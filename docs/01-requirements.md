# Ta'allam (تعلم) — Requirements Summary

Status: Draft 1 · 2026-12-09 · Owner: Architecture

This document condenses the product specification into per-module requirements, records the assumptions we build on,
challenges risky parts of the specification, and lists the open questions that would cause cross-module rework if guessed wrong.

---

## 0. Challenges to the specification (read first)

These are places where the specification is risky, missing something, or better done another way. Each has a proposed
resolution that the build follows unless overruled.

| # | Issue | Why it matters | Proposed resolution |
|---|-------|----------------|---------------------|
| C1 | **"Whole system, M1–M35 on four clients, one phase, no approval gates."** | 35 modules × 4 clients is several hundred person-months. A single ungated phase hides slippage until the end and produces four half-finished clients instead of one usable product. | Keep the build order but treat each step's "Done when" as an internal release gate verified by automated acceptance tests. Ship the **web client feature-complete first**, mobile for role-critical flows (teacher, student, parent), desktop only for front-office flows. Not every module needs every client (see §2 client-coverage matrix). |
| C2 | **Desktop client re-implements screens already on web.** | Triplicates UI work for admin flows. | Desktop scope is strictly front office (admissions, cashier, bulk grade entry, printing, ID cards). Everything else is web. |
| C3 | **RLS + "dedicated DB or on-prem" from day one.** | Supporting three topologies multiplies ops testing. | One codebase, one schema. Shared-DB-with-RLS is the default; dedicated DB is the same schema with one tenant row; on-prem is the dedicated topology with an offline licence. See ADR-0002. |
| C4 | **5,000 concurrent exam submitters per tenant with "no lost answers".** | Writing every keystroke to PostgreSQL synchronously will not hold p95. | Answers are autosaved to Redis Streams (append-only, per-attempt) and persisted asynchronously in batches; final submission is a synchronous, idempotent write. Clients keep a local journal and re-send until acknowledged. See ADR-0007. |
| C5 | **Student–teacher chat for minors.** | Child-safeguarding risk; legal exposure under Law 151/2020. | Default policy: students may message teachers **only inside class/subject groups or 1:1 threads that are always supervisor-visible**; no student↔student DMs by default; quiet hours on by default (21:00–07:00). Chat is behind a feature flag per tenant. |
| C6 | **AI question generation.** | Data leaving the tenant to a third-party LLM; hallucinated questions. | Off by default; per-tenant opt-in with explicit DPA acknowledgement; no student PII is ever sent; generated items land in a "draft" state that requires a teacher to approve. |
| C7 | **Bubble answer sheets "for scanning".** | Spec has no scanner/OMR engine. OMR is a product in itself. | Deliver printable bubble sheets with QR + alignment marks and a **web/mobile camera OMR** based on OpenCV in a separate `omr` worker. Flagged as a risk; fall back to manual bulk entry. |
| C8 | **Tax e-invoicing (Egyptian Tax Authority).** | ETA e-invoice/e-receipt integration requires a signing token/HSM and is regulated. | Build the integration point (port + outbox event + document mapping) only; the ETA adapter is a separate deliverable once a customer requires it. Educational services' VAT treatment must be confirmed by the customer's accountant. |
| C9 | **Bus tracking (M34)** | Needs driver devices and live GPS ingestion. | Driver app = a role in the mobile app posting location every 15 s over WebSocket; parent sees ETA. No hardware integration. |
| C10 | **Hijri dates.** | Umm al-Qura vs. tabular calendars differ. | Display-only, using the platform's Islamic-Umalqura calendar (ICU / `java.time.chrono.HijrahDate`); storage always Gregorian UTC. |
| C11 | **"Under 10 minutes" exam build** is a UX target, not a functional requirement. | Needs a measurable test. | Acceptance test: scripted Playwright run builds a 20-question blueprint exam and exports PDF; timed usability test with 3 real teachers before release. |
| C12 | **Missing: data migration from incumbent systems** (e.g., spreadsheets, other SIS). | Every sale starts with migration. | Covered by the generic import framework in M35 (Excel/CSV templates per entity with dry-run validation report). |
| C13 | **Missing: academic-year rollover** as a single orchestrated operation. | Promotion, fee re-assignment, roster rebuild, and archive must be atomic from the user's view. | Add a "Year-end rollover wizard" saga in M1/M2 with preview, run and per-student exceptions. |
| C14 | **Missing: parental consent records and age thresholds.** | Law 151 requires legal basis; children cannot consent. | Consent ledger in Identity: guardian consent per purpose (photos, chat, analytics, AI), versioned policy text, revocable. |
| C15 | **Performance target "p95 < 300 ms for read APIs"** is unrealistic for report-style reads (PDF, exports). | | Applies to interactive JSON reads. Exports and PDFs are async jobs with progress and a download link. |
| C16 | **Toolchain.** The build machine currently has .NET 10 and Node 26 but **no JDK or Gradle**. | Backend cannot compile locally. | Gradle wrapper is committed; JDK 21 LTS (or 25 LTS) must be installed, or builds run in Docker/CI. Recorded in PROGRESS open questions. |

