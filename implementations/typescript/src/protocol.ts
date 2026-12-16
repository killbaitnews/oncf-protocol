/** Strict JSON, Unicode-scalar canonicalization, and protocol validation. */
import { createHash, randomUUID } from "node:crypto";
import { domainToASCII } from "node:url";

export const VERSION = "1.0.0-draft.3";
export const MAX_INTEGER = Number.MAX_SAFE_INTEGER;
export const BODY_LIMIT = 1_048_576;
export type Json = null | boolean | number | string | Json[] | JsonObject;
export interface JsonObject {
  [key: string]: Json;
}
export const LINKS = [
  "links_to_original_comment",
  "links_to_original_website",
  "links_to_original_author_profile",
] as const;
export const own = (value: object, key: PropertyKey): boolean =>
  Object.hasOwn(value, key);
export const object = (): JsonObject => Object.create(null) as JsonObject;
export const copy = <T>(value: T): T => structuredClone(value);
export const newUuid = (): string => randomUUID();

export class ProtocolError extends Error {
  constructor(
    public http = 400,
    public code = "invalid_request",
    public retryAfter?: number,
  ) {
    super(code);
  }
}

export class Clock {
  now(): number {
    return Math.floor(Date.now() / 1000);
  }
  timestamp(value = this.now()): string {
    return new Date(value * 1000).toISOString().replace(".000Z", "Z");
  }
}

function validateJson(value: unknown, depth = 0): asserts value is Json {
  if (depth > 96) throw new ProtocolError();
  if (typeof value === "string") {
    for (const char of value) {
      const point = char.codePointAt(0)!;
      if (point >= 0xd800 && point <= 0xdfff) throw new ProtocolError();
    }
  } else if (typeof value === "number") {
    if (!Number.isSafeInteger(value) || value < 0) throw new ProtocolError();
  } else if (Array.isArray(value)) {
    for (const item of value) validateJson(item, depth + 1);
  } else if (
    value !== null &&
    typeof value === "object" &&
    (Object.getPrototypeOf(value) === null ||
      Object.getPrototypeOf(value) === Object.prototype)
  ) {
    for (const [key, child] of Object.entries(value)) {
      validateJson(key, depth + 1);
      validateJson(child, depth + 1);
    }
  } else if (value !== null && typeof value !== "boolean")
    throw new ProtocolError();
}

/** JSON.parse alone cannot detect duplicate member names or distinguish fractional numeric tokens. */
export function parseJson(raw: Buffer | string, depthLimit = 96): Json {
  let input: string;
  try {
    input =
      typeof raw === "string"
        ? raw
        : new TextDecoder("utf-8", { fatal: true, ignoreBOM: true }).decode(
            raw,
          );
  } catch {
    throw new ProtocolError();
  }
  let offset = 0;
  const space = () => {
    while (/[ \t\r\n]/.test(input[offset] ?? "\0")) offset++;
  };
  const string = (): string => {
    const start = offset;
    if (input[offset++] !== '"') throw new ProtocolError();
    while (offset < input.length) {
      const char = input[offset++];
      if (char === "\\") offset++;
      else if (char === '"') {
        try {
          const result: unknown = JSON.parse(input.slice(start, offset));
          validateJson(result);
          return result as string;
        } catch {
          throw new ProtocolError();
        }
      }
    }
    throw new ProtocolError();
  };
  const value = (depth: number): Json => {
    if (depth > depthLimit) throw new ProtocolError();
    space();
    const char = input[offset];
    if (char === "{" || char === "[") {
      const map = char === "{";
      const result = map ? object() : ([] as Json[]);
      const end = map ? "}" : "]";
      offset++;
      space();
      if (input[offset] === end) {
        offset++;
        return result;
      }
      while (true) {
        if (map) {
          space();
          const key = string();
          if (own(result, key)) throw new ProtocolError();
          space();
          if (input[offset++] !== ":") throw new ProtocolError();
          (result as JsonObject)[key] = value(depth + 1);
        } else (result as Json[]).push(value(depth + 1));
        space();
        const separator = input[offset++];
        if (separator === end) return result;
        if (separator !== ",") throw new ProtocolError();
      }
    }
    if (char === '"') return string();
    for (const [token, item] of [
      ["true", true],
      ["false", false],
      ["null", null],
    ] as const) {
      if (input.startsWith(token, offset)) {
        offset += token.length;
        return item;
      }
    }
    const match = /^-?(?:0|[1-9][0-9]*)/.exec(input.slice(offset));
    if (!match) throw new ProtocolError();
    offset += match[0].length;
    const number = Number(match[0]);
    if (
      !Number.isSafeInteger(number) ||
      number < 0 ||
      (match[0].startsWith("-") && match[0] !== "-0")
    )
      throw new ProtocolError();
    return number === 0 ? 0 : number;
  };
  const result = value(0);
  space();
  if (offset !== input.length) throw new ProtocolError();
  return result;
}

