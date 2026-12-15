package oncf

import (
	"bytes"
	"context"
	"database/sql"
	"encoding/json"
	"net/url"
	"os"
	"path/filepath"
	"strings"

	_ "modernc.org/sqlite"
)

type Peer struct {
	Authorized              bool            `json:"authorized"`
	Outgoing                bool            `json:"outgoing"`
	Accepting               bool            `json:"accepting"`
	Revoked                 bool            `json:"revoked,omitempty"`
	RelationshipID          string          `json:"relationship_id,omitempty"`
	AgreementID             string          `json:"agreement_id,omitempty"`
	PreparedUntil           string          `json:"prepared_until,omitempty"`
	Links                   map[string]bool `json:"links"`
	SourceIPs               []string        `json:"source_ips"`
	IPScope                 []string        `json:"ip_scope"`
	ControlSequence         int64           `json:"control_sequence,omitempty"`
	OutboundControlSequence int64           `json:"outbound_control_sequence,omitempty"`
	RemoteOutgoing          bool            `json:"remote_outgoing"`
	ConfirmationVerified    bool            `json:"confirmation_verified,omitempty"`
	LastHealthAt            int64           `json:"last_health_at,omitempty"`
	HealthOK                bool            `json:"health_ok"`
}
type Rules struct {
	AgreementID string          `json:"agreement_id"`
	Valid       bool            `json:"valid"`
	Links       map[string]bool `json:"links"`
	SourceIPs   []string        `json:"source_ips"`
	IPScope     []string        `json:"ip_scope"`
}
type OperationRecord struct {
	Fingerprint string   `json:"fingerprint"`
	Final       bool     `json:"final"`
	Kind        string   `json:"kind,omitempty"`
	CommentID   string   `json:"comment_id,omitempty"`
	Sequence    int64    `json:"sequence,omitempty"`
	AdmittedAt  int64    `json:"admitted_at,omitempty"`
	BufferedAt  int64    `json:"buffered_at,omitempty"`
	ProcessedAt string   `json:"processed_at"`
	Result      *Outcome `json:"result,omitempty"`
}
type Stream struct {
	Watermark      int64 `json:"watermark"`
	Initialized    bool  `json:"initialized,omitempty"`
	Suppressed     bool  `json:"suppressed,omitempty"`
	Deleted        bool  `json:"deleted,omitempty"`
	DeleteSequence int64 `json:"delete_sequence,omitempty"`
}
type Negotiation struct {
	RequestingDomain string `json:"requesting_domain"`
	RequestID        string `json:"request_id"`
	State            string `json:"state"`
	ExpiresAt        string `json:"expires_at"`
	AgreementID      string `json:"agreement_id,omitempty"`
	ApprovedAt       string `json:"approved_at,omitempty"`
	DecidedAt        string `json:"decided_at,omitempty"`
}
type Intent struct {
	RequestID      string `json:"request_id"`
	RequestState   string `json:"request_state"`
	Withdrawn      bool   `json:"withdrawn,omitempty"`
	ExpiresAt      string `json:"expires_at,omitempty"`
	AgreementID    string `json:"agreement_id,omitempty"`
	ApprovedAt     string `json:"approved_at,omitempty"`
	ConfirmationID string `json:"confirmation_id,omitempty"`
	CancellationID string `json:"cancellation_id,omitempty"`
}
type QueueItem struct {
	Domain           string   `json:"domain"`
	Endpoint         string   `json:"endpoint"`
	Body             Object   `json:"body,omitempty"`
	State            string   `json:"state"`
	CreatedAt        string   `json:"created_at"`
	Attempts         int64    `json:"attempts"`
	NextAt           int64    `json:"next_at"`
	FirstSent        int64    `json:"first_sent,omitempty"`
	ExplicitRecovery bool     `json:"explicit_recovery,omitempty"`
	CommentID        string   `json:"comment_id,omitempty"`
	Sequence         int64    `json:"sequence,omitempty"`
	Result           *Outcome `json:"result,omitempty"`
	LastError        string   `json:"last_error,omitempty"`
}
type KeyIdentity struct {
	Domain    string `json:"domain,omitempty"`
	Secret    string `json:"secret,omitempty"`
	Public    string `json:"public,omitempty"`
	CreatedAt string `json:"created_at,omitempty"`
}
type DiscoveryRecord struct {
	FetchedAt int64  `json:"fetched_at"`
	Document  Object `json:"document"`
}
type Rate struct {
	Bucket int64 `json:"bucket"`
	Count  int64 `json:"count"`
}
type LeaseRecord struct {
	Owner     string `json:"owner"`
	ExpiresAt int64  `json:"expires_at"`
}

