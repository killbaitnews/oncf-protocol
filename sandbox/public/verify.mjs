const encoder = new TextEncoder();
const uuidV4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const domainPattern = /^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/;
const timestampPattern = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;

function requireValue(condition, message) {
  if (!condition) throw new Error(message);
}

function signedHeaders(source) {
  requireValue(source && typeof source === "object" && !Array.isArray(source),
    "Provide the captured headers as a JSON object.");
  const headers = new Map();
  for (const [name, value] of Object.entries(source)) {
    const key = name.toLowerCase();
    if (!key.startsWith("oncf-")) continue;
    requireValue(!headers.has(key), `Duplicate header: ${name}.`);
    requireValue(typeof value === "string" && value.length && value === value.trim() && !/[\r\n]/.test(value),
      `Invalid value in ${name}.`);
    headers.set(key, value);
  }
  return (name) => {
    const value = headers.get(name.toLowerCase());
    requireValue(value !== undefined, `Missing ${name}.`);
    return value;
  };
}

function base64url(value, label) {
  requireValue(typeof value === "string" && /^[A-Za-z0-9_-]+$/.test(value) && value.length % 4 !== 1,
    `${label} must use unpadded Base64URL.`);
  const binary = atob(value.replaceAll("-", "+").replaceAll("_", "/"));
  const canonical = btoa(binary).replaceAll("+", "-").replaceAll("/", "_").replace(/=+$/, "");
  requireValue(canonical === value, `${label} must use canonical Base64URL.`);
  return Uint8Array.from(binary, (char) => char.charCodeAt(0));
}

function checkTimestamp(value, now) {
  const time = Date.parse(value);
  requireValue(timestampPattern.test(value) && Number.isFinite(time)
    && new Date(time).toISOString().replace(".000Z", "Z") === value,
    "ONCF-Timestamp must be a valid UTC timestamp with whole seconds.");
  requireValue(time >= now - 300_000 && time <= now + 60_000,
    "ONCF-Timestamp falls outside the allowed window.");
}

async function verifyMessage(message, keys, context, now, isResponse) {
  const header = signedHeaders(message.headers);
  const domain = header("ONCF-Domain");
  const keyId = header("ONCF-Key-Id");
  const requestId = header("ONCF-Request-Id");
  const timestamp = header("ONCF-Timestamp");
  const hash = header("ONCF-Content-Hash");
  const signature = base64url(header("ONCF-Signature"), "ONCF-Signature");
  requireValue(domainPattern.test(domain), "ONCF-Domain must be a lowercase domain.");
  requireValue(uuidV4.test(requestId), "ONCF-Request-Id must be a lowercase UUID v4.");
  requireValue(signature.length === 64, "An Ed25519 signature must be 64 bytes.");
  checkTimestamp(timestamp, now);
  requireValue(typeof message.body_utf8 === "string", "Provide the exact HTTP body in body_utf8.");
  const body = JSON.parse(message.body_utf8);
  const version = body?.protocol_version;
  requireValue(typeof version === "string" && /^[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9.-]+)?$/.test(version),
    "The body must contain a protocol_version.");
  const { method, path, receiver } = context;
  if (isResponse) {
    requireValue(domain === receiver, "The response domain differs from the intended receiver.");
    requireValue(requestId === context.requestId, "The response request ID differs from the request.");
    requireValue(Number.isInteger(message.http_status) && message.http_status >= 100 && message.http_status <= 599,
      "Provide a three-digit HTTP status in http_status.");
  }

  const keyRecords = keys.filter((key) => key?.domain === domain && key.key_id === keyId && key.algorithm === "Ed25519");
  requireValue(keyRecords.length === 1, `Provide one trusted Ed25519 public key for ${domain} / ${keyId}.`);
  const publicKey = base64url(keyRecords[0].public_key, "Public key");
  requireValue(publicKey.length === 32, "An Ed25519 public key must be 32 bytes.");
  const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", encoder.encode(message.body_utf8)));
  const bodyHash = Array.from(digest, (byte) => byte.toString(16).padStart(2, "0")).join("");
  const fields = isResponse
    ? ["ONCF-RESPONSE-V1", version, message.http_status, method, path, domain, context.sender, keyId, timestamp, requestId, hash]
    : ["ONCF-SIGNATURE-V1", version, method, path, domain, receiver, keyId, timestamp, header("ONCF-Nonce"), hash, requestId];
  if (!isResponse) {
    requireValue(base64url(header("ONCF-Nonce"), "ONCF-Nonce").length >= 16,
      "ONCF-Nonce must decode to at least 16 bytes.");
  }
  requireValue(/^[0-9a-f]{64}$/.test(hash), "ONCF-Content-Hash must be lowercase SHA-256 hex.");

  const canonical = fields.join("\n");
  if (bodyHash !== hash) {
    return { valid: false, error: "The body hash differs from ONCF-Content-Hash.", bodyHash, canonical };
  }
  const key = await crypto.subtle.importKey("raw", publicKey, "Ed25519", false, ["verify"]);
  const valid = await crypto.subtle.verify("Ed25519", key, signature, encoder.encode(canonical));
  return { valid, error: valid ? "" : "The Ed25519 signature does not match.", bodyHash, canonical, domain, requestId };
}

export async function verifyExchange(exchange, now = Date.now()) {
  requireValue(globalThis.crypto?.subtle, "Web Crypto requires HTTPS or localhost.");
  const { keys, request, response } = exchange ?? {};
  requireValue(Array.isArray(keys) && request && typeof request === "object",
    "Provide keys and a request in the exchange.");
  requireValue(Number.isFinite(now), "Provide a valid verification time.");
  const { method, path, receiver_domain: receiver } = request;
  requireValue(method === "POST", "ONCF federation requests use POST.");
  requireValue(typeof path === "string" && /^\/(?:[A-Za-z0-9._~!$&'()*+,;=:@/-]|%[0-9a-fA-F]{2})*$/.test(path),
    "Provide the exact percent-encoded request path without a query or fragment.");
  requireValue(typeof receiver === "string" && domainPattern.test(receiver),
    "Provide the receiver's discovery domain in receiver_domain.");
  const context = { method, path, receiver };
  const check = (message, isResponse) =>
    verifyMessage(message, keys, context, now, isResponse).catch((error) => ({ valid: false, error: error.message }));
  const requestResult = await check(request, false);
  if (response == null) return { request: requestResult };
  if (!requestResult.valid) {
    return { request: requestResult, response: { valid: false, error: "Verify the request first to correlate the response." } };
  }
  context.sender = requestResult.domain;
  context.requestId = requestResult.requestId;
  return { request: requestResult, response: await check(response, true) };
}
