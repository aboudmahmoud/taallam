# Architecture

Status: Draft 1 · 2026-12-09

## 1. C4 — System context

```mermaid
C4Context
  title Ta'allam — System Context
  Person(admin, "Institution staff", "Owner, branch manager, supervisor, registrar, accountant")
  Person(teacher, "Teacher")
  Person(student, "Student")
  Person(parent, "Parent / guardian")
  Person(external, "External learner")
  Person(platform, "Platform operator", "Super admin, support")
  System(taallam, "Ta'allam", "Multi-tenant education ERP")
  System_Ext(idp_sms, "SMS / WhatsApp providers", "OTP, notifications")
  System_Ext(push, "FCM / APNs", "Push notifications")
  System_Ext(mail, "Email (SMTP / SES)")
  System_Ext(pay, "Payment gateways", "Paymob, Fawry, …")
  System_Ext(eta, "ETA e-invoicing", "Egyptian Tax Authority (integration point)")
  System_Ext(ai, "LLM provider", "Optional, off by default")
  System_Ext(live, "Live-class providers", "Zoom / Meet / Jitsi")
  Rel(admin, taallam, "Web, desktop")
  Rel(teacher, taallam, "Web, mobile")
  Rel(student, taallam, "Mobile, web")
  Rel(parent, taallam, "Mobile, web")
  Rel(external, taallam, "Mobile, web")
  Rel(platform, taallam, "Web (platform console)")
  Rel(taallam, idp_sms, "Sends OTP & messages")
  Rel(taallam, push, "Pushes")
  Rel(taallam, mail, "Sends mail")
  Rel(taallam, pay, "Creates payments, receives webhooks")
  Rel(taallam, eta, "Submits e-invoices")
  Rel(taallam, ai, "Generates draft questions (no PII)")
  Rel(taallam, live, "Creates meeting links")
```

## 2. C4 — Containers

```mermaid
C4Container
  title Ta'allam — Containers
  Person(users, "All users")
  Container(web, "Web app", "React + TypeScript (Vite)", "Admin, teacher, student, parent and platform portals")
  Container(mobile, "Mobile app", "Kotlin Multiplatform + Compose MP", "Android & iOS, offline-first, role-based")
  Container(desktop, "Desktop front office", ".NET LTS, Avalonia, MVVM", "Cashier, admissions, bulk grades, printing, scanners")
  Container(gw, "Ingress / API gateway", "NGINX Ingress / Envoy", "TLS, rate limit, routing, WebSocket upgrade")
  Container(api, "Core API", "Kotlin, Spring Boot, Spring Modulith", "Modular monolith; REST /api/v1, OAuth2 AS + RS, STOMP over WebSocket")
  Container(worker, "Worker", "Same codebase, 'worker' profile", "Outbox relay consumers, projections, schedulers, imports")
  Container(render, "Document renderer", "Headless Chromium (Gotenberg) ", "HTML → PDF with Arabic shaping and KaTeX")
  Container(omr, "OMR worker", "Python + OpenCV", "Bubble-sheet recognition (optional)")
  ContainerDb(pg, "PostgreSQL", "Primary store, RLS, FTS, per-module schemas")
  ContainerDb(redis, "Redis", "Cache, rate limits, presence, exam autosave streams, WebSocket relay")
  ContainerQueue(broker, "Message broker", "RabbitMQ", "Domain events from outbox, jobs, STOMP relay")
  ContainerDb(s3, "Object storage", "S3-compatible (MinIO on-prem)", "Files, media, generated PDFs")
  Container(obs, "Observability", "OpenTelemetry Collector, Prometheus, Grafana, Loki, Tempo")
  Rel(users, web, "HTTPS")
  Rel(users, mobile, "")
  Rel(users, desktop, "")
  Rel(web, gw, "REST / WSS")
  Rel(mobile, gw, "REST / WSS")
  Rel(desktop, gw, "REST")
  Rel(gw, api, "HTTP")
  Rel(api, pg, "JDBC")
  Rel(api, redis, "")
  Rel(api, broker, "AMQP / STOMP relay")
  Rel(api, s3, "Pre-signed URLs")
  Rel(worker, pg, "")
  Rel(worker, broker, "consume")
  Rel(worker, render, "HTTP")
  Rel(worker, omr, "HTTP")
  Rel(api, obs, "OTLP")
  Rel(worker, obs, "OTLP")
```

