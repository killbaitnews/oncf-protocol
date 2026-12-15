/** Ed25519 keys and exact request/response signature inputs. */
import {
  KeyObject,
  createPrivateKey,
  createPublicKey,
  generateKeyPairSync,
  sign as nodeSign,
  verify as nodeVerify,
} from "node:crypto";
import { Clock, ProtocolError, timestamp } from "./protocol.js";
import { Config } from "./config.js";
import { Store } from "./state.js";

export const b64encode = (value: Buffer): string => value.toString("base64url");
export function b64decode(value: string, length?: number): Buffer {
  if (!/^[A-Za-z0-9_-]+$/.test(value))
    throw new ProtocolError(401, "invalid_signature");
  const raw = Buffer.from(value, "base64url");
  if (
    raw.toString("base64url") !== value ||
    (length !== undefined && raw.length !== length)
  )
    throw new ProtocolError(401, "invalid_signature");
  return raw;
}
export function publicBytes(key: KeyObject): Buffer {
  const der = (key.type === "private" ? createPublicKey(key) : key).export({
    type: "spki",
    format: "der",
  });
  return der.subarray(-32);
}
export function loadSecret(encoded: string): KeyObject {
  const raw = b64decode(encoded);
  const key = createPrivateKey({
    key:
      raw.length === 32 || raw.length === 64
        ? Buffer.concat([
            Buffer.from("302e020100300506032b657004220420", "hex"),
            raw.subarray(0, 32),
          ])
        : raw,
    format: "der",
    type: "pkcs8",
  });
  if (
    key.asymmetricKeyType !== "ed25519" ||
    (raw.length === 64 && !publicBytes(key).equals(raw.subarray(32)))
  )
    throw new Error("ONCF_SECRET_KEY must contain a consistent Ed25519 key.");
  return key;
}
export const sign = (value: string, secret: KeyObject): string =>
  b64encode(nodeSign(null, Buffer.from(value), secret));
export function verify(
  value: string,
  signature: string,
  publicKey: string,
): boolean {
  try {
    const key = createPublicKey({
      key: Buffer.concat([
        Buffer.from("302a300506032b6570032100", "hex"),
        b64decode(publicKey, 32),
      ]),
      type: "spki",
      format: "der",
    });
    return nodeVerify(null, Buffer.from(value), key, b64decode(signature, 64));
  } catch {
    return false;
  }
}
export const requestInput = (
  version: string,
  method: string,
  path: string,
  sender: string,
  receiver: string,
  key: string,
  time: string,
  nonce: string,
  digest: string,
  id: string,
): string =>
  [
    "ONCF-SIGNATURE-V1",
    version,
    method.toUpperCase(),
    path,
    sender,
    receiver,
    key,
    time,
    nonce,
    digest,
    id,
  ].join("\n");
export const responseInput = (
  version: string,
  status: number,
  method: string,
  path: string,
  sender: string,
  receiver: string,
  key: string,
  time: string,
  id: string,
  digest: string,
): string =>
  [
    "ONCF-RESPONSE-V1",
    version,
    String(status),
    method.toUpperCase(),
    path,
    sender,
    receiver,
    key,
    time,
    id,
    digest,
  ].join("\n");
export function fresh(value: string, clock: Clock): void {
  let time: number;
  try {
    time = timestamp(value, true)[0];
  } catch {
    throw new ProtocolError(401, "invalid_signature");
  }
  if (time < clock.now() - 300 || time > clock.now() + 60)
    throw new ProtocolError(401, "invalid_signature");
}

export class Identity {
  readonly secret: KeyObject;
  readonly public: string;
  readonly createdAt: string;
  constructor(config: Config, store: Store, clock: Clock) {
    config.validate();
    const result = store.transaction((state) => {
      const identity = state.identity;
      if (identity.domain && identity.domain !== config.domain)
        throw new Error(
          "An existing database cannot be reused for a different domain.",
        );
      identity.domain = config.domain;
      if (config.secretKey) {
        const key = loadSecret(config.secretKey),
          publicKey = b64encode(publicBytes(key));
        if (publicKey !== config.publicKey)
          throw new Error(
            "ONCF_SECRET_KEY and ONCF_PUBLIC_KEY must be a matching key pair.",
          );
        return { key, publicKey, createdAt: clock.timestamp() };
      }
      if (!identity.secret) {
        const { privateKey } = generateKeyPairSync("ed25519");
        identity.secret = b64encode(
          privateKey.export({ type: "pkcs8", format: "der" }),
        );
        identity.public = b64encode(publicBytes(privateKey));
        identity.created_at = clock.timestamp();
      }
      return {
        key: loadSecret(identity.secret),
        publicKey: identity.public!,
        createdAt: identity.created_at!,
      };
    });
    this.secret = result.key;
    this.public = result.publicKey;
    this.createdAt = result.createdAt;
  }
}
