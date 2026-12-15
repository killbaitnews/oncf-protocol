package org.oncf;

import com.fasterxml.jackson.databind.node.ObjectNode;
import java.util.function.Function;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Component;
import org.springframework.transaction.support.TransactionTemplate;

/** Database row lock serializes all state transitions, including multiple JVMs on a shared DB. */
@Component
public class Store {
  private final JdbcTemplate db;
  private final TransactionTemplate tx;

  public Store(JdbcTemplate db, org.springframework.transaction.PlatformTransactionManager tm) {
    this.db = db;
    tx = new TransactionTemplate(tm);
  }

  public <T> T transaction(Function<ObjectNode, T> action) {
    return tx.execute(
        status -> {
          String raw =
              db.queryForObject(
                  "SELECT document FROM oncf_state WHERE id=1 FOR UPDATE", String.class);
          ObjectNode state =
              (ObjectNode) Json.parse(raw.getBytes(java.nio.charset.StandardCharsets.UTF_8));
          T result = action.apply(state);
          db.update("UPDATE oncf_state SET document=? WHERE id=1", state.toString());
          return result;
        });
  }

  public static ObjectNode section(ObjectNode s, String name) {
    if (!s.has(name)) s.set(name, Json.object());
    return (ObjectNode) s.get(name);
  }

  public static ObjectNode entry(ObjectNode s, String section, String key) {
    ObjectNode map = section(s, section);
    if (!map.has(key)) map.set(key, Json.object());
    return (ObjectNode) map.get(key);
  }
}
