package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.net.*;
import java.time.*;
import java.util.*;
import org.springframework.stereotype.Component;

@Component
public class Peers {
  public static final List<String> LINKS =
      List.of(
          "links_to_original_comment",
          "links_to_original_website",
          "links_to_original_author_profile");
  private final Store store;
  private final OncfProperties p;
  private final Clock clock;

  public Peers(Store s, OncfProperties p, Clock c) {
    store = s;
    this.p = p;
    clock = c;
  }

  public ObjectNode peer(ObjectNode s, String domain) {
    return Store.entry(s, "peers", domain);
  }

  public boolean authorized(ObjectNode peer) {
    return peer.path("authorized").asBoolean()
        && (!peer.has("prepared_until")
            || Validation.time(peer.path("prepared_until").asText(), true)
                .isAfter(clock.instant()));
  }

  public boolean accepting(ObjectNode peer) {
    if (!authorized(peer) || !peer.path("accepting").asBoolean(true)) return false;
    for (String c : LINKS)
      if (peer.path("links").path(c).asBoolean() && !p.getCapabilities().get(c)) return false;
    return true;
  }

  public void authorize(ObjectNode s, String domain, String path, String source) {
    ObjectNode peer = peer(s, domain);
    source(peer, path, source);
    if (!authorized(peer)) throw new ProtocolException(403, "unauthorized");
  }

  public void source(ObjectNode peer, String path, String source) {
    JsonNode list = peer.path("source_ips");
    JsonNode scopes = peer.path("ip_scope");
    String scope = path.substring(path.lastIndexOf('/') + 1);
    boolean apply = Set.of("comments", "updates", "deletions", "skips", "batch").contains(scope);
    for (JsonNode x : scopes) if (x.asText().equals(scope)) apply = true;
    if (!apply || !list.isArray() || list.isEmpty()) return;
    for (JsonNode range : list) if (inCidr(source, range.asText())) return;
    throw new ProtocolException(403, "source_ip_not_allowed");
  }

  public static boolean inCidr(String address, String cidr) {
    try {
      if (!address.matches("[0-9a-fA-F:.]+")) return false;
      String[] parts = cidr.split("/", -1);
      if (!parts[0].matches("[0-9a-fA-F:.]+")) return false;
      byte[] ip = InetAddress.getByName(address).getAddress(),
          net = InetAddress.getByName(parts[0]).getAddress();
      int bits = parts.length == 1 ? net.length * 8 : Integer.parseInt(parts[1]);
      if (ip.length != net.length || bits < 0 || bits > net.length * 8) return false;
      for (int i = 0; i < bits; i++)
        if ((ip[i / 8] & (1 << (7 - i % 8))) != (net[i / 8] & (1 << (7 - i % 8)))) return false;
      return true;
    } catch (Exception e) {
      return false;
    }
  }

  public ObjectNode health(ObjectNode s, String domain) {
    ObjectNode peer = peer(s, domain);
    boolean auth = authorized(peer);
    ObjectNode b =
        Outcome.of(200, "processed", "success", null)
            .body()
            .put("requesting_domain", domain)
            .put("responding_domain", p.getDomain())
            .put("authenticated", true)
            .put("authorized", auth)
            .put(
                "federation_status",
                auth && peer.path("outgoing").asBoolean(false) && !peer.has("prepared_until")
                    ? "active"
                    : "paused")
            .put("accepting_operations", accepting(peer));
    if (auth) {
      b.put("relationship_id", peer.path("relationship_id").asText());
      b.put("agreement_id", peer.path("agreement_id").asText());
    } else {
      b.putNull("relationship_id");
      b.putNull("agreement_id");
    }
    ObjectNode caps = Json.MAPPER.valueToTree(p.getCapabilities());
    for (String c : LINKS)
      caps.put(c, auth && peer.path("links").path(c).asBoolean() && p.getCapabilities().get(c));
    b.set("capabilities", caps);
    b.set("supported_comment_languages", Json.MAPPER.valueToTree(p.getLanguages()));
    return b;
  }

  public void rules(ObjectNode s, String domain, JsonNode input) {
    String id = Json.uuid(input, "agreement_id");
    JsonNode links = input.path("links");
    for (String c : LINKS) {
      if (!links.path(c).isBoolean() || (links.path(c).asBoolean() && !p.getCapabilities().get(c)))
        throw ProtocolException.invalid();
    }
    ObjectNode r = Json.object().put("agreement_id", id).put("valid", true);
    r.set("links", links.deepCopy());
    r.set(
        "source_ips",
        input.path("source_ips").isMissingNode()
            ? Json.MAPPER.createArrayNode()
            : input.path("source_ips").deepCopy());
    r.set(
        "ip_scope",
        input.path("ip_scope").isMissingNode()
            ? Json.MAPPER.createArrayNode()
            : input.path("ip_scope").deepCopy());
    if (!r.path("source_ips").isArray() || !r.path("ip_scope").isArray())
      throw ProtocolException.invalid();
    for (JsonNode scope : r.path("ip_scope"))
      if (!scope.isTextual()
          || !Set.of("health", "control", "federation-requests").contains(scope.asText()))
        throw ProtocolException.invalid();
    for (JsonNode cidr : r.path("source_ips")) {
      if (!cidr.isTextual()) throw ProtocolException.invalid();
      String c = cidr.asText();
      if (!inCidr(c.split("/")[0], c)) throw ProtocolException.invalid();
    }
    Store.section(s, "rules").set(domain, r);
  }

  public void activate(
      ObjectNode s, String domain, String relationship, String agreement, boolean outgoing) {
    JsonNode rules = Store.section(s, "rules").path(domain);
    if (!rules.path("valid").asBoolean() || !agreement.equals(rules.path("agreement_id").asText()))
      throw new ProtocolException(409, "agreement_mismatch");
    ObjectNode peer = peer(s, domain);
    if (peer.path("revoked").asBoolean()
        && relationship.equals(peer.path("relationship_id").asText()))
      throw new ProtocolException(409, "federation_request_closed");
    if (authorized(peer) && !relationship.equals(peer.path("relationship_id").asText()))
      throw new ProtocolException(409, "federation_request_closed");
    peer.put("authorized", true)
        .put("relationship_id", relationship)
        .put("agreement_id", agreement)
        .put("outgoing", outgoing)
        .put("accepting", true);
    peer.put("revoked", false);
    peer.remove("prepared_until");
    for (String field : List.of("links", "source_ips", "ip_scope"))
      peer.set(field, rules.path(field).deepCopy());
  }

  public void revoke(ObjectNode s, String domain) {
    ObjectNode peer = peer(s, domain);
    peer.put("authorized", false).put("outgoing", false).put("revoked", true);
    peer.remove("prepared_until");
    Store.entry(s, "rules", domain).put("valid", false);
    JsonNode intent = Store.section(s, "outgoing_intents").get(domain);
    if (intent != null) {
      ((ObjectNode) intent).put("withdrawn", true);
      ObjectNode initial =
          (ObjectNode)
              Store.section(s, "outbox").get(domain + "|" + intent.path("request_id").asText());
      if (initial != null && !initial.path("state").asText().equals("complete"))
        initial.put("state", "withdrawn");
    }
    for (JsonNode n : Store.section(s, "negotiations")) {
      if (n.path("requesting_domain").asText().equals(domain)
          && Set.of("pending", "accepted").contains(n.path("state").asText())) {
        ((ObjectNode) n)
            .put("state", "rejected")
            .put(
                "decided_at",
                clock.instant().truncatedTo(java.time.temporal.ChronoUnit.SECONDS).toString());
      }
    }
  }
}