---

## 1. Global assumptions

- A1. **Tenant = institution (legal customer).** A tenant has 1..n branches. Users belong to one tenant; platform staff are tenant-less.
- A2. A **person** may hold many **role assignments** (role + scope) in one tenant. A parent with children at two different tenants has two accounts linked by phone number (cross-tenant identity linking is out of scope for v1).
- A3. Academic structure is a **typed tree**: `Institution → Branch → Stage → Grade → Class(Section)`; universities use `Faculty → Department → Program → Level`. The node types and their labels are tenant configuration (e.g., "Stage" = "مرحلة").
- A4. The **academic calendar** is `AcademicYear → Term → GradingPeriod` where grading periods are typed (`MONTH`, `TERM`, `CUSTOM`) and may overlap.
- A5. All timestamps stored as `timestamptz` UTC. Dates without time (birth date, due date) stored as `date` interpreted in the tenant time zone.
- A6. Money is `bigint` minor units + `char(3)` ISO 4217 code (M21). EGP has 2 minor digits (piastres).
- A7. Student codes are unique per tenant, generated by a configurable pattern (e.g., `{YY}{BRANCH}{SEQ:5}`).
- A8. Arabic is the default UI language; every tenant can set a default and each user may override.
- A9. Phone numbers stored in E.164. Egyptian national ID (14 digits) is optional, encrypted at rest, never shown in lists.
- A10. A "published" grade or "posted" financial entry is immutable; corrections are amendments or reversals with an audit record.
- A11. Feature flags are per tenant and per plan; a module disabled for a tenant returns `404` on its routes and is hidden in clients.
- A12. Week starts Saturday in Egypt for timetables; weekend days are tenant configuration.

---

## 2. Client coverage matrix

`●` full · `◐` read / role-critical subset · `—` not on this client

| Module | Web | Mobile | Desktop |
|---|---|---|---|
| M1 Setup | ● | — | ◐ (read) |
| M2 Students / admissions | ● | ◐ (profile, QR card) | ● |
| M3 Staff | ● | ◐ | ◐ |
| M4 Assignment | ● | ◐ | — |
| M5 Curriculum | ● | ● (teacher mark taught; student/parent view) | — |
| M6 Content | ● | ● (offline reading) | — |
| M7 Homework | ● | ● | — |
| M8 Timetable | ● | ◐ (view, reminders) | ◐ |
| M9 Attendance | ● | ● (teacher, QR) | ◐ (gate QR scanner) |
| M10 Support | ● | ● | — |
| M11–M12 Question bank / exam builder | ● | — | — |
| M13 Exam printing | ● | — | ● |
| M14 Online exams | ● | ● | — |
| M15 Grade entry | ● | ◐ (quick entry) | ● (bulk) |
| M16 Grade calculation | ● (config) | — | — |
| M17 Results | ● | ● | ● (print report cards) |
| M18 Appeals | ● | ● | — |
| M19–M22 Finance | ● | ◐ (parent pays, sees ledger) | ● (cashier) |
| M23–M25 Chat / notifications | ● | ● | ◐ (notifications) |
| M26 Tutoring | ● | ● | ◐ (check-in, cashier) |
| M27–M30 Analytics | ● | ● | — |
| M31 Nursery | ● | ● | ◐ (pickup verification) |
| M32 University | ● | ● | — |
| M33 Platform admin | ● | — | — |
| M34 Add-ons | ● | ◐ (bus, canteen balance) | ◐ (POS) |
| M35 Cross-cutting | ● | ◐ (search) | ◐ (search) |

