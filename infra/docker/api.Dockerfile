# The API. Build context: the repository root.
FROM eclipse-temurin:21-jdk AS build
WORKDIR /src
COPY api api
COPY backend backend
WORKDIR /src/backend
RUN sh ./gradlew --no-daemon :app:bootJar

FROM eclipse-temurin:21-jre
# Fonts for the pupils' cards, which the API draws itself; curl for the health check.
RUN apt-get update && apt-get install -y --no-install-recommends curl fontconfig fonts-noto-core fonts-dejavu-core && rm -rf /var/lib/apt/lists/*
RUN useradd --system --uid 10001 --home-dir /app taallam && mkdir -p /app /data/files && chown taallam /data/files
WORKDIR /app
COPY --from=build /src/backend/app/build/libs/taallam-api.jar app.jar
USER 10001
EXPOSE 8080
ENTRYPOINT ["java", "-Djava.awt.headless=true", "-jar", "app.jar"]
