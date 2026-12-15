"""Atomic operation admission, ordered processing, permanent deletion, and gap recovery."""

from __future__ import annotations

import copy

from . import VERSION
from .protocol import (
    Clock,
    Outcome,
    ProtocolError,
    comment_id,
    earlier,
    fields,
    fingerprint,
    news_url,
    object_value,
    positive,
    text,
    timestamp,
    uuid_value,
    validate_comment,
)
from .store import entry, section


class Operations:
    def __init__(self, config, peers, clock: Clock):
        self.config, self.peers, self.clock = config, peers, clock

    def process(self, state: dict, sender: str, operation: dict) -> Outcome:
        operation_id = key = record = None
        try:
            operation_id = uuid_value(operation, "operation_id")
            comment = comment_id(text(operation, "comment_id"), sender)
            sequence = positive(operation, "sequence")
            key = sender + "|" + operation_id
            records, payloads = section(state, "operations"), section(state, "payloads")
            digest = fingerprint(operation)
            if key in records:
                record = records[key]
                if record["fingerprint"] != digest:
                    return Outcome.error(409, "duplicate_operation_conflict", operation_id)
                self._expire(state, key, record)
                if record["final"]:
                    return Outcome.from_record(record["result"])
                if record["result"]["body"]["code"] == "pending_expired":
                    payloads[key] = copy.deepcopy(operation)
                    record["buffered_at"] = self.clock.now()
                    stream = entry(state, "streams", comment)
                    self._drain(state, sender, comment, stream)
                    if not record["final"]:
                        self._result(
                            record,
                            self._pending(operation_id, stream.get("watermark", 0) + 1),
                            False,
                        )
                return Outcome.from_record(record["result"])
            stream = entry(state, "streams", comment)
            record = {
                "fingerprint": digest,
                "comment_id": comment,
                "sequence": sequence,
                "final": False,
                "processed_at": self.clock.timestamp(),
            }
            if stream.get("deleted", False):
                records[key] = record
                return self._result(
                    record, Outcome.make(200, "ignored", "comment_deleted", operation_id)
                )
            self.validate(operation, sender)
            kind = operation["operation"]
            if kind != "delete" and not self.peers.accepting(entry(state, "peers", sender)):
                return Outcome.error(503, "federation_paused", operation_id)
            owners = entry(state, "reservations", comment)
            if str(sequence) in owners:
                records[key] = record
                return self._result(record, Outcome.error(409, "sequence_conflict", operation_id))
            if sequence <= stream.get("watermark", 0):
                records[key] = record
                return self._result(
                    record, Outcome.make(200, "ignored", "stale_operation", operation_id)
                )
            if kind == "skip" and not stream.get("initialized", False):
                records[key] = record
                return self._result(
                    record, Outcome.error(409, "recovery_requires_create", operation_id)
                )
            records[key], owners[str(sequence)] = record, key
            record.update(admitted_at=self.clock.now(), buffered_at=self.clock.now())
            if kind in ("delete", "skip"):
                stream["watermark"] = max(sequence, stream.get("watermark", 0))
                if kind == "delete":
                    stream.update(deleted=True, delete_sequence=sequence)
                    stream.pop("suppressed", None)
                    section(state, "comments").pop(comment, None)
                for pending_key, pending in records.items():
                    if (
                        pending_key != key
                        and not pending.get("final", True)
                        and pending.get("comment_id") == comment
                        and (kind == "delete" or pending["sequence"] < sequence)
                    ):
                        self._result(
                            pending,
                            Outcome.make(
                                200,
                                "ignored",
                                "comment_deleted" if kind == "delete" else "sequence_skipped",
                                pending_key[len(sender) + 1 :],
                            ),
                        )
                        payloads.pop(pending_key, None)
                result = self._result(
                    record, Outcome.make(200, "processed", "success", operation_id)
                )
                if kind == "skip":
                    self._drain(state, sender, comment, stream)
                return result
            payloads[key] = copy.deepcopy(operation)
            self._result(record, self._pending(operation_id, stream.get("watermark", 0) + 1), False)
            self._drain(state, sender, comment, stream)
            return Outcome.from_record(record["result"])
        except ProtocolError as error:
            result = Outcome.error(error.http, error.code, operation_id)
            if record is not None and key is not None and result.terminal:
                section(state, "operations")[key] = record
                self._result(record, result)
            return result

    def validate(self, operation: dict, sender: str) -> None:
        fields(
            operation,
            {
                "protocol_version",
                "operation_id",
                "operation",
                "sequence",
                "comment_id",
                "comment",
                "update_type",
            },
        )
        if text(operation, "protocol_version") != VERSION:
            raise ProtocolError()
        kind = text(operation, "operation")
        if kind not in ("create", "update", "delete", "skip"):
            raise ProtocolError()
        if kind in ("create", "update"):
            update_type = text(operation, "update_type") if kind == "update" else ""
            if (kind == "update" and update_type not in ("content", "votes")) or (
                kind == "create"
                and (positive(operation, "sequence") != 1 or "update_type" in operation)
            ):
                raise ProtocolError()
            comment = object_value(operation.get("comment"))
            if text(comment, "id") != text(operation, "comment_id"):
                raise ProtocolError()
            validate_comment(comment, kind == "create", update_type, sender)
            if (
                kind == "update"
                and not self.config.capabilities[
                    "supports_vote_updates" if update_type == "votes" else "supports_edits"
                ]
            ):
                raise ProtocolError(400, "unsupported_capability")
        elif "comment" in operation or "update_type" in operation:
            raise ProtocolError()

    def _drain(self, state: dict, sender: str, comment: str, stream: dict) -> None:
        owners = entry(state, "reservations", comment)
        records, payloads = section(state, "operations"), section(state, "payloads")
        while str(stream.get("watermark", 0) + 1) in owners:
            next_sequence = stream.get("watermark", 0) + 1
            key = owners[str(next_sequence)]
            record = records[key]
            self._expire(state, key, record)
            if record["final"] or key not in payloads:
                break
            operation = payloads[key]
            try:
                result = self._apply(state, sender, operation, stream)
            except ProtocolError as error:
                result = Outcome.error(error.http, error.code, operation["operation_id"])
            self._result(record, result)
            del payloads[key]
            stream["watermark"] = next_sequence
        for record in records.values():
            if (
                not record.get("final", True)
                and record.get("comment_id") == comment
                and record["result"]["body"]["code"] == "sequence_gap"
            ):
                self._result(
                    record,
                    self._pending(
                        record["result"]["body"]["operation_id"], stream.get("watermark", 0) + 1
                    ),
                    False,
                )

    def _apply(self, state: dict, sender: str, operation: dict, stream: dict) -> Outcome:
        comments = section(state, "comments")
        comment, key = operation["comment"], operation["comment_id"]
        success = Outcome.make(200, "accepted", "success", operation["operation_id"])
        if operation["operation"] == "create":
            stream["initialized"] = True
            if self._blocked(state, sender, comment["author_id"]):
                stream["suppressed"] = True
                return success
            if "in_reply_to" in comment:
                parent = section(state, "streams").get(comment["in_reply_to"], {})
                if not parent.get("initialized", False) and not parent.get("deleted", False):
                    stream["suppressed"] = True
                    return Outcome.make(
                        200, "ignored", "reply_target_unknown", operation["operation_id"]
                    )
            visible = copy.deepcopy(comment)
            visible["news_url"] = news_url(visible["news_url"])
            visible.setdefault("bot", False)
            comments[key] = self._strip_media(visible)
        else:
            if stream.get("suppressed", False):
                return success
            if key not in comments:
                raise ProtocolError(404, "not_found")
            existing = comments[key]
            if self._blocked(state, sender, existing["author_id"]):
                return success
            merged = copy.deepcopy(existing)
            for name, value in comment.items():
                if value is None:
                    merged.pop(name, None)
                else:
                    merged[name] = copy.deepcopy(value)
            if operation["update_type"] == "content" and (
                earlier(comment["updated_at"], existing["published_at"])
                or (
                    "updated_at" in existing
                    and earlier(comment["updated_at"], existing["updated_at"])
                )
            ):
                raise ProtocolError()
            validate_comment(merged, True, "", sender)
            comments[key] = self._strip_media(merged)
        return success

    def _strip_media(self, comment: dict) -> dict:
        for name in ("images", "videos", "links"):
            if not self.config.capabilities["supports_" + name]:
                comment.pop(name, None)
        return comment

    @staticmethod
    def _blocked(state: dict, sender: str, author: str) -> bool:
        return section(state, "blocks").get(sender + "|" + author, False)

    @staticmethod
    def _pending(operation_id: str, expected: int) -> Outcome:
        result = Outcome.make(202, "pending", "sequence_gap", operation_id)
        result.body.update(retry_after=60, details={"expected_sequence": expected})
        return result

    def _result(self, record: dict, result: Outcome, final: bool = True) -> Outcome:
        record.update(result=result.record(), final=final, processed_at=self.clock.timestamp())
        return result

    def _expire(self, state: dict, key: str, record: dict) -> None:
        payloads = section(state, "payloads")
        if (
            not record.get("final", True)
            and key in payloads
            and record["buffered_at"] + 604_800 <= self.clock.now()
        ):
            del payloads[key]
            self._result(
                record, Outcome.make(503, "pending", "pending_expired", key.split("|", 1)[1]), False
            )

    def expire(self, state: dict) -> None:
        for key, record in section(state, "operations").items():
            self._expire(state, key, record)

    def control(self, state: dict, sender: str, operation: dict) -> Outcome:
        operation_id = uuid_value(operation, "operation_id")
        key, digest = sender + "|" + operation_id, fingerprint(operation)
        records = section(state, "operations")
        if key in records:
            return (
                Outcome.from_record(records[key]["result"])
                if records[key]["fingerprint"] == digest
                else Outcome.error(409, "duplicate_operation_conflict", operation_id)
            )
        try:
            fields(
                operation,
                {
                    "protocol_version",
                    "operation",
                    "operation_id",
                    "control_sequence",
                    "reason",
                    "timestamp",
                },
            )
            kind = text(operation, "operation")
            if kind not in ("federation.pause", "federation.resume"):
                raise ProtocolError()
            text(operation, "reason")
            timestamp(text(operation, "timestamp"))
            sequence = positive(operation, "control_sequence")
            peer = entry(state, "peers", sender)
            if sequence <= peer.get("control_sequence", 0):
                result = Outcome.make(200, "ignored", "stale_operation", operation_id)
            else:
                peer.update(control_sequence=sequence, remote_outgoing=kind == "federation.resume")
                result = Outcome.make(200, "processed", "success", operation_id)
        except ProtocolError as error:
            result = Outcome.error(error.http, error.code, operation_id)
        records[key] = {"fingerprint": digest}
        return self._result(records[key], result)
