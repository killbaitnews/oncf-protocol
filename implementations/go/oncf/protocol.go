// Package oncf implements ONCF 1.0.0-draft.3 federation.
package oncf

import (
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"math"
	"net"
	"net/url"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"golang.org/x/net/idna"
)

const Version = "1.0.0-draft.3"
const BodyLimit = 1 << 20
const MaxInteger int64 = 9007199254740991

// Object preserves JSON object/array identity and extension members.
type Object = map[string]any
type ProtocolError struct {
	HTTP       int
	Code       string
	RetryAfter int64
}

func (e *ProtocolError) Error() string { return e.Code }
func invalid()                         { fail(400, "invalid_request") }
func fail(http int, code string)       { panic(&ProtocolError{HTTP: http, Code: code}) }
func recoverError(err *error) {
	if value := recover(); value != nil {
		if e, ok := value.(error); ok {
			*err = e
		} else {
			panic(value)
		}
	}
}
func protocolError(err error) *ProtocolError {
	if e, ok := err.(*ProtocolError); ok {
		return e
	}
	return &ProtocolError{HTTP: 503, Code: "service_unavailable"}
}

// StrictJSON rejects duplicate decoded keys, invalid Unicode and noninteger tokens.
func StrictJSON(raw []byte) (value any, err error) {
	defer recoverError(&err)
	if !utf8.Valid(raw) {
		invalid()
	}
	// encoding/json replaces invalid surrogate escapes; validate them before decoding.
	for i := 0; i < len(raw); i++ {
		if raw[i] != '"' {
			continue
		}
		i++
		for ; i < len(raw) && raw[i] != '"'; i++ {
			if raw[i] < 32 {
				invalid()
			}
			if raw[i] != '\\' {
				continue
			}
			i++
			if i >= len(raw) {
				invalid()
			}
			if raw[i] == 'u' {
				n := unicodeEscape(raw, i)
				i += 4
				if n >= 0xd800 && n <= 0xdbff {
					if i+6 >= len(raw) || raw[i+1] != '\\' || raw[i+2] != 'u' {
						invalid()
					}
					low := unicodeEscape(raw, i+2)
					if low < 0xdc00 || low > 0xdfff {
						invalid()
					}
					i += 6
				} else if n >= 0xdc00 && n <= 0xdfff {
					invalid()
				}
			}
		}
		if i >= len(raw) {
			invalid()
		}
	}
	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()
	var read func(int) any
	read = func(depth int) any {
		if depth > 96 {
			invalid()
		}
		token, e := decoder.Token()
		if e != nil {
			invalid()
		}
		switch item := token.(type) {
		case json.Delim:
			if item == '{' {
				object := Object{}
				for decoder.More() {
					key, e := decoder.Token()
					if e != nil {
						invalid()
					}
					name, ok := key.(string)
					if !ok {
						invalid()
					}
					if _, exists := object[name]; exists {
						invalid()
					}
					object[name] = read(depth + 1)
				}
				end, e := decoder.Token()
				if e != nil || end != json.Delim('}') {
					invalid()
				}
				return object
			}
			if item == '[' {
				array := []any{}
				for decoder.More() {
					array = append(array, read(depth+1))
				}
				end, e := decoder.Token()
				if e != nil || end != json.Delim(']') {
					invalid()
				}
				return array
			}
			invalid()
		case json.Number:
			_ = integer(item)
			return item
		case nil, bool, string:
			return item
		}
		invalid()
		return nil
	}
	value = read(0)
	if _, e := decoder.Token(); e != io.EOF {
		invalid()
	}
	return value, nil
}
func unicodeEscape(raw []byte, i int) uint64 {
	if i+4 >= len(raw) {
		invalid()
	}
	n, e := strconv.ParseUint(string(raw[i+1:i+5]), 16, 16)
	if e != nil {
		invalid()
	}
	return n
}
func mustJSON(raw []byte) any {
	value, err := StrictJSON(raw)
	if err != nil {
		panic(err)
	}
	return value
}
func encode(value any) []byte {
	raw, err := json.Marshal(value)
	if err != nil {
		panic(err)
	}
	return raw
}
func clone[T any](value T) T {
	var result T
	decoder := json.NewDecoder(bytes.NewReader(encode(value)))
	decoder.UseNumber()
	if err := decoder.Decode(&result); err != nil {
		panic(err)
	}
	return result
}
func sha(raw []byte) string { digest := sha256.Sum256(raw); return hex.EncodeToString(digest[:]) }

