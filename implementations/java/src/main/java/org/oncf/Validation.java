package org.oncf;

import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.ObjectNode;
import java.net.*;
import java.time.*;
import java.util.*;

public final class Validation {
  private Validation() {}

  public static String domain(String s) {
    if (s == null
        || s.length() > 253
        || !s.contains(".")
        || !s.equals(s.toLowerCase(Locale.ROOT))
        || !s.equals(IDN.toASCII(s))
        || !s.matches("[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?")) throw ProtocolException.invalid();
    for (String p : s.split("\\.", -1))
      if (p.isEmpty() || p.length() > 63 || p.startsWith("-") || p.endsWith("-"))
        throw ProtocolException.invalid();
    return s;
  }

  public static String commentId(String id, String sender) {
    int i = id.lastIndexOf('@');
    if (i <= 0 || !id.substring(i + 1).equals(sender)) throw ProtocolException.invalid();
    return id;
  }

  public static Instant time(String s, boolean seconds) {
    try {
      if (!s.endsWith("Z") || (seconds && !s.matches("\\d{4}-\\d\\d-\\d\\dT\\d\\d:\\d\\d:\\d\\dZ")))
        throw ProtocolException.invalid();
      return Instant.parse(s);
    } catch (Exception e) {
      throw ProtocolException.invalid();
    }
  }

  public static void https(String s) {
    try {
      URI u = URI.create(s);
      if (!"https".equalsIgnoreCase(u.getScheme())
          || u.getRawAuthority() == null
          || u.getUserInfo() != null
          || s.length() > 2048) throw ProtocolException.invalid();
      String host = host(u);
      if (host.isBlank()) throw ProtocolException.invalid();
    } catch (Exception e) {
      throw ProtocolException.invalid();
    }
  }

  public static String host(URI u) {
    String h = u.getHost();
    if (h != null) return h;
    String a = u.getRawAuthority();
    if (a == null || a.contains("@") || a.contains(":")) throw ProtocolException.invalid();
    return IDN.toASCII(a);
  }

  public static String newsUrl(String raw) {
    https(raw);
    try {
      URI u = URI.create(raw);
      String query = u.getRawQuery();
      if (query != null) {
        query =
            Arrays.stream(query.split("&", -1))
                .filter(
                    p -> {
                      String k =
                          URLDecoder.decode(
                                  p.split("=", 2)[0], java.nio.charset.StandardCharsets.UTF_8)
                              .toLowerCase(Locale.ROOT);
                      return !Set.of(
                              "utm_source",
                              "utm_medium",
                              "utm_campaign",
                              "utm_term",
                              "utm_content",
                              "utm_id",
                              "fbclid",
                              "gclid",
                              "msclkid")
                          .contains(k);
                    })
                .reduce((a, b) -> a + "&" + b)
                .orElse(null);
      }
      return "https://"
          + IDN.toASCII(host(u)).toLowerCase(Locale.ROOT)
          + (u.getPort() < 0 ? "" : ":" + u.getPort())
          + (u.getRawPath() == null ? "" : u.getRawPath())
          + (query == null ? "" : "?" + query);
    } catch (Exception e) {
      throw ProtocolException.invalid();
    }
  }

  public static void contacts(JsonNode n) {
    if (n == null) return;
    if (!n.isArray() || n.size() > 5) throw ProtocolException.invalid();
    for (JsonNode x : n) {
      if (!x.isTextual()) throw ProtocolException.invalid();
      String v = x.textValue();
      if (v.codePointCount(0, v.length()) > 254
          || v.contains("\r")
          || v.contains("\n")
          || !v.matches("[^\\s@]+@[^\\s@]+")) throw ProtocolException.invalid();
    }
  }

  private static final Set<String> REQUIRED =
      Set.of(
          "id",
          "original_domain",
          "news_url",
          "author_id",
          "author_name",
          "content",
          "published_at",
          "language");
  private static final Set<String> CREATE =
      Set.of(
          "id",
          "original_domain",
          "news_url",
          "author_id",
          "author_name",
          "content",
          "published_at",
          "language",
          "comment_url",
          "in_reply_to",
          "bot",
          "updated_at",
          "upvotes",
          "downvotes",
          "images",
          "videos",
          "links");

