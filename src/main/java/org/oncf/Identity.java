package org.oncf;

import java.security.*;
import org.springframework.stereotype.Component;

@Component
public class Identity {
  public final PrivateKey privateKey;
  public final PublicKey publicKey;
  public final String createdAt;

  public Identity(OncfProperties p, Store store) {
    Validation.domain(p.getDomain());
    if (!p.getPrivateKey().isEmpty()) {
      if (p.getPublicKey().isEmpty())
        throw new IllegalArgumentException("ONCF_PUBLIC_KEY is required with ONCF_PRIVATE_KEY");
      privateKey = Crypto.privateKey(p.getPrivateKey());
      publicKey = Crypto.publicKey(p.getPublicKey());
      createdAt = java.time.Instant.now().toString();
    } else {
      String[] keys =
          store.transaction(
              s -> {
                var n = Store.section(s, "identity");
                if (!n.has("private")) {
                  try {
                    KeyPair pair = KeyPairGenerator.getInstance("Ed25519").generateKeyPair();
                    n.put("private", Crypto.B64.encodeToString(pair.getPrivate().getEncoded()));
                    n.put("public", Crypto.rawPublic(pair.getPublic()));
                  } catch (Exception e) {
                    throw new IllegalStateException(e);
                  }
                }
                if (!n.has("created_at")) n.put("created_at", java.time.Instant.now().toString());
                return new String[] {
                  n.path("private").asText(),
                  n.path("public").asText(),
                  n.path("created_at").asText()
                };
              });
      privateKey = Crypto.privateKey(keys[0]);
      publicKey = Crypto.publicKey(keys[1]);
      createdAt = keys[2];
    }
    if (!Crypto.verify(publicKey, "key-check", Crypto.sign(privateKey, "key-check")))
      throw new IllegalArgumentException("Signing key pair does not match");
    if (!Boolean.TRUE.equals(p.getCapabilities().get("supports_new_comments"))
        || !Boolean.TRUE.equals(p.getCapabilities().get("supports_deletions")))
      throw new IllegalArgumentException("Core capabilities are mandatory");
    Validation.contacts(Json.MAPPER.valueToTree(p.getContactEmails()));
  }
}