---

## 3. Per-module requirements

Notation: **R** = requirement (testable), **A** = module-specific assumption.

### M1 Tenant and institution setup
- R1.1 Create/edit tenant profile: names (ar/en), logo, colors, document header/footer, currency, locale, time zone, weekend, numeral style, calendar display.
- R1.2 Branches with address, contact, own receipt sequence and own header override.
- R1.3 Academic years (one `ACTIVE`, many `PLANNED`/`CLOSED`), terms, typed grading periods.
- R1.4 Configurable structure tree (node types, labels, ordering); classes/sections with capacity and homeroom teacher.
- R1.5 Rooms (capacity, type: classroom, lab, hall, online).
- R1.6 Subjects (code, names, credit hours optional, category core/elective/activity, per-grade applicability).
- R1.7 Year-end rollover wizard (C13).
- A1.1 Exactly one active academic year per branch at a time.

### M2 Student information
- R2.1 Student profile, guardians (many, with relation, primary, financial responsibility, pickup authority), sibling links derived through shared guardians.
- R2.2 Documents with type, expiry and verification status; medical notes visible to a permissioned subset.
- R2.3 Enrollment history per year (class, status: `ENROLLED`, `PROMOTED`, `RETAINED`, `TRANSFERRED_OUT`, `WITHDRAWN`, `GRADUATED`).
- R2.4 Student code + QR ID card (signed payload, not raw ID).
- R2.5 Admissions pipeline with configurable stages (default: application → interview → accepted → enrolled), documents checklist, interview scheduling, application fee.
- R2.6 Bulk import from Excel/CSV with dry run, row-level validation report and partial commit option. 500 rows < 30 s.
- R2.7 Promotion, transfer (between branches = internal; out = external with transcript), withdrawal, alumni.

### M3 Staff
- R3.1 Staff profile, qualifications, contracts (type, start/end, salary basis: monthly / per session / mixed).
- R3.2 Teachable subjects and grades; max weekly periods; current workload computed from M4/M8.

### M4 Teacher–subject–student assignment
- R4.1 Teaching assignment = (teacher, subject, class **or** elective group, academic year, valid_from, valid_to, role primary/assistant).
- R4.2 Elective groups across classes.
- R4.3 Roster per assignment resolved at a point in time; history kept on teacher change (valid_to closes the old row).
- R4.4 Data scoping for teachers is derived from active assignments.

### M5 Curriculum and syllabus tracking
- R5.1 Syllabus tree per subject & grade: units → lessons → learning objectives (codes, ar/en).
- R5.2 Term plan and weekly plan per (subject, class): lesson → planned week/date.
- R5.3 Teacher marks lesson as taught (date, period, notes). Mobile offline capable.
- R5.4 Coverage view: planned vs taught per class & teacher, status `AHEAD`/`ON_TRACK`/`BEHIND` with tenant-configurable tolerance (default ±1 week).

### M6 Learning content
- R6.1 Rich-text authoring (ProseMirror/TipTap JSON document model) with LaTeX (KaTeX), images, PDF, video links, attachments.
- R6.2 Library by subject/unit/lesson; publish to classes; versions (immutable published versions); share with teachers (view/copy).
- R6.3 Mobile offline reading of published content (download package per lesson).

### M7 Homework and assignments
- R7.1 Create with due date, max marks, attachments, target classes/students, late policy (`ACCEPT`, `ACCEPT_WITH_PENALTY%/day`, `REJECT`).
- R7.2 Student submits files/photos/text; resubmission until due if allowed.
- R7.3 Teacher grades with feedback/annotations; grade flows into M16 category "homework".

