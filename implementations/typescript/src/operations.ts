/** Atomic admission, ordered processing, permanent tombstones, and skip recovery. */
import { Config } from "./config.js";
import { Peers } from "./peers.js";
import {
  Clock,
  JsonObject,
  Outcome,
  ProtocolError,
  VERSION,
  commentId,
  copy,
  earlier,
  fields,
  fingerprint,
  newsUrl,
  objectValue,
  own,
  positive,
  text,
  timestamp,
  uuidValue,
  validateComment,
} from "./protocol.js";
import { OperationRecord, State, Stream, peer, stream } from "./state.js";

export class Operations {
  constructor(
    private config: Config,
    private peers: Peers,
    private clock: Clock,
  ) {}
  process(state: State, sender: string, op: JsonObject): Outcome {
    let id: string | undefined,
      key: string | undefined,
      record: OperationRecord | undefined;
    try {
      id = uuidValue(op, "operation_id");
      const comment = commentId(text(op, "comment_id"), sender),
        sequence = positive(op, "sequence");
      key = sender + "|" + id;
      const digest = fingerprint(op);
      if (own(state.operations, key)) {
        record = state.operations[key];
        if (record.fingerprint !== digest)
          return Outcome.error(409, "duplicate_operation_conflict", id);
        this.expireRecord(state, key, record);
        if (record.final) return Outcome.from(record.result!);
        if (record.result!.body.code === "pending_expired") {
          state.payloads[key] = copy(op);
          record.buffered_at = this.clock.now();
          const value = stream(state, comment);
          this.drain(state, sender, comment, value);
          if (!record.final)
            this.result(record, this.pending(id, value.watermark + 1), false);
        }
        return Outcome.from(record.result!);
      }
      const value = stream(state, comment);
      record = {
        fingerprint: digest,
        comment_id: comment,
        sequence,
        final: false,
        processed_at: this.clock.timestamp(),
      };
      if (value.deleted) {
        state.operations[key] = record;
        return this.result(
          record,
          Outcome.make(200, "ignored", "comment_deleted", id),
        );
      }
      this.validate(op, sender);
      const kind = text(op, "operation");
      if (kind !== "delete" && !this.peers.accepting(peer(state, sender)))
        return Outcome.error(503, "federation_paused", id);
      const owners = (state.reservations[comment] ??= Object.create(
        null,
      ) as Record<string, string>);
      if (own(owners, String(sequence))) {
        state.operations[key] = record;
        return this.result(record, Outcome.error(409, "sequence_conflict", id));
      }
      if (sequence <= value.watermark) {
        state.operations[key] = record;
        return this.result(
          record,
          Outcome.make(200, "ignored", "stale_operation", id),
        );
      }
      if (kind === "skip" && !value.initialized) {
        state.operations[key] = record;
        return this.result(
          record,
          Outcome.error(409, "recovery_requires_create", id),
        );
      }
      state.operations[key] = record;
      owners[String(sequence)] = key;
      record.admitted_at = record.buffered_at = this.clock.now();
      if (kind === "delete" || kind === "skip") {
        value.watermark = Math.max(sequence, value.watermark);
        if (kind === "delete") {
          value.deleted = true;
          value.delete_sequence = sequence;
          delete value.suppressed;
          delete state.comments[comment];
        }
        for (const [pendingKey, pending] of Object.entries(state.operations))
          if (
            pendingKey !== key &&
            pending.final === false &&
            pending.comment_id === comment &&
            (kind === "delete" || pending.sequence! < sequence)
          ) {
            this.result(
              pending,
              Outcome.make(
                200,
                "ignored",
                kind === "delete" ? "comment_deleted" : "sequence_skipped",
                pendingKey.slice(sender.length + 1),
              ),
            );
            delete state.payloads[pendingKey];
          }
        const out = this.result(
          record,
          Outcome.make(200, "processed", "success", id),
        );
        if (kind === "skip") this.drain(state, sender, comment, value);
        return out;
      }
      state.payloads[key] = copy(op);
      this.result(record, this.pending(id, value.watermark + 1), false);
      this.drain(state, sender, comment, value);
      return Outcome.from(record.result!);
    } catch (error) {
      if (!(error instanceof ProtocolError)) throw error;
      const out = Outcome.error(error.http, error.code, id);
      if (record && key && out.terminal) {
        state.operations[key] = record;
        this.result(record, out);
      }
      return out;
    }
  }
  validate(op: JsonObject, sender: string): void {
    fields(op, [
      "protocol_version",
      "operation_id",
      "operation",
      "sequence",
      "comment_id",
      "comment",
      "update_type",
    ]);
    if (text(op, "protocol_version") !== VERSION) throw new ProtocolError();
    const kind = text(op, "operation");
    if (!["create", "update", "delete", "skip"].includes(kind))
      throw new ProtocolError();
    if (kind === "create" || kind === "update") {
      const update = kind === "update" ? text(op, "update_type") : "";
      if (
        (kind === "update" && !["content", "votes"].includes(update)) ||
        (kind === "create" &&
          (positive(op, "sequence") !== 1 || own(op, "update_type")))
      )
        throw new ProtocolError();
      const comment = objectValue(op.comment);
      if (text(comment, "id") !== text(op, "comment_id"))
        throw new ProtocolError();
      validateComment(comment, kind === "create", update, sender);
      if (
        kind === "update" &&
        !this.config.capabilities[
          update === "votes" ? "supports_vote_updates" : "supports_edits"
        ]
      )
        throw new ProtocolError(400, "unsupported_capability");
    } else if (own(op, "comment") || own(op, "update_type"))
      throw new ProtocolError();
  }
  private drain(
    state: State,
    sender: string,
    comment: string,
    value: Stream,
  ): void {
    const owners = (state.reservations[comment] ??= Object.create(
      null,
    ) as Record<string, string>);
    while (own(owners, String(value.watermark + 1))) {
      const next = value.watermark + 1,
        key = owners[String(next)],
        record = state.operations[key];
      this.expireRecord(state, key, record);
      if (record.final || !own(state.payloads, key)) break;
      const op = state.payloads[key];
      let out: Outcome;
      try {
        out = this.apply(state, sender, op, value);
      } catch (error) {
        if (!(error instanceof ProtocolError)) throw error;
        out = Outcome.error(error.http, error.code, op.operation_id);
      }
      this.result(record, out);
      delete state.payloads[key];
      value.watermark = next;
    }
    for (const record of Object.values(state.operations))
      if (
        record.final === false &&
        record.comment_id === comment &&
        record.result?.body.code === "sequence_gap"
      )
        this.result(
          record,
          this.pending(
            text(record.result.body, "operation_id"),
            value.watermark + 1,
          ),
          false,
        );
  }
  private apply(
    state: State,
    sender: string,
    op: JsonObject,
    value: Stream,
  ): Outcome {
    const comment = objectValue(op.comment),
      id = text(op, "comment_id"),
      success = Outcome.make(200, "accepted", "success", op.operation_id);
    if (op.operation === "create") {
      value.initialized = true;
      if (state.blocks[sender + "|" + text(comment, "author_id")]) {
        value.suppressed = true;
        return success;
      }
      if (own(comment, "in_reply_to")) {
        const parent = state.streams[text(comment, "in_reply_to")];
        if (!parent?.initialized && !parent?.deleted) {
          value.suppressed = true;
          return Outcome.make(
            200,
            "ignored",
            "reply_target_unknown",
            op.operation_id,
          );
        }
      }
      const visible = copy(comment);
      visible.news_url = newsUrl(text(visible, "news_url"));
      visible.bot ??= false;
      state.comments[id] = this.stripMedia(visible);
    } else {
      if (value.suppressed) return success;
      const existing = state.comments[id];
      if (!existing) throw new ProtocolError(404, "not_found");
      if (state.blocks[sender + "|" + text(existing, "author_id")])
        return success;
      const merged = objectValue(copy(existing));
      for (const [key, child] of Object.entries(comment)) {
        if (child === null) delete merged[key];
        else
          Object.defineProperty(merged, key, {
            value: copy(child),
            writable: true,
            enumerable: true,
            configurable: true,
          });
      }
      if (
        op.update_type === "content" &&
        (earlier(text(comment, "updated_at"), text(existing, "published_at")) ||
          (own(existing, "updated_at") &&
            earlier(text(comment, "updated_at"), text(existing, "updated_at"))))
      )
        throw new ProtocolError();
      validateComment(merged, true, "", sender);
      state.comments[id] = this.stripMedia(merged);
    }
    return success;
  }
  private stripMedia(comment: JsonObject): JsonObject {
    for (const name of ["images", "videos", "links"])
      if (!this.config.capabilities["supports_" + name]) delete comment[name];
    return comment;
  }
  private pending(id: string, expected: number): Outcome {
    const out = Outcome.make(202, "pending", "sequence_gap", id);
    out.body.retry_after = 60;
    out.body.details = { expected_sequence: expected };
    return out;
  }
  private result(record: OperationRecord, out: Outcome, final = true): Outcome {
    record.result = out.record();
    record.final = final;
    record.processed_at = this.clock.timestamp();
    return out;
  }
  private expireRecord(
    state: State,
    key: string,
    record: OperationRecord,
  ): void {
    if (
      record.final === false &&
      record.buffered_at !== undefined &&
      own(state.payloads, key) &&
      record.buffered_at + 604800 <= this.clock.now()
    ) {
      delete state.payloads[key];
      this.result(
        record,
        Outcome.make(
          503,
          "pending",
          "pending_expired",
          key.slice(key.indexOf("|") + 1),
        ),
        false,
      );
    }
  }
  expire(state: State): void {
    for (const [key, record] of Object.entries(state.operations))
      this.expireRecord(state, key, record);
  }
  control(state: State, sender: string, op: JsonObject): Outcome {
    const id = uuidValue(op, "operation_id"),
      key = sender + "|" + id,
      digest = fingerprint(op),
      existing = state.operations[key];
    if (existing)
      return existing.fingerprint === digest
        ? Outcome.from(existing.result!)
        : Outcome.error(409, "duplicate_operation_conflict", id);
    let out: Outcome;
    try {
      fields(op, [
        "protocol_version",
        "operation",
        "operation_id",
        "control_sequence",
        "reason",
        "timestamp",
      ]);
      const kind = text(op, "operation");
      if (!["federation.pause", "federation.resume"].includes(kind))
        throw new ProtocolError();
      text(op, "reason");
      timestamp(text(op, "timestamp"));
      const sequence = positive(op, "control_sequence"),
        value = peer(state, sender);
      if (sequence <= (value.control_sequence ?? 0))
        out = Outcome.make(200, "ignored", "stale_operation", id);
      else {
        value.control_sequence = sequence;
        value.remote_outgoing = kind === "federation.resume";
        out = Outcome.make(200, "processed", "success", id);
      }
    } catch (error) {
      if (!(error instanceof ProtocolError)) throw error;
      out = Outcome.error(error.http, error.code, id);
    }
    const record = (state.operations[key] = {
      fingerprint: digest,
      processed_at: this.clock.timestamp(),
    });
    return this.result(record, out);
  }
}
