package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import jakarta.servlet.http.HttpServletRequest;
import java.io.*;
import java.time.*;
import java.time.temporal.ChronoUnit;
import java.util.*;
import org.springframework.http.*;
import org.springframework.web.bind.annotation.*;

@RestController
public class Gateway {
  private final OncfProperties p;
  private final Identity identity;
  private final Store store;
  private final Discovery discovery;
  private final Authentication auth;
  private final Peers peers;
  private final OperationProcessor processor;
  private final Negotiations negotiations;
  private final Clock clock;

  public Gateway(
      OncfProperties p,
      Identity i,
      Store s,
      Discovery d,
      Authentication a,
      Peers peers,
      OperationProcessor processor,
      Negotiations n,
      Clock c) {
    this.p = p;
    identity = i;
    store = s;
    discovery = d;
    auth = a;
    this.peers = peers;
    this.processor = processor;
    negotiations = n;
    clock = c;
  }

  @GetMapping("/.well-known/oncf.json")
  public ResponseEntity<byte[]> discovery() {
    return ResponseEntity.ok()
        .contentType(MediaType.APPLICATION_JSON)
        .body(Json.bytes(discovery.local()));
  }

  @RequestMapping("/oncf/v1/**")
  public ResponseEntity<byte[]> incoming(HttpServletRequest request) {
    String sender = "unknown", id = null;
    Outcome out;
    try {
      if (!request.getMethod().equals("POST")
          || request.getQueryString() != null
          || request.getRequestURI().contains("%")) throw ProtocolException.invalid();
      String contentType = request.getContentType();
      if (contentType == null) throw ProtocolException.invalid();
      MediaType ct = MediaType.parseMediaType(contentType);
      if (!ct.isCompatibleWith(MediaType.APPLICATION_JSON)
          || (ct.getCharset() != null
              && !ct.getCharset().equals(java.nio.charset.StandardCharsets.UTF_8))
          || request.getHeader("Content-Encoding") != null) throw ProtocolException.invalid();
      byte[] raw = request.getInputStream().readNBytes(1048577);
      if (raw.length > 1048576) throw new ProtocolException(413, "payload_too_large");
      JsonNode body = Json.parse(raw);
      if (!body.isObject()) throw ProtocolException.invalid();
      if (!OncfProperties.VERSION.equals(Json.text(body, "protocol_version")))
        throw new ProtocolException(400, "unsupported_version");
      sender = auth.authenticate(request, body, raw);
      id = body.path("operation_id").asText(null);
      String authenticated = sender;
      out =
          store.transaction(
              s ->
                  dispatch(
                      s, authenticated, request.getRequestURI(), request.getRemoteAddr(), body));
    } catch (ProtocolException e) {
      out = Outcome.error(e.http, e.code, id);
    } catch (Exception e) {
      out = Outcome.error(500, "internal_error", id);
    }
    return signed(request, sender, out);
  }

  Outcome dispatch(ObjectNode s, String sender, String path, String source, JsonNode body) {
    String id = body.path("operation_id").asText(null);
    ObjectNode peer = peers.peer(s, sender);
    peers.source(peer, path, source);
    ObjectNode rate = Store.entry(s, "rates", sender);
    long bucket = clock.instant().getEpochSecond() / 60;
    if (rate.path("bucket").asLong() != bucket) rate.put("bucket", bucket).put("count", 0);
    if (rate.path("count").asInt() >= p.getRequestsPerMinute()) {
      Outcome limited = Outcome.error(429, "rate_limited", id);
      limited.body().put("retry_after", 60 - clock.instant().getEpochSecond() % 60);
      return limited;
    }
    rate.put("count", rate.path("count").asInt() + 1);
    if (path.equals("/oncf/v1/health")) {
      Json.fields(body, Set.of("protocol_version", "requesting_domain"));
      if (!sender.equals(Json.text(body, "requesting_domain"))) throw ProtocolException.invalid();
      return new Outcome(200, peers.health(s, sender));
    }
    if (path.equals("/oncf/v1/federation-requests")) return negotiations.handle(s, sender, body);
    peers.authorize(s, sender, path, source);
    if (path.equals("/oncf/v1/control")) return processor.control(s, sender, body);
    if (path.equals("/oncf/v1/batch")) return batch(s, sender, body);
    String type =
        Map.of(
                "/oncf/v1/comments",
                "create",
                "/oncf/v1/updates",
                "update",
                "/oncf/v1/deletions",
                "delete",
                "/oncf/v1/skips",
                "skip")
            .get(path);
    if (type == null) throw new ProtocolException(404, "not_found");
    if (!type.equals(body.path("operation").asText())) throw ProtocolException.invalid();
    return processor.process(s, sender, body);
  }