### M8 Timetable and scheduling
- R8.1 Period templates per branch/day; timetable entries (class, subject, teacher, room, day, period, valid range).
- R8.2 Hard conflict detection: teacher, room, class double-booking. Soft warnings: teacher max periods/day.
- R8.3 Substitutions per date with reason; notify affected.
- R8.4 Calendar views per student, teacher, class, room; institution calendar (holidays, events, exam schedule).
- R8.5 Private/extra lessons (feeds M26). Reminders N minutes before session.
- A8.1 Automatic timetable *generation* is out of v1 scope; the builder is manual with conflict detection (spec does not ask for a solver).

### M9 Attendance
- R9.1 Daily (homeroom) and per-period modes per tenant/grade.
- R9.2 Statuses: `PRESENT`, `ABSENT`, `LATE`, `EXCUSED`, `EARLY_LEAVE`; excuse documents.
- R9.3 QR scan (student card at gate or teacher scans) and teacher roster on mobile; offline queue.
- R9.4 Absence → parent notification within 5 minutes of submission (configurable delay to allow corrections).
- R9.5 Staff attendance (check-in/out, QR or desktop kiosk).

### M10 Student support
- R10.1 Portal aggregates (timetable, homework, materials, results, fees, appeals).
- R10.2 Per-lesson Q&A threads (student → teacher).
- R10.3 Tickets (complaint/suggestion) with category, assignee, SLA, status, satisfaction.
- R10.4 Individual improvement plans: goals, actions, owner, follow-up dates, status, parent visibility.

### M11 Question bank
- R11.1 Types: `SINGLE_CHOICE`, `MULTIPLE_CHOICE`, `TRUE_FALSE`, `FILL_BLANK`, `MATCHING`, `ORDERING`, `NUMERIC` (tolerance), `SHORT_ANSWER`, `ESSAY`.
- R11.2 Metadata: subject, unit, lesson, objective, difficulty (1–5), cognitive level (Bloom), default marks, language, tags.
- R11.3 Rich content with math and RTL; versioned; status `DRAFT`/`APPROVED`/`RETIRED`.
- R11.4 Import from Excel (template) and Word (structured template with styles); validation report.
- R11.5 AI-assisted generation (C6).

### M12 Exam builder
- R12.1 Manual pick or blueprint (count per unit × difficulty × type).
- R12.2 Sections, instructions, marks, total, duration.
- R12.3 Variants A/B/C… with deterministic seeds; per-variant answer keys.
- R12.4 Supervisor approval workflow; templates.

### M13 Exam printing
- R13.1 A4 PDF: header/logo, student fields, page numbers, RTL/LTR, math, page-break control (no question split).
- R13.2 Answer key, rubric, bubble sheet with per-student QR and alignment marks.
- R13.3 Seating plans, hall lists; export PDF and DOCX.

### M14 Online exams
- R14.1 Scheduled window, duration timer (server authoritative), shuffling, autosave, resume.
- R14.2 Offline tolerance: answers journaled locally; submit on reconnect within grace period.
- R14.3 Auto-grade objective; rubric grading for essays with grader assignment.
- R14.4 Single active session, focus-loss log, question pools, make-up attempts, extra time.

### M15 Grade entry
- R15.1 Grid per (class, assessment); keyboard-first; Excel import; validation vs max marks; special marks (`ABS`, `EXC`, `CHEAT`).
- R15.2 Workflow `DRAFT → SUBMITTED → APPROVED → PUBLISHED`; locked after publish; amendments audited.

### M16 Grade calculation
- R16.1 Grading scheme versioned per (tenant, grade, subject, year): categories with weights, aggregation rules (best-of-N, drop lowest), absent/excused handling, rounding (half-up, decimals).
- R16.2 Scales (percentage, letter bands, GPA points, pass threshold).
- R16.3 Totals for exam, month, term, year, custom range; rank (dense/competition, tenant setting) and averages.
- A16.1 Calculation runs as a pure function over (scheme, marks) and is unit-tested exhaustively; results are materialized and re-computed on events.

