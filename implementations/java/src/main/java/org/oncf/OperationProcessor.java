package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.time.*;
import java.util.*;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.stereotype.Component;

/**
 * All transitions run under Store's database lock. Permanent records never contain comment data.
 */
@Component
public class OperationProcessor {
  private final Store store;
  private final Peers peers;
  private final OncfProperties p;
  private final Clock clock;

  public OperationProcessor(Store s, Peers peers, OncfProperties p, Clock c) {
    store = s;
    this.peers = peers;
    this.p = p;
    clock = c;
  }

  public Outcome process(ObjectNode s, String sender, JsonNode op) {
    String id = null, key = null;
    ObjectNode rec = null;
    try {
      id = Json.uuid(op, "operation_id");
      String comment = Validation.commentId(Json.text(op, "comment_id"), sender);
      long sequence = Json.positive(op, "sequence");
      key = sender + "|" + id;
      ObjectNode records = Store.section(s, "operations");
      String fp = Json.fingerprint(op);
      if (records.has(key)) {
        rec = (ObjectNode) records.get(key);
        if (!fp.equals(rec.path("fingerprint").asText()))
          return Outcome.error(409, "duplicate_operation_conflict", id);
        expireRecord(s, key, rec);
        if (rec.path("final").asBoolean()) return Outcome.from(rec.path("result"));
        if (rec.path("result").path("body").path("code").asText().equals("pending_expired")) {
          Store.section(s, "payloads").set(key, op.deepCopy());
          rec.put("buffered_at", now());
          ObjectNode stream = Store.entry(s, "streams", comment);
          drain(s, sender, comment, stream);
          if (!rec.path("final").asBoolean())
            result(rec, pending(id, stream.path("watermark").asLong() + 1), false);
        }
        return Outcome.from(rec.path("result"));
      }
      ObjectNode stream = Store.entry(s, "streams", comment);
      rec =
          Json.object()
              .put("fingerprint", fp)
              .put("comment_id", comment)
              .put("sequence", sequence)
              .put("processed_at", now())
              .put("final", false);
      if (stream.path("deleted").asBoolean()) {
        records.set(key, rec);
        return finish(rec, Outcome.of(200, "ignored", "comment_deleted", id));
      }
      validate(op, sender);
      if (!op.path("operation").asText().equals("delete")
          && !peers.accepting(peers.peer(s, sender)))
        return Outcome.error(503, "federation_paused", id);
      ObjectNode owners = Store.entry(s, "reservations", comment);
      String seq = Long.toString(sequence);
      if (owners.has(seq)) {
        records.set(key, rec);
        return finish(rec, Outcome.error(409, "sequence_conflict", id));
      }
      if (sequence <= stream.path("watermark").asLong()) {
        records.set(key, rec);
        return finish(rec, Outcome.of(200, "ignored", "stale_operation", id));
      }
      String type = op.path("operation").asText();
      if (type.equals("skip") && !stream.path("initialized").asBoolean()) {
        records.set(key, rec);
        return finish(rec, Outcome.error(409, "recovery_requires_create", id));
      }
      records.set(key, rec);
      owners.put(seq, key);
      rec.put("admitted_at", now()).put("buffered_at", now());
      if (type.equals("delete") || type.equals("skip")) {
        long watermark = Math.max(sequence, stream.path("watermark").asLong());
        stream.put("watermark", watermark);
        if (type.equals("delete")) {
          stream.put("deleted", true).put("delete_sequence", sequence);
          stream.remove("suppressed");
          Store.section(s, "comments").remove(comment);
        }
        for (var it = records.fields(); it.hasNext(); ) {
          var e = it.next();
          ObjectNode pending = (ObjectNode) e.getValue();
          if (!pending.path("final").asBoolean()
              && pending.path("comment_id").asText().equals(comment)
              && !e.getKey().equals(key)
              && (type.equals("delete") || pending.path("sequence").asLong() < sequence)) {
            finish(
                pending,
                Outcome.of(
                    200,
                    "ignored",
                    type.equals("delete") ? "comment_deleted" : "sequence_skipped",
                    e.getKey().substring(sender.length() + 1)));
            Store.section(s, "payloads").remove(e.getKey());
          }
        }
        Outcome out = finish(rec, Outcome.of(200, "processed", "success", id));
        if (type.equals("skip")) drain(s, sender, comment, stream);
        return out;
      }
      Store.section(s, "payloads").set(key, op.deepCopy());
      result(rec, pending(id, stream.path("watermark").asLong() + 1), false);
      drain(s, sender, comment, stream);
      return Outcome.from(rec.path("result"));
    } catch (ProtocolException e) {
      Outcome out = Outcome.error(e.http, e.code, id);
      if (key != null && rec != null && out.terminal()) {
        Store.section(s, "operations").set(key, rec);
        finish(rec, out);
      }
      return out;
    }
  }

