package org.oncf;

import com.fasterxml.jackson.core.*;
import com.fasterxml.jackson.databind.*;
import com.fasterxml.jackson.databind.node.*;
import java.nio.*;
import java.nio.charset.*;
import java.security.*;
import java.util.*;

/** ONCF scalar ordering and escaping are deliberately independent of Jackson's serializer. */
public final class Json {
  public static final ObjectMapper MAPPER =
      new ObjectMapper(new JsonFactory().enable(JsonParser.Feature.STRICT_DUPLICATE_DETECTION));
  public static final long MAX = 9007199254740991L;

  private Json() {}

  public static ObjectNode object() {
    return MAPPER.createObjectNode();
  }

  public static JsonNode parse(byte[] bytes) {
    try {
      String s =
          StandardCharsets.UTF_8
              .newDecoder()
              .onMalformedInput(CodingErrorAction.REPORT)
              .decode(ByteBuffer.wrap(bytes))
              .toString();
      try (JsonParser p = MAPPER.createParser(s)) {
        JsonNode n = MAPPER.readTree(p);
        if (n == null || p.nextToken() != null) throw ProtocolException.invalid();
        canonical(n);
        return n;
      }
    } catch (ProtocolException e) {
      throw e;
    } catch (Exception e) {
      throw ProtocolException.invalid();
    }
  }

  public static byte[] bytes(JsonNode n) {
    try {
      return MAPPER.writeValueAsBytes(n);
    } catch (Exception e) {
      throw new IllegalStateException(e);
    }
  }

  public static String text(JsonNode n, String key) {
    if (!n.path(key).isTextual()) throw ProtocolException.invalid();
    return n.get(key).textValue();
  }

  public static long positive(JsonNode n, String key) {
    JsonNode x = n.path(key);
    if (!x.isIntegralNumber() || !x.canConvertToLong() || x.longValue() < 1 || x.longValue() > MAX)
      throw ProtocolException.invalid();
    return x.longValue();
  }

  public static String uuid(JsonNode n, String key) {
    String s = text(n, key);
    if (!isUuid(s)) throw ProtocolException.invalid();
    return s;
  }

  public static boolean isUuid(String s) {
    return s != null
        && s.matches("[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}");
  }

  public static void fields(JsonNode n, Set<String> allowed) {
    if (!n.isObject()) throw ProtocolException.invalid();
    n.fieldNames()
        .forEachRemaining(
            k -> {
              if (!allowed.contains(k)
                  && !k.matches("x_[A-Za-z0-9_]+|[a-z][a-z0-9.-]*:[A-Za-z0-9_]+"))
                throw ProtocolException.invalid();
            });
  }

  public static String hash(byte[] b) {
    try {
      return HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(b));
    } catch (Exception e) {
      throw new IllegalStateException(e);
    }
  }

  public static String fingerprint(JsonNode n) {
    return hash(canonical(n).getBytes(StandardCharsets.UTF_8));
  }

  public static String canonical(JsonNode n) {
    StringBuilder b = new StringBuilder();
    write(n, b);
    return b.toString();
  }

  private static void write(JsonNode n, StringBuilder b) {
    if (n.isObject()) {
      b.append('{');
      List<String> keys = new ArrayList<>();
      n.fieldNames().forEachRemaining(keys::add);
      keys.sort(Json::compare);
      boolean first = true;
      for (String k : keys) {
        if (!first) b.append(',');
        first = false;
        quote(k, b);
        b.append(':');
        write(n.get(k), b);
      }
      b.append('}');
    } else if (n.isArray()) {
      b.append('[');
      boolean first = true;
      for (JsonNode x : n) {
        if (!first) b.append(',');
        first = false;
        write(x, b);
      }
      b.append(']');
    } else if (n.isTextual()) quote(n.textValue(), b);
    else if (n.isNumber()) {
      if (!n.isIntegralNumber()
          || !n.canConvertToLong()
          || n.longValue() < 0
          || n.longValue() > MAX) throw ProtocolException.invalid();
      b.append(n.longValue());
    } else if (n.isBoolean() || n.isNull()) b.append(n);
    else throw ProtocolException.invalid();
  }

  private static int compare(String a, String b) {
    int[] x = a.codePoints().toArray(), y = b.codePoints().toArray();
    for (int i = 0; i < Math.min(x.length, y.length); i++) {
      int c = Integer.compare(x[i], y[i]);
      if (c != 0) return c;
    }
    return Integer.compare(x.length, y.length);
  }

  private static void quote(String s, StringBuilder b) {
    b.append('"');
    for (int i = 0; i < s.length(); ) {
      int c = s.codePointAt(i);
      i += Character.charCount(c);
      if (c >= 0xd800 && c <= 0xdfff) throw ProtocolException.invalid();
      if (c == '"') b.append("\\\"");
      else if (c == '\\') b.append("\\\\");
      else if (c < 32) b.append(String.format(Locale.ROOT, "\\u%04x", c));
      else b.appendCodePoint(c);
    }
    b.append('"');
  }
}