Key choices (ADRs in `docs/adr`):

| Decision | ADR |
|---|---|
| Modular monolith with Spring Modulith, one Gradle subproject per bounded context | 0001 |
| Multi-tenancy: shared DB + RLS by default, same schema for dedicated/on-prem | 0002 |
| Transactional outbox + RabbitMQ for domain events | 0003 |
| Spring Authorization Server embedded; OIDC; phone/OTP/student-code grants | 0004 |
| OpenAPI-first contract and generated clients | 0005 |
| Offline sync protocol (operation log + idempotency + per-entity conflict rules) | 0006 |
| Online exam autosave via Redis Streams, async persistence | 0007 |
| Chat over STOMP/WebSocket with broker relay; Postgres as message store | 0008 |
| HTML→PDF via headless Chromium (Gotenberg) | 0009 |
| Money as integer minor units | 0010 |
| UUIDv7 ids, soft delete, optimistic locking | 0011 |
| Monorepo layout and per-project version catalogs | 0012 |

## 3. Backend internal structure

```
backend/
  app/                         Spring Boot application (api + worker profiles), wiring only
  platform-libs/
    shared-kernel/             Money, LocalizedText, Ids (UUIDv7), DateRange, DomainEvent, Result types
    web-support/               ProblemDetails, @RequiresPermission, pagination, idempotency filter, locale resolution
    persistence-support/       TenantContext, RLS connection customizer, base JPA entities, ScopedQuery
    messaging-support/         Outbox writer/relay, event envelope, consumer dedup
    test-support/              Testcontainers fixtures, tenant fixtures, auth helpers
  modules/
    identity/ tenancy/ academic/ people/ admissions/ curriculum/ content/ scheduling/
    attendance/ support/ assessment/ grading/ finance/ booking/ communication/
    notification/ analytics/ documents/ platform/ audit/ nursery/ university/ addons-*/
      src/main/kotlin/app/taallam/<module>/
        domain/                Aggregates, value objects, domain services, events — no Spring imports
        application/           Use cases (command/query handlers), ports (in/out)
        infrastructure/        JPA adapters, external adapters, event listeners
        api/                   REST controllers (implement generated OpenAPI interfaces), DTO mappers
        <Module>Api.kt         Public interface exposed to other modules (Spring Modulith named interface)
      src/main/resources/db/migration/<module>/V###__*.sql
```

Rules enforced by tests in `app/src/test/.../ArchitectureTest.kt`:
1. `ApplicationModules.of(TaallamApplication::class.java).verify()` — no cycles, only named interfaces crossed.
2. ArchUnit: `domain` depends on nothing but `shared-kernel` and the JDK; `api` never touches `infrastructure`.
3. No repository of module A is injected in module B.
4. Each module's Flyway location only creates objects in its own schema.

## 4. Multi-tenancy design

### 4.1 Resolution
1. The access token carries `tid` (tenant id), `ctx` (active role assignment), and `sid` (session id).
2. `TenantContextFilter` reads them after JWT validation and stores an immutable `RequestContext` in a scoped value (virtual-thread friendly) / `ThreadLocal` fallback.
3. Unauthenticated routes that need a tenant (login page branding, external-learner signup) resolve it from the host (`{tenant}.taallam.app` or custom domain) or `X-Tenant-Code`.

### 4.2 Enforcement — two independent layers
**Database (RLS):**
```sql
alter table people.student enable row level security;
alter table people.student force row level security;
create policy tenant_isolation on people.student
  using (tenant_id = current_setting('app.tenant_id')::uuid)
  with check (tenant_id = current_setting('app.tenant_id')::uuid);
```
- The application connects as `taallam_app` (not owner, `NOBYPASSRLS`). Migrations run as `taallam_migrator`, which owns the schemas and has `BYPASSRLS`: some migrations change data of every tenant, and the policies are forced on the owner too.
- A Hikari `ConnectionCustomizer`/transaction hook runs `select set_config('app.tenant_id', ?, true)` (transaction-local) at the start of every transaction; a missing tenant makes `current_setting` throw → query fails closed.
- Platform jobs that legitimately span tenants (billing, usage metering) use a separate `taallam_platform` role with an explicit `platform_read` policy, only in the worker profile.

