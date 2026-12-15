/** Explicit environment configuration; peer consent is recorded separately. */
import { resolve } from "node:path";
import {
  JsonObject,
  contacts,
  domain,
  objectValue,
  parseJson,
} from "./protocol.js";
import { validateCidr } from "./network.js";

export function defaultCapabilities(): Record<string, boolean> {
  return Object.fromEntries(
    [
      "supports_new_comments",
      "supports_deletions",
      "supports_edits",
      "supports_vote_updates",
      "supports_images",
      "supports_videos",
      "supports_links",
      "links_to_original_comment",
      "links_to_original_website",
      "links_to_original_author_profile",
    ].map((name) => [name, name !== "links_to_original_author_profile"]),
  );
}
export class Config {
  domain = "localhost.example";
  database = resolve("data/oncf.sqlite");
  keyId = "ed25519-1";
  secretKey = "";
  publicKey = "";
  adminToken = "";
  automaticFederation = true;
  requestsPerMinute = 600;
  contactEmails: string[] = [];
  languages: string[] = ["und"];
  trustedProxies: string[] = [];
  additionalKeys: JsonObject[] = [];
  capabilities = defaultCapabilities();
  validate(): void {
    domain(this.domain);
    contacts(this.contactEmails);
    const defaults = defaultCapabilities();
    if (
      Object.keys(this.capabilities).length !== Object.keys(defaults).length ||
      Object.entries(this.capabilities).some(
        ([name, value]) => !(name in defaults) || typeof value !== "boolean",
      ) ||
      !this.capabilities.supports_new_comments ||
      !this.capabilities.supports_deletions
    )
      throw new Error(
        "Every standard capability must be boolean and mandatory capabilities must remain enabled.",
      );
    if (
      !Number.isSafeInteger(this.requestsPerMinute) ||
      this.requestsPerMinute < 0
    )
      throw new Error(
        "ONCF_REQUESTS_PER_MINUTE must be a nonnegative safe integer.",
      );
    if (
      !this.keyId ||
      /[^\x20-\x7e]|,/.test(this.keyId) ||
      this.keyId.trim() !== this.keyId
    )
      throw new Error(
        "ONCF_KEY_ID must be a nonempty, header-safe identifier.",
      );
    if (!this.languages.every((item) => typeof item === "string"))
      throw new Error("ONCF_LANGUAGES must contain strings.");
    for (const range of this.trustedProxies) validateCidr(range);
  }
  static environment(env: NodeJS.ProcessEnv = process.env): Config {
    const config = new Config();
    const strings = {
      ONCF_DOMAIN: "domain",
      ONCF_DATABASE: "database",
      ONCF_KEY_ID: "keyId",
      ONCF_SECRET_KEY: "secretKey",
      ONCF_PUBLIC_KEY: "publicKey",
      ONCF_ADMIN_TOKEN: "adminToken",
    } as const;
    for (const [name, key] of Object.entries(strings))
      if (env[name] !== undefined) config[key] = env[name]!;
    if (env.ONCF_AUTOMATIC_FEDERATION !== undefined) {
      const value = env.ONCF_AUTOMATIC_FEDERATION.toLowerCase();
      if (!["true", "false", "1", "0"].includes(value))
        throw new Error("ONCF_AUTOMATIC_FEDERATION must be true or false.");
      config.automaticFederation = value === "true" || value === "1";
    }
    if (env.ONCF_REQUESTS_PER_MINUTE !== undefined)
      config.requestsPerMinute = Number(env.ONCF_REQUESTS_PER_MINUTE);
    for (const [name, key] of Object.entries({
      ONCF_CONTACT_EMAILS: "contactEmails",
      ONCF_LANGUAGES: "languages",
      ONCF_TRUSTED_PROXIES: "trustedProxies",
    } as const)) {
      if (env[name] !== undefined) {
        const value = parseJson(env[name]!);
        if (
          !Array.isArray(value) ||
          !value.every((item) => typeof item === "string")
        )
          throw new Error(`${name} must be a JSON string array.`);
        config[key] = value as string[];
      }
    }
    if (env.ONCF_ADDITIONAL_KEYS !== undefined) {
      const value = parseJson(env.ONCF_ADDITIONAL_KEYS);
      if (!Array.isArray(value))
        throw new Error("ONCF_ADDITIONAL_KEYS must be a JSON array.");
      config.additionalKeys = value.map(objectValue);
    }
    if (env.ONCF_CAPABILITIES !== undefined)
      Object.assign(
        config.capabilities,
        objectValue(parseJson(env.ONCF_CAPABILITIES)),
      );
    config.validate();
    return config;
  }
}
