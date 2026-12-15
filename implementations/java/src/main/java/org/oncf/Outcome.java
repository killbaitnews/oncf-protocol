package org.oncf;

import com.fasterxml.jackson.databind.node.ObjectNode;

public record Outcome(int http, ObjectNode body) {
  public static Outcome of(int http, String status, String code, String id) {
    ObjectNode b =
        Json.object()
            .put("protocol_version", OncfProperties.VERSION)
            .put("status", status)
            .put("code", code);
    if (Json.isUuid(id)) b.put("operation_id", id);
    return new Outcome(http, b);
  }

  public static Outcome error(int http, String code, String id) {
    return of(http, "rejected", code, id);
  }

  public boolean terminal() {
    return http != 202 && http < 500 && http != 429;
  }

  public ObjectNode record() {
    ObjectNode technical = Json.object();
    for (String field :
        java.util.List.of(
            "protocol_version",
            "status",
            "code",
            "operation_id",
            "request_operation_id",
            "requesting_domain",
            "responding_domain",
            "request_state",
            "expires_at",
            "approved_at",
            "decided_at",
            "agreement_id",
            "relationship_id",
            "retry_after")) if (body.has(field)) technical.set(field, body.get(field).deepCopy());
    if (body.path("details").path("expected_sequence").isIntegralNumber())
      technical
          .putObject("details")
          .set("expected_sequence", body.path("details").get("expected_sequence"));
    return Json.object().put("http", http).set("body", technical);
  }

  public static Outcome from(com.fasterxml.jackson.databind.JsonNode n) {
    return new Outcome(n.path("http").asInt(), (ObjectNode) n.path("body").deepCopy());
  }
}
