/** Bounded HTTPS with validated DNS addresses pinned to the TLS connection. */
import { lookup } from "node:dns/promises";
import { request as httpsRequest } from "node:https";
import { BODY_LIMIT, ProtocolError, httpsUrl } from "./protocol.js";
import { publicAddress } from "./network.js";

export type Headers = Record<string, string> | [string, string][];
export class Message {
  constructor(
    public headers: Headers,
    public body: Buffer,
  ) {}
  hasHeader(name: string): boolean {
    return this.pairs().some(
      ([key]) => key.toLowerCase() === name.toLowerCase(),
    );
  }
  header(name: string): string {
    const values = this.pairs().filter(
      ([key]) => key.toLowerCase() === name.toLowerCase(),
    );
    if (values.length !== 1) throw new ProtocolError(401, "invalid_signature");
    return values[0][1];
  }
  private pairs(): [string, string][] {
    return Array.isArray(this.headers)
      ? this.headers
      : Object.entries(this.headers);
  }
}
export class Request extends Message {
  constructor(
    public method: string,
    public target: string,
    headers: Headers,
    body: Buffer,
    public source = "127.0.0.1",
  ) {
    super(headers, body);
  }
  get path(): string {
    return this.target.split("?")[0];
  }
}
export class Response extends Message {
  constructor(
    public status: number,
    headers: Headers,
    body: Buffer,
  ) {
    super(headers, body);
  }
}
export interface Transport {
  exchange(
    method: string,
    url: string,
    headers: Record<string, string>,
    body?: Buffer,
  ): Promise<Response>;
}
export class PublicHttpsTransport implements Transport {
  async exchange(
    method: string,
    address: string,
    headers: Record<string, string>,
    body?: Buffer,
  ): Promise<Response> {
    httpsUrl(address, true);
    const url = new URL(address);
    const records = await Promise.race([
      lookup(url.hostname.replace(/^\[|\]$/g, ""), {
        all: true,
        verbatim: true,
      }),
      new Promise<never>((_, reject) => {
        const timer = setTimeout(
          () => reject(new ProtocolError(503, "service_unavailable")),
          10000,
        );
        timer.unref();
      }),
    ]);
    if (
      !records.length ||
      records.some((record) => !publicAddress(record.address))
    )
      throw new ProtocolError(503, "service_unavailable");
    const selected = records[0];
    return new Promise((resolve, reject) => {
      const fail = (): void =>
        reject(new ProtocolError(503, "service_unavailable"));
      const req = httpsRequest(
        url,
        {
          method,
          headers: {
            ...headers,
            ...(body ? { "Content-Length": String(body.length) } : {}),
          },
          agent: false,
          lookup: (_host, options, callback) => {
            if (options.all) callback(null, [selected]);
            else callback(null, selected.address, selected.family);
          },
        },
        (response) => {
          let length = 0;
          const chunks: Buffer[] = [];
          response.on("data", (chunk: Buffer) => {
            length += chunk.length;
            if (length > BODY_LIMIT) {
              response.destroy();
              req.destroy();
              fail();
            } else chunks.push(chunk);
          });
          response.on("error", fail);
          response.on("end", () => {
            const pairs: [string, string][] = [];
            for (let i = 0; i < response.rawHeaders.length; i += 2)
              pairs.push([response.rawHeaders[i], response.rawHeaders[i + 1]]);
            resolve(
              new Response(
                response.statusCode ?? 503,
                pairs,
                Buffer.concat(chunks),
              ),
            );
          });
        },
      );
      const timer = setTimeout(
        () => req.destroy(new Error("HTTPS request timed out.")),
        20000,
      );
      timer.unref();
      req.on("close", () => clearTimeout(timer));
      req.on("error", fail);
      req.end(body);
    });
  }
}
