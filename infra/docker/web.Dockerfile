# The web app and the HTTPS entrance. Build context: the repository root.
FROM node:22 AS build
WORKDIR /src/web
COPY web/package.json web/package-lock.json ./
COPY web/apps/portal/package.json apps/portal/
RUN npm ci
COPY web .
RUN npm run build

FROM caddy:2
COPY infra/docker/Caddyfile /etc/caddy/Caddyfile
COPY --from=build /src/web/apps/portal/dist /srv