### M17 Results and report cards
- R17.1 Published results visible per release date; per-exam download with marks and (optionally) corrected paper.
- R17.2 Report card and transcript templates (ar/en) rendered to PDF; batch printing per class.

### M18 Appeals
- R18.1 Window and fee configurable; one appeal per assessment-result per student unless re-opened.
- R18.2 Workflow `SUBMITTED → UNDER_REVIEW → REMARKED → DECIDED(ACCEPTED|REJECTED)`; remarker ≠ original grader.
- R18.3 Accepted changes emit `GradeAmended` → recompute totals, rank, report cards; notification each step.

### M19 Fees and billing
- R19.1 Fee items and fee structures per grade & year; mandatory vs optional (bus, activities).
- R19.2 Installment plans with due dates; per-student assignment generates invoices.
- R19.3 Discounts/scholarships (percentage or fixed, rule-based: sibling order, staff child, merit) with approval.
- R19.4 One ledger per student (double-entry projections: invoice = debit, payment = credit).

### M20 Payments and collection
- R20.1 Cash, transfer, card (POS), wallet, online gateway; partial payments; allocation to oldest-due first (configurable).
- R20.2 Gap-free receipt numbering per branch per year (`R-2026-000123`), A4 and 80 mm thermal, PDF via email/WhatsApp.
- R20.3 Refunds and voids are reversal entries.
- R20.4 Late fees (rule-based, posted by scheduled job), overdue reminders.
- R20.5 Cashier shifts: open with float, close with counted cash by denomination, variance recorded.
- R20.6 Gateway port (`PaymentGateway`) with adapters; webhook verification; idempotency keys.
- A20.1 First gateway adapters: Paymob and Fawry (common in Egypt) — exact API to be verified against their official docs at implementation time.

### M21 Money rules
- R21.1 `Money(amountMinor: Long, currency: CurrencyCode)`; arithmetic rejects mixed currencies; allocation uses largest remainder.
- R21.2 `exchange_rate` table (base, quote, rate as `numeric(18,8)`, valid_from) present from day one.

### M22 Financial reports
- R22.1 Daily collections, outstanding & aging (0–30/31–60/61–90/90+), revenue by fee type, discounts, cashier reconciliation; Excel & PDF.
- R22.2 Expenses (categories, approval), teacher payroll (monthly + per-session from M26/M8), payroll runs as posted batches.
- R22.3 E-invoicing integration port (C8).

### M23 Chat
- R23.1 1:1 and group conversations; channel types: `DIRECT`, `GROUP`, `CLASS`, `SUBJECT`, `STAFF`, `PARENTS`, `ANNOUNCEMENT` (read-only for members).
- R23.2 Text, images, files, voice notes; reply, mention, pin, read receipts, typing, search, mute.
- R23.3 Real time via WebSocket (STOMP); offline delivery via push.

### M24 Chat safety
- R24.1 Policy matrix (sender role → recipient role, allowed hours) per tenant.
- R24.2 Student–teacher conversations visible to authorized supervisors (with banner shown to participants).
- R24.3 Report/block, profanity filter (ar/en lists, tenant extendable), retention policy, export (JSON + PDF) for investigation, audited.

### M25 Notifications
- R25.1 Channels: push (FCM/APNs), in-app, email, SMS, WhatsApp (optional) behind `NotificationChannel` port.
- R25.2 Templates per event × channel × language; variables; tenant overrides.
- R25.3 Preferences per user per event category; quiet hours (except critical: e.g., pickup, emergency).

### M26 Tutoring
- R26.1 Session catalog (subject, grade, teacher, time, place/online, capacity, price, pricing model per-session/monthly package).
- R26.2 External learner self-registration with phone + OTP; minimal profile; guardian consent if under 18 (C14).
- R26.3 Booking with seat hold (10 min), payment online or at center, waitlist with auto-promotion, QR check-in.
- R26.4 Cancellation and refund policy; teacher revenue share and settlement report.

### M27 Student analytics
- R27.1 Level per subject chart, trend, vs class average; strengths/weaknesses by unit & objective; engagement score (weighted: attendance, homework, exams, content views, app usage); early-warning rules with alerts.

