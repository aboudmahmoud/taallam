# Task Breakdown and Acceptance Tests

Inside each step the order is **backend → web → mobile → desktop**. Each acceptance test (AT) is automated unless marked *(manual)*,
and lives in: backend `*IT.kt` (Testcontainers), web `e2e/*.spec.ts` (Playwright), mobile `*Test.kt` (shared, Compose UI tests),
desktop `*.Tests` (xUnit + Avalonia headless). Step gates = all ATs of the step green on the seeded demo tenant.

Effort: S ≤ 2 days, M ≤ 1 week, L ≤ 2 weeks (one engineer).

---

## Step 1 — Foundations (M35 + platform)

| ID | Task | Size |
|---|---|---|
| 1.1 | Monorepo skeleton, `.gitignore`, editorconfig, CI workflows (path-filtered), gitleaks | S |
| 1.2 | `infra/compose` dev stack: PostgreSQL, Redis, RabbitMQ (+STOMP), MinIO, Gotenberg, Mailpit, OTel collector | S |
| 1.3 | Backend build-logic, version catalog, shared-kernel (Money, LocalizedText, UUIDv7, DateRange), problem details | M |
| 1.4 | persistence-support: TenantContext, RLS session setter, base entity, soft delete, optimistic locking, `change_seq` trigger | M |
| 1.5 | messaging-support: outbox writer, relay, consumer dedup | M |
| 1.6 | tenancy module: tenants, branches, settings, feature flags, provisioning | M |
| 1.7 | identity module: users, roles, permissions (yaml), assignments, Spring Authorization Server, password+TOTP, OTP grant, sessions, devices, context switch, consents | L |
| 1.8 | audit module + `@Audited`; idempotency filter; rate limiting | M |
| 1.9 | files: pre-signed upload/download, AV scan hook, MIME checks | S |
| 1.10 | notification module skeleton: push (FCM/APNs), in-app, email, SMS ports with dev adapters; device token registration | M |
| 1.11 | OpenAPI bundle + Spectral + client generation for 3 clients | M |
| 1.12 | Web: Vite/React/TS app, design system (RTL, tokens, theming, branding), i18n, OIDC PKCE, route guards, shell, context switcher | L |
| 1.13 | Mobile: KMP project, core modules, design system, Ktor client, secure storage, auth (PKCE + OTP), MVI base, i18n, push | L |
| 1.14 | Desktop: Avalonia solution, generic host, DI, MVVM base, loopback PKCE, RTL, resx localization, SQLite cache, auto-update channel | L |
| 1.15 | Seed: demo tenant "مدرسة النور الخاصة" with users per role | S |

**AT-1.1** `TenantIsolationIT`: tenant B cannot read tenant A rows with app filter disabled (RLS) and with RLS bypassed in test (app filter).
**AT-1.2** `AuthFlowsIT`: password+TOTP, OTP grant, refresh rotation, refresh reuse revokes family, context switch changes `ctx`.
**AT-1.3** `ArchitectureTest`: modulith verify + layering rules + every controller method has `@RequiresPermission`.
**AT-1.4** `OutboxIT`: event committed with the transaction is delivered exactly once to a deduplicating consumer after broker restart.
**AT-1.5** Web e2e `login.spec.ts`: demo owner logs in in Arabic (dir=rtl) and switches to English (dir=ltr).
**AT-1.6** Mobile `LoginStoreTest` + Android instrumented smoke: parent logs in with OTP (dev SMS adapter) and sees home in ar/en.
**AT-1.7** Desktop `LoginViewModelTests` + headless smoke: cashier logs in; UI FlowDirection RightToLeft for ar.
**AT-1.8** `AuditIT`: role change produces an audit event with before/after.

## Step 2 — Core records (M1–M4)

