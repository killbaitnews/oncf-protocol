package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.time.*;
import java.time.temporal.ChronoUnit;
import java.util.*;
import org.springframework.stereotype.Component;

@Component
public class Negotiations {
  private final OncfProperties p;
  private final Peers peers;
  private final Clock clock;

  public Negotiations(OncfProperties p, Peers peers, Clock c) {
    this.p = p;
    this.peers = peers;
    clock = c;
  }

  public Outcome handle(ObjectNode s, String sender, JsonNode op) {
    String id = Json.uuid(op, "operation_id");
    if (!sender.equals(Json.text(op, "requesting_domain"))
        || !p.getDomain().equals(Json.text(op, "target_domain"))) throw ProtocolException.invalid();
    String key = sender + "|" + id, fp = Json.fingerprint(op);
    ObjectNode records = Store.section(s, "operations"),
        requests = Store.section(s, "negotiations");
    if (records.has(key)) {
      JsonNode rec = records.get(key);
      if (!fp.equals(rec.path("fingerprint").asText()))
        return Outcome.error(409, "duplicate_operation_conflict", id);
      if (rec.path("kind").asText().equals("request")) {
        ObjectNode n = (ObjectNode) requests.get(key);
        expire(n);
        return response(n, id, null, false);
      }
      return Outcome.from(rec.path("result"));
    }
    Outcome out;
    try {
      String type = Json.text(op, "operation");
      Set<String> fields =
          new HashSet<>(
              Set.of(
                  "protocol_version",
                  "operation",
                  "operation_id",
                  "requesting_domain",
                  "target_domain"));
      switch (type) {
        case "federation.request" -> fields.add("contact_emails");
        case "federation.confirm" -> {
          fields.add("request_operation_id");
          fields.add("agreement_id");
        }
        case "federation.cancel" -> fields.add("request_operation_id");
        default -> throw ProtocolException.invalid();
      }
      Json.fields(op, fields);
      if (type.equals("federation.request")) {
        Validation.contacts(op.get("contact_emails"));
        if (!p.isAutomaticFederation())
          return Outcome.error(503, "federation_requests_disabled", id);
        if (peers.authorized(peers.peer(s, sender)))
          throw new ProtocolException(409, "federation_request_closed");
        for (JsonNode existing : requests) {
          ObjectNode n = (ObjectNode) existing;
          expire(n);
          if (n.path("requesting_domain").asText().equals(sender) && open(n))
            throw new ProtocolException(409, "federation_request_conflict");
        }
        if (Store.section(s, "outgoing_intents").has(sender))
          throw new ProtocolException(409, "federation_request_conflict");
        ObjectNode n =
            Json.object()
                .put("requesting_domain", sender)
                .put("request_id", id)
                .put("state", "pending")
                .put("expires_at", now().plus(Duration.ofDays(30)).toString());
        requests.set(key, n);
        records.set(
            key,
            Json.object()
                .put("kind", "request")
                .put("fingerprint", fp)
                .put("processed_at", now().toString()));
        if (op.has("contact_emails"))
          Store.section(s, "negotiation_contacts").set(key, op.get("contact_emails").deepCopy());
        return response(n, id, null, false);
      }
      String request = Json.uuid(op, "request_operation_id");
      JsonNode target = requests.get(sender + "|" + request);
      if (target == null) {
        for (JsonNode n : requests)
          if (n.path("request_id").asText().equals(request))
            throw new ProtocolException(403, "unauthorized");
        throw new ProtocolException(404, "not_found");
      }
      ObjectNode n = (ObjectNode) target;
      expire(n);
      if (!open(n)) throw new ProtocolException(409, "federation_request_closed");
      if (type.equals("federation.confirm")) {
        String agreement = Json.uuid(op, "agreement_id");
        if (!n.path("state").asText().equals("accepted"))
          throw new ProtocolException(409, "federation_not_accepted");
        if (!agreement.equals(n.path("agreement_id").asText()))
          throw new ProtocolException(409, "agreement_mismatch");
        JsonNode rules = Store.section(s, "rules").path(sender);
        if (!rules.path("valid").asBoolean()
            || !agreement.equals(rules.path("agreement_id").asText())) {
          terminal(n, "rejected");
          throw new ProtocolException(409, "federation_request_closed");
        }
        peers.activate(s, sender, request, agreement, true);
        terminal(n, "confirmed");
      } else terminal(n, "cancelled");
      out = response(n, id, request, true);
    } catch (ProtocolException e) {
      out = Outcome.error(e.http, e.code, id);
      if (op.has("request_operation_id") && Json.isUuid(op.path("request_operation_id").asText()))
        out.body().put("request_operation_id", op.path("request_operation_id").asText());
    }
    if (out.terminal()) {
      ObjectNode rec =
          Json.object()
              .put("fingerprint", fp)
              .put("final", true)
              .put("processed_at", now().toString());
      rec.set("result", out.record());
      records.set(key, rec);
    }
    return out;
  }

  public void decide(
      ObjectNode s, String sender, String request, boolean approve, String agreement) {
    ObjectNode n = (ObjectNode) Store.section(s, "negotiations").get(sender + "|" + request);
    if (n == null) throw new ProtocolException(404, "not_found");
    expire(n);
    if (!open(n)) throw new ProtocolException(409, "federation_request_closed");
    if (!approve) {
      terminal(n, "rejected");
      return;
    }
    JsonNode rules = Store.section(s, "rules").path(sender);
    if (!rules.path("valid").asBoolean() || !agreement.equals(rules.path("agreement_id").asText()))
      throw new ProtocolException(409, "agreement_mismatch");
    if (n.path("state").asText().equals("accepted")) {
      if (!n.path("agreement_id").asText().equals(agreement))
        throw new ProtocolException(409, "agreement_mismatch");
      return;
    }
    if (peers.authorized(peers.peer(s, sender)))
      throw new ProtocolException(409, "federation_request_closed");
    n.put("state", "accepted").put("agreement_id", agreement).put("approved_at", now().toString());
  }

  public void expire(ObjectNode n) {
    if (open(n) && !Validation.time(n.path("expires_at").asText(), true).isAfter(clock.instant()))
      terminal(n, "expired");
  }

  public static boolean open(JsonNode n) {
    return Set.of("pending", "accepted").contains(n.path("state").asText());
  }

  private void terminal(ObjectNode n, String state) {
    n.put("state", state).put("decided_at", now().toString());
  }

  private Instant now() {
    return clock.instant().truncatedTo(ChronoUnit.SECONDS);
  }

  private Outcome response(ObjectNode n, String id, String ref, boolean command) {
    String state = n.path("state").asText();
    boolean pending = open(n);
    String status =
        pending ? "pending" : state.equals("confirmed") || command ? "processed" : "rejected";
    Outcome out = Outcome.of(pending ? 202 : 200, status, "federation_" + state, id);
    ObjectNode b =
        out.body()
            .put("requesting_domain", n.path("requesting_domain").asText())
            .put("responding_domain", p.getDomain())
            .put("request_state", state)
            .put("expires_at", n.path("expires_at").asText());
    if (ref != null) b.put("request_operation_id", ref);
    if (pending) b.put("retry_after", 60);
    for (String field : List.of("agreement_id", "approved_at", "decided_at"))
      if (n.has(field)) b.set(field, n.get(field));
    if (state.equals("confirmed")) b.put("relationship_id", n.path("request_id").asText());
    return out;
  }
}
