<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Operations
{
    public function __construct(private Config $config, private Peers $peers, private Clock $clock) {}

    public function process(object $state, string $sender, \stdClass $op): Outcome
    {
        $id = $key = $record = null;
        try {
            $id = Validation::uuid($op, 'operation_id');
            $comment = Validation::commentId(Validation::text($op, 'comment_id'), $sender);
            $sequence = Validation::positive($op, 'sequence');
            $key = $sender . '|' . $id;
            $records = Store::section($state, 'operations');
            $payloads = Store::section($state, 'payloads');
            $fingerprint = Json::fingerprint($op);
            if (isset($records->{$key})) {
                $record = $records->{$key};
                if ($record->fingerprint !== $fingerprint) {
                    return Outcome::error(409, 'duplicate_operation_conflict', $id);
                }
                $this->expireRecord($state, $key, $record);
                if ($record->final) {
                    return Outcome::from($record->result);
                }
                if ($record->result->body->code === 'pending_expired') {
                    $payloads->{$key} = Json::copy($op);
                    $record->buffered_at = $this->clock->now();
                    $stream = Store::entry($state, 'streams', $comment);
                    $this->drain($state, $sender, $comment, $stream);
                    if (!$record->final) {
                        $this->result($record, $this->pending($id, ($stream->watermark ?? 0) + 1), false);
                    }
                }
                return Outcome::from($record->result);
            }
            $stream = Store::entry($state, 'streams', $comment);
            $record = Json::object(['fingerprint' => $fingerprint, 'comment_id' => $comment, 'sequence' => $sequence, 'final' => false, 'processed_at' => $this->clock->timestamp()]);
            if ($stream->deleted ?? false) {
                $records->{$key} = $record;
                return $this->result($record, Outcome::make(200, 'ignored', 'comment_deleted', $id));
            }
            $this->validate($op, $sender);
            if ($op->operation !== 'delete' && !$this->peers->accepting(Store::entry($state, 'peers', $sender))) {
                return Outcome::error(503, 'federation_paused', $id);
            }
            $owners = Store::entry($state, 'reservations', $comment);
            if (isset($owners->{(string) $sequence})) {
                $records->{$key} = $record;
                return $this->result($record, Outcome::error(409, 'sequence_conflict', $id));
            }
            if ($sequence <= ($stream->watermark ?? 0)) {
                $records->{$key} = $record;
                return $this->result($record, Outcome::make(200, 'ignored', 'stale_operation', $id));
            }
            if ($op->operation === 'skip' && !($stream->initialized ?? false)) {
                $records->{$key} = $record;
                return $this->result($record, Outcome::error(409, 'recovery_requires_create', $id));
            }
            $records->{$key} = $record;
            $owners->{(string) $sequence} = $key;
            $record->admitted_at = $record->buffered_at = $this->clock->now();
            if (in_array($op->operation, ['delete', 'skip'], true)) {
                $delete = $op->operation === 'delete';
                $stream->watermark = max($sequence, $stream->watermark ?? 0);
                if ($delete) {
                    $stream->deleted = true;
                    $stream->delete_sequence = $sequence;
                    unset($stream->suppressed, Store::section($state, 'comments')->{$comment});
                }
                foreach ($records as $pendingKey => $pending) {
                    if ($pendingKey !== $key && !($pending->final ?? true) && ($pending->comment_id ?? '') === $comment && ($delete || $pending->sequence < $sequence)) {
                        $this->result($pending, Outcome::make(200, 'ignored', $delete ? 'comment_deleted' : 'sequence_skipped', substr($pendingKey, strlen($sender) + 1)));
                        unset($payloads->{$pendingKey});
                    }
                }
                $out = $this->result($record, Outcome::make(200, 'processed', 'success', $id));
                if (!$delete) {
                    $this->drain($state, $sender, $comment, $stream);
                }
                return $out;
            }
            $payloads->{$key} = Json::copy($op);
            $this->result($record, $this->pending($id, ($stream->watermark ?? 0) + 1), false);
            $this->drain($state, $sender, $comment, $stream);
            return Outcome::from($record->result);
        } catch (ProtocolError $e) {
            $out = Outcome::error($e->http, $e->protocolCode, $id);
            if ($record !== null && $key !== null && $out->terminal()) {
                Store::section($state, 'operations')->{$key} = $record;
                $this->result($record, $out);
            }
            return $out;
        }
    }

    public function validate(\stdClass $op, string $sender): void
    {
        Validation::fields($op, ['protocol_version', 'operation_id', 'operation', 'sequence', 'comment_id', 'comment', 'update_type']);
        if (Validation::text($op, 'protocol_version') !== Config::VERSION) {
            throw ProtocolError::invalid();
        }
        $type = Validation::text($op, 'operation');
        if (!in_array($type, ['create', 'update', 'delete', 'skip'], true)) {
            throw ProtocolError::invalid();
        }
        if (in_array($type, ['create', 'update'], true)) {
            $update = $type === 'update' ? Validation::text($op, 'update_type') : '';
            if (($type === 'update' && !in_array($update, ['content', 'votes'], true)) || ($type === 'create' && (Validation::positive($op, 'sequence') !== 1 || property_exists($op, 'update_type')))) {
                throw ProtocolError::invalid();
            }
            $comment = Validation::object($op->comment ?? null);
            if (Validation::text($comment, 'id') !== Validation::text($op, 'comment_id')) {
                throw ProtocolError::invalid();
            }
            Validation::comment($comment, $type === 'create', $update, $sender);
            if ($type === 'update' && !$this->config->capabilities[$update === 'votes' ? 'supports_vote_updates' : 'supports_edits']) {
                throw new ProtocolError(400, 'unsupported_capability');
            }
        } elseif (property_exists($op, 'comment') || property_exists($op, 'update_type')) {
            throw ProtocolError::invalid();
        }
    }

    private function drain(object $state, string $sender, string $comment, object $stream): void
    {
        $owners = Store::entry($state, 'reservations', $comment);
        $records = Store::section($state, 'operations');
        $payloads = Store::section($state, 'payloads');
        while (isset($owners->{(string) (($stream->watermark ?? 0) + 1)})) {
            $next = ($stream->watermark ?? 0) + 1;
            $key = $owners->{(string) $next};
            $record = $records->{$key};
            $this->expireRecord($state, $key, $record);
            if ($record->final || !isset($payloads->{$key})) {
                break;
            }
            $op = $payloads->{$key};
            try {
                $out = $this->apply($state, $sender, $op, $stream);
            } catch (ProtocolError $e) {
                $out = Outcome::error($e->http, $e->protocolCode, $op->operation_id);
            }
            $this->result($record, $out);
            unset($payloads->{$key});
            $stream->watermark = $next;
        }
        foreach ($records as $record) {
            if (!($record->final ?? true) && ($record->comment_id ?? '') === $comment && $record->result->body->code === 'sequence_gap') {
                $this->result($record, $this->pending($record->result->body->operation_id, ($stream->watermark ?? 0) + 1), false);
            }
        }
    }

    private function apply(object $state, string $sender, object $op, object $stream): Outcome
    {
        $comments = Store::section($state, 'comments');
        $comment = $op->comment;
        $id = $op->comment_id;
        if ($op->operation === 'create') {
            $stream->initialized = true;
            if ($this->blocked($state, $sender, $comment->author_id)) {
                $stream->suppressed = true;
                return Outcome::make(200, 'accepted', 'success', $op->operation_id);
            }
            if (isset($comment->in_reply_to)) {
                $parent = Store::section($state, 'streams')->{$comment->in_reply_to} ?? null;
                if ($parent === null || (!($parent->initialized ?? false) && !($parent->deleted ?? false))) {
                    $stream->suppressed = true;
                    return Outcome::make(200, 'ignored', 'reply_target_unknown', $op->operation_id);
                }
            }
            $visible = Json::copy($comment);
            $visible->news_url = Validation::newsUrl($visible->news_url);
            $visible->bot ??= false;
            $comments->{$id} = $this->stripMedia($visible);
        } else {
            if ($stream->suppressed ?? false) {
                return Outcome::make(200, 'accepted', 'success', $op->operation_id);
            }
            $existing = $comments->{$id} ?? throw new ProtocolError(404, 'not_found');
            if ($this->blocked($state, $sender, $existing->author_id)) {
                return Outcome::make(200, 'accepted', 'success', $op->operation_id);
            }
            $merged = Json::copy($existing);
            foreach ($comment as $field => $value) {
                if ($value === null) {
                    unset($merged->{$field});
                } else {
                    $merged->{$field} = Json::copy($value);
                }
            }
            if ($op->update_type === 'content' && (Validation::compareTimes($comment->updated_at, $existing->published_at) < 0 || (isset($existing->updated_at) && Validation::compareTimes($comment->updated_at, $existing->updated_at) < 0))) {
                throw ProtocolError::invalid();
            }
            Validation::comment($merged, true, '', $sender);
            $comments->{$id} = $this->stripMedia($merged);
        }
        return Outcome::make(200, 'accepted', 'success', $op->operation_id);
    }

    private function stripMedia(object $comment): object
    {
        foreach (['images', 'videos', 'links'] as $field) {
            if (!$this->config->capabilities['supports_' . $field]) {
                unset($comment->{$field});
            }
        }
        return $comment;
    }

    private function blocked(object $state, string $sender, string $author): bool
    {
        return Store::section($state, 'blocks')->{$sender . '|' . $author} ?? false;
    }

    private function pending(string $id, int $next): Outcome
    {
        $out = Outcome::make(202, 'pending', 'sequence_gap', $id);
        $out->body->retry_after = 60;
        $out->body->details = Json::object(['expected_sequence' => $next]);
        return $out;
    }

    private function result(object $record, Outcome $out, bool $final = true): Outcome
    {
        $record->result = $out->record();
        $record->final = $final;
        $record->processed_at = $this->clock->timestamp();
        return $out;
    }

    private function expireRecord(object $state, string $key, object $record): void
    {
        $payloads = Store::section($state, 'payloads');
        if (!($record->final ?? true) && isset($record->buffered_at, $payloads->{$key}) && $record->buffered_at + 604800 <= $this->clock->now()) {
            unset($payloads->{$key});
            $this->result($record, Outcome::make(503, 'pending', 'pending_expired', substr($key, strpos($key, '|') + 1)), false);
        }
    }

    public function expire(object $state): void
    {
        foreach (Store::section($state, 'operations') as $key => $record) {
            $this->expireRecord($state, $key, $record);
        }
    }

    public function control(object $state, string $sender, object $op): Outcome
    {
        $id = Validation::uuid($op, 'operation_id');
        $key = $sender . '|' . $id;
        $fingerprint = Json::fingerprint($op);
        $records = Store::section($state, 'operations');
        if (isset($records->{$key})) {
            return $records->{$key}->fingerprint === $fingerprint ? Outcome::from($records->{$key}->result) : Outcome::error(409, 'duplicate_operation_conflict', $id);
        }
        try {
            Validation::fields($op, ['protocol_version', 'operation', 'operation_id', 'control_sequence', 'reason', 'timestamp']);
            $type = Validation::text($op, 'operation');
            if (!in_array($type, ['federation.pause', 'federation.resume'], true)) {
                throw ProtocolError::invalid();
            }
            Validation::text($op, 'reason');
            Validation::timestamp(Validation::text($op, 'timestamp'));
            $sequence = Validation::positive($op, 'control_sequence');
            $peer = Store::entry($state, 'peers', $sender);
            if ($sequence <= ($peer->control_sequence ?? 0)) {
                $out = Outcome::make(200, 'ignored', 'stale_operation', $id);
            } else {
                $peer->control_sequence = $sequence;
                $peer->remote_outgoing = $type === 'federation.resume';
                $out = Outcome::make(200, 'processed', 'success', $id);
            }
        } catch (ProtocolError $e) {
            $out = Outcome::error($e->http, $e->protocolCode, $id);
        }
        $records->{$key} = Json::object(['fingerprint' => $fingerprint]);
        return $this->result($records->{$key}, $out);
    }
}