export function encodeJson(value: unknown): Buffer {
  return Buffer.from(JSON.stringify(value), "utf8");
}
export const hash = (raw: Buffer | string): string =>
  createHash("sha256").update(raw).digest("hex");
export function canonical(value: unknown): string {
  validateJson(value);
  const quote = (s: string) =>
    '"' +
    s.replace(/[\x00-\x1f"\\]/g, (c) =>
      c === '"'
        ? '\\"'
        : c === "\\"
          ? "\\\\"
          : "\\u" + c.charCodeAt(0).toString(16).padStart(4, "0"),
    ) +
    '"';
  const compare = (a: string, b: string): number => {
    const x = Array.from(a, (c) => c.codePointAt(0)!),
      y = Array.from(b, (c) => c.codePointAt(0)!);
    for (let i = 0; i < Math.min(x.length, y.length); i++)
      if (x[i] !== y[i]) return x[i] - y[i];
    return x.length - y.length;
  };
  const write = (item: Json): string => {
    if (Array.isArray(item)) return "[" + item.map(write).join(",") + "]";
    if (item !== null && typeof item === "object")
      return (
        "{" +
        Object.keys(item)
          .sort(compare)
          .map((key) => quote(key) + ":" + write(item[key]))
          .join(",") +
        "}"
      );
    if (typeof item === "string") return quote(item);
    return String(item);
  };
  return write(value);
}
export const fingerprint = (value: unknown): string => hash(canonical(value));

export function objectValue(value: unknown): JsonObject {
  if (value === null || typeof value !== "object" || Array.isArray(value))
    throw new ProtocolError();
  return value as JsonObject;
}
export function text(value: JsonObject, key: string): string {
  if (!own(value, key) || typeof value[key] !== "string")
    throw new ProtocolError();
  return value[key] as string;
}
export function positive(value: JsonObject, key: string): number {
  const item = value[key];
  if (typeof item !== "number" || !Number.isSafeInteger(item) || item < 1)
    throw new ProtocolError();
  return item;
}
export const isUuid = (value: unknown): value is string =>
  typeof value === "string" &&
  /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(
    value,
  );
export function uuidValue(value: JsonObject, key: string): string {
  if (!isUuid(value[key])) throw new ProtocolError();
  return value[key] as string;
}
export function fields(value: JsonObject, allowed: readonly string[]): void {
  for (const key of Object.keys(value))
    if (
      !allowed.includes(key) &&
      !/^(?:x_[A-Za-z0-9_]+|[a-z][a-z0-9.-]*:[A-Za-z0-9_]+)$/.test(key)
    )
      throw new ProtocolError();
}
export function domain(value: string): string {
  if (
    value.length > 253 ||
    !value.includes(".") ||
    value !== value.toLowerCase() ||
    domainToASCII(value) !== value ||
    !value
      .split(".")
      .every((p) => /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(p))
  )
    throw new ProtocolError();
  return value;
}
export function commentId(value: string, origin: string): string {
  const index = value.lastIndexOf("@");
  if (index <= 0 || value.slice(index + 1) !== origin)
    throw new ProtocolError();
  return value;
}
export function timestamp(value: string, seconds = false): [number, string] {
  const match = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d+))?Z$/.exec(
    value,
  );
  if (!match || (seconds && match[2] !== undefined)) throw new ProtocolError();
  const time = Date.parse(match[1] + "Z");
  if (
    !Number.isFinite(time) ||
    new Date(time).toISOString().slice(0, 19) !== match[1]
  )
    throw new ProtocolError();
  const fraction = match[2] ?? "";
  let end = fraction.length;
  // An unanchored /0+$/ replacement retries at each zero when a long run
  // ends in a nonzero digit. Scan the suffix once, preserving full precision.
  while (end > 0 && fraction.charCodeAt(end - 1) === 48) end--;
  return [time / 1000, fraction.slice(0, end)];
}
export function earlier(left: string, right: string): boolean {
  const [a, af] = timestamp(left),
    [b, bf] = timestamp(right),
    n = Math.max(af.length, bf.length);
  return a < b || (a === b && af.padEnd(n, "0") < bf.padEnd(n, "0"));
}
export function httpsUrl(value: string, endpoint = false): URL {
  try {
    const url = new URL(value);
    if (
      !/^https:\/\/[^/?#]+/i.test(value) ||
      url.protocol !== "https:" ||
      !url.hostname ||
      url.port === "0" ||
      url.username ||
      url.password ||
      Array.from(value).length > 2048 ||
      /[\x00-\x20\x7f\\]/.test(value) ||
      (endpoint && /[?#]/.test(value))
    )
      throw new ProtocolError();
    return url;
  } catch {
    throw new ProtocolError();
  }
}
export function newsUrl(value: string): string {
  const url = httpsUrl(value);
  const match = /^https:\/\/([^/?#]+)([^?#]*)(?:\?([^#]*))?(?:#.*)?$/i.exec(
    value,
  );
  if (!match) throw new ProtocolError();
  const tracking = new Set([
    "utm_source",
    "utm_medium",
    "utm_campaign",
    "utm_term",
    "utm_content",
    "utm_id",
    "fbclid",
    "gclid",
    "msclkid",
  ]);
  const kept = match[3]?.split("&").filter((item) => {
    try {
      return !tracking.has(
        decodeURIComponent(
          item.split("=", 1)[0].replace(/\+/g, " "),
        ).toLowerCase(),
      );
    } catch {
      return true;
    }
  });
  let authority = url.hostname.toLowerCase();
  // Preserve explicitly supplied ports, including HTTPS's default port.
  const port = /:(\d+)$/.exec(match[1]);
  if (port) authority += ":" + port[1];
  return (
    "https://" +
    authority +
    match[2] +
    (kept?.length ? "?" + kept.join("&") : "")
  );
}
export function contacts(value: unknown): asserts value is string[] {
  if (
    !Array.isArray(value) ||
    value.length > 5 ||
    value.some(
      (x) =>
        typeof x !== "string" ||
        Array.from(x).length > 254 ||
        !/^[^\s@]+@[^\s@]+$/u.test(x),
    )
  )
    throw new ProtocolError();
}
const language =
  /^(?:(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4}|[a-z]{5,8})(?:-[a-z]{4})?(?:-(?:[a-z]{2}|[0-9]{3}))?(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*(?:-[0-9a-wy-z](?:-[a-z0-9]{2,8})+)*(?:-x(?:-[a-z0-9]{1,8})+)?|x(?:-[a-z0-9]{1,8})+)$/i;
const grandfathered = new Set(
  "en-gb-oed i-ami i-bnn i-default i-enochian i-hak i-klingon i-lux i-mingo i-navajo i-pwn i-tao i-tay i-tsu sgn-be-fr sgn-be-nl sgn-ch-de art-lojban cel-gaulish no-bok no-nyn zh-guoyu zh-hakka zh-min zh-min-nan zh-xiang".split(
    " ",
  ),
);

export function validateComment(
  value: unknown,
  create: boolean,
  updateType: string,
  sender: string,
): void {
  const c = objectValue(value);
  const required = [
    "id",
    "original_domain",
    "news_url",
    "author_id",
    "author_name",
    "content",
    "published_at",
    "language",
  ];
  const mutable = [
    "content",
    "language",
    "comment_url",
    "images",
    "videos",
    "links",
  ];
  const allowed = create
    ? [
        ...required,
        "comment_url",
        "in_reply_to",
        "bot",
        "updated_at",
        "upvotes",
        "downvotes",
        "images",
        "videos",
        "links",
      ]
    : updateType === "content"
      ? ["id", ...mutable, "updated_at"]
      : ["id", "upvotes", "downvotes"];
  fields(c, allowed);
  text(c, "id");
  if (create) {
    for (const key of required) text(c, key);
    if (
      c.original_domain !== sender ||
      !text(c, "author_id") ||
      text(c, "author_id").includes("@")
    )
      throw new ProtocolError();
    commentId(text(c, "id"), sender);
  } else if (updateType === "content") {
    text(c, "updated_at");
    if (!mutable.some((key) => own(c, key))) throw new ProtocolError();
  } else if (!own(c, "upvotes") && !own(c, "downvotes"))
    throw new ProtocolError();
  for (const [key, item] of Object.entries(c)) {
    if (!allowed.includes(key)) continue;
    if (item === null && !create && key === "comment_url") continue;
    if (key === "upvotes" || key === "downvotes") {
      if (typeof item !== "number" || !Number.isSafeInteger(item) || item < 0)
        throw new ProtocolError();
    } else if (key === "bot") {
      if (typeof item !== "boolean") throw new ProtocolError();
    } else if (["images", "videos", "links"].includes(key)) media(item, key);
    else {
      if (typeof item !== "string") throw new ProtocolError();
      if (key === "content" && Array.from(item).length > 20000)
        throw new ProtocolError(413, "payload_too_large");
      if (key === "author_name" && Array.from(item).length > 200)
        throw new ProtocolError();
      if (["news_url", "comment_url"].includes(key)) httpsUrl(item);
      if (["published_at", "updated_at"].includes(key)) timestamp(item);
      if (key === "in_reply_to") commentId(item, sender);
      if (
        key === "language" &&
        !language.test(item) &&
        !grandfathered.has(item.toLowerCase())
      )
        throw new ProtocolError();
    }
  }
  if (
    create &&
    own(c, "updated_at") &&
    earlier(text(c, "updated_at"), text(c, "published_at"))
  )
    throw new ProtocolError();
}
function media(value: Json, kind: string): void {
  if (!Array.isArray(value)) throw new ProtocolError();
  if (value.length > (kind === "videos" ? 5 : 10))
    throw new ProtocolError(413, "payload_too_large");
  const allowed =
    kind === "links"
      ? ["url", "title", "description"]
      : ["url", "mime_type", "title", ...(kind === "images" ? ["alt"] : [])];
  for (const item of value) {
    const m = objectValue(item);
    fields(m, allowed);
    httpsUrl(text(m, "url"));
    if (
      kind !== "links" &&
      !/^[a-zA-Z0-9!#$&^_.+-]+\/[a-zA-Z0-9!#$&^_.+-]+$/.test(
        text(m, "mime_type"),
      )
    )
      throw new ProtocolError();
    if (
      Object.entries(m).some(
        ([key, child]) => allowed.includes(key) && typeof child !== "string",
      )
    )
      throw new ProtocolError();
  }
}

export interface ResultRecord {
  http: number;
  body: JsonObject;
}
export class Outcome {
  constructor(
    public http: number,
    public body: JsonObject,
  ) {}
  static make(
    http: number,
    status: string,
    code: string,
    id?: unknown,
  ): Outcome {
    const body: JsonObject = { protocol_version: VERSION, status, code };
    if (isUuid(id)) body.operation_id = id;
    return new Outcome(http, body);
  }
  static error(http: number, code: string, id?: unknown): Outcome {
    return Outcome.make(http, "rejected", code, id);
  }
  get terminal(): boolean {
    return this.http !== 202 && this.http !== 429 && this.http < 500;
  }
  record(): ResultRecord {
    const allowed = [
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
      "retry_after",
    ];
    const body = object();
    for (const name of allowed)
      if (own(this.body, name)) body[name] = copy(this.body[name]);
    if (
      this.body.details &&
      !Array.isArray(this.body.details) &&
      typeof this.body.details === "object" &&
      typeof this.body.details.expected_sequence === "number"
    )
      body.details = { expected_sequence: this.body.details.expected_sequence };
    return { http: this.http, body };
  }
  static from(record: ResultRecord): Outcome {
    return new Outcome(record.http, copy(record.body));
  }
}
