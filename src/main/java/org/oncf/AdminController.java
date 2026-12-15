package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.util.*;
import org.springframework.http.*;
import org.springframework.web.bind.annotation.*;

/**
 * Local integration API; never part of the ONCF wire protocol. Disabled until a token is
 * configured.
 */
@RestController
@RequestMapping("/admin/oncf")
public class AdminController {
  private final Store store;
  private final OncfProperties p;
  private final Peers peers;
  private final Negotiations negotiations;
  private final Outbox outbox;
  private final Discovery discovery;
  private final java.time.Clock clock;

  public AdminController(
      Store s,
      OncfProperties p,
      Peers peers,
      Negotiations n,
      Outbox o,
      Discovery d,
      java.time.Clock clock) {
    store = s;
    this.p = p;
    this.peers = peers;
    negotiations = n;
    outbox = o;
    discovery = d;
    this.clock = clock;
  }

  private void token(String header) {
    if (p.getAdminToken().isBlank()) throw new ProtocolException(404, "not_found");
    if (header == null
        || !MessageDigest.isEqual(
            ("Bearer " + p.getAdminToken()).getBytes(StandardCharsets.UTF_8),
            header.getBytes(StandardCharsets.UTF_8)))
      throw new ProtocolException(403, "unauthorized");
  }

  @GetMapping("/{section}")
  public JsonNode inspect(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String section) {
    token(authorization);
    if (!Set.of("peers", "negotiations", "comments", "outbox", "operations", "outgoing_intents")
        .contains(section)) throw new ProtocolException(404, "not_found");
    return store.transaction(s -> Store.section(s, section).deepCopy());
  }

  @PostMapping("/peers/{domain}/{action}")
  public JsonNode peer(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String domain,
      @PathVariable String action,
      @RequestBody byte[] raw) {
    token(authorization);
    Validation.domain(domain);
    JsonNode input = Json.parse(raw);
    if (!input.isObject()) throw ProtocolException.invalid();
    JsonNode health = action.equals("enable-outgoing") ? outbox.health(domain) : null;
    return store.transaction(
        s -> {
          ObjectNode peer = peers.peer(s, domain);
          switch (action) {
            case "rules" -> {
              String agreement = Json.uuid(input, "agreement_id");
              JsonNode old = Store.section(s, "rules").path(domain);
              if (old.has("agreement_id")
                  && !old.path("valid").asBoolean()
                  && old.path("agreement_id").asText().equals(agreement))
                throw new ProtocolException(409, "agreement_mismatch");
              if (old.has("agreement_id") && !old.path("agreement_id").asText().equals(agreement)) {
                if (peers.authorized(peer))
                  throw new ProtocolException(409, "federation_request_closed");
                for (JsonNode n : Store.section(s, "negotiations"))
                  if (n.path("requesting_domain").asText().equals(domain)
                      && n.path("state").asText().equals("accepted"))
                    negotiations.decide(s, domain, n.path("request_id").asText(), false, "");
              }
              if (old.path("agreement_id").asText().equals(agreement)
                  && old.path("valid").asBoolean()
                  && !sameRules(old, input)) throw new ProtocolException(409, "agreement_mismatch");
              peers.rules(s, domain, input);
            }
            case "activate" -> {
              if (Store.section(s, "outgoing_intents").has(domain))
                throw new ProtocolException(409, "federation_request_conflict");
              for (JsonNode n : Store.section(s, "negotiations")) {
                negotiations.expire((ObjectNode) n);
                if (n.path("requesting_domain").asText().equals(domain) && Negotiations.open(n))
                  negotiations.decide(s, domain, n.path("request_id").asText(), false, "");
              }
              peers.activate(
                  s,
                  domain,
                  Json.uuid(input, "relationship_id"),
                  Json.uuid(input, "agreement_id"),
                  false);
            }
            case "revoke" -> peers.revoke(s, domain);
            case "pause" -> {
              peer.put("outgoing", false);
              queueControl(s, domain, peer, true);
            }
            case "enable-outgoing" -> {
              if (!peers.authorized(peer)
                  || peer.has("prepared_until")
                  || !outbox.matches(peer, health))
                throw new ProtocolException(409, "agreement_mismatch");
              peer.put("outgoing", true);
              queueControl(s, domain, peer, false);
              if (Store.section(s, "outgoing_intents")
                  .path(domain)
                  .path("request_state")
                  .asText()
                  .equals("confirmed")) Store.section(s, "outgoing_intents").remove(domain);
            }
            case "acceptance" -> {
              if (!input.path("accepting").isBoolean()) throw ProtocolException.invalid();
              peer.put("accepting", input.path("accepting").asBoolean());
            }
            default -> throw new ProtocolException(404, "not_found");
          }
          return peers.health(s, domain);
        });
  }

  private boolean sameRules(JsonNode old, JsonNode input) {
    for (String field : List.of("links", "source_ips", "ip_scope")) {
      JsonNode a = old.path(field), b = input.path(field);
      if (b.isMissingNode() && a.isArray() && a.isEmpty()) continue;
      if (!a.equals(b)) return false;
    }
    return true;
  }