**Application:**
- Every aggregate extends `TenantScopedEntity`; Hibernate `@TenantId` sets/filters `tenant_id` automatically.
- `ScopedQuery` appends role-scope predicates (see permission matrix §4).
- Integration test `TenantIsolationIT` creates two tenants and asserts that every repository's `findAll`/`findById` returns nothing across tenants **with RLS disabled** (proves the app layer) and **with Hibernate filter disabled** (proves RLS).

### 4.3 Topologies
| Topology | How | Differences |
|---|---|---|
| Shared (default) | All tenants in one DB cluster | none |
| Dedicated DB | `tenant.db_ref` → `TenantRoutingDataSource` selects a per-tenant pool | same schema, same migrations, RLS still on |
| On-premise | Helm chart / Docker Compose bundle, one tenant, offline licence file | feature flags from licence; update channel via signed bundles |

### 4.4 Caching and storage keys
- Redis keys prefixed `t:{tenantId}:`.
- Object keys `tenants/{tenantId}/{module}/{yyyy}/{mm}/{uuid}`; pre-signed URLs valid 5 minutes; bucket policy denies listing.

## 5. Authentication and authorization flows

### 5.1 Grants
| Client | Grant |
|---|---|
| Web (SPA) | Authorization Code + PKCE via a BFF-less public client; access token in memory, refresh token in `HttpOnly; Secure; SameSite=Strict` cookie scoped to `/oauth2/token` |
| Mobile | Authorization Code + PKCE through the system browser, **or** native custom grant `urn:taallam:grant:otp` for phone OTP (first-party only); refresh token in Keystore/Keychain |
| Desktop | Authorization Code + PKCE with loopback redirect; refresh token in DPAPI-protected store |
| Server-to-server (gateway webhooks, on-prem sync) | Client credentials, mTLS optional |

Token lifetimes: access 10 min (JWT, ES256, `kid` rotation), refresh 30 days sliding with **rotation and reuse detection** (reuse of a used token revokes the whole family).

### 5.2 Login with phone + OTP (parents, external learners)

```mermaid
sequenceDiagram
  autonumber
  participant C as Client
  participant AS as Authorization server (identity)
  participant R as Redis (rate limits)
  participant SMS as SMS port
  C->>AS: POST /api/v1/auth/otp/request {tenantCode, phone, purpose:LOGIN}
  AS->>R: check rate (5/hour/phone, 20/hour/IP)
  AS->>AS: create OTP_CHALLENGE (6 digits, hash, 5 min, 5 attempts)
  AS->>SMS: send localized code
  AS-->>C: 202 {challengeId, resendAfter}
  C->>AS: POST /oauth2/token grant_type=urn:taallam:grant:otp challenge_id, code, code_verifier
  AS->>AS: verify hash (constant time), attempts++
  AS->>AS: create session + device, pick default context
  AS-->>C: {access_token, refresh_token, id_token, contexts[]}
```

### 5.3 Staff login with password + 2FA
Password (Argon2id) → if `mfa_enabled` or role requires it (owner, accountant, supervisor, platform): TOTP or SMS OTP step → tokens. New-device login sends a notification.

### 5.4 Student-code login
Younger students log in with `student_code` + PIN/password set by the guardian; optionally QR login (the student card QR contains a signed, short-lived login hint verified against the device the parent approved).

### 5.5 Context switching
`POST /api/v1/auth/context {assignmentId}` → new access token with a different `ctx`; refresh token family unchanged. Clients show a context switcher when the user has more than one assignment.

### 5.6 Authorization pipeline per request
1. JWT validation (issuer, audience, expiry, `sid` not revoked — revocation list cached in Redis).
2. `@RequiresPermission("grading:grade:approve")` → permission set of the active context (cached per `ctx`, invalidated on `RoleChanged`).
3. Scope filter injected into queries; out-of-scope IDs return `404`.
4. Feature flag check per module (`@RequiresFeature("chat")`).
5. Audit interceptor records sensitive actions (annotated `@Audited`).

## 6. Offline sync design (mobile, desktop)