| ID | Task | Size |
|---|---|---|
| 2.1 | academic: years, terms, grading periods, structure node types/nodes, classes, rooms, subjects, grade-subjects, calendar events | L |
| 2.2 | Year-end rollover saga (preview/run) | M |
| 2.3 | people: students, guardians, links, documents, medical (encrypted), enrollments, student code generator, QR card payload signing | L |
| 2.4 | admissions pipeline | M |
| 2.5 | staff, contracts, qualifications, teachables | M |
| 2.6 | curriculum: teaching assignments, elective groups, rosters as-of, `assignment_scope` read model | M |
| 2.7 | Import framework (xlsx/csv, Apache POI, templates, dry-run, row report) for students, guardians, staff, classes | M |
| 2.8 | Web: setup wizard, structure tree editor, students list/profile, import screen, staff, assignments | L |
| 2.9 | Mobile: student/child profile, QR ID card, teacher rosters | M |
| 2.10 | Desktop: admissions desk, student search, ID card printing | M |

**AT-2.1** `SchoolSetupIT`: configure year, 2 terms, monthly periods, KG1–G12 tree, 3 classes/grade, 15 subjects via API from a JSON fixture.
**AT-2.2** `StudentImportIT`: 500-row Arabic xlsx (with 7 invalid rows) → dry run reports exactly 7 errors with row numbers; commit imports 493 in < 30 s; guardians de-duplicated by phone.
**AT-2.3** `AssignmentHistoryIT`: teacher change mid-year closes old assignment; roster as of earlier date returns old teacher.
**AT-2.4** Web e2e `import.spec.ts` uploads the 500-row file and sees the report.
**AT-2.5** Desktop: print ID card to PDF printer; QR decodes to signed payload verified by API.

## Step 3 — Daily operations (M8, M9)

| ID | Task | Size |
|---|---|---|
| 3.1 | scheduling: period templates, timetable entries, exclusion constraints, conflict API (dry-check), publish, substitutions | L |
| 3.2 | Calendar views query (student/teacher/class/room) and iCal export | S |
| 3.3 | attendance: sessions, records, QR scan endpoint, excuses, staff attendance, `StudentAbsent` event with configurable delay | M |
| 3.4 | Notification templates absence (ar/en), push + SMS | S |
| 3.5 | Sync endpoints for timetable and attendance (pull/push) | M |
| 3.6 | Web timetable builder (drag/drop + keyboard), calendar views, attendance screens | L |
| 3.7 | Mobile: timetable offline, teacher attendance (offline), QR scanner, parent absence notification | L |
| 3.8 | Desktop: gate QR attendance kiosk, staff check-in | S |

**AT-3.1** `TimetableConflictIT`: scheduling a teacher, a room or a class twice in one slot returns 409 `schedule-conflict` listing the clash; a valid full week for 6 classes publishes.
**AT-3.2** `AbsenceNotificationIT`: teacher marks student absent → parent receives in-app + push (fake FCM) within the delay window; correction within window suppresses it.
**AT-3.3** Mobile `OfflineAttendanceTest`: mark attendance offline, reconnect, ops applied once; duplicate replay → `DUPLICATE`.

## Step 4 — Finance (M19–M22)

| ID | Task | Size |
|---|---|---|
| 4.1 | Money + allocation property tests | S |
| 4.2 | Fee items, structures, installment plans, assignment → invoices | M |
| 4.3 | Discounts with rules and approval | M |
| 4.4 | Payments (all methods), allocation, gap-free receipt numbering, reversals (void/refund, four-eyes) | L |
| 4.5 | Cashier shifts with denomination count and variance | M |
| 4.6 | Late fees scheduler, overdue reminders | S |
| 4.7 | Gateway port + Paymob/Fawry adapters + webhook verification + idempotency | M |
| 4.8 | Reports: daily collections, aging, revenue by type, discounts, reconciliation; xlsx/pdf export | M |
| 4.9 | Expenses, payroll runs, e-invoice port | M |
| 4.10 | Web finance screens, ledger (keyboard), reports | L |
| 4.11 | Mobile parent fees view + online pay | M |
| 4.12 | Desktop cashier: shift, collect, print A4 + 80 mm ESC/POS, offline cash with reserved receipt blocks | L |

