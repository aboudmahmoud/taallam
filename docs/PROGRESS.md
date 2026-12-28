# Progress

Last updated: 2026-12-29

> **Laravel is the only backend since 2026-12-28** (ADR-0028). The Kotlin server, `infra/` and the demo data were removed; they are under the Git tag `kotlin-backend-final`. The backend entries below record how the Kotlin server was built, and their test names and paths refer to it. The Laravel server follows the same contract.
>
> Since then (ADR-0029): demonstration data for five institutions (`demo:seed`), level tables by week and month, sign-in without an institution code, a short menu per role, and a guide of the whole project, `docs/taallam-guide.pdf` (built by `docs/guide/build.mjs`). The portal was gone through in a browser per role, and at phone size, against the Laravel server. That found and fixed: file uploads on Windows, the grade list stopping at the oldest 500, results, attendance and fees that parents could not open, course registration that was empty for university students (`GET /university/terms`), and nursery teachers who did not find the children of their own class.
>
> The student and parent apps were opened on an emulator against Laravel (sign-in, home, results, homework, levels). The desktop app was opened against Laravel too: sign-in and every section load for a school, a tutor and a nursery (nothing was saved from it yet); its default address is now `127.0.0.1`, because `localhost` cost two seconds per request on Windows. The whole interface is on Figma, built by the local plugin in `design/figma`. Still open: saving from each desktop section, a full pass through the phone apps, a production stack with tested backups, and a second layer of tenant isolation.

## Done
- **Design package**
  - `docs/01-requirements.md`: 16 spec challenges with resolutions, global assumptions, client coverage matrix, testable requirements per module M1–M35, and 10 open questions.
  - `docs/02-permission-matrix.md`, `docs/03-domain-model.md`, `docs/04-architecture.md`, `docs/05-monorepo-layout.md`, `docs/06-task-breakdown.md`.
  - `docs/adr/0001–0018`. ADR-0013 (first-party token service) supersedes the identity-provider part of ADR-0004; ADR-0018 supersedes the Redis Streams autosave of ADR-0007.
  - `api/openapi/taallam.yaml`: OpenAPI 3.1 with 353 operations, each with an `x-permission`. Step 1 added `POST /api/v1/auth/token`, `POST /api/v1/auth/logout`, `GET /.well-known/jwks.json`, and the `TokenRequest` and `MeTenant` schemas; `Me` and `TokenResponse` were tightened.
- **Step 1 Foundations: backend** (`backend/`, Gradle 9.9.3 wrapper, Kotlin 2.4, Spring Boot 4.2, JDK 21)
  - `platform-libs/shared-kernel`: Money (minor units, largest-remainder allocation), ExchangeRate, LocalizedText, DateRange, UUIDv7 ids, domain exceptions. Has unit tests, including a property test.
  - `platform-libs/platform-core` merges the planned web, persistence and messaging support libraries into one library:
    - Request context.
    - Row-level security (RLS) on every connection through `TenantAwareDataSource`.
    - Hibernate `@TenantId`.
    - `TenantTransactions`, which switches tenant only in a new transaction.
    - `@RequiresPermission` and `@RequiresFeature` interceptors.
    - JWT context filter.
    - RFC 9457 problem details.
    - Transactional outbox, relay (`SKIP LOCKED`) and consumer de-duplication.
    - Idempotency-Key filter.
    - AES-GCM field encryption.
  - `modules/tenancy`: tenants, branches and feature flags. Provisioning is retry-safe across two transactions and emits `TenantProvisioned`. Endpoints cover tenant settings with ETag, public branding, and branches.
  - `modules/identity`:
    - Users, roles, scoped role assignments, sessions, rotating refresh tokens with reuse detection, OTP (rate-limited and non-enumerating), Argon2id passwords, TOTP MFA, consents, and a privilege-escalation guard.
    - Context resolver with a 15-second cache.
    - Provisioning listener that seeds the 9 system roles and the owner.
  - `modules/audit`: append-only audit log. The app role has no UPDATE or DELETE on it. Includes a search endpoint.
  - `app`: Boot application, stateless security (resource server plus filters), Flyway running as the owner while the app connects as `taallam_app` (NOBYPASSRLS), and the `dev` profile demo seed.
  - Tests (16 integration tests and the architecture test, all passing on a real embedded PostgreSQL 19, no Docker needed):
    - Tenant isolation: role check, per-tenant reads, a cross-tenant write rejected by policy, and API listing.
    - Auth flows: OTP, bad OTP, no enumeration, refresh rotation and reuse revocation, logout revocation, password login and lockout, users without a role.
    - Outbox exactly-once effect.
    - Audit append-only.
    - Spring Modulith boundaries and "every endpoint declares a permission".
- **Step 1 Foundations: web** (`web/`, npm workspaces, Vite 8, React 19, TypeScript 5.9, TanStack Query, i18next, openapi-fetch)
  - `apps/portal`: types generated from the contract (`npm run gen:api`); token store (access token in memory, refresh token in `sessionStorage`, single-flight refresh); authenticated fetch with retry on 401.
  - RTL-first styles using logical properties; Arabic by default and English; tenant branding.
  - Login by phone OTP (accepts Egyptian local formats and Arabic-Indic digits) or by password with TOTP.
  - Home page with role-context switching and the signed-in devices list (revoke).
  - 26 Vitest tests pass; typecheck and production build pass. Manually verified against the live dev API in the browser.
- **Step 1 Foundations: desktop** (`desktop/`, .NET 10, Avalonia 12.2, CommunityToolkit.Mvvm 8.4, central package management)
  - `Taallam.Desktop.Core`: typed API client (bearer token, Accept-Language, refresh on 401), in-memory single-flight token store, phone normalization, ar/en `.resx` strings with a runtime language switch, and MVVM view models for the shell, login (OTP or password with TOTP) and home (role switch, devices).
  - `Taallam.Desktop`: Avalonia views that mirror to right-to-left for Arabic; the API address comes from `appsettings.json` or `TAALLAM_API_URL`.
  - 19 xUnit v3 tests pass. The app builds without warnings and starts.
- **Step 1 Foundations: mobile** (`mobile/`, Kotlin 2.5, Compose Multiplatform 1.13, AGP 9.5, Ktor 3.6)
  - `shared` (Android, iOS arm64 and simulator, plus a JVM host target for tests): Ktor API client with refresh on 401, mutex single-flight token store, phone normalization, MVI stores for login and home, and Compose screens.
  - Arabic is the default locale (`composeResources/values`) with English in `values-en`; layout direction follows the device language.
  - `androidApp`: activity, per-app language config (Android 13+), and a debug-only cleartext rule for the emulator dev API (`10.0.2.2`).
  - 8 shared tests pass on the JVM target. `assembleDebug` builds the APK.
  - The iOS entry point is `MainViewController(baseUrl)`; the Xcode host project needs a macOS machine (CI job `mobile.yml/ios`).
