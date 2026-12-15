package oncf

// KeyTransition signs the administrative declaration format shared by this repository.
// ONCF leaves its container unspecified; this is not a standard HTTP endpoint.
func KeyTransition(origin, oldID, newID, newPublic, secret string) (result Object, err error) {
	defer recoverError(&err)
	domain(origin)
	unb64(newPublic, 32)
	if oldID == "" || newID == "" {
		invalid()
	}
	key, e := LoadSecret(secret)
	if e != nil {
		return nil, e
	}
	clock := SystemClock{}
	now := clock.Now().Unix()
	result = Object{"domain": origin, "old_key_id": oldID, "new_key_id": newID, "new_public_key": newPublic, "issued_at": timestamp(now), "activation_at": timestamp(now), "expires_at": timestamp(now + 604800)}
	result["signature"] = sign("ONCF-KEY-TRANSITION-V1\n"+canonical(result), key)
	return result, nil
}
