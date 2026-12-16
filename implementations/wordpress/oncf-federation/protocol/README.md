# Bundled ONCF protocol engine

This is an isolated adaptation of this repository's PHP implementation of
ONCF 1.0.0-draft.3. It ships inside the plugin; installation does not depend on
the other implementation folders or Composer.

Adaptations:

- The namespace is `ONCF\WordPress\Protocol` to prevent global class collisions.
- `Store` uses versioned atomic commits in the WordPress database, with retryable
  pure callbacks and separate native comment projections.
- A namespaced compatibility helper supports PHP 8.2 and 8.3.
- Worker passes are bounded and prioritize deletes.
- Verified rate limits impose persistent peer-wide cooldowns.
- Explicit recovery preserves polling deadlines and large delays remain safe integers.

The plugin suite checks the shared canonical fingerprints, signed exchanges and
all federation state scenarios, plus bidirectional communication with the original
PHP engine. Keep these tests when updating this snapshot.

The original specification and documentation attribution remain at the repository
root. Protocol author: Rafael Pastor, oncfprotocol@proton.me.
