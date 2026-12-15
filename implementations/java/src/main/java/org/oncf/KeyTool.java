package org.oncf;

import java.security.*;
import java.time.*;

/**
 * Offline key generation / transition signing. Writes secret material only when explicitly invoked.
 */
public final class KeyTool {
  private KeyTool() {}

  public static void main(String[] args) throws Exception {
    if (args.length != 0 && args.length != 3)
      throw new IllegalArgumentException(
          "Usage: KeyTool [domain old_key_id new_key_id]; transition requires ONCF_PRIVATE_KEY");
    KeyPair pair = KeyPairGenerator.getInstance("Ed25519").generateKeyPair();
    String pub = Crypto.rawPublic(pair.getPublic());
    var result =
        Json.object()
            .put("private_key_pkcs8", Crypto.B64.encodeToString(pair.getPrivate().getEncoded()))
            .put("public_key", pub);
    if (args.length == 3) {
      Validation.domain(args[0]);
      String secret = System.getenv("ONCF_PRIVATE_KEY");
      if (secret == null)
        throw new IllegalArgumentException("ONCF_PRIVATE_KEY is required for a transition");
      Instant issue = Instant.now().truncatedTo(java.time.temporal.ChronoUnit.SECONDS);
      var transition =
          Json.object()
              .put("domain", args[0])
              .put("old_key_id", args[1])
              .put("new_key_id", args[2])
              .put("new_public_key", pub)
              .put("issued_at", issue.toString())
              .put("activation_at", issue.toString())
              .put("expires_at", issue.plus(Duration.ofDays(7)).toString());
      // The core specification leaves the declaration's container/serialization unspecified.
      String canonical = "ONCF-KEY-TRANSITION-V1\n" + Json.canonical(transition);
      transition.put("signature", Crypto.sign(Crypto.privateKey(secret), canonical));
      result.set("transition", transition);
      result.put("transition_canonical", canonical);
    }
    System.out.println(Json.MAPPER.writerWithDefaultPrettyPrinter().writeValueAsString(result));
  }
}