**AT-4.1** `MoneyPropertyTest`: allocation of any amount into n installments sums exactly; mixed currency throws.
**AT-4.2** `CashierDayIT`: open shift 500.00 float, collect 12 mixed payments incl. partial and one void → close with counted cash; daily collections report total == sum of posted cash payments, variance 0.
**AT-4.3** `ReceiptSequenceIT`: 200 concurrent cash payments in one branch → receipts 1..200 with no gaps or duplicates.
**AT-4.4** `GatewayWebhookIT`: duplicate webhook delivery posts payment once; invalid signature rejected.
**AT-4.5** Desktop: thermal receipt ESC/POS bytes match golden file (Arabic via raster image).

## Step 5 — Teaching (M5–M7)

| ID | Task | Size |
|---|---|---|
| 5.1 | Syllabus tree CRUD + import | M |
| 5.2 | Teaching plans (term/weekly), mark taught (sync), coverage computation & status | M |
| 5.3 | Content items, versions, publish, share, offline package endpoint | L |
| 5.4 | Homework, submissions (files), grading & feedback, late policy | M |
| 5.5 | Web: plan builder, rich-text + KaTeX editor, library, homework | L |
| 5.6 | Mobile: plans view, mark taught offline, content offline reader, homework submit (camera) | L |

**AT-5.1** `CoverageIT`: plan 12 lessons over 6 weeks, mark 4 taught by week 3 → `BEHIND`; after 6 taught → `ON_TRACK`.
**AT-5.2** Web e2e: teacher publishes a lesson with an equation to 2 classes; student sees it; mobile offline read works in airplane mode *(manual + instrumented)*.

## Step 6 — Exams on paper (M11–M13)

| ID | Task | Size |
|---|---|---|
| 6.1 | Question bank with all 9 types, versions, metadata, approval | L |
| 6.2 | Import from Excel & Word templates | M |
| 6.3 | Exam builder: manual & blueprint, sections, variants with deterministic seeds, answer keys, approval, templates | L |
| 6.4 | Documents module: templates, Gotenberg client, KaTeX pre-render, render jobs | M |
| 6.5 | Exam PDF, answer key, rubric, bubble sheets with QR, seating plans, hall lists, DOCX export | L |
| 6.6 | Web: question editor, bank browser, exam builder, print preview | L |
| 6.7 | Desktop: exam batch printing | S |

**AT-6.1** `ExamVariantsIT`: 3 variants of a 20-question Arabic math exam; each variant's answer key matches its permutation (property test over 1,000 seeds).
**AT-6.2** `ExamPdfIT`: rendered PDF text extraction contains Arabic in logical order, page numbers, no question split across pages; visual snapshot diff ≤ threshold.
**AT-6.3** Web e2e `exam-in-10-min.spec.ts`: blueprint → approve → print in one scripted session.

## Step 7 — Online exams and grades (M14–M18)

| ID | Task | Size |
|---|---|---|
| 7.1 | Sittings, attempts, variant assignment, single active session, integrity events, accommodations, make-ups | L |
| 7.2 | Autosave stream + drainer + submit + auto-submit | L |
| 7.3 | Auto-grading of objective types; essay rubric grading queue | M |
| 7.4 | Grade entry grid API, Excel import, batch workflow, amendments | L |
| 7.5 | Grade calculation engine (pure) + scheme config + materialized results + ranks | L |
| 7.6 | Results publication, release dates, report cards & transcripts | M |
| 7.7 | Appeals workflow with fee invoice and recompute | M |
| 7.8 | Web: online exam player, grading queue, gradebook grid, scheme editor, results, appeals | L |
| 7.9 | Mobile: exam player with local journal, results, appeals | L |
| 7.10 | Desktop: bulk grade entry grid, report card printing | M |
| 7.11 | k6 load test 5,000 concurrent submitters | M |

**AT-7.1** `GradeCalculationTest`: table-driven cases for weights, best-of-N, drop lowest, absent policies, rounding, ranks (≥ 60 cases).
**AT-7.2** `ExamLifecycleIT`: take on mobile client simulator → auto-grade → supervisor approves → publish → parent appeals → remark by another teacher → accepted → totals, rank and report card revision updated; audit trail has every step.
**AT-7.3** k6 `exam-5000.js`: 0 lost answers, p95 autosave < 150 ms, p95 submit < 1 s.
**AT-7.4** `PublishedImmutabilityIT`: direct UPDATE on a published mark is rejected by trigger.