// Canonical implements the protocol's Unicode scalar ordering and control escapes.
func Canonical(value any) (result string, err error) {
	defer recoverError(&err)
	var output strings.Builder
	quote := func(value string) {
		if !utf8.ValidString(value) {
			invalid()
		}
		output.WriteByte('"')
		for _, c := range value {
			switch {
			case c == '"' || c == '\\':
				output.WriteByte('\\')
				output.WriteRune(c)
			case c < 32:
				fmt.Fprintf(&output, "\\u%04x", c)
			default:
				output.WriteRune(c)
			}
		}
		output.WriteByte('"')
	}
	var write func(any, int)
	write = func(value any, depth int) {
		if depth > 96 {
			invalid()
		}
		switch item := value.(type) {
		case nil:
			output.WriteString("null")
		case bool:
			output.WriteString(strconv.FormatBool(item))
		case string:
			quote(item)
		case Object:
			keys := make([]string, 0, len(item))
			for key := range item {
				keys = append(keys, key)
			}
			sort.Strings(keys)
			output.WriteByte('{')
			for i, key := range keys {
				if i > 0 {
					output.WriteByte(',')
				}
				quote(key)
				output.WriteByte(':')
				write(item[key], depth+1)
			}
			output.WriteByte('}')
		case []any:
			output.WriteByte('[')
			for i, child := range item {
				if i > 0 {
					output.WriteByte(',')
				}
				write(child, depth+1)
			}
			output.WriteByte(']')
		default:
			output.WriteString(strconv.FormatInt(integer(item), 10))
		}
	}
	write(value, 0)
	return output.String(), nil
}
func canonical(value any) string {
	result, err := Canonical(value)
	if err != nil {
		panic(err)
	}
	return result
}
func Fingerprint(value any) (string, error) {
	result, err := Canonical(value)
	if err != nil {
		return "", err
	}
	return sha([]byte(result)), nil
}
func fingerprint(value any) string { return sha([]byte(canonical(value))) }

var integerPattern = regexp.MustCompile(`^-?(0|[1-9][0-9]*)$`)

func integer(value any) int64 {
	var result int64
	switch v := value.(type) {
	case json.Number:
		s := v.String()
		if !integerPattern.MatchString(s) {
			invalid()
		}
		n, e := strconv.ParseInt(s, 10, 64)
		if e != nil || (strings.HasPrefix(s, "-") && s != "-0") {
			invalid()
		}
		result = n
	case int64:
		result = v
	case int:
		result = int64(v)
	case float64:
		if math.IsNaN(v) || math.IsInf(v, 0) || v != math.Trunc(v) || v < 0 || v > float64(MaxInteger) {
			invalid()
		}
		result = int64(v)
	default:
		invalid()
	}
	if result < 0 || result > MaxInteger {
		invalid()
	}
	return result
}
func obj(value any) Object {
	result, ok := value.(map[string]any)
	if !ok || result == nil {
		invalid()
	}
	return result
}
func str(value Object, key string) string {
	result, ok := value[key].(string)
	if !ok {
		invalid()
	}
	return result
}
func optionalString(value Object, key string) string {
	if !has(value, key) {
		return ""
	}
	return str(value, key)
}
func positive(value Object, key string) int64 {
	result := integer(value[key])
	if result < 1 {
		invalid()
	}
	return result
}
func has(value Object, key string) bool { _, ok := value[key]; return ok }
func contains(values []string, value string) bool {
	for _, item := range values {
		if item == value {
			return true
		}
	}
	return false
}
func list(value any) []any {
	result, ok := value.([]any)
	if !ok {
		invalid()
	}
	return result
}
func boolValue(value any) bool {
	result, ok := value.(bool)
	if !ok {
		invalid()
	}
	return result
}