  private void validate(JsonNode op, String sender) {
    Json.fields(
        op,
        Set.of(
            "protocol_version",
            "operation_id",
            "operation",
            "sequence",
            "comment_id",
            "comment",
            "update_type"));
    if (!OncfProperties.VERSION.equals(Json.text(op, "protocol_version")))
      throw ProtocolException.invalid();
    String type = Json.text(op, "operation");
    if (!Set.of("create", "update", "delete", "skip").contains(type))
      throw ProtocolException.invalid();
    if (type.equals("create") || type.equals("update")) {
      String update = type.equals("update") ? Json.text(op, "update_type") : "";
      if (type.equals("update") && !Set.of("content", "votes").contains(update))
        throw ProtocolException.invalid();
      if (type.equals("create") && (Json.positive(op, "sequence") != 1 || op.has("update_type")))
        throw ProtocolException.invalid();
      JsonNode c = op.path("comment");
      if (!Json.text(op, "comment_id").equals(Json.text(c, "id")))
        throw ProtocolException.invalid();
      Validation.comment(c, type.equals("create"), update, sender);
      if (type.equals("update")
          && !p.getCapabilities()
              .get(update.equals("votes") ? "supports_vote_updates" : "supports_edits"))
        throw new ProtocolException(400, "unsupported_capability");
    } else if (op.has("comment") || op.has("update_type")) throw ProtocolException.invalid();
  }

  private void drain(ObjectNode s, String sender, String comment, ObjectNode stream) {
    ObjectNode owners = Store.entry(s, "reservations", comment),
        records = Store.section(s, "operations"),
        payloads = Store.section(s, "payloads");
    while (true) {
      long next = stream.path("watermark").asLong() + 1;
      String key = owners.path(Long.toString(next)).asText();
      if (key.isEmpty()) break;
      ObjectNode rec = (ObjectNode) records.get(key);
      expireRecord(s, key, rec);
      if (rec.path("final").asBoolean() || !payloads.has(key)) break;
      JsonNode op = payloads.get(key);
      Outcome out;
      try {
        out = apply(s, sender, op, stream);
      } catch (ProtocolException e) {
        out = Outcome.error(e.http, e.code, op.path("operation_id").asText());
      }
      finish(rec, out);
      payloads.remove(key);
      stream.put("watermark", next);
    }
    // Keep polling advice consistent with the new head without extending admission timers.
    for (JsonNode n : records) {
      ObjectNode r = (ObjectNode) n;
      if (!r.path("final").asBoolean()
          && r.path("comment_id").asText().equals(comment)
          && r.path("result").path("body").path("code").asText().equals("sequence_gap"))
        result(
            r,
            pending(
                r.path("result").path("body").path("operation_id").asText(),
                stream.path("watermark").asLong() + 1),
            false);
    }
  }

  private Outcome apply(ObjectNode s, String sender, JsonNode op, ObjectNode stream) {
    String id = op.path("operation_id").asText(),
        comment = op.path("comment_id").asText(),
        type = op.path("operation").asText();
    JsonNode c = op.path("comment");
    ObjectNode comments = Store.section(s, "comments");
    if (type.equals("create")) {
      stream.put("initialized", true);
      if (blocked(s, sender, c.path("author_id").asText())) {
        stream.put("suppressed", true);
        return Outcome.of(200, "accepted", "success", id);
      }
      if (c.has("in_reply_to")
          && !Store.section(s, "streams").has(c.path("in_reply_to").asText())) {
        stream.put("suppressed", true);
        return Outcome.of(200, "ignored", "reply_target_unknown", id);
      }
      if (c.has("in_reply_to")) {
        JsonNode parent = Store.section(s, "streams").path(c.path("in_reply_to").asText());
        if (!parent.path("initialized").asBoolean() && !parent.path("deleted").asBoolean()) {
          stream.put("suppressed", true);
          return Outcome.of(200, "ignored", "reply_target_unknown", id);
        }
      }
      ObjectNode visible = c.deepCopy();
      visible.put("news_url", Validation.newsUrl(c.path("news_url").asText()));
      visible.put("bot", c.path("bot").asBoolean(false));
      stripUnsupported(visible);
      comments.set(comment, visible);
    } else {
      if (stream.path("suppressed").asBoolean()) return Outcome.of(200, "accepted", "success", id);
      if (!comments.has(comment)) throw new ProtocolException(404, "not_found");
      ObjectNode existing = (ObjectNode) comments.get(comment);
      if (blocked(s, sender, existing.path("author_id").asText()))
        return Outcome.of(200, "accepted", "success", id);
      ObjectNode merged = Validation.merge(existing, c);
      if (op.path("update_type").asText().equals("content")) {
        Instant updated = Validation.time(c.path("updated_at").asText(), false);
        if (updated.isBefore(Validation.time(existing.path("published_at").asText(), false))
            || (existing.has("updated_at")
                && updated.isBefore(Validation.time(existing.path("updated_at").asText(), false))))
          throw ProtocolException.invalid();
      }
      Validation.comment(merged, true, "", sender);
      stripUnsupported(merged);
      comments.set(comment, merged);
    }
    return Outcome.of(200, "accepted", "success", id);
  }