  public static void comment(JsonNode c, boolean create, String type, String sender) {
    Set<String> fields =
        create
            ? CREATE
            : "content".equals(type)
                ? Set.of(
                    "id",
                    "content",
                    "language",
                    "comment_url",
                    "images",
                    "videos",
                    "links",
                    "updated_at")
                : Set.of("id", "upvotes", "downvotes");
    Json.fields(c, fields);
    Json.text(c, "id");
    if (create) {
      for (String k : REQUIRED) Json.text(c, k);
      if (!sender.equals(Json.text(c, "original_domain"))) throw ProtocolException.invalid();
      commentId(Json.text(c, "id"), sender);
      if (Json.text(c, "author_id").isBlank() || Json.text(c, "author_id").contains("@"))
        throw ProtocolException.invalid();
    } else if ("content".equals(type)) {
      Json.text(c, "updated_at");
      if (Collections.disjoint(
          fieldsPresent(c),
          Set.of("content", "language", "comment_url", "images", "videos", "links")))
        throw ProtocolException.invalid();
    } else if (!c.has("upvotes") && !c.has("downvotes")) throw ProtocolException.invalid();
    for (String k : fields) {
      if (!c.has(k)) continue;
      JsonNode v = c.get(k);
      if (v.isNull()) {
        if (!create && k.equals("comment_url")) continue;
        throw ProtocolException.invalid();
      }
      switch (k) {
        case "upvotes", "downvotes" -> {
          if (!v.isIntegralNumber() || v.longValue() < 0) throw ProtocolException.invalid();
        }
        case "bot" -> {
          if (!v.isBoolean()) throw ProtocolException.invalid();
        }
        case "images", "videos", "links" -> media(v, k);
        default -> {
          if (!v.isTextual()) throw ProtocolException.invalid();
          String s = v.textValue();
          if (k.equals("content") && s.codePointCount(0, s.length()) > 20000)
            throw new ProtocolException(413, "payload_too_large");
          if (k.equals("author_name") && s.codePointCount(0, s.length()) > 200)
            throw ProtocolException.invalid();
          if (k.equals("language")) {
            try {
              new Locale.Builder().setLanguageTag(s);
              if (s.isBlank()) throw ProtocolException.invalid();
            } catch (IllformedLocaleException e) {
              throw ProtocolException.invalid();
            }
          }
          if (k.equals("news_url") || k.equals("comment_url")) https(s);
          if (k.equals("published_at") || k.equals("updated_at")) time(s, false);
          if (k.equals("in_reply_to")) commentId(s, sender);
        }
      }
    }
    if (create
        && c.has("updated_at")
        && time(c.get("updated_at").asText(), false)
            .isBefore(time(c.get("published_at").asText(), false)))
      throw ProtocolException.invalid();
  }

  private static Set<String> fieldsPresent(JsonNode n) {
    Set<String> s = new HashSet<>();
    n.fieldNames().forEachRemaining(s::add);
    return s;
  }

  private static void media(JsonNode a, String kind) {
    if (!a.isArray()) throw ProtocolException.invalid();
    if (a.size() > (kind.equals("videos") ? 5 : 10))
      throw new ProtocolException(413, "payload_too_large");
    for (JsonNode x : a) {
      Json.fields(
          x,
          kind.equals("links")
              ? Set.of("url", "title", "description")
              : kind.equals("images")
                  ? Set.of("url", "mime_type", "title", "alt")
                  : Set.of("url", "mime_type", "title"));
      https(Json.text(x, "url"));
      if (!kind.equals("links")) {
        String mime = Json.text(x, "mime_type");
        if (!mime.matches("[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+"))
          throw ProtocolException.invalid();
      }
      x.fields()
          .forEachRemaining(
              e -> {
                if (!e.getKey().startsWith("x_")
                    && !e.getKey().contains(":")
                    && !e.getValue().isTextual()) throw ProtocolException.invalid();
              });
    }
  }

  public static ObjectNode merge(ObjectNode existing, JsonNode patch) {
    ObjectNode n = existing.deepCopy();
    patch
        .fields()
        .forEachRemaining(
            e -> {
              if (e.getValue().isNull()) n.remove(e.getKey());
              else n.set(e.getKey(), e.getValue().deepCopy());
            });
    return n;
  }
}