- Infra: `infra/compose/docker-compose.dev.yml` (PostgreSQL and Redis), `.env.example`, and CI workflows in `.github/workflows` (backend, web, mobile, desktop, gitleaks).
- **Step 2 People & academic structure: backend** (modules `files`, `academic`, `people`, `curriculum`, `imports`; platform jobs and import SPI)
  - Academic structure: configurable node types and tree, academic years (one ACTIVE per branch), terms and grading periods, rooms, classes with capacity, subjects and per-grade subjects, calendar events.
  - People: students (code from the tenant pattern, encrypted national ID with Egyptian validation, masked display), guardians de-duplicated by phone with parent accounts scoped to their children, enrollments with as-of history, lifecycle (transfer, withdraw, graduate), documents, encrypted medical profile with audited reads, staff with contracts and teachables, admissions pipeline (application → interview → accepted → enrolled).
  - Curriculum: teaching assignments with history (reassign closes the old row), elective groups across classes; teachers' ASSIGNMENTS scope follows their current assignments.
  - Files: encrypted local storage (AES-GCM per file), magic-byte type check, optional ClamAV scan, signed download links, per-module read rules.
  - Imports: xlsx/csv with Arabic or English headers, generated RTL templates, dry run with row-level errors, commit of valid rows as a background job; optional `branchId` option for rows without a branch code.
  - Signed QR student ID cards (CR80 PDF) and `POST /id-cards/verify`; year-end rollover (preview, then promote/retain/graduate in one transaction).
  - 257 backend tests pass, including AT-2.1 `SchoolSetupIT`, AT-2.2 `StudentImportIT` (500 Arabic rows, 7 invalid reported, 493 committed in < 30 s, guardians de-duplicated), AT-2.3 `AssignmentHistoryIT`, `PeopleIT` (parent scope, encrypted medical data, QR round trip, admissions, lifecycle, rollover) and `FilesIT`.
- **Step 2: web** — side navigation filtered by permission, setup wizard (structure tree, year and terms, subjects, classes in bulk), students list and profile (guardians, enrollment history, lifecycle, medical, ID card print), staff, teaching assignments with as-of view and teacher change, import wizard (template, validate, report, commit). 34 Vitest tests pass; walked through in the browser against the dev API in Arabic and English.
- **Step 2: mobile**: home buttons gated by permission and role (students / my children / my card; my classes for teachers), student list and search, profile (masked national ID, guardians), the signed ID card as a PNG with QR, teacher class rosters. Store tests with Ktor MockEngine; 13 JVM tests pass; `assembleDebug` builds.
- **Step 2: desktop**: Students tab (search, profile, print the ID card PDF through the system viewer from a private temp folder cleaned daily), Admissions tab (register at the counter, filter by stage, accept, enroll into a class showing seats). Tabs appear only when the role holds `people:student:view` / `admissions:application:view`. 28 xUnit tests pass.

- **Step 3 Daily operations: backend** (modules `scheduling`, `attendance`, `notification`; platform delayed events and offline sync)
  - Scheduling: bell schedules (period templates with breaks), timetables (draft → published, superseded ones archived), entries with partial unique indexes per teacher, room, class and elective group per slot. A dry-run conflict check returns errors (teacher, room, class, elective against class) and warnings (teacher daily maximum, room smaller than the class); saving a clash returns 409 `schedule-conflict` with the list. Substitutions are checked the same way and notify the substitute.
  - Calendar: lessons with substitutions applied, events and holidays (all-day), for ME / student / teacher / class / room, with per-scope access (parents only their children, teachers only themselves); iCal export (RFC 5545, folded lines).
  - Attendance: daily or per-period sessions (newest mark wins by `takenAt`), record edits with If-Match, office corrections lock a record against teachers, QR gate scans with the signed student card (late after the start plus grace, departure as early leave), excuses from parents (absences become EXCUSED), summaries with attendance rate, staff check-in and check-out.
  - Absence alerts: a delayed `attendance.student-absent` event (3 minutes by default) that a correction, excuse or late arrival cancels; the notifier checks again before telling the guardians (ADR-0014).
  - Notifications: in-app inbox with unread count, push (FCM HTTP v1 when configured) and SMS fallback for guardians without the app, templates ar/en with tenant overrides, preferences and quiet hours, device registration, retries with backoff.
  - Offline sync (ADR-0006): `GET /sync/{collection}` for `timetable` (restarts when the person's classes change), `rosters` (snapshot) and `attendance`; `POST /sync/ops` for `attendance.submit`, `attendance.update` (CONFLICT with the server's record when locked or older) and `staff.check`, each op recorded so a replay answers DUPLICATE.
  - 263 backend tests pass, including AT-3.1 `TimetableConflictIT` (teacher, room and class clashes → 409; a 180-lesson week for 6 classes publishes; calendar, substitutions, holidays, iCal, timetable sync with tombstones) and AT-3.2 `AbsenceNotificationIT` (in-app and fake-FCM push after the delay, SMS for a guardian without the app, a correction suppresses the alert, excuses and QR arrival cancel it, offline ops with CONFLICT and DUPLICATE, staff check-in).
