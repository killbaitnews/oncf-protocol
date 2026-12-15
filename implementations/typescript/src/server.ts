/** Native HTTP adapter preserving raw paths and repeated headers. */
import { Server, createServer } from "node:http";
import { Application } from "./application.js";
import { BODY_LIMIT, Outcome, ProtocolError } from "./protocol.js";
import { Request } from "./transport.js";

export function createHttpServer(app: Application): Server {
  const server = createServer(
    { maxHeaderSize: 16384, requestTimeout: 30000, headersTimeout: 15000 },
    (incoming, outgoing) => {
      void (async () => {
        const chunks: Buffer[] = [];
        let size = 0;
        await new Promise<void>((resolve, reject) => {
          const data = (bytes: Buffer): void => {
            const part = bytes.subarray(0, BODY_LIMIT + 1 - size);
            chunks.push(part);
            size += part.length;
            if (size > BODY_LIMIT) {
              incoming.pause();
              incoming.removeListener("data", data);
              resolve();
            }
          };
          incoming.on("data", data);
          incoming.once("end", resolve);
          incoming.once("error", reject);
          incoming.once("aborted", () => reject(new Error("Request aborted.")));
        });
        const headers: [string, string][] = [];
        for (let i = 0; i < incoming.rawHeaders.length; i += 2)
          headers.push([incoming.rawHeaders[i], incoming.rawHeaders[i + 1]]);
        const request = new Request(
          incoming.method ?? "",
          incoming.url ?? "/",
          headers,
          Buffer.concat(chunks),
          incoming.socket.remoteAddress ?? "127.0.0.1",
        );
        let response;
        try {
          const forwarded = headers
            .filter(([key]) => key.toLowerCase() === "x-forwarded-for")
            .map(([, value]) => value)
            .join(",");
          request.source = app.source(request.source, forwarded);
          response = await app.handle(request);
        } catch (error) {
          response = app.gateway.signed(
            request,
            "unknown",
            error instanceof ProtocolError
              ? Outcome.error(error.http, error.code)
              : Outcome.error(500, "internal_error"),
          );
        }
        outgoing.writeHead(response.status, {
          ...Object.fromEntries(
            Array.isArray(response.headers)
              ? response.headers
              : Object.entries(response.headers),
          ),
          "Content-Length": String(response.body.length),
          ...(size > BODY_LIMIT ? { Connection: "close" } : {}),
        });
        outgoing.end(response.body);
      })().catch(() => {
        if (!outgoing.headersSent) outgoing.writeHead(500);
        outgoing.end();
      });
    },
  );
  server.keepAliveTimeout = 5000;
  return server;
}
