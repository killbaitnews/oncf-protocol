package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.net.URI;
import java.time.*;
import java.util.*;
import java.util.concurrent.ConcurrentHashMap;
import org.springframework.stereotype.Component;

@Component
public class Discovery {
  private final PublicHttp http;
  private final OncfProperties p;
  private final Identity identity;
  private final Clock clock;
  private final Store store;

  private record Cached(JsonNode document, Instant fetched) {}

  private final Map<String, Cached> cache = new ConcurrentHashMap<>();

  public Discovery(PublicHttp http, OncfProperties p, Identity identity, Clock clock, Store store) {
    this.http = http;
    this.p = p;
    this.identity = identity;
    this.clock = clock;
    this.store = store;
  }

  public JsonNode remote(String domain, boolean refresh) {
    Validation.domain(domain);
    Cached c = cache.get(domain);
    if (!refresh && c != null && c.fetched.plusSeconds(900).isAfter(clock.instant()))
      return c.document;
    var r =
        http.exchange(
            "GET",
            URI.create("https://" + domain + "/.well-known/oncf.json"),
            Map.of("Accept", "application/json"),
            null);
    if (r.status() != 200) throw new ProtocolException(503, "service_unavailable");
    JsonNode n = Json.parse(r.body());
    validate(n, domain);
    store.transaction(
        s -> {
          ObjectNode known = Store.entry(s, "known_keys", domain);
          for (JsonNode k : n.path("public_keys")) {
            String id = k.path("key_id").asText(), pub = k.path("public_key").asText();
            if (known.has(id) && !known.path(id).asText().equals(pub))
              throw new ProtocolException(401, "invalid_signature");
            known.put(id, pub);
            if (k.path("status").asText().equals("revoked"))
              Store.entry(s, "revoked_keys", domain).put(id, true);
          }
          return null;
        });
    cache.put(domain, new Cached(n, clock.instant()));
    return n;
  }

  public java.security.PublicKey key(String domain, String id) {
    JsonNode d = remote(domain, false);
    JsonNode k = find(d, id);
    if (k == null) k = find(remote(domain, true), id);
    if (k == null
        || k.path("status").asText().equals("revoked")
        || store.transaction(s -> Store.entry(s, "revoked_keys", domain).path(id).asBoolean()))
      throw new ProtocolException(401, "invalid_signature");
    return Crypto.publicKey(k.path("public_key").asText());
  }

  private JsonNode find(JsonNode d, String id) {
    for (JsonNode k : d.path("public_keys")) if (id.equals(k.path("key_id").asText())) return k;
    return null;
  }

  public static void validate(JsonNode n, String domain) {
    if (!n.isObject()
        || !n.path("protocol").asText().equals("ONCF")
        || !n.path("domain").asText().equals(domain)
        || !n.path("protocol_versions").isArray()
        || !n.path("supports_automatic_federation").isBoolean()
        || !n.path("public_keys").isArray()
        || n.path("public_keys").isEmpty()) throw ProtocolException.invalid();
    Validation.time(Json.text(n, "updated_at"), false);
    Validation.contacts(n.get("contact_emails"));
    for (String c : new OncfProperties().getCapabilities().keySet())
      if (!n.path("capabilities").path(c).isBoolean()) throw ProtocolException.invalid();
    if (!n.path("capabilities").path("supports_new_comments").asBoolean()
        || !n.path("capabilities").path("supports_deletions").asBoolean())
      throw ProtocolException.invalid();
    Set<String> ids = new HashSet<>();
    for (JsonNode k : n.path("public_keys")) {
      String id = Json.text(k, "key_id");
      if (!ids.add(id)
          || !k.path("algorithm").asText().equals("Ed25519")
          || !Set.of("active", "rotating", "revoked").contains(k.path("status").asText()))
        throw ProtocolException.invalid();
      Crypto.publicKey(Json.text(k, "public_key"));
      Validation.time(Json.text(k, "created_at"), false);
    }
    for (String e :
        List.of("federation", "health", "updates", "deletions", "skips", "control", "batch"))
      endpoint(n, e);
    if (n.path("supports_automatic_federation").asBoolean()) endpoint(n, "federation_requests");
  }

  public static URI endpoint(JsonNode n, String name) {
    String s = Json.text(n.path("endpoints"), name);
    Validation.https(s);
    URI u = URI.create(s);
    if (u.getRawQuery() != null || u.getRawFragment() != null) throw ProtocolException.invalid();
    return u;
  }

  public ObjectNode local() {
    ObjectNode d =
        Json.object()
            .put("protocol", "ONCF")
            .put("domain", p.getDomain())
            .put("updated_at", clock.instant().toString())
            .put("supports_automatic_federation", p.isAutomaticFederation());
    d.putArray("protocol_versions").add(OncfProperties.VERSION);
    ObjectNode e = d.putObject("endpoints");
    Map.of(
            "federation",
            "comments",
            "health",
            "health",
            "updates",
            "updates",
            "deletions",
            "deletions",
            "skips",
            "skips",
            "control",
            "control",
            "batch",
            "batch",
            "federation_requests",
            "federation-requests")
        .forEach((k, v) -> e.put(k, "https://" + p.getDomain() + "/oncf/v1/" + v));
    d.set("capabilities", Json.MAPPER.valueToTree(p.getCapabilities()));
    d.set("contact_emails", Json.MAPPER.valueToTree(p.getContactEmails()));
    ArrayNode keys = d.putArray("public_keys");
    keys.add(
        Json.object()
            .put("key_id", p.getKeyId())
            .put("algorithm", "Ed25519")
            .put("public_key", Crypto.rawPublic(identity.publicKey))
            .put("status", "active")
            .put("created_at", identity.createdAt));
    for (Map<String, String> k : p.getAdditionalPublicKeys()) keys.add(Json.MAPPER.valueToTree(k));
    validate(d, p.getDomain());
    return d;
  }
}