### M28 Teacher evaluation
- R28.1 Composite score with tenant weights over: results & trend, coverage, punctuality, grading turnaround, surveys, observations; visible only to teacher & supervisors.

### M29 Subject analytics
- R29.1 Average, pass rate, distribution per subject/class/teacher; hardest topics; item analysis (difficulty index p, discrimination D using upper/lower 27%).

### M30 Dashboards
- R30.1 Role-scoped dashboards from read models; < 2 s load.

### M31 Nursery mode
- R31.1 Daily report (meals, naps, diaper/toilet, mood, activities, photos) sent to parents at configurable time.
- R31.2 Developmental milestones by skill area with rating scale; incidents & health notes; pickup verification (authorized list + photo + one-time code).

### M32 University mode
- R32.1 Course catalog with credit hours & prerequisites (AND/OR expressions); sections with capacity and halls; registration windows; add/drop; GPA (term & cumulative) and standing rules (probation, dean's list).

### M33 Platform administration
- R33.1 Tenant onboarding wizard (institution type template → seeds structure, roles, grading scheme, fee items).
- R33.2 Plans (per student / per module), subscriptions, platform invoices, usage metrics.
- R33.3 Feature flags; support impersonation requires tenant-admin consent token with expiry; all actions audited and visible to the tenant.

### M34 Add-ons
- Transport (routes, stops, assignments, live tracking), library (catalog, loans, fines), inventory & POS (books, uniforms), HR & payroll (leave, payslips), canteen (wallet, purchases, allergy alerts), events & trips (consent forms, payments), certificates (template → PDF with QR verification), surveys & forms builder, live-class integration (Zoom/Google Meet/Jitsi link providers via port).

### M35 Cross-cutting
- Audit log (who, when, what, before/after, IP, device), global search (PostgreSQL FTS with Arabic normalization: remove tashkeel, unify alef/ya/ta-marbuta), import/export framework, document templates (Handlebars-like HTML), report builder (saved queries over read models with column picker, filters and export).

---

## 4. Open questions (max 10)

Only items where a wrong guess causes cross-module rework.

1. **Q1 Grade structure for Egyptian national curriculum vs. international (IGCSE/American) tracks** — do we need multiple grading schemes *within one class* (e.g., a student on a different track)? Assumed: scheme is per (grade, subject, track) with track optional.
2. **Q2 Payment gateways** — which providers does the first customer already contract with (Paymob, Fawry, Kashier, Geidea)? Assumed: Paymob + Fawry adapters.
3. **Q3 SMS / WhatsApp provider** — preferred vendor (e.g., Vodafone/Cequens/Twilio/WhatsApp Cloud API)? Assumed: provider port with a Twilio-compatible adapter and a log-only dev adapter.
4. **Q4 Hosting region** — Law 151 cross-border transfer rules: must data stay in Egypt? Assumed: deployable to any Kubernetes; default cloud region in EU (Frankfurt) with an in-country option for large customers.
5. **Q5 Ranking policy** — is class rank published to parents (sensitive in some schools)? Assumed: computed always, visibility is a tenant setting (default hidden).
6. **Q6 Teacher payroll depth** — just gross per-session/monthly amounts for export, or full payroll with deductions, social insurance and tax? Assumed: gross + configurable deductions; statutory calculations are an HR add-on (M34).
7. **Q7 Identity provider** — build the authorization server in-house (Spring Authorization Server) or adopt Keycloak? Assumed: **Spring Authorization Server** embedded in the identity module (ADR-0004), because OTP-by-phone and student-code login are first-class.
8. **Q8 Licensing for on-premise** — online licence check or offline signed licence file? Assumed: offline signed licence (Ed25519) with seat/module claims.
9. **Q9 Corrected-paper downloads** — scanned images from paper exams or only online attempts? Assumed: both; scanned upload per student is supported.
10. **Q10 iOS distribution for white-label builds** — one app with tenant picker vs per-tenant App Store builds? Assumed: one store app with tenant code entry; white-label builds generated by CI flavor for customers who pay for it.
