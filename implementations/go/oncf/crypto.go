package oncf

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/subtle"
	"crypto/x509"
	"encoding/base64"
	"fmt"
	"strconv"
	"strings"
)

func b64(raw []byte) string { return base64.RawURLEncoding.EncodeToString(raw) }
func unb64(value string, length int) []byte {
	raw, e := base64.RawURLEncoding.Strict().DecodeString(value)
	if e != nil || len(raw) == 0 || b64(raw) != value || (length > 0 && len(raw) != length) {
		fail(401, "invalid_signature")
	}
	return raw
}
func LoadSecret(value string) (key ed25519.PrivateKey, err error) {
	defer recoverError(&err)
	raw := unb64(value, 0)
	switch len(raw) {
	case 32:
		return ed25519.NewKeyFromSeed(raw), nil
	case 64:
		key = ed25519.NewKeyFromSeed(raw[:32])
		if subtle.ConstantTimeCompare(key, raw) != 1 {
			return nil, fmt.Errorf("inconsistent Sodium Ed25519 secret")
		}
		return key, nil
	default:
		decoded, e := x509.ParsePKCS8PrivateKey(raw)
		if e != nil {
			return nil, fmt.Errorf("invalid Ed25519 PKCS#8 private key")
		}
		key, ok := decoded.(ed25519.PrivateKey)
		if !ok {
			return nil, fmt.Errorf("an Ed25519 key is required")
		}
		return key, nil
	}
}
func sign(value string, key ed25519.PrivateKey) string { return b64(ed25519.Sign(key, []byte(value))) }
func verify(value, signature, public string) (valid bool) {
	defer func() {
		if recover() != nil {
			valid = false
		}
	}()
	return ed25519.Verify(unb64(public, 32), []byte(value), unb64(signature, 64))
}
func requestInput(version, method, path, sender, receiver, key, time, nonce, digest, id string) string {
	return strings.Join([]string{"ONCF-SIGNATURE-V1", version, strings.ToUpper(method), path, sender, receiver, key, time, nonce, digest, id}, "\n")
}
func responseInput(version string, status int, method, path, sender, receiver, key, time, id, digest string) string {
	return strings.Join([]string{"ONCF-RESPONSE-V1", version, strconv.Itoa(status), strings.ToUpper(method), path, sender, receiver, key, time, id, digest}, "\n")
}
func (a *Application) fresh(value string) {
	defer func() {
		if recovered := recover(); recovered != nil {
			if _, ok := recovered.(*ProtocolError); ok {
				fail(401, "invalid_signature")
			}
			panic(recovered)
		}
	}()
	time, _ := stamp(value, true)
	if time < a.now()-300 || time > a.now()+60 {
		fail(401, "invalid_signature")
	}
}

type Identity struct {
	Secret    ed25519.PrivateKey
	Public    string
	CreatedAt string
}

func (a *Application) initializeIdentity() error {
	var resultErr error
	a.update(func(s *State) {
		if s.Identity.Domain != "" && s.Identity.Domain != a.Config.Domain {
			resultErr = fmt.Errorf("an existing database cannot be reused for a different domain")
			return
		}
		s.Identity.Domain = a.Config.Domain
		if a.Config.SecretKey != "" {
			key, e := LoadSecret(a.Config.SecretKey)
			if e != nil {
				resultErr = e
				return
			}
			public := b64(key.Public().(ed25519.PublicKey))
			if public != a.Config.PublicKey {
				resultErr = fmt.Errorf("ONCF_SECRET_KEY and ONCF_PUBLIC_KEY must match")
				return
			}
			a.Identity = Identity{key, public, a.time()}
			return
		}
		if s.Identity.Secret == "" {
			pub, key, e := ed25519.GenerateKey(rand.Reader)
			if e != nil {
				resultErr = e
				return
			}
			s.Identity.Secret = b64(key.Seed())
			s.Identity.Public = b64(pub)
			s.Identity.CreatedAt = a.time()
		}
		key, e := LoadSecret(s.Identity.Secret)
		if e != nil {
			resultErr = e
			return
		}
		a.Identity = Identity{key, s.Identity.Public, s.Identity.CreatedAt}
	})
	return resultErr
}
