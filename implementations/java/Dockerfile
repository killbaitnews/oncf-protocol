FROM maven:3.9.9-eclipse-temurin-21 AS build
WORKDIR /build/implementations/java
COPY implementations/java/pom.xml .
COPY implementations/java/src ./src
COPY TEST_VECTORS.json FEDERATION_SCENARIOS.json /build/
RUN mvn -B verify

FROM eclipse-temurin:21-jre
WORKDIR /app
RUN mkdir -p /app/data && chown -R 10001:10001 /app
COPY --from=build --chown=10001:10001 /build/implementations/java/target/oncf-server-1.0.0-draft.3.jar /app/oncf.jar
USER 10001:10001
EXPOSE 8080
VOLUME ["/app/data"]
ENTRYPOINT ["java","-jar","/app/oncf.jar"]