  private void queueControl(ObjectNode s, String domain, ObjectNode peer, boolean pause) {
    if (!peers.authorized(peer)) throw new ProtocolException(403, "unauthorized");
    long seq = peer.path("outbound_control_sequence").asLong() + 1;
    peer.put("outbound_control_sequence", seq);
    ObjectNode b =
        base(pause ? "federation.pause" : "federation.resume")
            .put("control_sequence", seq)
            .put("reason", "Administrator action")
            .put("timestamp", clock.instant().toString());
    outbox.enqueue(s, domain, b, "control");
  }

  @PostMapping("/blocks")
  public JsonNode block(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @RequestBody byte[] raw) {
    token(authorization);
    JsonNode n = Json.parse(raw);
    String d = Validation.domain(Json.text(n, "domain")), author = Json.text(n, "author_id");
    if (!n.path("blocked").isBoolean()) throw ProtocolException.invalid();
    return store.transaction(
        s -> {
          Store.section(s, "blocks").put(d + "|" + author, n.path("blocked").asBoolean());
          return Json.object().put("saved", true);
        });
  }

  @PostMapping("/negotiations/{domain}/{request}/{decision}")
  public JsonNode decide(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String domain,
      @PathVariable String request,
      @PathVariable String decision,
      @RequestBody byte[] raw) {
    token(authorization);
    if (!Set.of("accept", "reject").contains(decision)) throw ProtocolException.invalid();
    JsonNode n = Json.parse(raw);
    return store.transaction(
        s -> {
          negotiations.decide(
              s,
              domain,
              request,
              decision.equals("accept"),
              decision.equals("accept") ? Json.uuid(n, "agreement_id") : "");
          return Json.object().put("saved", true);
        });
  }

  @PostMapping("/requests/{domain}/{action}")
  public JsonNode request(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String domain,
      @PathVariable String action) {
    token(authorization);
    Validation.domain(domain);
    if (action.equals("start")
        && !discovery.remote(domain, true).path("supports_automatic_federation").asBoolean())
      throw new ProtocolException(503, "federation_requests_disabled");
    return store.transaction(
        s -> {
          ObjectNode intents = Store.section(s, "outgoing_intents");
          ObjectNode intent = (ObjectNode) intents.get(domain);
          ObjectNode b;
          if (action.equals("start")) {
            if (intent != null) throw new ProtocolException(409, "federation_request_conflict");
            if (peers.authorized(peers.peer(s, domain)))
              throw new ProtocolException(409, "federation_request_closed");
            for (JsonNode n : Store.section(s, "negotiations")) {
              negotiations.expire((ObjectNode) n);
              if (n.path("requesting_domain").asText().equals(domain) && Negotiations.open(n))
                throw new ProtocolException(409, "federation_request_conflict");
            }
            b = adminBase("federation.request", domain);
            b.set("contact_emails", Json.MAPPER.valueToTree(p.getContactEmails()));
            intent =
                Json.object()
                    .put("request_id", b.path("operation_id").asText())
                    .put("request_state", "pending");
            intents.set(domain, intent);
          } else {
            if (intent == null) throw new ProtocolException(404, "not_found");
            String ref = intent.path("request_id").asText();
            if (action.equals("resolve")) {
              if (!Set.of("confirmed", "rejected", "expired", "cancelled")
                  .contains(intent.path("request_state").asText()))
                throw new ProtocolException(409, "federation_request_conflict");
              intents.remove(domain);
              return Json.object().put("saved", true);
            }
            if (action.equals("confirm")) {
              if (intent.has("confirmation_id"))
                return Json.object().put("operation_id", intent.path("confirmation_id").asText());
              if (!intent.path("request_state").asText().equals("accepted"))
                throw new ProtocolException(409, "federation_not_accepted");
              String agreement = intent.path("agreement_id").asText();
              if (!Validation.time(intent.path("expires_at").asText(), true)
                  .isAfter(clock.instant()))
                throw new ProtocolException(409, "federation_request_closed");
              peers.activate(s, domain, ref, agreement, false);
              ObjectNode peer = peers.peer(s, domain);
              peer.put("prepared_until", intent.path("expires_at").asText());
              b =
                  adminBase("federation.confirm", domain)
                      .put("request_operation_id", ref)
                      .put("agreement_id", agreement);
              intent.put("confirmation_id", b.path("operation_id").asText());
            } else if (action.equals("cancel")) {
              if (intent.has("confirmation_id"))
                throw new ProtocolException(409, "federation_request_conflict");
              if (intent.has("cancellation_id"))
                return Json.object().put("operation_id", intent.path("cancellation_id").asText());
              b = adminBase("federation.cancel", domain).put("request_operation_id", ref);
              intent.put("cancellation_id", b.path("operation_id").asText());
              ObjectNode peer = peers.peer(s, domain);
              peer.put("outgoing", false);
              if (peer.has("prepared_until")) peer.put("authorized", false);
              ObjectNode original = (ObjectNode) Store.section(s, "outbox").get(domain + "|" + ref);
              if (original != null) original.put("state", "withdrawn");
            } else throw ProtocolException.invalid();
          }
          return Json.object()
              .put("operation_id", outbox.enqueue(s, domain, b, "federation_requests"));
        });
  }

