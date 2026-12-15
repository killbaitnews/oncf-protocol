package org.oncf;

import java.nio.charset.StandardCharsets;
import java.security.*;
import java.security.spec.*;
import java.util.*;

public final class Crypto {
  private Crypto() {}

  public static final Base64.Encoder B64 = Base64.getUrlEncoder().withoutPadding();

  public static byte[] decode(String s) {
    if (s == null || !s.matches("[A-Za-z0-9_-]+"))
      throw new ProtocolException(401, "invalid_signature");
    try {
      return Base64.getUrlDecoder().decode(s);
    } catch (Exception e) {
      throw new ProtocolException(401, "invalid_signature");
    }
  }

  public static PublicKey publicKey(String raw) {
    try {
      byte[] k = decode(raw);
      if (k.length != 32) throw new IllegalArgumentException();
      byte[] prefix = HexFormat.of().parseHex("302a300506032b6570032100");
      byte[] der = Arrays.copyOf(prefix, 44);
      System.arraycopy(k, 0, der, 12, 32);
      return KeyFactory.getInstance("Ed25519").generatePublic(new X509EncodedKeySpec(der));
    } catch (Exception e) {
      throw new ProtocolException(401, "invalid_signature");
    }
  }

  public static String rawPublic(PublicKey key) {
    byte[] der = key.getEncoded();
    return B64.encodeToString(Arrays.copyOfRange(der, der.length - 32, der.length));
  }

  public static PrivateKey privateKey(String pkcs8) {
    try {
      return KeyFactory.getInstance("Ed25519")
          .generatePrivate(new PKCS8EncodedKeySpec(decode(pkcs8)));
    } catch (Exception e) {
      throw new IllegalArgumentException(
          "ONCF_PRIVATE_KEY must be an unpadded Base64URL PKCS#8 Ed25519 key", e);
    }
  }

  public static String sign(PrivateKey key, String canonical) {
    try {
      Signature s = Signature.getInstance("Ed25519");
      s.initSign(key);
      s.update(canonical.getBytes(StandardCharsets.UTF_8));
      return B64.encodeToString(s.sign());
    } catch (Exception e) {
      throw new IllegalStateException(e);
    }
  }

  public static boolean verify(PublicKey key, String canonical, String signature) {
    try {
      Signature s = Signature.getInstance("Ed25519");
      s.initVerify(key);
      s.update(canonical.getBytes(StandardCharsets.UTF_8));
      return s.verify(decode(signature));
    } catch (Exception e) {
      return false;
    }
  }

  public static String request(
      String version,
      String method,
      String path,
      String sender,
      String receiver,
      String key,
      String timestamp,
      String nonce,
      String hash,
      String requestId) {
    return String.join(
        "\n",
        "ONCF-SIGNATURE-V1",
        version,
        method,
        path,
        sender,
        receiver,
        key,
        timestamp,
        nonce,
        hash,
        requestId);
  }

  public static String response(
      String version,
      int status,
      String method,
      String path,
      String responder,
      String requester,
      String key,
      String timestamp,
      String requestId,
      String hash) {
    return String.join(
        "\n",
        "ONCF-RESPONSE-V1",
        version,
        Integer.toString(status),
        method,
        path,
        responder,
        requester,
        key,
        timestamp,
        requestId,
        hash);
  }
}