  private void stripUnsupported(ObjectNode c) {
    for (String field : List.of("images", "videos", "links"))
      if (!p.getCapabilities().get("supports_" + field)) c.remove(field);
  }

  private boolean blocked(ObjectNode s, String sender, String author) {
    return Store.section(s, "blocks").path(sender + "|" + author).asBoolean();
  }

  private Outcome pending(String id, long expected) {
    Outcome o = Outcome.of(202, "pending", "sequence_gap", id);
    o.body().put("retry_after", 60).putObject("details").put("expected_sequence", expected);
    return o;
  }

  private Outcome finish(ObjectNode rec, Outcome out) {
    result(rec, out, true);
    return out;
  }

  private void result(ObjectNode rec, Outcome out, boolean terminal) {
    rec.set("result", out.record());
    rec.put("final", terminal).put("processed_at", now());
  }

  private String now() {
    return clock.instant().toString();
  }

  private void expireRecord(ObjectNode s, String key, ObjectNode rec) {
    if (!rec.path("final").asBoolean()
        && rec.has("buffered_at")
        && Instant.parse(rec.path("buffered_at").asText())
                .plus(Duration.ofDays(7))
                .compareTo(clock.instant())
            <= 0
        && Store.section(s, "payloads").has(key)) {
      Store.section(s, "payloads").remove(key);
      result(
          rec,
          Outcome.of(503, "pending", "pending_expired", key.substring(key.indexOf('|') + 1)),
          false);
    }
  }

  @Scheduled(fixedDelay = 60000)
  public void expire() {
    store.transaction(
        s -> {
          Store.section(s, "operations")
              .fields()
              .forEachRemaining(e -> expireRecord(s, e.getKey(), (ObjectNode) e.getValue()));
          return null;
        });
  }

  public Outcome control(ObjectNode s, String sender, JsonNode op) {
    String id = Json.uuid(op, "operation_id"), key = sender + "|" + id, fp = Json.fingerprint(op);
    ObjectNode records = Store.section(s, "operations");
    if (records.has(key)) {
      JsonNode rec = records.get(key);
      return fp.equals(rec.path("fingerprint").asText())
          ? Outcome.from(rec.path("result"))
          : Outcome.error(409, "duplicate_operation_conflict", id);
    }
    Outcome out;
    try {
      Json.fields(
          op,
          Set.of(
              "protocol_version",
              "operation",
              "operation_id",
              "control_sequence",
              "reason",
              "timestamp"));
      String type = Json.text(op, "operation");
      if (!Set.of("federation.pause", "federation.resume").contains(type))
        throw ProtocolException.invalid();
      Json.text(op, "reason");
      Validation.time(Json.text(op, "timestamp"), false);
      long seq = Json.positive(op, "control_sequence");
      ObjectNode peer = peers.peer(s, sender);
      if (seq <= peer.path("control_sequence").asLong())
        out = Outcome.of(200, "ignored", "stale_operation", id);
      else {
        peer.put("control_sequence", seq).put("remote_outgoing", type.equals("federation.resume"));
        out = Outcome.of(200, "processed", "success", id);
      }
    } catch (ProtocolException e) {
      out = Outcome.error(e.http, e.code, id);
    }
    ObjectNode rec =
        Json.object().put("fingerprint", fp).put("final", true).put("processed_at", now());
    rec.set("result", out.record());
    records.set(key, rec);
    return out;
  }
}