  @PostMapping("/outbox/{domain}")
  public JsonNode enqueue(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String domain,
      @RequestBody byte[] raw) {
    token(authorization);
    Validation.domain(domain);
    JsonNode n = Json.parse(raw);
    String type = Json.text(n, "operation");
    String endpoint =
        Map.of("create", "federation", "update", "updates", "delete", "deletions", "skip", "skips")
            .get(type);
    if (endpoint == null || n.has("sequence")) throw ProtocolException.invalid();
    ObjectNode b = n.deepCopy();
    b.put("protocol_version", OncfProperties.VERSION);
    if (!b.has("operation_id")) b.put("operation_id", UUID.randomUUID().toString());
    Validation.commentId(Json.text(b, "comment_id"), p.getDomain());
    if (type.equals("create") || type.equals("update")) {
      if (!b.path("comment_id").asText().equals(b.path("comment").path("id").asText()))
        throw ProtocolException.invalid();
      Validation.comment(
          b.path("comment"), type.equals("create"), b.path("update_type").asText(), p.getDomain());
    } else if (b.has("comment")) throw ProtocolException.invalid();
    return store.transaction(
        s -> {
          if (!peers.authorized(peers.peer(s, domain)))
            throw new ProtocolException(403, "unauthorized");
          return Json.object().put("operation_id", outbox.enqueue(s, domain, b, endpoint));
        });
  }

  @PostMapping("/outbox/{domain}/{id}/recover")
  public JsonNode recover(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String domain,
      @PathVariable String id) {
    token(authorization);
    return store.transaction(
        s -> {
          ObjectNode item = (ObjectNode) Store.section(s, "outbox").get(domain + "|" + id);
          if (item == null || !item.has("body")) throw new ProtocolException(404, "not_found");
          item.put("explicit_recovery", true).put("state", "queued").put("next_at", 0);
          return Json.object().put("saved", true);
        });
  }

  @PostMapping("/outbox/{domain}/{id}/replace")
  public JsonNode replace(
      @RequestHeader(value = "Authorization", required = false) String authorization,
      @PathVariable String domain,
      @PathVariable String id,
      @RequestBody byte[] raw) {
    token(authorization);
    JsonNode input = Json.parse(raw);
    if (!input.path("pre_admission_rejection").isBoolean()
        || !input.path("pre_admission_rejection").asBoolean()) throw ProtocolException.invalid();
    JsonNode operation = input.path("operation");
    if (!operation.isObject()) throw ProtocolException.invalid();
    return store.transaction(
        s -> {
          ObjectNode old = (ObjectNode) Store.section(s, "outbox").get(domain + "|" + id);
          if (old == null
              || !old.path("state").asText().equals("failed")
              || !old.has("sequence")
              || !Set.of(
                      "invalid_request",
                      "payload_too_large",
                      "unsupported_capability",
                      "recovery_requires_create")
                  .contains(old.path("result").path("body").path("code").asText()))
            throw new ProtocolException(409, "sequence_conflict");
          ObjectNode b = operation.deepCopy();
          String type = Json.text(b, "operation");
          String endpoint =
              Map.of(
                      "create",
                      "federation",
                      "update",
                      "updates",
                      "delete",
                      "deletions",
                      "skip",
                      "skips")
                  .get(type);
          if (endpoint == null
              || b.has("sequence")
              || !old.path("comment_id").asText().equals(Json.text(b, "comment_id")))
            throw ProtocolException.invalid();
          b.put("protocol_version", OncfProperties.VERSION)
              .put("operation_id", UUID.randomUUID().toString())
              .put("sequence", old.path("sequence").asLong());
          if (type.equals("create") || type.equals("update")) {
            if (!b.path("comment_id").asText().equals(b.path("comment").path("id").asText()))
              throw ProtocolException.invalid();
            Validation.comment(
                b.path("comment"),
                type.equals("create"),
                b.path("update_type").asText(),
                p.getDomain());
          } else if (b.has("comment")) throw ProtocolException.invalid();
          String newId = outbox.enqueue(s, domain, b, endpoint);
          old.put("state", "replaced");
          return Json.object().put("operation_id", newId);
        });
  }

  private ObjectNode base(String operation) {
    return Json.object()
        .put("protocol_version", OncfProperties.VERSION)
        .put("operation", operation)
        .put("operation_id", UUID.randomUUID().toString());
  }

  private ObjectNode adminBase(String operation, String domain) {
    return base(operation).put("requesting_domain", p.getDomain()).put("target_domain", domain);
  }

  @ExceptionHandler(ProtocolException.class)
  public ResponseEntity<JsonNode> error(ProtocolException e) {
    return ResponseEntity.status(e.http).body(Outcome.error(e.http, e.code, null).body());
  }
}
