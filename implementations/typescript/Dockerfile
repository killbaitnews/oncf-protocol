FROM node:24-bookworm-slim AS build
WORKDIR /app/implementations/typescript
COPY implementations/typescript/package.json implementations/typescript/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY implementations/typescript/tsconfig.json implementations/typescript/README.md ./
COPY implementations/typescript/src ./src
COPY implementations/typescript/tests ./tests
COPY TEST_VECTORS.json FEDERATION_SCENARIOS.json /app/
RUN npm test && npm run format:check && npm prune --omit=dev --no-audit --no-fund

FROM node:24-bookworm-slim
WORKDIR /app
COPY --from=build /app/implementations/typescript/package.json ./
COPY --from=build /app/implementations/typescript/node_modules ./node_modules
COPY --from=build /app/implementations/typescript/dist/src ./dist/src
RUN mkdir -p /var/lib/oncf && chown node:node /var/lib/oncf
ENV ONCF_DATABASE=/var/lib/oncf/oncf.sqlite
USER node
VOLUME ["/var/lib/oncf"]
EXPOSE 8080
ENTRYPOINT ["node", "dist/src/cli.js"]
CMD ["serve", "--host", "0.0.0.0", "--port", "8080"]