var uuidPattern = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`)

func validUUID(value any) bool {
	result, ok := value.(string)
	return ok && uuidPattern.MatchString(result)
}
func uuid(value Object, key string) string {
	result := str(value, key)
	if !validUUID(result) {
		invalid()
	}
	return result
}
func NewUUID() string {
	var raw [16]byte
	if _, err := rand.Read(raw[:]); err != nil {
		panic(err)
	}
	raw[6] = raw[6]&15 | 64
	raw[8] = raw[8]&63 | 128
	return fmt.Sprintf("%x-%x-%x-%x-%x", raw[:4], raw[4:6], raw[6:8], raw[8:10], raw[10:])
}

var extensionPattern = regexp.MustCompile(`^(x_[A-Za-z0-9_]+|[a-z][a-z0-9.-]*:[A-Za-z0-9_]+)$`)

func fields(value Object, allowed ...string) {
	for key := range value {
		if !contains(allowed, key) && !extensionPattern.MatchString(key) {
			invalid()
		}
	}
}

var labelPattern = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)

func domain(value string) string {
	ascii, e := idna.Lookup.ToASCII(value)
	if e != nil || len(value) > 253 || !strings.Contains(value, ".") || value != strings.ToLower(value) || value != ascii {
		invalid()
	}
	for _, part := range strings.Split(value, ".") {
		if !labelPattern.MatchString(part) {
			invalid()
		}
	}
	return value
}
func commentID(value, sender string) string {
	index := strings.LastIndexByte(value, '@')
	if index < 1 || value[index+1:] != sender {
		invalid()
	}
	return value
}

var timePattern = regexp.MustCompile(`^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.([0-9]+))?Z$`)

func stamp(value string, seconds bool) (int64, string) {
	match := timePattern.FindStringSubmatch(value)
	if match == nil || (seconds && match[2] != "") {
		invalid()
	}
	parsed, e := time.Parse("2006-01-02T15:04:05Z", match[1]+"Z")
	if e != nil {
		invalid()
	}
	return parsed.Unix(), strings.TrimRight(match[3], "0")
}
func earlier(left, right string) bool {
	a, af := stamp(left, false)
	b, bf := stamp(right, false)
	n := max(len(af), len(bf))
	af += strings.Repeat("0", n-len(af))
	bf += strings.Repeat("0", n-len(bf))
	return a < b || (a == b && af < bf)
}
func timestamp(seconds int64) string {
	return time.Unix(seconds, 0).UTC().Format("2006-01-02T15:04:05Z")
}
func httpsURL(value string, endpoint bool) *url.URL {
	u, e := url.Parse(value)
	if e != nil || !strings.HasPrefix(strings.ToLower(value), "https://") || u.Scheme != "https" || u.Hostname() == "" || u.User != nil || utf8.RuneCountInString(value) > 2048 || strings.ContainsAny(value, "\\") || (endpoint && strings.ContainsAny(value, "?#")) {
		invalid()
	}
	for _, c := range value {
		if c <= 32 || c == 127 {
			invalid()
		}
	}
	if port := u.Port(); port != "" {
		n, e := strconv.Atoi(port)
		if e != nil || n < 1 || n > 65535 {
			invalid()
		}
	}
	if net.ParseIP(u.Hostname()) == nil {
		if _, e := idna.Lookup.ToASCII(u.Hostname()); e != nil {
			invalid()
		}
	}
	return u
}
func NormalizeNewsURL(value string) (result string, err error) {
	defer recoverError(&err)
	u := httpsURL(value, false)
	host := strings.ToLower(u.Hostname())
	if net.ParseIP(host) == nil {
		host, _ = idna.Lookup.ToASCII(host)
	}
	if strings.Contains(host, ":") {
		host = "[" + host + "]"
	}
	if u.Port() != "" {
		host += ":" + u.Port()
	}
	kept := []string{}
	tracking := []string{"utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content", "utm_id", "fbclid", "gclid", "msclkid"}
	for _, item := range strings.Split(u.RawQuery, "&") {
		name, _ := url.QueryUnescape(strings.SplitN(item, "=", 2)[0])
		if !contains(tracking, strings.ToLower(name)) {
			kept = append(kept, item)
		}
	}
	result = "https://" + host + u.EscapedPath()
	if (u.RawQuery != "" || u.ForceQuery) && len(kept) > 0 {
		result += "?" + strings.Join(kept, "&")
	}
	return result, nil
}
func contacts(value any) {
	values := list(value)
	if len(values) > 5 {
		invalid()
	}
	for _, item := range values {
		email, ok := item.(string)
		if !ok || utf8.RuneCountInString(email) > 254 || strings.Count(email, "@") != 1 || strings.HasPrefix(email, "@") || strings.HasSuffix(email, "@") || strings.ContainsFunc(email, unicode.IsSpace) {
			invalid()
		}
	}
}

var languagePattern = regexp.MustCompile(`(?i)^(([a-z]{2,3}(-[a-z]{3}){0,3}|[a-z]{4}|[a-z]{5,8})(-[a-z]{4})?(-([a-z]{2}|[0-9]{3}))?(-([a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*(-[0-9a-wy-z](-[a-z0-9]{2,8})+)*(-x(-[a-z0-9]{1,8})+)?|x(-[a-z0-9]{1,8})+)$`)
var grandfathered = strings.Fields("en-gb-oed i-ami i-bnn i-default i-enochian i-hak i-klingon i-lux i-mingo i-navajo i-pwn i-tao i-tay i-tsu sgn-be-fr sgn-be-nl sgn-ch-de art-lojban cel-gaulish no-bok no-nyn zh-guoyu zh-hakka zh-min zh-min-nan zh-xiang")

func validateComment(value any, create bool, update, sender string) {
	c := obj(value)
	required := []string{"id", "original_domain", "news_url", "author_id", "author_name", "content", "published_at", "language"}
	mutable := []string{"content", "language", "comment_url", "images", "videos", "links"}
	allowed := []string{"id", "upvotes", "downvotes"}
	if create {
		allowed = append(append([]string{}, required...), "comment_url", "in_reply_to", "bot", "updated_at", "upvotes", "downvotes", "images", "videos", "links")
	} else if update == "content" {
		allowed = append(append([]string{"id"}, mutable...), "updated_at")
	}
	fields(c, allowed...)
	_ = str(c, "id")
	if create {
		for _, key := range required {
			_ = str(c, key)
		}
		if str(c, "original_domain") != sender || str(c, "author_id") == "" || strings.Contains(str(c, "author_id"), "@") {
			invalid()
		}
		commentID(str(c, "id"), sender)
	} else if update == "content" {
		_ = str(c, "updated_at")
		found := false
		for _, key := range mutable {
			found = found || has(c, key)
		}
		if !found {
			invalid()
		}
	} else if !has(c, "upvotes") && !has(c, "downvotes") {
		invalid()
	}
	for key, value := range c {
		if !contains(allowed, key) {
			continue
		}
		if value == nil && !create && key == "comment_url" {
			continue
		}
		switch key {
		case "upvotes", "downvotes":
			_ = integer(value)
		case "bot":
			_ = boolValue(value)
		case "images", "videos", "links":
			validateMedia(value, key)
		default:
			s := str(c, key)
			if key == "content" && utf8.RuneCountInString(s) > 20000 {
				fail(413, "payload_too_large")
			}
			if key == "author_name" && utf8.RuneCountInString(s) > 200 {
				invalid()
			}
			if key == "news_url" || key == "comment_url" {
				httpsURL(s, false)
			}
			if key == "published_at" || key == "updated_at" {
				stamp(s, false)
			}
			if key == "in_reply_to" {
				commentID(s, sender)
			}
			if key == "language" && !languagePattern.MatchString(s) && !contains(grandfathered, strings.ToLower(s)) {
				invalid()
			}
		}
	}
	if create && has(c, "updated_at") && earlier(str(c, "updated_at"), str(c, "published_at")) {
		invalid()
	}
}

var mimePattern = regexp.MustCompile(`^[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+$`)

func validateMedia(value any, kind string) {
	values := list(value)
	limit := 10
	if kind == "videos" {
		limit = 5
	}
	if len(values) > limit {
		fail(413, "payload_too_large")
	}
	allowed := []string{"url", "title", "description"}
	if kind != "links" {
		allowed = []string{"url", "mime_type", "title"}
		if kind == "images" {
			allowed = append(allowed, "alt")
		}
	}
	for _, item := range values {
		m := obj(item)
		fields(m, allowed...)
		httpsURL(str(m, "url"), false)
		if kind != "links" && !mimePattern.MatchString(str(m, "mime_type")) {
			invalid()
		}
		for key := range m {
			if contains(allowed, key) {
				_ = str(m, key)
			}
		}
	}
}

type Outcome struct {
	HTTP int    `json:"http"`
	Body Object `json:"body"`
}

func outcome(http int, status, code string, id any) Outcome {
	body := Object{"protocol_version": Version, "status": status, "code": code}
	if validUUID(id) {
		body["operation_id"] = id
	}
	return Outcome{http, body}
}
func rejected(http int, code string, id any) Outcome { return outcome(http, "rejected", code, id) }
func (r Outcome) Terminal() bool                     { return r.HTTP < 500 && r.HTTP != 202 && r.HTTP != 429 }
func (r Outcome) Record() Outcome {
	body := Object{}
	for _, key := range strings.Fields("protocol_version status code operation_id request_operation_id requesting_domain responding_domain request_state expires_at approved_at decided_at agreement_id relationship_id retry_after") {
		if has(r.Body, key) {
			body[key] = clone(r.Body[key])
		}
	}
	if details, ok := r.Body["details"].(map[string]any); ok && has(details, "expected_sequence") {
		body["details"] = Object{"expected_sequence": details["expected_sequence"]}
	}
	return Outcome{r.HTTP, body}
}
func retryAt(now, delay int64) int64 {
	if delay > MaxInteger-now {
		return MaxInteger
	}
	return now + delay
}
