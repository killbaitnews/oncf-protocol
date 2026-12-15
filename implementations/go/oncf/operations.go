package oncf

// process applies admission precedence before state-dependent processing.
func (a *Application) process(s *State, sender string, op Object) (result Outcome) {
	var id, key string
	var record *OperationRecord
	defer func() {
		if value := recover(); value != nil {
			if e, ok := value.(*ProtocolError); ok {
				result = rejected(e.HTTP, e.Code, id)
				if record != nil && key != "" && result.Terminal() {
					s.Operations[key] = record
					a.operationResult(record, result, true)
				}
			} else {
				panic(value)
			}
		}
	}()
	id = uuid(op, "operation_id")
	comment := commentID(str(op, "comment_id"), sender)
	sequence := positive(op, "sequence")
	key = sender + "|" + id
	digest := fingerprint(op)
	if old := s.Operations[key]; old != nil {
		record = old
		if record.Fingerprint != digest {
			return rejected(409, "duplicate_operation_conflict", id)
		}
		a.expireRecord(s, key, record)
		if record.Final {
			return clone(*record.Result)
		}
		if record.Result.Body["code"] == "pending_expired" {
			s.Payloads[key] = clone(op)
			record.BufferedAt = a.now()
			stream := getStream(s, comment)
			a.drain(s, sender, comment, stream)
			if !record.Final {
				a.operationResult(record, pending(id, stream.Watermark+1), false)
			}
		}
		return clone(*record.Result)
	}
	stream := getStream(s, comment)
	record = &OperationRecord{Fingerprint: digest, CommentID: comment, Sequence: sequence, ProcessedAt: a.time()}
	if stream.Deleted {
		s.Operations[key] = record
		return a.operationResult(record, outcome(200, "ignored", "comment_deleted", id), true)
	}
	a.validateOperation(op, sender)
	kind := str(op, "operation")
	if kind != "delete" && !a.accepting(getPeer(s, sender)) {
		return rejected(503, "federation_paused", id)
	}
	owners := s.Reservations[comment]
	if owners == nil {
		owners = map[int64]string{}
		s.Reservations[comment] = owners
	}
	if _, exists := owners[sequence]; exists {
		s.Operations[key] = record
		return a.operationResult(record, rejected(409, "sequence_conflict", id), true)
	}
	if sequence <= stream.Watermark {
		s.Operations[key] = record
		return a.operationResult(record, outcome(200, "ignored", "stale_operation", id), true)
	}
	if kind == "skip" && !stream.Initialized {
		s.Operations[key] = record
		return a.operationResult(record, rejected(409, "recovery_requires_create", id), true)
	}
	s.Operations[key] = record
	owners[sequence] = key
	record.AdmittedAt = a.now()
	record.BufferedAt = a.now()
	if kind == "delete" || kind == "skip" {
		stream.Watermark = max(stream.Watermark, sequence)
		if kind == "delete" {
			stream.Deleted = true
			stream.DeleteSequence = sequence
			stream.Suppressed = false
			delete(s.Comments, comment)
		}
		for pendingKey, waiting := range s.Operations {
			if pendingKey != key && !waiting.Final && waiting.CommentID == comment && (kind == "delete" || waiting.Sequence < sequence) {
				code := "sequence_skipped"
				if kind == "delete" {
					code = "comment_deleted"
				}
				a.operationResult(waiting, outcome(200, "ignored", code, pendingKey[len(sender)+1:]), true)
				delete(s.Payloads, pendingKey)
			}
		}
		result = a.operationResult(record, outcome(200, "processed", "success", id), true)
		if kind == "skip" {
			a.drain(s, sender, comment, stream)
		}
		return result
	}
	s.Payloads[key] = clone(op)
	a.operationResult(record, pending(id, stream.Watermark+1), false)
	a.drain(s, sender, comment, stream)
	return clone(*record.Result)
}
func (a *Application) validateOperation(op Object, sender string) {
	fields(op, "protocol_version", "operation_id", "operation", "sequence", "comment_id", "comment", "update_type")
	if str(op, "protocol_version") != Version {
		invalid()
	}
	kind := str(op, "operation")
	if !contains([]string{"create", "update", "delete", "skip"}, kind) {
		invalid()
	}
	if kind == "create" || kind == "update" {
		update := ""
		if kind == "update" {
			update = str(op, "update_type")
			if update != "content" && update != "votes" {
				invalid()
			}
		} else if positive(op, "sequence") != 1 || has(op, "update_type") {
			invalid()
		}
		comment := obj(op["comment"])
		if str(comment, "id") != str(op, "comment_id") {
			invalid()
		}
		validateComment(comment, kind == "create", update, sender)
		if kind == "update" {
			capability := "supports_edits"
			if update == "votes" {
				capability = "supports_vote_updates"
			}
			if !a.Config.Capabilities[capability] {
				fail(400, "unsupported_capability")
			}
		}
	} else if has(op, "comment") || has(op, "update_type") {
		invalid()
	}
}
func (a *Application) operationResult(record *OperationRecord, result Outcome, final bool) Outcome {
	stored := result.Record()
	record.Result = &stored
	record.Final = final
	record.ProcessedAt = a.time()
	return result
}
func pending(id string, expected int64) Outcome {
	result := outcome(202, "pending", "sequence_gap", id)
	result.Body["retry_after"] = int64(60)
	result.Body["details"] = Object{"expected_sequence": expected}
	return result
}
func (a *Application) drain(s *State, sender, comment string, stream *Stream) {
	owners := s.Reservations[comment]
	for {
		next := stream.Watermark + 1
		key, ok := owners[next]
		if !ok {
			break
		}
		record := s.Operations[key]
		a.expireRecord(s, key, record)
		if record.Final || s.Payloads[key] == nil {
			break
		}
		op := s.Payloads[key]
		result := func() (result Outcome) {
			defer func() {
				if value := recover(); value != nil {
					if e, ok := value.(*ProtocolError); ok {
						result = rejected(e.HTTP, e.Code, op["operation_id"])
					} else {
						panic(value)
					}
				}
			}()
			return a.apply(s, sender, op, stream)
		}()
		a.operationResult(record, result, true)
		delete(s.Payloads, key)
		stream.Watermark = next
	}
	for _, record := range s.Operations {
		if !record.Final && record.CommentID == comment && record.Result.Body["code"] == "sequence_gap" {
			a.operationResult(record, pending(str(record.Result.Body, "operation_id"), stream.Watermark+1), false)
		}
	}
}
func (a *Application) apply(s *State, sender string, op Object, stream *Stream) Outcome {
	comment := obj(op["comment"])
	id := str(op, "comment_id")
	success := outcome(200, "accepted", "success", op["operation_id"])
	if op["operation"] == "create" {
		stream.Initialized = true
		if s.Blocks[sender+"|"+str(comment, "author_id")] {
			stream.Suppressed = true
			return success
		}
		if has(comment, "in_reply_to") {
			parent := s.Streams[str(comment, "in_reply_to")]
			if parent == nil || (!parent.Initialized && !parent.Deleted) {
				stream.Suppressed = true
				return outcome(200, "ignored", "reply_target_unknown", op["operation_id"])
			}
		}
		visible := clone(comment)
		normalized, err := NormalizeNewsURL(str(visible, "news_url"))
		if err != nil {
			panic(err)
		}
		visible["news_url"] = normalized
		if !has(visible, "bot") {
			visible["bot"] = false
		}
		s.Comments[id] = a.stripMedia(visible)
	} else {
		if stream.Suppressed {
			return success
		}
		existing := s.Comments[id]
		if existing == nil {
			fail(404, "not_found")
		}
		if s.Blocks[sender+"|"+str(existing, "author_id")] {
			return success
		}
		merged := clone(existing)
		for key, value := range comment {
			if value == nil {
				delete(merged, key)
			} else {
				merged[key] = clone(value)
			}
		}
		if op["update_type"] == "content" && (earlier(str(comment, "updated_at"), str(existing, "published_at")) || (has(existing, "updated_at") && earlier(str(comment, "updated_at"), str(existing, "updated_at")))) {
			invalid()
		}
		validateComment(merged, true, "", sender)
		s.Comments[id] = a.stripMedia(merged)
	}
	return success
}
func (a *Application) stripMedia(comment Object) Object {
	for _, kind := range []string{"images", "videos", "links"} {
		if !a.Config.Capabilities["supports_"+kind] {
			delete(comment, kind)
		}
	}
	return comment
}
func (a *Application) expireRecord(s *State, key string, record *OperationRecord) {
	if !record.Final && record.Kind != "request" && s.Payloads[key] != nil && record.BufferedAt+604800 <= a.now() {
		delete(s.Payloads, key)
		id := key[len(a.senderFromKey(key))+1:]
		a.operationResult(record, outcome(503, "pending", "pending_expired", id), false)
	}
}
func (a *Application) senderFromKey(key string) string {
	for i, c := range key {
		if c == '|' {
			return key[:i]
		}
	}
	return key
}
func (a *Application) expireOperations(s *State) {
	for key, record := range s.Operations {
		a.expireRecord(s, key, record)
	}
}
func (a *Application) control(s *State, sender string, op Object) (result Outcome) {
	id := uuid(op, "operation_id")
	key := sender + "|" + id
	digest := fingerprint(op)
	if old := s.Operations[key]; old != nil {
		if old.Fingerprint != digest {
			return rejected(409, "duplicate_operation_conflict", id)
		}
		return clone(*old.Result)
	}
	defer func() {
		if value := recover(); value != nil {
			if e, ok := value.(*ProtocolError); ok {
				result = rejected(e.HTTP, e.Code, id)
			} else {
				panic(value)
			}
		}
		record := &OperationRecord{Fingerprint: digest}
		s.Operations[key] = record
		a.operationResult(record, result, true)
	}()
	fields(op, "protocol_version", "operation", "operation_id", "control_sequence", "reason", "timestamp")
	kind := str(op, "operation")
	if !contains([]string{"federation.pause", "federation.resume"}, kind) {
		invalid()
	}
	_ = str(op, "reason")
	stamp(str(op, "timestamp"), false)
	sequence := positive(op, "control_sequence")
	p := getPeer(s, sender)
	if sequence <= p.ControlSequence {
		return outcome(200, "ignored", "stale_operation", id)
	}
	p.ControlSequence = sequence
	p.RemoteOutgoing = kind == "federation.resume"
	return outcome(200, "processed", "success", id)
}