### 6.1 Reads
- Each syncable collection exposes `GET /api/v1/sync/{collection}?since={cursor}` returning `{items, tombstones, nextCursor, hasMore}`.
- Cursor = opaque base64 of `(updated_at, id)` from a monotonic `change_seq bigint` column maintained by trigger per table — avoids clock skew.
- Collections for mobile: timetable, content packages, homework, results, attendance (teacher's rosters), notifications, chat (per conversation via its own seq).
- Local store: SQLDelight (mobile), SQLite via EF Core (desktop).

### 6.2 Writes — operation log
- Client writes go to a local **outbox** table `pending_op(op_id UUIDv7, type, payload, created_at, attempts, status)`.
- The UI applies the change optimistically to the local DB.
- A sync worker sends `POST /api/v1/sync/ops` with a batch (≤ 100) of ops; each op carries `opId` used as **idempotency key**; the server records `(tenant, user, opId) → result` for 30 days.
- Server responds per op: `APPLIED`, `DUPLICATE` (same result returned), `REJECTED` (with problem detail), `CONFLICT` (with server version).

### 6.3 Conflict rules (explicit per entity)
| Entity | Rule |
|---|---|
| Attendance record | Last-writer-wins **by `takenAt` client timestamp** within the same day; a record edited by an admin after submission wins over any teacher offline op (admin edits set `locked=true`). |
| Mark (grade entry) | Accepted only while batch is `DRAFT`/`RETURNED`; if the batch moved on, op is `REJECTED` with `batch-locked`; client shows a resolution sheet. Concurrent edits on the same mark → server compares `baseVersion`: mismatch → `CONFLICT` (user chooses). |
| Exam answer | Append-only by `clientSeq`; server keeps the highest `clientSeq` per question; never conflicts. Accepted after deadline only within `graceSeconds` if `clientSavedAt` ≤ deadline and the device clock offset (measured at attempt start) is applied. |
| Lesson taught | Idempotent by `(plan, lesson, date)`; duplicates merged. |
| Homework submission | Each submission is a new version; the latest before due wins for grading. |
| Chat message | `clientMsgId` dedup; server assigns `seq`; order by `seq`. |
| Payments (desktop offline cashier) | Desktop can record cash payments offline with a **provisional receipt number** from a pre-allocated block of the branch sequence (block of 50 reserved per cashier device per shift), keeping receipts gap-free and unique; card/online never offline. |

### 6.4 Mobile sync scheduling
WorkManager (Android) / BGTaskScheduler (iOS) via expect/actual; triggers on connectivity regained, app foreground, and every 15 min. Exponential backoff, max 8 attempts, then surface an error badge.

## 7. Chat design

### 7.1 Transport
- STOMP over WebSocket at `/ws` (SockJS fallback for old webviews disabled — native WS only).
- Spring's STOMP **broker relay** to RabbitMQ STOMP plugin so any API pod can deliver to any connected user; user destinations `/user/queue/messages`, topic `/topic/conversation.{id}` (authorization checked on SUBSCRIBE).
- Auth: access token in the `CONNECT` frame header; re-auth on refresh via `RECONNECT`.

### 7.2 Message send path
```mermaid
sequenceDiagram
  autonumber
  participant A as Sender client
  participant API as Chat module
  participant POL as Policy engine (M24)
  participant DB as PostgreSQL
  participant MQ as RabbitMQ
  participant B as Recipient client
  participant N as Notification module
  A->>API: SEND /app/chat.send {conversationId, clientMsgId, body}
  API->>POL: allowed(sender, conversation, now)? profanity?
  POL-->>API: ok | reject(reason) | flag
  API->>DB: insert message (seq = conversation.next_seq), outbox MessageSent
  API-->>A: ACK {clientMsgId, id, seq}
  API->>MQ: /topic/conversation.{id} message
  MQ-->>B: MESSAGE frame
  DB-->>N: MessageSent (outbox → consumer)
  N->>N: offline participants & not muted → push
```

### 7.3 Presence, typing, receipts
- Presence: Redis set `t:{tid}:online:{userId}` with 60 s TTL refreshed by heartbeat; typing indicators are ephemeral frames not persisted.
- Read receipts: client sends `lastReadSeq`; `participant.last_read_seq` updated; per-message receipts derived for groups ≤ 50 members, otherwise counts only.

### 7.4 Governance
- Policy evaluation on conversation creation and on every send (hours may change).
- `supervised = true` conversations show a banner and add supervisors as `OBSERVER` participants (read-only).
- Retention job deletes (hard) messages older than `retention_days` except those under legal hold (`MESSAGE_REPORT` open or export pending).
- Search: `tsvector` with an Arabic-normalizing text search configuration (`taallam_ar`: unaccent-like removal of tashkeel and letter unification via a custom dictionary function).

## 8. Online exam design (high concurrency)

- Attempt start: synchronous DB write (attempt row, variant, deadline); returns the full question set (cached per variant in Redis).
- Autosave: `POST /api/v1/attempts/{id}/answers` (or a WS frame) → `XADD t:{tid}:attempt:{id}` with `{qid, response, clientSeq}` → 202 in < 20 ms.
- A consumer group drains streams in batches of 500 into `attempt_answer` using `INSERT … ON CONFLICT DO UPDATE WHERE excluded.client_seq > attempt_answer.client_seq`.
- Submit: synchronous; flushes the attempt's stream, writes final answers, marks `SUBMITTED`, enqueues auto-grading. Idempotent by attempt id.
- Deadline enforcement: server-side scheduled `AUTO_SUBMIT` at `deadline + grace`.
- Load test target (k6): 5,000 virtual students, 40 questions, autosave every 10 s, submit within the same 2-minute window; success = 0 lost answers (compare client journal vs DB), p95 autosave < 150 ms, p95 submit < 1 s.

## 9. Documents & printing

- Templates are HTML + CSS (Arabic font: Noto Naskh Arabic / Cairo; math pre-rendered with KaTeX to HTML on the server via a Node sidecar in the renderer image) → Gotenberg (headless Chromium) → PDF. Chromium uses HarfBuzz, so Arabic shaping and bidi are correct.
- DOCX export of exams via docx4j-like generation in the documents module (or Pandoc in the renderer image) — decision deferred to step 6, recorded in an ADR then.
- Thermal receipts: desktop prints 80 mm ESC/POS directly; PDF version rendered by the server.
- Large jobs (class report cards) are async `RENDER_JOB` with progress over WebSocket and a merged PDF.

## 10. Events and projections

- Each module publishes events through `OutboxWriter` in the same transaction. Envelope:
  `{eventId, eventType, version, tenantId, occurredAt, aggregateType, aggregateId, actorId, payload}`.
- Relay polls `outbox_event where published_at is null` with `FOR UPDATE SKIP LOCKED`, publishes to RabbitMQ topic exchange `taallam.events` with routing key `{module}.{event}`.
- In-process listeners (Spring Modulith `@ApplicationModuleListener`) are used for same-process reactions; RabbitMQ consumers in the worker for projections, notifications and integrations. Consumers dedupe by `eventId`.
- Analytics projections are rebuildable: `POST /api/v1/platform/projections/{name}/rebuild` replays from the event archive table.

## 11. Observability
- Logs: JSON (Logback + logstash encoder), MDC `tenantId`, `requestId`, `userId`, `traceId`.
- Metrics: Micrometer → Prometheus; RED metrics per endpoint, outbox lag, sync op rejects, exam autosave lag, gateway failures.
- Tracing: OpenTelemetry Java agent → Tempo.
- Health: `/actuator/health/{liveness,readiness}`; readiness includes DB, Redis, broker.
- Alerts: p95 > 300 ms for 10 min, outbox lag > 60 s, 5xx > 1 %, backup age > 26 h.

## 12. Security checklist (OWASP ASVS L2 baseline)
- Input validation at the API edge (generated DTO constraints + Bean Validation) and domain invariants.
- Rate limiting in Redis (Bucket4j) per IP, per user, per tenant; stricter on auth and OTP endpoints.
- Secrets via Kubernetes Secrets / external secret manager; `.env` files git-ignored; gitleaks in CI.
- Encryption at rest: managed disk encryption + column-level AES-GCM (envelope keys per tenant) for national IDs and medical notes.
- File uploads: MIME sniffing, size limits, antivirus scan (ClamAV sidecar) before files are made visible.
- CSP, HSTS, `X-Content-Type-Options` on web; no inline scripts.
- Dependency scanning (OWASP Dependency-Check / `npm audit` / `dotnet list package --vulnerable`), SBOM (CycloneDX).

## 13. Privacy of minors (Law 151/2020, GDPR-style)
- Data minimization: national ID optional; photos optional with consent; analytics on pseudonymous IDs.
- Guardian consent ledger with purposes: `PROFILE_PHOTO`, `CHAT`, `ANALYTICS`, `AI_FEATURES`, `MARKETING`.
- Data subject requests: export (`/api/v1/privacy/requests`), correction, deletion (anonymize personal fields, keep financial & grade records per retention law), retention schedules per entity.
- Profile visibility: students see only first name + photo of classmates (if consented); never contact details.