  private Outcome batch(ObjectNode s, String sender, JsonNode body) {
    Json.fields(body, Set.of("protocol_version", "operations"));
    JsonNode ops = body.path("operations");
    if (!ops.isArray() || ops.isEmpty()) throw ProtocolException.invalid();
    if (ops.size() > 100) throw new ProtocolException(413, "payload_too_large");
    Set<String> ids = new HashSet<>();
    for (JsonNode op : ops) {
      if (!op.isObject()
          || Set.of(
                  "federation.pause",
                  "federation.resume",
                  "federation.request",
                  "federation.confirm",
                  "federation.cancel")
              .contains(op.path("operation").asText())) throw ProtocolException.invalid();
      String id = op.path("operation_id").asText();
      if (Json.isUuid(id) && !ids.add(id)) throw ProtocolException.invalid();
    }
    List<Outcome> outcomes = new ArrayList<>();
    for (JsonNode op : ops) {
      if (!OncfProperties.VERSION.equals(op.path("protocol_version").asText()))
        outcomes.add(Outcome.error(400, "invalid_request", op.path("operation_id").asText()));
      else outcomes.add(processor.process(s, sender, op));
    }
    Outcome out = Outcome.of(200, "processed", "batch_processed", null);
    ArrayNode results = out.body().putArray("results");
    int index = 0;
    for (Outcome result : outcomes) {
      String id = result.body().path("operation_id").asText();
      JsonNode record = Store.section(s, "operations").get(sender + "|" + id);
      if (result.http() == 202 && record != null && record.has("result"))
        result = Outcome.from(record.path("result"));
      ObjectNode row = result.body().deepCopy();
      row.remove("protocol_version");
      row.put("index", index++).put("http_status", result.http());
      results.add(row);
    }
    return out;
  }

  ResponseEntity<byte[]> signed(HttpServletRequest request, String sender, Outcome out) {
    byte[] raw = Json.bytes(out.body());
    String requestId = "invalid";
    try {
      String v = Authentication.header(request, "ONCF-Request-Id");
      if (Json.isUuid(v)) requestId = v;
    } catch (Exception ignored) {
    }
    String timestamp = clock.instant().truncatedTo(ChronoUnit.SECONDS).toString(),
        hash = Json.hash(raw);
    String canonical =
        Crypto.response(
            OncfProperties.VERSION,
            out.http(),
            request.getMethod(),
            request.getRequestURI(),
            p.getDomain(),
            sender,
            p.getKeyId(),
            timestamp,
            requestId,
            hash);
    HttpHeaders headers = new HttpHeaders();
    headers.setContentType(MediaType.APPLICATION_JSON);
    headers.set("Cache-Control", "no-store");
    headers.set("ONCF-Domain", p.getDomain());
    headers.set("ONCF-Key-Id", p.getKeyId());
    headers.set("ONCF-Request-Id", requestId);
    headers.set("ONCF-Timestamp", timestamp);
    headers.set("ONCF-Content-Hash", hash);
    headers.set("ONCF-Signature", Crypto.sign(identity.privateKey, canonical));
    if (out.http() == 202 || out.http() == 429)
      headers.set("Retry-After", out.body().path("retry_after").asText());
    return new ResponseEntity<>(raw, headers, HttpStatusCode.valueOf(out.http()));
  }
}
