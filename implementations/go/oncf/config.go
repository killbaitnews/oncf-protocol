package oncf

import (
	"fmt"
	"os"
	"strconv"
	"strings"
	"time"
)

var linkNames = []string{"links_to_original_comment", "links_to_original_website", "links_to_original_author_profile"}

func DefaultCapabilities() map[string]bool {
	result := map[string]bool{}
	for _, name := range strings.Fields("supports_new_comments supports_deletions supports_edits supports_vote_updates supports_images supports_videos supports_links links_to_original_comment links_to_original_website links_to_original_author_profile") {
		result[name] = name != "links_to_original_author_profile"
	}
	return result
}

type Config struct {
	Domain              string
	Database            string
	KeyID               string
	SecretKey           string
	PublicKey           string
	AdminToken          string
	AutomaticFederation bool
	RequestsPerMinute   int64
	ContactEmails       []string
	Languages           []string
	TrustedProxies      []string
	AdditionalKeys      []Object
	Capabilities        map[string]bool
}

func DefaultConfig() Config {
	return Config{Domain: "localhost.example", Database: "data/oncf.sqlite", KeyID: "ed25519-1", AutomaticFederation: true, RequestsPerMinute: 600, ContactEmails: []string{}, Languages: []string{"und"}, TrustedProxies: []string{}, AdditionalKeys: []Object{}, Capabilities: DefaultCapabilities()}
}
func (c Config) Validate() (err error) {
	defer recoverError(&err)
	domain(c.Domain)
	contacts(toArray(c.ContactEmails))
	if c.RequestsPerMinute < 0 || c.RequestsPerMinute > MaxInteger {
		return fmt.Errorf("ONCF_REQUESTS_PER_MINUTE must be a nonnegative safe integer")
	}
	if c.KeyID == "" || strings.TrimSpace(c.KeyID) != c.KeyID {
		return fmt.Errorf("ONCF_KEY_ID must be nonempty and header-safe")
	}
	for _, r := range c.KeyID {
		if r < 32 || r > 126 || r == ',' {
			return fmt.Errorf("ONCF_KEY_ID must be header-safe")
		}
	}
	defaults := DefaultCapabilities()
	if len(c.Capabilities) != len(defaults) || !c.Capabilities["supports_new_comments"] || !c.Capabilities["supports_deletions"] {
		return fmt.Errorf("all standard capabilities must be present and mandatory support must stay enabled")
	}
	for name := range c.Capabilities {
		if _, ok := defaults[name]; !ok {
			invalid()
		}
	}
	for _, ip := range c.TrustedProxies {
		validateCIDR(ip)
	}
	return nil
}
func ConfigFromEnv() (c Config, err error) {
	defer recoverError(&err)
	c = DefaultConfig()
	for name, target := range map[string]*string{"ONCF_DOMAIN": &c.Domain, "ONCF_DATABASE": &c.Database, "ONCF_KEY_ID": &c.KeyID, "ONCF_SECRET_KEY": &c.SecretKey, "ONCF_PUBLIC_KEY": &c.PublicKey, "ONCF_ADMIN_TOKEN": &c.AdminToken} {
		if value, ok := os.LookupEnv(name); ok {
			*target = value
		}
	}
	if value, ok := os.LookupEnv("ONCF_AUTOMATIC_FEDERATION"); ok {
		switch strings.ToLower(value) {
		case "true", "1":
			c.AutomaticFederation = true
		case "false", "0":
			c.AutomaticFederation = false
		default:
			return c, fmt.Errorf("ONCF_AUTOMATIC_FEDERATION must be true or false")
		}
	}
	if value, ok := os.LookupEnv("ONCF_REQUESTS_PER_MINUTE"); ok {
		c.RequestsPerMinute, err = strconv.ParseInt(value, 10, 64)
		if err != nil {
			return c, fmt.Errorf("invalid ONCF_REQUESTS_PER_MINUTE")
		}
	}
	for name, target := range map[string]*[]string{"ONCF_CONTACT_EMAILS": &c.ContactEmails, "ONCF_LANGUAGES": &c.Languages, "ONCF_TRUSTED_PROXIES": &c.TrustedProxies} {
		if value, ok := os.LookupEnv(name); ok {
			*target = stringArray(mustJSON([]byte(value)))
		}
	}
	if value, ok := os.LookupEnv("ONCF_ADDITIONAL_KEYS"); ok {
		c.AdditionalKeys = []Object{}
		for _, item := range list(mustJSON([]byte(value))) {
			c.AdditionalKeys = append(c.AdditionalKeys, obj(item))
		}
	}
	if value, ok := os.LookupEnv("ONCF_CAPABILITIES"); ok {
		for key, item := range obj(mustJSON([]byte(value))) {
			c.Capabilities[key] = boolValue(item)
		}
	}
	return c, c.Validate()
}
func toArray(values []string) []any {
	result := make([]any, len(values))
	for i, value := range values {
		result[i] = value
	}
	return result
}
func stringArray(value any) []string {
	result := []string{}
	for _, item := range list(value) {
		s, ok := item.(string)
		if !ok {
			invalid()
		}
		result = append(result, s)
	}
	return result
}

type Clock interface{ Now() time.Time }
type SystemClock struct{}

func (SystemClock) Now() time.Time  { return time.Now().UTC() }
func (a *Application) now() int64   { return a.Clock.Now().Unix() }
func (a *Application) time() string { return timestamp(a.now()) }