// State separates visible and pending payloads from permanent technical history.
type State struct {
	Identity            KeyIdentity                  `json:"identity"`
	Peers               map[string]*Peer             `json:"peers"`
	Rules               map[string]*Rules            `json:"rules"`
	Operations          map[string]*OperationRecord  `json:"operations"`
	Streams             map[string]*Stream           `json:"streams"`
	Reservations        map[string]map[int64]string  `json:"reservations"`
	Comments            map[string]Object            `json:"comments"`
	Payloads            map[string]Object            `json:"payloads"`
	Blocks              map[string]bool              `json:"blocks"`
	Negotiations        map[string]*Negotiation      `json:"negotiations"`
	NegotiationContacts map[string][]string          `json:"negotiation_contacts"`
	OutgoingIntents     map[string]*Intent           `json:"outgoing_intents"`
	Outbox              map[string]*QueueItem        `json:"outbox"`
	QueueOrder          []string                     `json:"queue_order"`
	OutboundSequences   map[string]int64             `json:"outbound_sequences"`
	Nonces              map[string]int64             `json:"nonces"`
	Rates               map[string]*Rate             `json:"rates"`
	DiscoveryCache      map[string]*DiscoveryRecord  `json:"discovery_cache"`
	KnownKeys           map[string]map[string]string `json:"known_keys"`
	RevokedKeys         map[string]map[string]bool   `json:"revoked_keys"`
	PeerCooldowns       map[string]int64             `json:"peer_cooldowns"`
	WorkerLease         *LeaseRecord                 `json:"worker_lease,omitempty"`
}

func newState() *State {
	return &State{Peers: map[string]*Peer{}, Rules: map[string]*Rules{}, Operations: map[string]*OperationRecord{}, Streams: map[string]*Stream{}, Reservations: map[string]map[int64]string{}, Comments: map[string]Object{}, Payloads: map[string]Object{}, Blocks: map[string]bool{}, Negotiations: map[string]*Negotiation{}, NegotiationContacts: map[string][]string{}, OutgoingIntents: map[string]*Intent{}, Outbox: map[string]*QueueItem{}, QueueOrder: []string{}, OutboundSequences: map[string]int64{}, Nonces: map[string]int64{}, Rates: map[string]*Rate{}, DiscoveryCache: map[string]*DiscoveryRecord{}, KnownKeys: map[string]map[string]string{}, RevokedKeys: map[string]map[string]bool{}, PeerCooldowns: map[string]int64{}}
}
func getPeer(s *State, domain string) *Peer {
	if s.Peers[domain] == nil {
		s.Peers[domain] = &Peer{Accepting: true, Links: map[string]bool{}, SourceIPs: []string{}, IPScope: []string{}}
	}
	return s.Peers[domain]
}
func getStream(s *State, id string) *Stream {
	if s.Streams[id] == nil {
		s.Streams[id] = &Stream{}
	}
	return s.Streams[id]
}

type Store struct{ db *sql.DB }

func OpenStore(filename string) (*Store, error) {
	dsn := "file:oncf-" + NewUUID() + "?mode=memory&cache=private"
	if filename != ":memory:" {
		absolute, err := filepath.Abs(filename)
		if err != nil {
			return nil, err
		}
		if err = os.MkdirAll(filepath.Dir(absolute), 0700); err != nil {
			return nil, err
		}
		path := filepath.ToSlash(absolute)
		if !strings.HasPrefix(path, "/") {
			path = "/" + path
		}
		dsn = (&url.URL{Scheme: "file", Path: path}).String() + "?"
	}
	if !strings.HasSuffix(dsn, "?") {
		dsn += "&"
	}
	dsn += "_txlock=immediate&_pragma=busy_timeout(10000)"
	db, err := sql.Open("sqlite", dsn)
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(1)
	if _, err = db.Exec("PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA secure_delete=ON; CREATE TABLE IF NOT EXISTS state (id INTEGER PRIMARY KEY, document TEXT NOT NULL); INSERT OR IGNORE INTO state VALUES(1, '{}')"); err != nil {
		db.Close()
		return nil, err
	}
	return &Store{db}, nil
}

// Update serializes a local transition across processes. Network calls belong outside it.
func (s *Store) Update(action func(*State) error) error {
	conn, err := s.db.Conn(context.Background())
	if err != nil {
		return err
	}
	defer conn.Close()
	if _, err = conn.ExecContext(context.Background(), "BEGIN IMMEDIATE"); err != nil {
		return err
	}
	defer conn.ExecContext(context.Background(), "ROLLBACK")
	var raw string
	if err = conn.QueryRowContext(context.Background(), "SELECT document FROM state WHERE id=1").Scan(&raw); err != nil {
		return err
	}
	state := newState()
	decoder := json.NewDecoder(bytes.NewBufferString(raw))
	decoder.UseNumber()
	if err = decoder.Decode(state); err != nil {
		return err
	}
	if err = action(state); err != nil {
		return err
	}
	if _, err = conn.ExecContext(context.Background(), "UPDATE state SET document=? WHERE id=1", string(encode(state))); err != nil {
		return err
	}
	_, err = conn.ExecContext(context.Background(), "COMMIT")
	return err
}
func (s *Store) Close() error { return s.db.Close() }
func (a *Application) update(action func(*State)) {
	if err := a.Store.Update(func(s *State) error { action(s); return nil }); err != nil {
		panic(err)
	}
}
