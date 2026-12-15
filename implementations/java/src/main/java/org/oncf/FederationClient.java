package org.oncf;

import com.fasterxml.jackson.databind.*;
import java.net.URI;
import java.security.SecureRandom;
import java.time.*;
import java.time.temporal.ChronoUnit;
import java.util.*;
import org.springframework.stereotype.Component;

@Component
public class FederationClient {
  private final PublicHttp http;
  private final Discovery discovery;
  private final OncfProperties p;
  private final Identity identity;
  private final Clock clock;
  private final SecureRandom random = new SecureRandom();

  public FederationClient(PublicHttp h, Discovery d, OncfProperties p, Identity i, Clock c) {
    http = h;
    discovery = d;
    this.p = p;
    identity = i;
    clock = c;
  }

  public Outcome send(String domain, String endpoint, JsonNode body) {
    JsonNode d = discovery.remote(domain, false);
    boolean version = false;
    for (JsonNode v : d.path("protocol_versions"))
      if (v.asText().equals(OncfProperties.VERSION)) version = true;
    if (!version) throw new ProtocolException(400, "unsupported_version");
    URI uri = Discovery.endpoint(d, endpoint);
    byte[] raw = Json.bytes(body), nonce = new byte[24];
    random.nextBytes(nonce);
    String requestId = UUID.randomUUID().toString(),
        timestamp = clock.instant().truncatedTo(ChronoUnit.SECONDS).toString(),
        hash = Json.hash(raw),
        n = Crypto.B64.encodeToString(nonce);
    String signature =
        Crypto.sign(
            identity.privateKey,
            Crypto.request(
                OncfProperties.VERSION,
                "POST",
                uri.getRawPath(),
                p.getDomain(),
                domain,
                p.getKeyId(),
                timestamp,
                n,
                hash,
                requestId));
    Map<String, String> headers =
        new LinkedHashMap<>(
            Map.of(
                "ONCF-Domain",
                p.getDomain(),
                "ONCF-Key-Id",
                p.getKeyId(),
                "ONCF-Request-Id",
                requestId,
                "ONCF-Timestamp",
                timestamp,
                "ONCF-Nonce",
                n,
                "ONCF-Content-Hash",
                hash,
                "ONCF-Signature",
                signature,
                "Accept",
                "application/json"));
    PublicHttp.Reply reply = http.exchange("POST", uri, headers, raw);
    return verify(reply, domain, uri.getRawPath(), requestId, body);
  }

  Outcome verify(
      PublicHttp.Reply reply, String domain, String path, String requestId, JsonNode request) {
    String responder = header(reply, "ONCF-Domain"),
        key = header(reply, "ONCF-Key-Id"),
        ts = header(reply, "ONCF-Timestamp"),
        id = header(reply, "ONCF-Request-Id"),
        hash = header(reply, "ONCF-Content-Hash"),
        sig = header(reply, "ONCF-Signature");
    if (!domain.equals(responder) || !requestId.equals(id) || !hash.equals(Json.hash(reply.body())))
      throw new ProtocolException(401, "invalid_signature");
    Authentication.fresh(ts, clock);
    JsonNode b = Json.parse(reply.body());
    if (!OncfProperties.VERSION.equals(b.path("protocol_version").asText()))
      throw new ProtocolException(400, "unsupported_version");
    if (!Crypto.verify(
        discovery.key(domain, key),
        Crypto.response(
            OncfProperties.VERSION,
            reply.status(),
            "POST",
            path,
            domain,
            p.getDomain(),
            key,
            ts,
            id,
            hash),
        sig)) throw new ProtocolException(401, "invalid_signature");
    String contentType = header(reply, "Content-Type");
    if (!org.springframework.http.MediaType.parseMediaType(contentType)
            .isCompatibleWith(org.springframework.http.MediaType.APPLICATION_JSON)
        || reply.headers().containsKey("Content-Encoding")) throw ProtocolException.invalid();
    if (!b.isObject()
        || !Set.of("accepted", "processed", "pending", "ignored", "rejected")
            .contains(b.path("status").asText())
        || !b.path("code").isTextual()) throw ProtocolException.invalid();
    if (request.has("operation_id")
        && !request.path("operation_id").asText().equals(b.path("operation_id").asText()))
      throw ProtocolException.invalid();
    validateOutcome(reply.status(), b, request);
    if (reply.status() == 202 || reply.status() == 429) {
      long seconds = Json.positive(b, "retry_after");
      if (reply.status() == 202 && seconds < 60) throw ProtocolException.invalid();
      if (!Long.toString(seconds).equals(header(reply, "Retry-After")))
        throw ProtocolException.invalid();
    }
    return new Outcome(reply.status(), (com.fasterxml.jackson.databind.node.ObjectNode) b);
  }

  private void validateOutcome(int http, JsonNode b, JsonNode request) {
    String code = b.path("code").asText(),
        status = b.path("status").asText(),
        operation = request.path("operation").asText();
    int expected =
        switch (code) {
          case "success",
              "stale_operation",
              "comment_deleted",
              "reply_target_unknown",
              "sequence_skipped",
              "batch_processed",
              "federation_confirmed",
              "federation_rejected",
              "federation_expired",
              "federation_cancelled" ->
              200;
          case "sequence_gap", "federation_pending", "federation_accepted" -> 202;
          case "invalid_request", "unsupported_version", "unsupported_capability" -> 400;
          case "invalid_signature", "replay_detected" -> 401;
          case "unauthorized", "source_ip_not_allowed" -> 403;
          case "not_found" -> 404;
          case "duplicate_operation_conflict",
              "sequence_conflict",
              "recovery_requires_create",
              "federation_not_accepted",
              "agreement_mismatch",
              "federation_request_closed",
              "federation_request_conflict" ->
              409;
          case "payload_too_large" -> 413;
          case "rate_limited" -> 429;
          case "internal_error" -> 500;
          case "federation_paused",
              "service_unavailable",
              "pending_expired",
              "federation_requests_disabled" ->
              503;
          default -> throw ProtocolException.invalid();
        };
    String required =
        switch (code) {
          case "success" ->
              Set.of("create", "update").contains(operation) ? "accepted" : "processed";
          case "stale_operation", "comment_deleted", "reply_target_unknown", "sequence_skipped" ->
              "ignored";
          case "sequence_gap", "pending_expired", "federation_pending", "federation_accepted" ->
              "pending";
          case "batch_processed", "federation_confirmed" -> "processed";
          case "federation_cancelled" ->
              operation.equals("federation.cancel") ? "processed" : "rejected";
          default -> "rejected";
        };
    if (http != expected || !required.equals(status)) throw ProtocolException.invalid();
  }

  private String header(PublicHttp.Reply r, String name) {
    List<String> values = r.headers().get(name);
    if (values == null || values.size() != 1) throw new ProtocolException(401, "invalid_signature");
    String s = values.getFirst();
    if (s.isBlank() || !s.equals(s.strip()) || s.contains("\r") || s.contains("\n"))
      throw new ProtocolException(401, "invalid_signature");
    return s;
  }
}
