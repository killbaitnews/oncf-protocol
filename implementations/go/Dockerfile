FROM golang:1.26-bookworm AS build
WORKDIR /app/implementations/go
COPY implementations/go/go.mod implementations/go/go.sum ./
RUN go mod download
COPY implementations/go/oncf ./oncf
COPY implementations/go/cmd ./cmd
COPY TEST_VECTORS.json FEDERATION_SCENARIOS.json /app/
RUN go test ./... && go vet ./... \
    && CGO_ENABLED=0 go build -trimpath -o /out/oncf ./cmd/oncf

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --uid 10001 --create-home oncf \
    && mkdir -p /var/lib/oncf && chown oncf:oncf /var/lib/oncf
COPY --from=build /out/oncf /usr/local/bin/oncf
ENV ONCF_DATABASE=/var/lib/oncf/oncf.sqlite
USER 10001:10001
VOLUME ["/var/lib/oncf"]
EXPOSE 8080
ENTRYPOINT ["oncf"]
CMD ["serve", "--host", "0.0.0.0", "--port", "8080"]