- **Step 3: web** — timetable builder (bell schedule generator, draft timetable, a days × periods grid per class; lessons placed by drag and drop or from the keyboard with arrows, Enter and Delete; every placement is dry-checked so clashes and warnings show before saving; publish), week calendar (mine, or a class, teacher or room for staff; iCal download), attendance (take a class's daily attendance with an idempotency key per attempt, summary with rates, staff check-in and today's list). 38 Vitest tests pass.
- **Step 3: mobile** — offline timetable (saved copy, incremental pull with tombstones, rebuilt when the cursor is rejected), offline attendance (rosters saved on the device, sessions queued as ops before sending, sent once on reconnect, lost replies retried and answered DUPLICATE, office corrections shown), in-app notification inbox for the parent absence alert. Offline data lives in app-private storage (Android files, iOS user defaults) and is cleared on sign-out. 17 JVM tests pass, including AT-3.3 `OfflineAttendanceTest`; `assembleDebug` builds.
- **Step 3: desktop** — Gate tab: a kiosk for USB/Bluetooth barcode scanners (arrival or departure, a double read within 30 s counts once, scans kept while offline and sent later with their original time, the student's name and late minutes shown); Staff attendance tab: check in and out, and today's list for the office. 31 xUnit tests pass.

- **Step 4 Finance: backend** (module `finance`; ADR-0015)
  - Fee items, fee structures per grade and year with installment plans (shares total 100 %, increasing due dates), assignment to classes as a background job (one transaction per student, re-running skips students already billed), optional items, sibling and staff-child discounts applied automatically.
  - Invoices (`INV-YYYY-nnnnnn`), student ledger (append-only), payments with an Idempotency-Key, oldest-due-first allocation or explicit allocations, overpayment refused; gap-free receipts per branch and year; A4 PDF and 80 mm PNG receipts with Arabic shaped by the server.
  - Cashier shifts (float, expected cash, drawer count by denomination, variance), receipt blocks for offline cash, voids and refunds with four-eyes approval, discount rules and grants with approval.
  - Online payment: Paymob (Intention API, HMAC-SHA512 callback) and Fawry (charge API, SHA-256 signatures) behind a gateway port, enabled by configuration; signed webhooks routed to the tenant through a non-RLS routing table, de-duplicated per event; stale checkouts expire.
  - Daily job: overdue marking with one guardian notification, late-fee invoices after the grace period, installment reminders. Receipt notification to guardians.
  - Expenses with categories and approval, exchange rates, payroll v1 (base, sessions × rate, absence deduction), finance reports (daily collections, outstanding, aging, revenue by fee type, discounts, cashier reconciliation, expenses, payroll) as JSON, XLSX (RTL sheet) or PDF.
  - 274 backend tests pass, including AT-4.1 `MoneyPropertyTest` (splits and discounts always add up), AT-4.2 `CashierDayIT` (a cashier day end to end, reversal queue, expenses and payroll), AT-4.3 `ReceiptSequenceIT` (220 concurrent requests, 200 receipts numbered 1–200 with no gaps) and AT-4.4 `GatewayWebhookIT` (fake Paymob, signed callback, replay ignored, bad signature 401, other family's invoice 404).
- **Step 4: web** — Finance page with tabs by permission: the counter (shift open and close with a denomination count, student search with `/`, keyboard ledger: ↑/↓, Space selects, Enter jumps to the amount; collect with an idempotency key per attempt; A4 or 80 mm receipt; statement; void/refund requests), fees (items, structures with installments, assignment job with progress), discounts and the approvals queue (grants and reversals), reports with Excel and PDF export, expenses and payroll with approval, late-fee policy. Money is parsed and shown from integer minor units (Arabic digits accepted). 48 Vitest tests pass.
- **Step 4: mobile** — Fees screen for parents and students: balance, overdue and next installment per child, unpaid invoices oldest first, pay online with the gateways the school enabled (card or wallet opens the gateway page; Fawry shows a reference), one idempotency key per attempt, and the `taallam://payments/return` deep link back into the app. 21 JVM tests pass; `assembleDebug` builds.
- **Step 4: desktop** — Cashier tab: shift open and close with the drawer count, student search (a scanned code opens the student), invoices to tick, collect with F9/Enter, the server's 80 mm receipt sent to the thermal printer as an ESC/POS raster image (opens the cash drawer for cash) or A4 through the viewer. Offline cash: reserved receipt numbers, receipts drawn locally with Avalonia (Arabic shaped), a DPAPI-protected queue sent when the server is back, refused payments kept for review. 42 xUnit tests pass, including AT-4.5 (ESC/POS output equals the golden file).

- **Step 5 Teaching: backend** (modules `curriculum` extended, new `content`; ADR-0016)
  - Syllabi as a unit → lesson → objective tree per subject, grade and year, edited with If-Match; a lesson that is planned or taught cannot be removed (409 `lesson-in-use`); Excel/CSV import (`SYLLABUS`) upserts by code.
  - Teaching plans per class, syllabus and term (week per lesson, approval by office staff), mark taught online with an Idempotency-Key or offline as the `curriculum.mark-taught` sync op, coverage computed on read (BEHIND / ON_TRACK / AHEAD with a tenant tolerance).
  - Content: drafts, immutable published versions per class with `visibleFrom`, view/copy shares between teachers, copy, offline package with SHA-256 and 5-minute signed links; rich documents validated against an allow-list (equations, images by file id, safe links).
  - Homework: targets (classes or chosen students), due date, late policy (accept, penalty per day, reject), resubmission, submissions with files, grading with feedback and return for revision; events `content.published`, `homework.assigned`, `homework.graded`.
  - 279 backend tests pass, including AT-5.1 `CoverageIT` (12 lessons over 6 weeks: 4 taught by week 3 → BEHIND −1.0, 6 → ON_TRACK; sync replay DUPLICATE; teacher scope; import) and `ContentHomeworkIT` (publish to two classes, drafts private, offline package checksums match the downloads, shares, unsafe link refused, idempotent submit, late penalty 10 → 8, REJECT, return for revision).
- **Step 5: web** — Teaching page (plan builder with a week per lesson and even distribution, mark taught, coverage badges and table, syllabus editor), Library (TipTap rich-text editor with KaTeX equations and images, publish to classes, share, copy, version view), Homework (create with late policy, grading with penalty shown, learner hand-in with files). The editor is lazy-loaded. 53 Vitest tests pass.
- **Step 5: mobile** — Lesson plan for teachers (plans and lessons kept on the device, mark taught offline as a queued op, sent once on reconnect, coverage), Lessons (published content, saved for offline reading after each file's size and SHA-256 are checked, opens in airplane mode, native rendering of the rich document), Homework for students (status, task, hand in text, a camera photo or a file on Android; a retry reuses the uploads and the idempotency key). 25 JVM tests pass, including `LearningStoresTest`; `assembleDebug` builds.

- **Step 6 Exams on paper: backend** (new modules `documents` and `assessment`; ADR-0017)
  - Question bank: nine question types with per-type answer rules and rubrics, immutable versions (an edit to an approved question makes a new DRAFT version; exams keep theirs), review (approve, retire, reinstate; no self-approval), teacher scope, search.
  - Imports: Excel/CSV entity `QUESTIONS` through the import engine, and a styled Word template (`GET /questions/import/word-template`, `POST /questions/import/word`) that reports problems per question and saves all or nothing; `$…$` becomes an equation.
  - Exam builder: sections, marks per question, blueprint drawing from approved questions by a seed, templates and copies, submit → approve/return → archive; approval freezes up to six variants generated from SplitMix64 seeds, with answer keys derived from the same permutation.
  - Printing as a job: question paper (draft watermark before approval), answer key, rubric, bubble sheets (corner marks, signed QR), seating plan across rooms and hall lists; PDF through Chromium (Gotenberg or a local Chrome) with vendored KaTeX and page numbers, DOCX for paper, key and hall lists.
  - 288 backend tests pass, including AT-6.1 (`VariantsPropertyTest` over 1,000 seeds, `ExamVariantsIT` with a 20-question Arabic math exam in 3 variants via the API) and AT-6.2 `ExamPdfIT` (Arabic extracted in logical order, "صفحة n من m" on every page, no question split across pages, page-1 snapshot within 3 %, QR decoded from a rendered sheet, seating, hall lists, Word).
- **Step 6: web** — Question bank (filters, editor for all nine types with equations in stem and options, rubric with a running sum, versions, review, Word import with a per-question report) and Exams (create, builder with sections and a bank picker, blueprint, submit/approve/return, variants with answer keys side by side, print panel with classes, rooms and seating preview; the finished job downloads itself). Both pages are lazy-loaded. 57 Vitest tests pass, including AT-6.3 `exam-in-10-min.spec.tsx` (blueprint → submit → approve → variants → print in one scripted session).
- **Step 6: desktop** — Exam printing tab: choose approved exams, documents, classes and exam rooms; each exam × document is rendered in turn, downloaded through its signed path on the API host and opened for printing; per-grade classes, blank sheets, skipped rows with the reason, retry of failed ones, stop. 46 xUnit tests pass.

- **Step 7 Online exams and grades: backend** (online exams in `assessment`, new module `grading`; ADR-0018)
  - Online sittings for approved exams: windows, duration, accommodations (extra time), make-ups, variant per student, one active device (`X-Device-Id`, takeover after 2 min of silence), integrity events, server-clock deadline with an offline grace, autosave as an upsert that keeps the newest answer per question by client sequence, idempotent submit and an auto-submit sweeper.
  - Auto-grading of objective types from the frozen answer key; an essay queue graded with rubrics; online results flow into the gradebook.
  - Gradebook: assessments per teaching assignment and period, mark sheets with `If-Match` and per-row versions, Excel import (entity `MARKS`), workflow DRAFT → SUBMITTED → APPROVED/RETURNED → PUBLISHED with release dates, amendments with four-eyes approval and history. A trigger blocks any change to a published mark outside the amendment path.
  - Pure grade calculator (weights, best-of-N, drop lowest, absent/excused policies, rounding, ranks), versioned schemes with a preview, materialized results with class rank and average, result papers (PDF).
  - Report cards issued as a job, revisions on amendment or appeal, transcripts, and a whole-class print merged into one PDF.
  - Appeals: window, optional fee invoiced through finance and started on payment, remarker not among the graders, decision by someone other than the remarker, acceptance amends the mark, recomputes results and issues a new report card revision.
  - 367 backend tests pass. Acceptance: AT-7.1 `GradeCalculationTest` (74 cases), AT-7.2 `ExamLifecycleIT` (online exam → auto-grade + essay → approve → publish → appeal with and without fee → remark by another teacher → accepted → totals, rank, average and report card revision updated, every step audited; takeover, accommodations and late saves), AT-7.4 `PublishedImmutabilityIT`. AT-7.3 `load/k6/exam-5000.js` is written but not run (k6 is not installed).
- **Step 7: web** — Online exams (player with a local journal, autosave every 3 s, server-time countdown, auto-submit, integrity events; staff: scheduling, live monitor, accommodations, essay queue), Gradebook (keyboard grid, conflict-safe save, workflow, amendments and approvals), Results (own results with the result paper and appeal, class results, report cards, scheme editor, appeal settings) and Appeals. 62 Vitest tests pass.
- **Step 7: mobile** — Exam player for students (answers journalled on the phone first, sent every 3 s and on reconnect; survives an app restart offline; countdown on server time; all nine question types, Arabic-Indic digits; a closed or moved attempt shows its status) and Results for students and parents (exams first, rank and class average, file and withdraw appeals). 29 JVM tests pass, including `ExamStoresTest` (offline answers survive a restart and are sent once, newest sequence wins); `assembleDebug` builds.
- **Step 7: desktop** — Grade entry tab (marks grid in name order, Enter and arrow keys move between marks, paste a column from Excel, Arabic digits and special marks, live statistics, saves only changed rows with the ETag, keeps the teacher's edits through a concurrent save and flags collisions, submit for review) and Report cards tab (issue a new revision for chosen classes as a job, then print each class as one PDF, retry failed classes). 61 xUnit tests pass.
- **Step 8 Communication and support: backend** (new modules `communication` and `support`; ADR-0019)
  - Chat: direct, group, staff, class, class-parents, subject and announcement conversations (context groups resolve their members from enrollments, assignments and guardians), messages with a per-conversation `seq`, idempotent sends by `clientMsgId`, photos, files and voice notes as CHAT files, edits, deletes (tombstones), pins, mentions, read receipts with read counts, mute, block, search, and a contacts list that says who may be messaged now.
  - Real time: STOMP on `/ws` (bearer token on CONNECT, only the user's own queues), presence and typing; fan-out across instances through `pg_notify` (ids only) instead of a broker relay; offline members get the `chat.message` notification.
  - Policy engine per school: who may message whom and when (no student↔student direct chats by default, student→teacher 07:00–21:00, quiet hours 22:00–06:00), supervised conversations with branch supervisors as observers, a profanity filter with Arabic normalization (block, mask or flag), reports and their decision, retention (never below 30 days) and an export job (JSON + PDF) for investigations.
  - Notifications: SUPPORT category; templates for chat, homework (assigned, graded) and content published; support events.
  - Support: tickets (complaint, suggestion, request) with numbers `T-yyyy-nnnnnn`, SLA by priority with an overdue sweep, assignment, internal comments hidden from the requester, satisfaction rating on close; lesson Q&A (classmates' names hidden); individual improvement plans with goals, follow-ups, family visibility and a review reminder.
  - 381 backend tests pass. Acceptance: AT-8.1 `ChatRealtimeIT` (two app instances on one database; a STOMP client on each; one order by seq; receipts, typing, edits and errors cross instances; an idempotent resend; no connection with a forged token), AT-8.2 `ChatPolicyIT` (student→student refused, student→teacher outside the window refused, the supervisor sees the supervised conversation), and AT-8.3 at the protocol level in `ChatRealtimeIT` (admin↔teacher, student↔teacher with the supervisor following, admin↔parent and a class group all deliver live both ways, nobody receives another pair's messages). Also `SupportIT` and `PolicyEngineTest`/`ProfanityTest`.
- **Step 8: web** — Chat (conversation list with unread counts and typing, live messages over a small STOMP client with reconnect and REST fallback, pending/failed states with retry, read receipts, mute, delete, report, new direct or group/class/parents/announcement conversations from the contacts list), notification center with an unread bell in the top bar, Tickets (list with SLA, raise, detail with status, priority, take, internal notes, rating) and Improvement plans (goals and follow-ups editor). The dev server proxies `/ws`. 73 Vitest tests pass, including the STOMP codec and client and `Step8Screens.test.tsx` (live receive, send over STOMP, a policy refusal on the error queue, REST fallback offline, contacts, notifications, tickets).
- **Step 8: mobile** — Chat (live over STOMP on Ktor WebSockets with backoff, REST fallback and gap filling after reconnect, photos from the camera or files, voice notes recorded on Android (AAC, at most 2 minutes, microphone asked on first use) and played back, receipts, typing, delete, report, new direct chats from contacts) and Tickets (raise, follow, comment, rate). Notifications were already there. 35 JVM tests pass, including `ChatStoresTest` (STOMP codec, live send and refusal, a voice note sent once over REST after a failed try without a second upload, gap filling, tickets); `assembleDebug` builds.
- Step 8 has no desktop task.
- **Step 9 Analytics: backend** (new module `analytics`; ADR-0020)
  - Read models projected from events (marks, attendance, homework, online answers, payments) with idempotent upserts; source events enriched (`grades-published` carries the marks, new `attendance.recorded` and `homework.submitted`, `attempt-graded` carries per-question items); `POST /analytics/rebuild` replays the tenant's outbox as a job.
  - Common period filter (EXAM, MONTH, TERM, YEAR, RANGE) on student levels (trend and class average), mastery by unit/lesson/objective, engagement (attendance, homework, exams, content read, app use), subject analytics (average, pass rate, distribution, by class, hardest topics), item analysis (p, D, option counts, flags), teacher evaluation (weights, observations, surveys with a 5-response floor, coverage, punctuality, grading turnaround), dashboards (me, class, grade, branch, institution, finance); XLSX and PDF export.
  - Early warnings (attendance, failing subject, grade drop, missed homework) raised, escalated and resolved per student, sent to the homeroom teacher and supervisors, never shown to families.
  - Public API additions: `CurriculumCoverage`, `CurriculumApi.objectives`, `AttendanceApi.staffStatusCounts`.
  - 387 backend tests pass. Acceptance: AT-9.1 `AnalyticsFilterIT` (EXAM, MONTH, TERM and RANGE against hand-computed numbers on student, subject and teacher reports, the same numbers after a rebuild, XLSX export, scope checks), AT-9.2 `ItemAnalysisTest` (worked 10-student example, partial credit, flags). AT-9.3 `DashboardLoadIT` (p95 about 0.7 s for the slowest dashboard with 5,000 students and 50 concurrent users, on the 32-thread development machine; on GitHub's 4-core runner it is about 10 s, so the target is **not met on a small server** yet). It failed when first measured, by running out of memory, passed after the dashboards moved to SQL aggregation, and became three times faster once the isolation policy was evaluated once per query (V2130, ADR-0020).
  - Completed later: content read and app use in engagement, the subject level's letter (`EngagementIT`).
- **Step 9: web** — Analytics page: dashboards by role (KPIs, bars with the class average, weekly lines, warning list) with a rebuild button for the owner; a student's levels, trend against the class, mastery and engagement; subject analytics with item analysis; teacher evaluation with the weights editor and classroom observations; early warnings; surveys (create, answer). SVG charts with hover, legend and a table view for each. 78 Vitest tests pass (`Step9Screens.test.tsx`); type check and build are clean.
- **Step 9: mobile** — "My progress" dashboard for students, parents (child picker) and teachers, with a range choice, KPI cards, bar rows with a class-average tick and a line chart (Compose Canvas). 37 JVM tests pass (`AnalyticsStoreTest`); `assembleDebug` builds.
- Step 9 has no desktop task.

- **Step 10 Tutoring: backend** (new module `booking`; ADR-0021)
  - Offerings, sessions, booking with holds, waitlist and promotion, monthly packages, cancellation bands, signed check-in codes (also as an image), teacher settlements; outside learners with OTP sign-up and guardian consent; a public catalog.
  - Acceptance: AT-10.1 `ExternalLearnerJourneyIT` (register, book, pay, check in, settle) and AT-10.2 `WaitlistIT`.
- **Step 10: web** — public catalog with sign-up (`/catalog?tenant=<code>`), my bookings, offerings, front desk, settlements. 84 Vitest tests pass. The catalog and the offerings were looked at in a browser with the demo center; booking and payment there were not.
- **Step 10: mobile** — catalog, booking, my bookings with the check-in code, guardian consent. 40 JVM tests pass; `assembleDebug` builds. Not run on a device.
- **Step 10: desktop** — tutoring desk: sessions, check-in by scanner, hand-off to the cashier. 64 tests pass.

- **Step 11 Nursery, university, platform: backend** (new modules `nursery`, `university`, `backoffice`; ADR-0022)
  - Platform console as a tenant of its own (`taallam-platform`), onboarding job with a template per institution type, plans that limit modules, nightly usage, platform invoices, support access that the institution approves and can end, every support request in its audit log.
  - Nursery: daily reports sent at a set time, milestones, incidents, pickup with a one-time code or photo. University: catalog, prerequisite expressions, registration with waitlist, letters, GPA and standing.
  - Acceptance: AT-11.1 `OnboardingIT` (nursery, university, tutoring center from templates only), AT-11.2 `PrerequisiteIT`, AT-11.3 `ImpersonationIT`.
- **Step 11: clients** — web: platform console, support access, nursery, pickup, university. Mobile: nursery for families, course registration. Desktop: pickup desk. White label: Android flavors from `mobile/brands`, web colors from the branding, workflow `white-label.yml` (not run yet).
- **Step 12 Add-ons and AI: backend** (new modules `addons` and `ai`; ADR-0023)
  - Transport, library, inventory and point of sale, HR leave into payroll, canteen wallet, events and trips, certificates, forms and surveys, live classes (Jitsi, Zoom); `finance.counter_sale` for money taken at a counter.
  - AI question drafts with Claude, after the owner accepts the terms; drafts wait for approval and the request carries teaching material only.
  - Acceptance: `AddonsIT` (AT-12.x, one test or more per add-on) and `AiQuestionDraftIT` (AT-12.AI).
- **Step 12: web** — a screen for each add-on and AI drafts in the question bank.
- **Step 12: mobile** — bus (families follow it, the driver reports from the phone only after asking for it) and canteen wallet.
- **Step 12: desktop** — one till for the store and the canteen with a thermal receipt. 73 xUnit tests pass.
- **Demo institutions** — `DemoData` builds a school, a nursery, a tutoring center and a university through the public API; `DemoTenantsIT` checks each one's main path and that none sees another's data.
- **Browser check of Steps 10–12** (development server, demo data): signed in as the school's owner, a father (375 px wide), the owners of the nursery, the center and the university, and the platform operator. It found three faults that the tests had not, now fixed:
  - Times used the device's zone on many web screens, and forms read them in it. Everything now goes through `web/apps/portal/src/lib/time.ts` in the institution's zone; the public branding carries `timeZone`.
  - The chat client could open two sockets when it was restarted before its token arrived.
  - After signing out, the next person landed on the last page of the previous account.

- **After Step 12** (2026-12-10)
  - **Run modes** (ADR-0024): `taallam.mode` is stage (one tap), beta (production's sign-in without its guards) or production (the default). Isolation, permissions, encryption and audit are the same in all three.
  - **New look** on web, desktop and mobile: a home page in a grid, search over pages and students (`Ctrl K` on web), shared Lucide icons (`tools/icons.mjs`), light and dark.
  - **Student and parent apps** (ADR-0025): sign-in by phone without naming the institution, the session kept in the Keystore or Keychain, a home page with today's lessons, homework, attendance and the next exam, and the exam dates of a parent's children (`GET /students/{id}/exams`). Looked at on an Android emulator in Arabic, light and dark: sign-in by one tap and by phone (a student of two institutions), timetable, homework, starting an exam, results, level, attendance, chat list, fees, bus, canteen and tickets.
  - **Announcements** (`/announcements`, module `communication`) and **personal data requests** (`/privacy/requests`, module `support`, Law 151/2020) were in the contract without an implementation; both are built with a web page. Requests fall due after six working days; counsel should confirm that period. Email and WhatsApp announcements answer `channel-not-available`.
  - **Demonstration data for every feature**: `DemoSchool`, `DemoInstitutions`. Each part is filled through the public API; a part that fails is logged and the rest goes on. `DemoTenantsIT` requires that none fails.
  - Fixed: the QR check in `PeopleIT` failed now and then (it failed on GitHub) because ZXing's detector for photographs misses about one whole card in seventy; the test now reads the code from its place on the card (400 of 400 random cards read).

- **The five areas that were only in the contract** (2026-12-11, ADR-0026). Every operation in the contract is now served.
  - **Question pools** (`/question-pools`, module `assessment`): sets of one subject's questions; a blueprint rule may draw from one (`poolId`). Web: Question bank → Question pools, and a column in the exam's blueprint.
  - **Global search** (`/search`, new module `reporting`): students, guardians, staff, classes, subjects, content, questions, invoices and receipts, each module answering with its own access rules. Web: `Ctrl K`.
  - **Report builder and export** (`/reports`, `/exports`): nine sources (students, staff, classes, attendance, homework, results, invoices, payments, tickets), grouping, figures, filters, sorting, a live preview, sharing with roles, Excel, CSV and PDF files. Web: Reports and export.
  - **Document templates** (`/document-templates`, module `documents`): exam papers, report card, transcript, receipts, ID card and certificate. Web: Document templates, owner only.
  - Demonstration data: two pools, four shared reports and the school's own report card.
  - Looked at in the browser: search, a saved report and the builder, the template list and the PDF preview of a report card, a question pool; the report at phone width too.
  - Fixed: "today" was taken from the machine's zone in some places and from UTC in others, so a role given between midnight and 2 am in Egypt did not work until then, and a first start at that hour created no demonstration data. The injected clock now carries the country's zone (`taallam.time-zone`, default `Africa/Cairo`) and `ArchitectureTest` refuses `LocalDate.now()` without it.
  - Fixed: early warnings had no notification text, so where a branch had a supervisor or manager the warning itself was rolled back and lost. `ArchitectureTest` now requires an Arabic and an English text for every notification.
  - Fixed: the demonstration chats depended on the hour the data was created. After 9 pm some were missing and `DemoTenantsIT` failed.

- **Production on one server, moderation, lesson questions, faster dashboards (2026-12-11)**
  - `infra/deploy`: Compose files for a production server with HTTPS, generated secrets, encrypted backups and a tested restore (ADR-0027). Docker is not on the development machine; the `deploy` workflow on GitHub builds and runs it. ClamAV and a public certificate were not tried.
  - Web: chat reports, conversation copies for an investigation and the chat rules; questions on a lesson. `MessageReport.reporterName` and `LessonQuestion.lessonTitle` were added to the contract.
  - Dashboards are kept for 30 seconds per institution, scope and permissions (ADR-0020); AT-9.3 now passes on four cores and runs on GitHub.
  - Fixed: students and parents saw "Plans and syllabus" in the web menu, a page they could never load.
- **Last full runs** — backend 445 tests and web 127 (2026-12-11); desktop 75, mobile 61 JVM tests (2026-12-10), and the debug builds of the three Taallam and three Demo apps.

## In progress
- Nothing. Steps 1–12 are built; what is left needs outside input, devices or a Mac (see Next).

## Next
0. Reports follow-ups: aggregation in SQL for very large institutions (the row limit answers `report-too-large` today); DOCX files are not offered; templates for invoices, statements and payslips when the server prints them.
1. Phase exit: run all acceptance tests in CI on the release branch. The repository is public at https://github.com/aboudmahmoud/taallam; see its Actions tab for the state of the workflows.
2. Step 1 follow-ups:
   - Create the iOS Xcode host project (needs macOS).
   - Route OTP codes through the notification SMS gateway once the vendor is chosen (Q3); dev builds write OTPs to the log.
3. Step 3 follow-ups:
   - Mobile camera QR scanning and receiving push messages need the CameraX/ML Kit and Firebase Messaging (APNs on iOS) SDKs and a Firebase project; until then the gate is scanned at the desktop kiosk and the mobile app shows alerts in its inbox. The device registration API (`POST /devices`) and server-side FCM sending are in place.
   - Check on a device that offline attendance works after the app is restarted without a connection (the session is kept now).
   - Add the RabbitMQ outbox transport.
4. Step 4 follow-ups:
   - Merchant accounts for Paymob and Fawry (Q2), then a test against each sandbox; refunds through the gateway APIs.
   - Egyptian e-invoicing (ETA) for schools that need it.
   - iOS: register the `taallam` URL scheme in the Xcode host project.
   - Payroll tax and social insurance once Q6 is answered.
   - An automated check of the Avalonia receipt renderer (it is built and wired, but only the ESC/POS encoding is tested).
5. Step 5 follow-ups:
   - AT-5.2's airplane-mode check on a device (manual or instrumented); the store-level offline read is covered by `LearningStoresTest`.
   - Notification consumers for `content.published`, `homework.assigned` and `homework.graded` (the events are published).
   - The gradebook (M16, Step 7) consumes `homework.graded`.
   - iOS camera/file picker for homework (needs the Xcode host); iOS students can hand in text meanwhile.
   - Typeset equations on mobile (shown as LaTeX source today).
   - Split the web main bundle (540 kB) further.
6. Step 6 follow-ups:
   - Run `ExamPdfIT` against Gotenberg in CI (it uses a local Chrome or Edge today and is skipped where none is installed), and record the page-1 snapshot there.
   - Equations in Word exports are LaTeX text; convert to Office Math (OMML) if schools edit math exams in Word.
   - Question images in Word imports (the importer reads text, styles and equations; pictures are ignored).
   - Mobile has no Step 6 screens by design (6.6 web, 6.7 desktop).
   - Scanning filled bubble sheets (OMR) is not built yet: the sheets carry signed QR codes and corner marks for it, but Step 7 marks paper exams through the grid and the Excel import.
   - The `ExamApproved` event (`assessment.exam-approved`) has no consumer yet.
7. Step 7 follow-ups:
   - Run AT-7.3 (`load/k6/seed-exam.mjs` then `k6 run load/k6/exam-5000.js`) on a machine with k6 and a production-like database; put the Redis stream of ADR-0007 in front of the upsert only if p95 autosave misses 150 ms.
   - The web Results page prints report cards one student at a time; add the class print (`GET /report-cards/print`) there as on the desktop.
   - Mobile shows equations in exam questions as LaTeX source (as in lessons).
   - iOS: the exam player needs the Xcode host project.

8. Step 8 follow-ups:
   - AT-8.3 on devices: the four pairs are proven over the same STOMP protocol in `ChatRealtimeIT` and each client against fakes; a run with a browser and a phone against one server is still to do.
   - iOS voice notes and photos in chat (AVAudioRecorder, PHPicker) need the Xcode host project; iOS hides the buttons meanwhile.
   - Push for chat on phones needs Firebase (same item as Step 3); offline members get the in-app notification.
   - Lesson Q&A screens on mobile. On the web a student reaches the questions from the lesson's material in the library; lessons without material have no link for students yet.

9. Step 9 follow-ups:
   - Repeat AT-9.3 with `load/k6/dashboards-5000.js` on production-like hardware; `DashboardLoadIT` measures it on the development machine.
   - Marks published before Step 9 carry no marks in their event, so analytics starts empty for them; republish those batches or add a one-off backfill for tenants that were live earlier.

10. Steps 11 and 12 follow-ups:
   - Only the student and parent apps were run, on an emulator; the teacher's app, the branded apps, iOS and the desktop tutoring desk and pickup screens were not looked at on screen.
   - AI was tested with a fake model only; a call to Claude needs a key. The Zoom adapter was tested against a local stand-in for its API (`MeetingProvidersTest`), never against Zoom.
   - iOS: following the bus works in shared code, reporting its position needs the Xcode host project. Branded iOS apps need a Mac and Q10.
   - Give each branded app its own payment-return scheme before two of them can be on one phone (ADR-0022).
   - Google Meet and Teams adapters.
   - Run `white-label.yml` with a signing key.

## Deviations from the design (recorded)
- Test JVMs run with `-Xshare:off`. It was added against the intermittent native crash described in the environment notes, and did not cure it.
- Step 10: the waitlist is bookings with status `WAITLISTED`, not a separate table (ADR-0021). Contract addition: `GET /tutoring/bookings/{id}/qr`.
- Fixed while testing Step 9: creating a grading scheme always failed with a 500 (Step 7; no test covered creating one). `EngagementIT` covers it now.
- `GET /structure/nodes/{id}/subjects` was added to the contract while building the setup wizard.
- Identity uses a first-party token service instead of Spring Authorization Server (ADR-0013).
- The planned `web-support`, `persistence-support` and `messaging-support` libraries are merged into `platform-core`; `build-logic` convention plugins are deferred (the root `subprojects {}` block is used meanwhile).
- The web project uses npm workspaces instead of pnpm (pnpm is not installed); for now there is one app, `apps/portal`, and its packages will be split out when a second app needs them.
- Integration tests use embedded PostgreSQL (zonky) because Docker is not available; Testcontainers can replace it in CI without changing the tests.
- Mobile: one `shared` KMP module plus `androidApp`, because AGP 9 does not allow the KMP plugin in an application module. The planned `core/*` and `feature/*` split happens as features arrive.
- Desktop: `Taallam.Desktop.Core` currently also holds the API client and localization; `ApiClient`, `Data` and `Devices` projects are split out when offline sync and printing arrive (Steps 6 and 8).
- The desktop shell keeps tokens in memory only, on purpose, for shared front-office PCs. Mobile keeps the session in the Keystore or Keychain (ADR-0025).
- Step 3 additions to the contract: `GET /calendar/ical` and `allDay` on `CalendarOccurrence`. Domain and conflict problems now carry extra properties (for example `conflicts` on 409 `schedule-conflict`).
- Delayed events (`platform.delayed_event`) were added for the absence alert delay; the notification module was pulled forward from Step 8 because Step 3 needs it (ADR-0014).
- Staff QR badges are not supported yet: `POST /staff-attendance` with a QR payload answers 422 `staff-badge-unsupported`; staff check in from their own account or at the office.
- Idempotency keys are purged after 24 hours and sync-op records after 30 days, through delete-only row-level-security policies for the purge job instead of a security-definer function.
- `JobsConfig` now injects the job executor into the beans that use it; calling the `@Bean` method directly had created extra thread pools.
- Step 4 additions to the contract: `GET /payment-reversals` (the approvals queue), `GET /payment-gateways`, `/expense-categories`, `POST /expenses/{id}/review`, `GET|PUT /finance/settings`, `KIOSK` as a payment method and `currency` on `TabularReport`.
- The web permission check accepts a wildcard on the required side (`can("finance:*:view")` = holds any finance view permission), used for the Finance menu entry.
- Desktop printing and the offline cash book live in `Taallam.Desktop.Core` (`Printing`, `Finance` folders) for now, like the API client.
- Repository class names in the attendance module carry an `Attendance` prefix: Spring Data registers repositories by simple class name across modules, and `SessionRepository` clashed with identity's.

- Step 5 additions to the contract: `GET|PUT /curriculum/settings`, `GET /teaching-plans/{id}/deliveries`, the `Attachment` schema, `studentId` on submissions (for staff entering paper work), `RETURNED` as a submission status, raw mark and penalty on graded submissions.
- `FilesApi` gained `signedLink` and `infos` (with SHA-256), and `CurriculumApi` gained `lessons` and `units`, for the content and homework modules.
- Parents view homework but cannot hand it in (`homework:submission:create` is for learners in the permission matrix).
- Migration numbering: a new module's migrations are numbered above the highest version applied anywhere (V1300 curriculum, V1310 content; ADR-0016).
- Step 7: autosave is a PostgreSQL upsert keyed by client sequence instead of the Redis stream and drainer of ADR-0007 (ADR-0018); k6 is not installed, so AT-7.3 has not been run here.
- Step 7 additions to the contract: `X-Device-Id` on answer, event and submit calls (409 when another device holds the attempt); `GET /assessments/{id}/workflow` (events), `/mark-amendments` and their decision, `GET|PUT /grading/settings`, `GET /report-cards/print`; the marks import moved to `/imports` (entity `MARKS`); appeals may name the assessment and student instead of the mark id; extra read-only fields on sittings, papers, results and appeals.
- Step 8: chat fans out across instances with PostgreSQL `LISTEN/NOTIFY` and an in-process simple broker per instance instead of a RabbitMQ STOMP broker relay (ADR-0019); presence is a table refreshed every 30 s.
- Step 9: analytics reads only events (plus public APIs for labels and live inputs) and rebuilds by replaying the outbox (ADR-0020). Early warnings are staff-only. Contract additions: `GET/POST /surveys`, `GET /surveys/{id}/teachers`, `POST /analytics/rebuild` (permission `analytics:model:rebuild`), the `Survey` schema, and extra read-only fields on `EarlyWarning`, `TeacherEvaluation`, `SubjectAnalytics` and `Dashboard`; `periodRef` also accepts a term or year id.
- Step 8 additions to the contract: `GET /conversations/{id}`, `GET /chat/contacts`, `DELETE /chat/blocks/{userId}`, `POST /chat/moderation/reports/{id}/decision`, `GET /tickets/{id}`; `lastReadSeq` and `members` on conversations, `supervisorRoles` on the chat policy, the `ChatEvent` and `SendAck` frame schemas, `TicketComment`; improvement-plan goals are stored as one jsonb document per plan.
- Teachers hold `support:ticket:update` (for tickets assigned to them); existing tenants got it through `V1701`.
- Mobile uses `kotlinx-datetime` to compute the school's date in the tenant time zone, and a common-code SHA-256 (tested against the FIPS vectors) for download checks.

## How to run
- Backend: see [the README](../README.md#2-تشغيل-الخادم) and [laravel-backend/README.md](../laravel-backend/README.md).

- AI question drafts: on a server set `TAALLAM_AI_API_KEY`. On a developer's machine run `ant auth login` and start with `taallam.ai.use-environment=true`. The owner then accepts the terms in the question bank.

- Live classes: set `TAALLAM_JITSI_URL`, or `TAALLAM_ZOOM_ACCOUNT_ID`, `TAALLAM_ZOOM_CLIENT_ID` and `TAALLAM_ZOOM_CLIENT_SECRET`. Only the demo school has the module on; the platform operator can switch it on for the others.

- Web:

  ```
  cd web
  npm install
  npm run dev
  ```

  The portal opens on http://localhost:5173 and proxies `/api` to port 8080. Run its tests with `npm test`.

- Desktop:

  ```
  cd desktop
  dotnet test --solution Taallam.Desktop.sln
  dotnet run --project src/Taallam.Desktop
  ```

  For the cashier's thermal printer, set `ReceiptPrinter` in `appsettings.json` to `tcp://<printer-ip>:9100` or to a Windows printer share such as `\\localhost\Thermal` (shared with the "Generic / Text Only" driver). After an intended change to the receipt encoding, regenerate the golden file with `UPDATE_GOLDEN=1`.

- Online payment in development: set `TAALLAM_FINANCE_PAYMOB_SECRETKEY`, `TAALLAM_FINANCE_PAYMOB_PUBLICKEY`, `TAALLAM_FINANCE_PAYMOB_HMACSECRET` and `TAALLAM_FINANCE_PAYMOB_CARDINTEGRATIONID` (or the `taallam.finance.fawry.*` merchant code and secure key) in the environment, and `TAALLAM_FINANCE_PUBLICBASEURL` to an address the gateway can reach. Without them the gateways are off and the apps hide online payment.

- Mobile:

  ```
  cd mobile
  ./gradlew :shared:jvmTest :androidApp:assembleTaallamStudentDebug :androidApp:assembleTaallamParentDebug :androidApp:assembleTaallamAllDebug
  ```

  The emulator reaches the dev API at `10.0.2.2:8080`.

- Exam load test (AT-7.3, needs k6): seed students and a sitting against a running API, then run the scenario. The password for the seeded students comes from the environment and is never stored:

  ```
  LOAD_STUDENT_PASSWORD=<choose one> node load/k6/seed-exam.mjs --base <api url> --tenant <code> --token <owner access token> --exam <examId> --year <yearId> --classes <classId,...>
  BASE_URL=<api url> LOAD_STUDENT_PASSWORD=<same> k6 run load/k6/exam-5000.js
  ```

## Open questions (from 01-requirements §4)
- Q1 tracks or multiple schemes per class
- Q2 payment gateways
- Q3 SMS/WhatsApp vendor
- Q4 hosting region and data residency
- Q5 rank visibility
- Q6 payroll depth
- Q7 in-house auth server vs Keycloak (answered for v1 by ADR-0013)
- Q8 on-prem licensing
- Q9 corrected-paper source
- Q10 white-label iOS distribution

## Environment notes
- The `:app:test` JVM used to die with a native access violation (0xC0000005), leaving no crash report. Measured on full runs: 4 of 6 crashed with `spring.threads.virtual.enabled=true` (whatever `-XX:UseAVX=2` or `-XX:TieredStopAtLevel=1`), 0 of 10 with it off. Virtual threads are therefore off by default (`TAALLAM_VIRTUAL_THREADS=true` turns them on); try them again on a newer JDK. The exact JVM defect is not identified.
- JDK 21 (Temurin) is installed. Bash sessions need `JAVA_HOME="C:/Program Files/Eclipse Adoptium/jdk-21.0.13.10002-hotspot"`.
- Docker, Python and pnpm are not installed. The .NET 10 SDK and the Android SDK (platforms 35–37) are present.
- Step 6 aligned the paper-exam part of the contract with the implementation: `/questions/{id}/review` and `/versions`, the Word import endpoints, `/exams/{id}/structure`, `/blueprint`, `/copy`, `GET /exams/{id}/variants` and `/exams/{id}/seating` replace the drafted `approve`, `generate`, `submit`, `POST variants` and sitting-level seating endpoints; `ExamStatus` has no `RETURNED` (a returned exam is a DRAFT with a review note). The online-exam paths were aligned in Step 7 (see the deviations above).
- Templates for exam documents are defined in code (no `doc_template` table yet), and question options live in the version's jsonb rather than a separate table.
- AT-6.3 is a scripted Vitest flow against a stateful fake server (like the earlier web acceptance tests), not a Playwright run against a live server.
- Integration tests that compare against "today" use the school's date (`schoolToday()`, Africa/Cairo); the test JVM stays in UTC, and the two dates differ between 22:00 and 24:00 UTC.