## Step 8 — Communication and support (M10, M23–M25)

| ID | Task | Size |
|---|---|---|
| 8.1 | Conversations, messages, attachments, receipts, pins, mentions, search, mute | L |
| 8.2 | STOMP config, broker relay, presence, typing | M |
| 8.3 | Policy engine, supervision, report/block, profanity filter (ar normalization), retention, export | M |
| 8.4 | Notification service complete: templates, preferences, quiet hours, all triggers | M |
| 8.5 | Support: tickets, lesson Q&A, improvement plans | M |
| 8.6 | Web chat UI, notification center, tickets, plans | L |
| 8.7 | Mobile chat (voice notes, images), notifications, tickets | L |

**AT-8.1** `ChatRealtimeIT`: two WebSocket clients on different app instances exchange messages; order by seq; read receipts updated.
**AT-8.2** `ChatPolicyIT`: student→student DM rejected by default policy; student→teacher at 23:00 rejected; supervisor sees supervised conversation.
**AT-8.3** Web+mobile e2e: admin↔teacher, student↔teacher, admin↔parent, class group all deliver in real time.

## Step 9 — Analytics (M27–M30)

| ID | Task | Size |
|---|---|---|
| 9.1 | Projections from events into read models; rebuild command | L |
| 9.2 | Query API with a common filter `{scope, period: EXAM|MONTH|TERM|RANGE, ...}` | M |
| 9.3 | Student analytics incl. objective mastery, engagement score, early-warning rules | L |
| 9.4 | Teacher evaluation (weights, surveys, observation forms) | M |
| 9.5 | Subject analytics + item analysis | M |
| 9.6 | Dashboards; PDF/Excel export | M |
| 9.7 | Web and mobile charts | L |

**AT-9.1** `AnalyticsFilterIT`: for a seeded student the subject level for EXAM/MONTH/TERM/RANGE filters equals hand-computed fixtures.
**AT-9.2** `ItemAnalysisTest`: p and D match a worked textbook example.
**AT-9.3** Dashboard API p95 < 2 s with 5,000 students seeded (Gatling/k6).

## Step 10 — Tutoring (M26)

**Tasks:** offerings & sessions, external learner OTP signup + guardian consent, booking holds, waitlist promotion, online payment, QR check-in, cancellation/refund policy, teacher settlements; web catalog; mobile booking; desktop check-in & cashier.
**AT-10.1** `ExternalLearnerJourneyIT`: register by OTP → book → pay via fake gateway → QR check-in → settlement line for teacher share.
**AT-10.2** `WaitlistIT`: capacity 10, 12 bookings → 2 waitlisted; one cancels → first waitlisted promoted and notified.

## Step 11 — Nursery, university, platform (M31–M33)

**Tasks:** nursery daily reports, milestones, pickup verification; university catalog, prerequisites, registration, GPA & standing; platform onboarding wizard with institution-type templates, plans, subscriptions, usage, flags, consented impersonation; white-label build pipeline (mobile flavors, web theming).
**AT-11.1** `OnboardingIT`: onboard a nursery, a university and a tutoring center via API with type templates only; each runs its type-specific journey test.
**AT-11.2** `PrerequisiteIT`: registration blocked when prerequisite expression unsatisfied.
**AT-11.3** `ImpersonationIT`: support access denied without consent; allowed with consent; all actions audited and visible to tenant admin.

## Step 12 — Add-ons and AI (M34, AI)

**Tasks:** each add-on module behind a flag with its own schema and acceptance test; AI provider port with a Claude adapter (model from config) and a fake; question generation drafts requiring teacher approval; PII scrubber.
**AT-12.x** one IT per add-on (transport, library, inventory/POS, HR/payroll, canteen, events, certificates, forms, live-class).
**AT-12.AI** `AiQuestionDraftIT`: generated questions are saved as `DRAFT` with `source=AI`, never visible in exams until approved; request payload contains no student data.

## Phase exit
All ATs green on four seeded demo tenants (school, nursery, tutoring center, university) in CI on the release branch.
