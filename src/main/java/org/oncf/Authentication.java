package org.oncf;

import com.fasterxml.jackson.databind.JsonNode;
import jakarta.servlet.http.HttpServletRequest;
import java.time.*;
import java.util.*;
import org.springframework.stereotype.Component;

@Component
public class Authentication {
  private final Discovery discovery;
  private final OncfProperties p;
  private final Store store;
  private final Clock clock;

  public Authentication(Discovery d, OncfProperties p, Store s, Clock c) {
    discovery = d;
    this.p = p;
    store = s;
    clock = c;
  }

  public static String header(HttpServletRequest r, String name) {
    List<String> v = Collections.list(r.getHeaders(name));
    if (v.size() != 1) throw new ProtocolException(401, "invalid_signature");
    String s = v.getFirst();
    if (s.isEmpty() || !s.equals(s.strip()) || s.contains("\r") || s.contains("\n"))
      throw new ProtocolException(401, "invalid_signature");
    return s;
  }

  public static void fresh(String timestamp, Clock clock) {
    Instant t;
    try {
      t = Validation.time(timestamp, true);
    } catch (Exception e) {
      throw new ProtocolException(401, "invalid_signature");
    }
    Instant now = clock.instant();
    if (t.isBefore(now.minusSeconds(300)) || t.isAfter(now.plusSeconds(60)))
      throw new ProtocolException(401, "invalid_signature");
  }

  public String authenticate(HttpServletRequest r, JsonNode body, byte[] raw) {
    String domain = header(r, "ONCF-Domain"),
        key = header(r, "ONCF-Key-Id"),
        id = header(r, "ONCF-Request-Id"),
        timestamp = header(r, "ONCF-Timestamp"),
        nonce = header(r, "ONCF-Nonce"),
        hash = header(r, "ONCF-Content-Hash"),
        sig = header(r, "ONCF-Signature");
    try {
      Validation.domain(domain);
    } catch (Exception e) {
      throw new ProtocolException(401, "invalid_signature");
    }
    if (!Json.isUuid(id) || Crypto.decode(nonce).length < 16 || !hash.equals(Json.hash(raw)))
      throw new ProtocolException(401, "invalid_signature");
    fresh(timestamp, clock);
    String canonical =
        Crypto.request(
            body.path("protocol_version").asText(),
            r.getMethod(),
            r.getRequestURI(),
            domain,
            p.getDomain(),
            key,
            timestamp,
            nonce,
            hash,
            id);
    if (!Crypto.verify(discovery.key(domain, key), canonical, sig))
      throw new ProtocolException(401, "invalid_signature");
    boolean used =
        store.transaction(
            s -> {
              var n = Store.section(s, "nonces");
              List<String> old = new ArrayList<>();
              n.fields()
                  .forEachRemaining(
                      e -> {
                        if (e.getValue().asLong() <= clock.instant().getEpochSecond())
                          old.add(e.getKey());
                      });
              old.forEach(n::remove);
              String k = domain + "|" + nonce;
              if (n.has(k)) return true;
              n.put(k, clock.instant().plusSeconds(600).getEpochSecond());
              return false;
            });
    if (used) throw new ProtocolException(401, "replay_detected");
    return domain;
  }
}
