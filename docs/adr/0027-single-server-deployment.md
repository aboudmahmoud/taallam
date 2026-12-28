# ADR-0027: Production on one server with Docker Compose

- Status: superseded by ADR-0028 (the files are under the Git tag `kotlin-backend-final`)
- Context: The architecture plans a Helm chart and Terraform, but the hosting place is not decided (Law 151/2020) and the first institutions fit on one server. There was no way to run the system in production at all.
- Decision:
  - `infra/deploy` runs everything on one Linux server with Docker Compose: Caddy (automatic HTTPS, the built web app, proxy to the API), the API, PostgreSQL 19, Gotenberg, ClamAV and a backup service. The images are built from this repository.
  - Only Caddy publishes ports. PostgreSQL and Gotenberg are on a network without a route to the internet. Gotenberg prints HTML that institutions write, so it must not be able to call out. `/actuator` is not proxied.
  - Caddy sends a content security policy without inline scripts, HSTS, and no framing by other sites. The API trusts the caller's address only from the entrance (`SERVER_FORWARD_HEADERS_STRATEGY=native`).
  - `init-env.sh` generates every secret on the server and never replaces them.
  - Backups are encrypted with age to a public key; the private key stays off the server. Without a key nothing is written, rather than a readable copy. The database is dumped before the files, so every file that the dump mentions is in the copy.
  - A restore never writes over existing data.
  - `deploy.yml` builds the images, starts them in production mode, checks them from outside with `smoke-test.sh`, makes a backup and compares the restored copy.
- Consequences:
  - One server is a single point of failure, and an update stops the service for about a minute. Kubernetes can use the same images later.
  - Traffic between the containers stays on the server and is not encrypted. A database on another host needs `sslmode=verify-full` in `TAALLAM_DB_URL`.
  - Not tested by the workflow: a public certificate, and ClamAV (its signatures take minutes to download).
