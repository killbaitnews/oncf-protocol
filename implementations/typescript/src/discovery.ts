/** Discovery cache and durable key continuity and revocation. */
import { Config } from "./config.js";
import { Identity, b64decode } from "./crypto.js";
import {
  Clock,
  JsonObject,
  ProtocolError,
  VERSION,
  contacts,
  copy,
  domain,
  httpsUrl,
  object,
  objectValue,
  parseJson,
  text,
  timestamp,
} from "./protocol.js";
import { Store } from "./state.js";
import { Transport } from "./transport.js";

export function endpoint(document: JsonObject, name: string): string {
  const value = text(objectValue(document.endpoints), name);
  httpsUrl(value, true);
  return value;
}
export function validateDiscovery(
  document: JsonObject,
  origin: string,
  capabilities: Record<string, boolean>,
): void {
  if (
    document.protocol !== "ONCF" ||
    document.domain !== origin ||
    !Array.isArray(document.protocol_versions) ||
    !document.protocol_versions.length ||
    !document.protocol_versions.every((item) => typeof item === "string") ||
    typeof document.supports_automatic_federation !== "boolean" ||
    !Array.isArray(document.public_keys) ||
    !document.public_keys.length
  )
    throw new ProtocolError();
  timestamp(text(document, "updated_at"));
  contacts(document.contact_emails ?? []);
  const caps = objectValue(document.capabilities);
  if (
    Object.keys(capabilities).some((name) => typeof caps[name] !== "boolean") ||
    !caps.supports_new_comments ||
    !caps.supports_deletions
  )
    throw new ProtocolError();
  const ids = new Set<string>();
  for (const item of document.public_keys) {
    const key = objectValue(item),
      id = text(key, "key_id");
    if (
      !id ||
      ids.has(id) ||
      key.algorithm !== "Ed25519" ||
      !["active", "rotating", "revoked"].includes(text(key, "status"))
    )
      throw new ProtocolError();
    ids.add(id);
    b64decode(text(key, "public_key"), 32);
    timestamp(text(key, "created_at"));
  }
  for (const name of [
    "federation",
    "health",
    "updates",
    "deletions",
    "skips",
    "control",
    "batch",
    ...(document.supports_automatic_federation ? ["federation_requests"] : []),
  ])
    endpoint(document, name);
}
export class Discovery {
  constructor(
    private config: Config,
    public store: Store,
    private identity: Identity,
    private clock: Clock,
    private transport: Transport,
  ) {}
  local(): JsonObject {
    const paths = {
      federation: "comments",
      health: "health",
      updates: "updates",
      deletions: "deletions",
      skips: "skips",
      control: "control",
      batch: "batch",
      federation_requests: "federation-requests",
    };
    const endpoints = object();
    for (const [name, path] of Object.entries(paths))
      endpoints[name] = `https://${this.config.domain}/oncf/v1/${path}`;
    const document: JsonObject = {
      protocol: "ONCF",
      protocol_versions: [VERSION],
      domain: this.config.domain,
      updated_at: this.clock.timestamp(),
      supports_automatic_federation: this.config.automaticFederation,
      endpoints,
      public_keys: [
        {
          key_id: this.config.keyId,
          algorithm: "Ed25519",
          public_key: this.identity.public,
          status: "active",
          created_at: this.identity.createdAt,
        },
        ...copy(this.config.additionalKeys),
      ],
      capabilities: { ...this.config.capabilities },
      contact_emails: this.config.contactEmails.slice(),
    };
    validateDiscovery(document, this.config.domain, this.config.capabilities);
    return document;
  }
  async remote(origin: string, refresh = false): Promise<JsonObject> {
    domain(origin);
    const cached = this.store.transaction((state) =>
      copy(state.discovery_cache[origin]),
    );
    if (!refresh && cached && cached.fetched_at + 900 > this.clock.now())
      return cached.document;
    const response = await this.transport.exchange(
      "GET",
      `https://${origin}/.well-known/oncf.json`,
      { Accept: "application/json" },
    );
    if (
      response.status !== 200 ||
      !/^application\/json(?:\s*;|$)/i.test(response.header("Content-Type")) ||
      response.hasHeader("Content-Encoding")
    )
      throw new ProtocolError(503, "service_unavailable");
    const document = objectValue(parseJson(response.body));
    validateDiscovery(document, origin, this.config.capabilities);
    this.store.transaction((state) => {
      const known = (state.known_keys[origin] ??= Object.create(null) as Record<
        string,
        string
      >);
      const revoked = (state.revoked_keys[origin] ??= Object.create(
        null,
      ) as Record<string, boolean>);
      for (const item of document.public_keys as JsonObject[]) {
        const id = text(item, "key_id"),
          material = text(item, "public_key");
        if (known[id] && known[id] !== material)
          throw new ProtocolError(401, "invalid_signature");
        known[id] = material;
        if (item.status === "revoked") revoked[id] = true;
      }
      state.discovery_cache[origin] = {
        fetched_at: this.clock.now(),
        document,
      };
    });
    return document;
  }
  async key(origin: string, id: string): Promise<string> {
    const find = (document: JsonObject): JsonObject | undefined =>
      (document.public_keys as JsonObject[]).find((key) => key.key_id === id);
    let key = find(await this.remote(origin));
    if (!key) key = find(await this.remote(origin, true));
    if (
      !key ||
      key.status === "revoked" ||
      this.store.transaction((state) => !!state.revoked_keys[origin]?.[id])
    )
      throw new ProtocolError(401, "invalid_signature");
    return text(key, "public_key");
  }
}
