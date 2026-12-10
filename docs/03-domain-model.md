# Domain Model

Status: Draft 1 · 2026-12-09

## 1. Conventions (apply to every table, omitted from diagrams)

Every aggregate table carries:

| Column | Type | Notes |
|---|---|---|
| `id` | `uuid` | UUIDv7, generated in the application |
| `tenant_id` | `uuid not null` | RLS key; first column of every composite index |
| `created_at`, `created_by` | `timestamptz`, `uuid` | |
| `updated_at`, `updated_by` | `timestamptz`, `uuid` | |
| `version` | `bigint` | optimistic locking (`@Version`) |
| `deleted_at` | `timestamptz null` | soft delete; partial unique indexes use `where deleted_at is null` |

Localized names are stored as `jsonb` `{"ar": "...", "en": "..."}` (type `LocalizedText`).
Money = `*_minor bigint` + `currency char(3)`.
Cross-context references are **IDs only** — no foreign keys across module schemas. Each module owns one PostgreSQL schema.

## 2. Bounded contexts and context map

| Context (module / schema) | Owns | Spec modules |
|---|---|---|
| `identity` | users, credentials, roles, permissions, role assignments, sessions, devices, OTP, consents | auth, M24 policy parts, M33 impersonation |
| `tenancy` | tenants, branches, settings, branding, feature flags | M1 (tenant), M33 |
| `academic` | academic years, terms, grading periods, structure nodes, classes, rooms, subjects, calendar | M1 |
| `people` | students, guardians, staff, documents, enrollments | M2, M3 |
| `admissions` | applications, pipeline stages, interviews | M2 |
| `curriculum` | syllabus tree, teaching assignments, plans, coverage | M4, M5 |
| `content` | learning content, versions, library, homework | M6, M7 |
| `scheduling` | periods, timetable, substitutions, events | M8 |
| `attendance` | attendance sessions & records, staff attendance | M9 |
| `support` | tickets, lesson Q&A, improvement plans | M10 |
| `assessment` | question bank, exams, variants, attempts, answers | M11–M14 |
| `grading` | assessments, marks, schemes, computed results, appeals, report cards | M15–M18 |
| `finance` | fee structures, invoices, payments, receipts, ledger, shifts, expenses, payroll | M19–M22 |
| `booking` | tutoring sessions, bookings, waitlists, settlements | M26 |
| `communication` | conversations, messages, policies, moderation | M23, M24 |
| `notification` | templates, deliveries, preferences, device tokens | M25 |
| `analytics` | read models / projections | M27–M30 |
| `documents` | templates, render jobs, generated files | M13, M17, M35 |
| `platform` | plans, subscriptions, platform invoices, usage | M33 |
| `nursery`, `university`, `addons.*` | vertical extensions | M31, M32, M34 |
| `shared-kernel` (library, no tables) | Money, LocalizedText, IDs, DateRange, Problem | M21 |
| `audit` (cross-cutting, own schema) | audit events | M35 |

```mermaid
flowchart LR
  identity[[identity]] -->|UserRegistered, RoleAssigned| people
  tenancy[[tenancy]] -->|TenantProvisioned| academic & identity & finance & notification
  academic -->|ClassCreated, YearActivated| people & curriculum & scheduling
  admissions -->|ApplicationAccepted| people
  people -->|StudentEnrolled, GuardianLinked| finance & curriculum & communication & analytics
  curriculum -->|TeachingAssigned, LessonTaught| scheduling & communication & analytics & identity
  scheduling -->|SessionScheduled, SubstitutionCreated| attendance & notification
  attendance -->|StudentAbsent| notification & analytics
  content -->|HomeworkGraded, ContentViewed| grading & analytics
  assessment -->|AttemptSubmitted, AttemptGraded| grading & analytics
  grading -->|GradesPublished, GradeAmended| notification & analytics & documents
  finance -->|InvoiceIssued, PaymentPosted, PaymentOverdue| notification & analytics
  booking -->|BookingConfirmed, CheckedIn| finance & notification & analytics
  communication -->|MessageSent| notification
  support -->|TicketUpdated| notification
  documents -->|DocumentRendered| notification
```

Relationship types: **identity** and **tenancy** are upstream *open-host services*; **shared-kernel** is shared; **analytics** is a downstream *conformist* consuming events only; payment gateways and messaging providers sit behind an *anti-corruption layer* (ports/adapters).

## 3. ERDs per context

### 3.1 identity

```mermaid
erDiagram
  USER_ACCOUNT ||--o{ CREDENTIAL : has
  USER_ACCOUNT ||--o{ ROLE_ASSIGNMENT : holds
  ROLE ||--o{ ROLE_ASSIGNMENT : "granted via"
  ROLE ||--o{ ROLE_PERMISSION : contains
  PERMISSION ||--o{ ROLE_PERMISSION : in
  USER_ACCOUNT ||--o{ USER_SESSION : opens
  USER_SESSION ||--o{ REFRESH_TOKEN : rotates
  USER_ACCOUNT ||--o{ DEVICE : registers
  USER_ACCOUNT ||--o{ CONSENT : "gives/has"
  USER_ACCOUNT ||--o{ OTP_CHALLENGE : receives
  USER_ACCOUNT { uuid id; uuid tenant_id; string phone_e164; string email; string login_code; string display_name; string locale; string status; bool mfa_enabled; uuid person_id; string person_type }
  CREDENTIAL { uuid id; uuid user_id; string type "PASSWORD|TOTP|PASSKEY"; string secret_hash; timestamptz last_used_at }
  ROLE { uuid id; uuid tenant_id; string key; jsonb name; bool system; bool editable }
  PERMISSION { string code PK "module:resource:action"; string module }
  ROLE_PERMISSION { uuid role_id; string permission_code }
  ROLE_ASSIGNMENT { uuid id; uuid user_id; uuid role_id; string scope_type; uuid scope_id; date valid_from; date valid_to }
  USER_SESSION { uuid id; uuid user_id; uuid device_id; uuid active_assignment_id; inet ip; timestamptz expires_at; timestamptz revoked_at }
  REFRESH_TOKEN { uuid id; uuid session_id; string token_hash; uuid family_id; timestamptz used_at; timestamptz expires_at }
  DEVICE { uuid id; uuid user_id; string platform; string push_token; string name; timestamptz last_seen_at }
  CONSENT { uuid id; uuid subject_user_id; uuid granted_by_user_id; string purpose; string policy_version; timestamptz granted_at; timestamptz revoked_at }
  OTP_CHALLENGE { uuid id; string destination; string purpose; string code_hash; int attempts; timestamptz expires_at }
```

### 3.2 tenancy & platform

```mermaid
erDiagram
  TENANT ||--o{ BRANCH : has
  TENANT ||--|| TENANT_SETTINGS : configures
  TENANT ||--o{ FEATURE_FLAG : toggles
  TENANT ||--o{ SUBSCRIPTION : buys
  PLAN ||--o{ SUBSCRIPTION : "priced by"
  SUBSCRIPTION ||--o{ PLATFORM_INVOICE : bills
  TENANT ||--o{ SUPPORT_SESSION : "consents to"
  TENANT ||--o{ USAGE_RECORD : meters
  TENANT { uuid id; string code UK; jsonb name; string institution_type "NURSERY|SCHOOL|TUTORING|UNIVERSITY"; string status; string deployment "SHARED|DEDICATED|ONPREM"; string db_ref }
  BRANCH { uuid id; uuid tenant_id; string code; jsonb name; jsonb address; string phone; jsonb header_override }
  TENANT_SETTINGS { uuid tenant_id PK; string currency; string default_locale; string time_zone; int[] weekend_days; string numeral_style; bool hijri_display; jsonb branding; jsonb grading_defaults; string student_code_pattern }
  FEATURE_FLAG { uuid tenant_id; string flag_key; bool enabled; jsonb config }
  PLAN { uuid id; string key; jsonb name; string pricing "PER_STUDENT|PER_MODULE|FLAT"; bigint price_minor; string currency; string[] modules }
  SUBSCRIPTION { uuid id; uuid tenant_id; uuid plan_id; date start_date; date end_date; int seats; string status }
  PLATFORM_INVOICE { uuid id; uuid subscription_id; bigint amount_minor; string currency; string status; date due_date }
  SUPPORT_SESSION { uuid id; uuid tenant_id; uuid platform_user_id; uuid approved_by; string reason; timestamptz starts_at; timestamptz ends_at }
  USAGE_RECORD { uuid tenant_id; date day; int active_students; int active_users; bigint storage_bytes; int sms_sent }
```

### 3.3 academic

```mermaid
erDiagram
  ACADEMIC_YEAR ||--o{ TERM : contains
  ACADEMIC_YEAR ||--o{ GRADING_PERIOD : defines
  STRUCTURE_NODE_TYPE ||--o{ STRUCTURE_NODE : types
  STRUCTURE_NODE ||--o{ STRUCTURE_NODE : parent
  STRUCTURE_NODE ||--o{ CLASS_SECTION : "grade has"
  ACADEMIC_YEAR ||--o{ CLASS_SECTION : "for year"
  SUBJECT ||--o{ GRADE_SUBJECT : "offered in"
  STRUCTURE_NODE ||--o{ GRADE_SUBJECT : offers
  ROOM ||--o{ CLASS_SECTION : "home room"
  ACADEMIC_YEAR ||--o{ CALENDAR_EVENT : schedules
  ACADEMIC_YEAR { uuid id; uuid tenant_id; uuid branch_id; jsonb name; date starts_on; date ends_on; string status "PLANNED|ACTIVE|CLOSED" }
  TERM { uuid id; uuid academic_year_id; jsonb name; int ordinal; date starts_on; date ends_on }
  GRADING_PERIOD { uuid id; uuid academic_year_id; uuid term_id; string kind "MONTH|TERM|CUSTOM|YEAR"; jsonb name; date starts_on; date ends_on }
  STRUCTURE_NODE_TYPE { uuid id; uuid tenant_id; string key "STAGE|GRADE|FACULTY|DEPARTMENT|PROGRAM|LEVEL"; jsonb label; int depth }
  STRUCTURE_NODE { uuid id; uuid branch_id; uuid parent_id; uuid type_id; string code; jsonb name; int sort_order }
  CLASS_SECTION { uuid id; uuid grade_node_id; uuid academic_year_id; string code; jsonb name; int capacity; uuid homeroom_teacher_id; uuid room_id }
  SUBJECT { uuid id; string code; jsonb name; string category "CORE|ELECTIVE|ACTIVITY"; numeric credit_hours; string color }
  GRADE_SUBJECT { uuid grade_node_id; uuid subject_id; int weekly_periods; bool graded }
  ROOM { uuid id; uuid branch_id; string code; jsonb name; string kind "CLASSROOM|LAB|HALL|ONLINE"; int capacity }
  CALENDAR_EVENT { uuid id; uuid academic_year_id; string kind "HOLIDAY|EVENT|EXAM_PERIOD"; jsonb title; date starts_on; date ends_on; uuid[] branch_ids }
```

### 3.4 people & admissions

```mermaid
erDiagram
  STUDENT ||--o{ STUDENT_GUARDIAN : "linked to"
  GUARDIAN ||--o{ STUDENT_GUARDIAN : "responsible for"
  STUDENT ||--o{ ENROLLMENT : has
  STUDENT ||--o{ PERSON_DOCUMENT : uploads
  STUDENT ||--o| MEDICAL_PROFILE : has
  STAFF ||--o{ STAFF_CONTRACT : signs
  STAFF ||--o{ STAFF_QUALIFICATION : holds
  STAFF ||--o{ STAFF_TEACHABLE : "can teach"
  APPLICATION ||--o{ APPLICATION_EVENT : moves
  APPLICATION ||--o{ INTERVIEW : schedules
  APPLICATION }o--|| ADMISSION_STAGE : "currently in"
  STUDENT { uuid id; uuid tenant_id; uuid branch_id; string student_code UK; jsonb full_name; date birth_date; string gender; string national_id_enc; string nationality; string status "APPLICANT|ACTIVE|WITHDRAWN|GRADUATED|ALUMNI"; string photo_key; uuid user_id }
  GUARDIAN { uuid id; jsonb full_name; string phone_e164; string email; string national_id_enc; string occupation; uuid user_id }
  STUDENT_GUARDIAN { uuid student_id; uuid guardian_id; string relation; bool is_primary; bool financially_responsible; bool can_pickup; bool can_view }
  ENROLLMENT { uuid id; uuid student_id; uuid academic_year_id; uuid class_section_id; string status; date enrolled_on; date left_on; string reason }
  PERSON_DOCUMENT { uuid id; uuid owner_id; string owner_type; string doc_type; string object_key; date expires_on; string verification }
  MEDICAL_PROFILE { uuid student_id; string blood_type; text allergies_enc; text conditions_enc; text medications_enc; jsonb emergency_contacts }
  STAFF { uuid id; uuid branch_id; string staff_code; jsonb full_name; string phone_e164; string email; string job_title; uuid user_id; int max_weekly_periods }
  STAFF_CONTRACT { uuid id; uuid staff_id; string kind; date starts_on; date ends_on; string pay_basis "MONTHLY|PER_SESSION|MIXED"; bigint monthly_minor; bigint per_session_minor; string currency }
  STAFF_QUALIFICATION { uuid id; uuid staff_id; string title; string institution; int year }
  STAFF_TEACHABLE { uuid staff_id; uuid subject_id; uuid grade_node_id }
  ADMISSION_STAGE { uuid id; string key; jsonb name; int ordinal; bool terminal }
  APPLICATION { uuid id; uuid branch_id; uuid target_grade_node_id; uuid academic_year_id; jsonb applicant; jsonb guardian; uuid stage_id; string status; uuid student_id }
  APPLICATION_EVENT { uuid id; uuid application_id; uuid from_stage; uuid to_stage; text note; uuid actor_id; timestamptz at }
  INTERVIEW { uuid id; uuid application_id; timestamptz at; uuid interviewer_id; string result; text notes }
```

### 3.5 curriculum (assignments, syllabus, plans)

```mermaid
erDiagram
  TEACHING_ASSIGNMENT }o--|| ELECTIVE_GROUP : "or group"
  ELECTIVE_GROUP ||--o{ ELECTIVE_MEMBER : has
  SYLLABUS ||--o{ UNIT : contains
  UNIT ||--o{ LESSON : contains
  LESSON ||--o{ LEARNING_OBJECTIVE : targets
  TEACHING_PLAN ||--o{ PLAN_ITEM : schedules
  PLAN_ITEM }o--|| LESSON : plans
  TEACHING_PLAN ||--o{ LESSON_DELIVERY : records
  LESSON_DELIVERY }o--|| LESSON : delivers
  TEACHING_ASSIGNMENT { uuid id; uuid academic_year_id; uuid teacher_id; uuid subject_id; uuid class_section_id; uuid elective_group_id; string role "PRIMARY|ASSISTANT"; date valid_from; date valid_to }
  ELECTIVE_GROUP { uuid id; uuid academic_year_id; uuid subject_id; jsonb name }
  ELECTIVE_MEMBER { uuid elective_group_id; uuid student_id; date valid_from; date valid_to }
  SYLLABUS { uuid id; uuid subject_id; uuid grade_node_id; uuid academic_year_id; string status }
  UNIT { uuid id; uuid syllabus_id; string code; jsonb title; int ordinal }
  LESSON { uuid id; uuid unit_id; string code; jsonb title; int ordinal; int planned_periods }
  LEARNING_OBJECTIVE { uuid id; uuid lesson_id; string code; jsonb text; string bloom_level }
  TEACHING_PLAN { uuid id; uuid syllabus_id; uuid class_section_id; uuid term_id; string status }
  PLAN_ITEM { uuid id; uuid plan_id; uuid lesson_id; date week_start; int ordinal }
  LESSON_DELIVERY { uuid id; uuid plan_id; uuid lesson_id; uuid teacher_id; date taught_on; int period_no; text notes; string client_op_id UK }
```

### 3.6 content & homework

```mermaid
erDiagram
  CONTENT_ITEM ||--o{ CONTENT_VERSION : versions
  CONTENT_VERSION ||--o{ CONTENT_ASSET : embeds
  CONTENT_ITEM ||--o{ CONTENT_PUBLICATION : "published to"
  CONTENT_ITEM ||--o{ CONTENT_SHARE : "shared with"
  HOMEWORK ||--o{ HOMEWORK_TARGET : targets
  HOMEWORK ||--o{ SUBMISSION : receives
  SUBMISSION ||--o{ SUBMISSION_FILE : attaches
  CONTENT_ITEM { uuid id; uuid owner_teacher_id; uuid subject_id; uuid unit_id; uuid lesson_id; jsonb title; string kind "DOC|PDF|VIDEO_LINK|FILE"; int current_version }
  CONTENT_VERSION { uuid id; uuid content_item_id; int number; jsonb body_doc "ProseMirror JSON"; string status "DRAFT|PUBLISHED"; timestamptz published_at }
  CONTENT_ASSET { uuid id; uuid version_id; string object_key; string mime; bigint size }
  CONTENT_PUBLICATION { uuid content_item_id; int version; uuid class_section_id; timestamptz visible_from }
  CONTENT_SHARE { uuid content_item_id; uuid teacher_id; string mode "VIEW|COPY" }
  HOMEWORK { uuid id; uuid teaching_assignment_id; jsonb title; jsonb body_doc; timestamptz due_at; numeric max_marks; string late_policy; numeric late_penalty_pct_per_day; bool allow_resubmit }
  HOMEWORK_TARGET { uuid homework_id; uuid class_section_id; uuid student_id }
  SUBMISSION { uuid id; uuid homework_id; uuid student_id; timestamptz submitted_at; bool late; text text_answer; numeric marks; jsonb feedback_doc; string status; string client_op_id UK }
  SUBMISSION_FILE { uuid id; uuid submission_id; string object_key; string mime }
```

### 3.7 scheduling

```mermaid
erDiagram
  PERIOD_TEMPLATE ||--o{ PERIOD_SLOT : defines
  TIMETABLE ||--o{ TIMETABLE_ENTRY : contains
  TIMETABLE_ENTRY }o--|| PERIOD_SLOT : at
  TIMETABLE_ENTRY ||--o{ SUBSTITUTION : "replaced by"
  PERIOD_TEMPLATE { uuid id; uuid branch_id; jsonb name }
  PERIOD_SLOT { uuid id; uuid template_id; int day_of_week; int period_no; time starts_at; time ends_at; bool is_break }
  TIMETABLE { uuid id; uuid branch_id; uuid academic_year_id; uuid term_id; string status "DRAFT|PUBLISHED"; date effective_from }
  TIMETABLE_ENTRY { uuid id; uuid timetable_id; uuid period_slot_id; uuid class_section_id; uuid elective_group_id; uuid subject_id; uuid teacher_id; uuid room_id }
  SUBSTITUTION { uuid id; uuid entry_id; date on_date; uuid substitute_teacher_id; uuid room_id; string reason }
```

Conflict rule (DB-enforced as well as in domain): exclusion constraints on `(tenant_id, timetable_id, period_slot_id, teacher_id)`, `(…, room_id)`, `(…, class_section_id)` for published timetables.

### 3.8 attendance

```mermaid
erDiagram
  ATTENDANCE_SESSION ||--o{ ATTENDANCE_RECORD : contains
  STAFF_ATTENDANCE
  ATTENDANCE_SESSION { uuid id; uuid class_section_id; date on_date; int period_no; uuid subject_id; uuid taken_by; string mode "DAILY|PERIOD"; timestamptz submitted_at }
  ATTENDANCE_RECORD { uuid id; uuid session_id; uuid student_id; string status; int minutes_late; string excuse_reason; string excuse_doc_key; string source "MANUAL|QR"; string client_op_id UK }
  STAFF_ATTENDANCE { uuid id; uuid staff_id; date on_date; timestamptz check_in; timestamptz check_out; string source; string status }
```

### 3.9 support

```mermaid
erDiagram
  TICKET ||--o{ TICKET_COMMENT : has
  LESSON_QUESTION ||--o{ LESSON_ANSWER : has
  IMPROVEMENT_PLAN ||--o{ PLAN_GOAL : sets
  PLAN_GOAL ||--o{ PLAN_FOLLOWUP : tracks
  TICKET { uuid id; uuid branch_id; uuid raised_by; uuid student_id; string kind "COMPLAINT|SUGGESTION|REQUEST"; string category; jsonb subject; string status; string priority; uuid assignee_id; timestamptz sla_due_at; int satisfaction }
  TICKET_COMMENT { uuid id; uuid ticket_id; uuid author_id; text body; bool internal }
  LESSON_QUESTION { uuid id; uuid lesson_id; uuid class_section_id; uuid student_id; text body; string status }
  LESSON_ANSWER { uuid id; uuid question_id; uuid author_id; text body }
  IMPROVEMENT_PLAN { uuid id; uuid student_id; uuid owner_id; string status; date starts_on; date reviews_on; bool parent_visible }
  PLAN_GOAL { uuid id; uuid plan_id; uuid subject_id; jsonb description; string measure; string status }
  PLAN_FOLLOWUP { uuid id; uuid goal_id; date due_on; date done_on; text note }
```

### 3.10 assessment (question bank, exams, online attempts)

```mermaid
erDiagram
  QUESTION ||--o{ QUESTION_VERSION : versions
  QUESTION_VERSION ||--o{ QUESTION_OPTION : offers
  QUESTION_POOL ||--o{ QUESTION_POOL_ITEM : groups
  EXAM ||--o{ EXAM_SECTION : has
  EXAM_SECTION ||--o{ EXAM_QUESTION : includes
  EXAM ||--o| EXAM_BLUEPRINT : "generated from"
  EXAM ||--o{ EXAM_VARIANT : shuffles
  EXAM ||--o{ EXAM_SITTING : "scheduled as"
  EXAM_SITTING ||--o{ ATTEMPT : has
  ATTEMPT ||--o{ ATTEMPT_ANSWER : records
  ATTEMPT ||--o{ INTEGRITY_EVENT : logs
  ATTEMPT_ANSWER ||--o{ ESSAY_GRADE : "rubric graded"
  QUESTION { uuid id; uuid subject_id; uuid unit_id; uuid lesson_id; uuid objective_id; string type; int difficulty; string bloom_level; numeric default_marks; string lang; string status; uuid author_id; string source "MANUAL|IMPORT|AI" }
  QUESTION_VERSION { uuid id; uuid question_id; int number; jsonb stem_doc; jsonb answer_spec "correct answers/tolerance/pairs/order"; jsonb rubric }
  QUESTION_OPTION { uuid id; uuid version_id; string key; jsonb body_doc; bool correct; int ordinal }
  QUESTION_POOL { uuid id; uuid subject_id; jsonb name }
  QUESTION_POOL_ITEM { uuid pool_id; uuid question_id }
  EXAM { uuid id; uuid subject_id; uuid grade_node_id; jsonb title; jsonb instructions; int duration_min; numeric total_marks; string mode "PAPER|ONLINE|BOTH"; string status "DRAFT|SUBMITTED|APPROVED|ARCHIVED"; uuid approved_by; bool is_template }
  EXAM_BLUEPRINT { uuid exam_id; jsonb rules "unit x difficulty x type -> count"; bigint seed }
  EXAM_SECTION { uuid id; uuid exam_id; jsonb title; jsonb instructions; int ordinal }
  EXAM_QUESTION { uuid id; uuid section_id; uuid question_version_id; uuid pool_id; numeric marks; int ordinal }
  EXAM_VARIANT { uuid id; uuid exam_id; string label "A|B|C"; bigint seed; jsonb order "question+option permutation"; jsonb answer_key }
  EXAM_SITTING { uuid id; uuid exam_id; uuid assessment_id; timestamptz window_start; timestamptz window_end; bool shuffle_questions; bool shuffle_options; int max_attempts; jsonb accommodations }
  ATTEMPT { uuid id; uuid sitting_id; uuid student_id; uuid variant_id; int attempt_no; timestamptz started_at; timestamptz deadline_at; timestamptz submitted_at; string status "IN_PROGRESS|SUBMITTED|AUTO_SUBMITTED|GRADED"; uuid active_session_id; numeric score }
  ATTEMPT_ANSWER { uuid attempt_id; uuid exam_question_id; jsonb response; bigint client_seq; timestamptz saved_at; numeric auto_marks; numeric final_marks }
  INTEGRITY_EVENT { uuid id; uuid attempt_id; string kind "FOCUS_LOST|RESUMED|NEW_DEVICE|PASTE"; timestamptz at; jsonb detail }
  ESSAY_GRADE { uuid id; uuid attempt_id; uuid exam_question_id; uuid grader_id; jsonb rubric_scores; numeric marks; text feedback }
```

### 3.11 grading (entry, schemes, results, appeals, report cards)

```mermaid
erDiagram
  GRADING_SCHEME ||--o{ SCHEME_CATEGORY : weights
  GRADING_SCHEME ||--o{ SCALE_BAND : maps
  ASSESSMENT ||--o{ MARK : records
  ASSESSMENT }o--|| SCHEME_CATEGORY : "counts in"
  GRADE_BATCH ||--o{ MARK : groups
  MARK ||--o{ MARK_AMENDMENT : amended
  COMPUTED_RESULT }o--|| GRADING_SCHEME : "computed by"
  APPEAL ||--o{ APPEAL_EVENT : progresses
  APPEAL }o--|| MARK : contests
  REPORT_CARD }o--|| COMPUTED_RESULT : summarizes
  GRADING_SCHEME { uuid id; uuid academic_year_id; uuid grade_node_id; uuid subject_id; string track; int version; string scale_kind "PERCENT|LETTER|GPA|PASS_FAIL"; numeric pass_threshold; string rounding "HALF_UP|HALF_EVEN|FLOOR"; int decimals; string rank_method "DENSE|COMPETITION"; string absent_policy "ZERO|EXCLUDE|MAKEUP" }
  SCHEME_CATEGORY { uuid id; uuid scheme_id; string key "CLASSWORK|HOMEWORK|QUIZ|MONTHLY|MIDTERM|FINAL|BEHAVIOR|ATTENDANCE|CUSTOM"; jsonb name; numeric weight; string aggregation "AVERAGE|SUM|BEST_OF_N|DROP_LOWEST_N"; int n }
  SCALE_BAND { uuid scheme_id; numeric min_pct; numeric max_pct; string letter; numeric gpa_points; jsonb label }
  ASSESSMENT { uuid id; uuid teaching_assignment_id; uuid category_id; uuid grading_period_id; jsonb title; date held_on; numeric max_marks; uuid exam_id; string source "MANUAL|ONLINE|HOMEWORK|IMPORT" }
  GRADE_BATCH { uuid id; uuid assessment_id; string status "DRAFT|SUBMITTED|APPROVED|PUBLISHED|RETURNED"; uuid submitted_by; uuid approved_by; uuid published_by; timestamptz published_at; date release_on }
  MARK { uuid id; uuid assessment_id; uuid student_id; numeric value; string special "ABS|EXC|CHEAT|null"; text comment; string client_op_id UK }
  MARK_AMENDMENT { uuid id; uuid mark_id; numeric old_value; numeric new_value; string reason; uuid appeal_id; uuid actor_id; uuid approved_by; timestamptz at }
  COMPUTED_RESULT { uuid id; uuid student_id; uuid subject_id; string period_kind; uuid period_ref; date range_from; date range_to; numeric percent; string letter; numeric gpa; int class_rank; numeric class_avg; int scheme_version; timestamptz computed_at }
  APPEAL { uuid id; uuid mark_id; uuid student_id; uuid filed_by; text reason; bigint fee_minor; uuid invoice_id; string status; uuid remarker_id; numeric remark_value; string decision; text decision_reason }
  APPEAL_EVENT { uuid id; uuid appeal_id; string from_status; string to_status; uuid actor_id; text note; timestamptz at }
  REPORT_CARD { uuid id; uuid student_id; uuid grading_period_id; uuid template_id; string object_key; int revision; timestamptz released_at }
```

### 3.12 finance

```mermaid
erDiagram
  FEE_ITEM ||--o{ FEE_STRUCTURE_LINE : priced
  FEE_STRUCTURE ||--o{ FEE_STRUCTURE_LINE : contains
  FEE_STRUCTURE ||--o{ INSTALLMENT_PLAN : "split by"
  INSTALLMENT_PLAN ||--o{ INSTALLMENT : schedules
  STUDENT_FEE_ASSIGNMENT }o--|| FEE_STRUCTURE : uses
  STUDENT_FEE_ASSIGNMENT ||--o{ INVOICE : generates
  INVOICE ||--o{ INVOICE_LINE : has
  DISCOUNT_RULE ||--o{ DISCOUNT_GRANT : applied
  DISCOUNT_GRANT }o--|| STUDENT_FEE_ASSIGNMENT : reduces
  PAYMENT ||--o{ PAYMENT_ALLOCATION : allocates
  PAYMENT_ALLOCATION }o--|| INVOICE : settles
  PAYMENT ||--|| RECEIPT : "proved by"
  PAYMENT ||--o{ PAYMENT_REVERSAL : "reversed by"
  CASHIER_SHIFT ||--o{ PAYMENT : collects
  LEDGER_ENTRY }o--|| INVOICE : "debit from"
  LEDGER_ENTRY }o--|| PAYMENT : "credit from"
  EXPENSE }o--|| EXPENSE_CATEGORY : in
  PAYROLL_RUN ||--o{ PAYROLL_LINE : pays
  FEE_ITEM { uuid id; string code; jsonb name; string kind "TUITION|REGISTRATION|BOOKS|UNIFORM|BUS|ACTIVITY|LATE_FEE|APPEAL|OTHER"; bool optional; bool taxable }
  FEE_STRUCTURE { uuid id; uuid academic_year_id; uuid grade_node_id; jsonb name; string currency; string status }
  FEE_STRUCTURE_LINE { uuid structure_id; uuid fee_item_id; bigint amount_minor }
  INSTALLMENT_PLAN { uuid id; uuid structure_id; jsonb name; bool is_default }
  INSTALLMENT { uuid id; uuid plan_id; int ordinal; date due_on; numeric share_pct }
  STUDENT_FEE_ASSIGNMENT { uuid id; uuid student_id; uuid structure_id; uuid installment_plan_id; uuid[] optional_items; string status }
  DISCOUNT_RULE { uuid id; string kind "SIBLING|STAFF_CHILD|MERIT|MANUAL"; jsonb name; string value_type "PERCENT|FIXED"; numeric value; jsonb conditions; uuid[] fee_item_ids }
  DISCOUNT_GRANT { uuid id; uuid assignment_id; uuid rule_id; bigint amount_minor; string status "PENDING|APPROVED|REJECTED"; uuid approved_by }
  INVOICE { uuid id; uuid student_id; uuid branch_id; string number UK; date issued_on; date due_on; bigint total_minor; bigint paid_minor; string currency; string status "OPEN|PARTIAL|PAID|VOID|OVERDUE"; string source }
  INVOICE_LINE { uuid id; uuid invoice_id; uuid fee_item_id; jsonb description; bigint amount_minor; bigint discount_minor }
  PAYMENT { uuid id; uuid student_id; uuid payer_guardian_id; uuid branch_id; uuid shift_id; string method "CASH|TRANSFER|CARD|WALLET|ONLINE"; bigint amount_minor; string currency; string reference; string gateway; string gateway_txn_id; string idempotency_key UK; string status "PENDING|POSTED|REVERSED|FAILED"; timestamptz posted_at }
  PAYMENT_ALLOCATION { uuid payment_id; uuid invoice_id; bigint amount_minor }
  RECEIPT { uuid id; uuid payment_id; string number UK "gap-free per branch/year"; string object_key }
  PAYMENT_REVERSAL { uuid id; uuid payment_id; string kind "VOID|REFUND"; bigint amount_minor; string reason; uuid requested_by; uuid approved_by; string status }
  CASHIER_SHIFT { uuid id; uuid branch_id; uuid cashier_id; timestamptz opened_at; bigint opening_float_minor; timestamptz closed_at; jsonb counted_denominations; bigint counted_minor; bigint expected_minor; bigint variance_minor }
  LEDGER_ENTRY { uuid id; uuid student_id; date entry_date; string kind "INVOICE|PAYMENT|DISCOUNT|REVERSAL|LATE_FEE"; uuid source_id; bigint debit_minor; bigint credit_minor; string currency }
  EXCHANGE_RATE { string base; string quote; numeric rate; date valid_from }
  EXPENSE_CATEGORY { uuid id; jsonb name }
  EXPENSE { uuid id; uuid branch_id; uuid category_id; bigint amount_minor; string currency; date spent_on; string status; uuid approved_by; string attachment_key }
  PAYROLL_RUN { uuid id; string period "YYYY-MM"; string status "DRAFT|APPROVED|POSTED"; bigint total_minor }
  PAYROLL_LINE { uuid id; uuid run_id; uuid staff_id; bigint base_minor; int sessions; bigint sessions_minor; bigint deductions_minor; bigint net_minor }
  NUMBER_SEQUENCE { string scope "RECEIPT:branch:year"; bigint next_value }
```

### 3.13 booking (tutoring)

```mermaid
erDiagram
  TUTORING_OFFERING ||--o{ TUTORING_SESSION : schedules
  TUTORING_SESSION ||--o{ BOOKING : seats
  TUTORING_SESSION ||--o{ WAITLIST_ENTRY : queues
  BOOKING ||--o| CHECK_IN : "attended by"
  TEACHER_SETTLEMENT ||--o{ SETTLEMENT_LINE : itemizes
  EXTERNAL_LEARNER ||--o{ BOOKING : makes
  TUTORING_OFFERING { uuid id; uuid branch_id; uuid subject_id; uuid grade_node_id; uuid teacher_id; jsonb title; string pricing "PER_SESSION|MONTHLY"; bigint price_minor; string currency; int capacity; numeric teacher_share_pct; jsonb cancellation_policy; bool open_to_external }
  TUTORING_SESSION { uuid id; uuid offering_id; timestamptz starts_at; timestamptz ends_at; uuid room_id; string online_url; string status }
  EXTERNAL_LEARNER { uuid id; uuid user_id; jsonb full_name; string phone_e164; date birth_date; uuid guardian_consent_id }
  BOOKING { uuid id; uuid session_id; uuid offering_id; uuid learner_id; string learner_type "STUDENT|EXTERNAL"; string status "HELD|CONFIRMED|CANCELLED|NO_SHOW|ATTENDED"; timestamptz hold_expires_at; uuid invoice_id; string idempotency_key UK }
  WAITLIST_ENTRY { uuid id; uuid session_id; uuid learner_id; int position; timestamptz notified_at }
  CHECK_IN { uuid booking_id; timestamptz at; uuid by_user_id; string method "QR|MANUAL" }
  TEACHER_SETTLEMENT { uuid id; uuid teacher_id; string period; bigint gross_minor; bigint share_minor; string status }
  SETTLEMENT_LINE { uuid settlement_id; uuid session_id; int attendees; bigint revenue_minor; bigint share_minor }
```

### 3.14 communication

```mermaid
erDiagram
  CONVERSATION ||--o{ PARTICIPANT : has
  CONVERSATION ||--o{ MESSAGE : contains
  MESSAGE ||--o{ MESSAGE_ATTACHMENT : carries
  MESSAGE ||--o{ MESSAGE_RECEIPT : "read by"
  MESSAGE ||--o{ MESSAGE_REPORT : reported
  CHAT_POLICY ||--o{ CHAT_POLICY_RULE : contains
  CONVERSATION { uuid id; string kind "DIRECT|GROUP|CLASS|SUBJECT|STAFF|PARENTS|ANNOUNCEMENT"; jsonb title; uuid context_ref; bool read_only; bool supervised; uuid created_by; timestamptz last_message_at }
  PARTICIPANT { uuid conversation_id; uuid user_id; string role "OWNER|ADMIN|MEMBER|OBSERVER"; bigint last_read_seq; bool muted; timestamptz joined_at; timestamptz left_at }
  MESSAGE { uuid id; uuid conversation_id; bigint seq; uuid sender_id; string kind "TEXT|IMAGE|FILE|VOICE|SYSTEM"; text body; uuid reply_to_id; uuid[] mentions; bool pinned; bool flagged; timestamptz edited_at; string client_msg_id UK; tsvector search }
  MESSAGE_ATTACHMENT { uuid id; uuid message_id; string object_key; string mime; bigint size; int duration_ms }
  MESSAGE_RECEIPT { uuid message_id; uuid user_id; timestamptz delivered_at; timestamptz read_at }
  MESSAGE_REPORT { uuid id; uuid message_id; uuid reporter_id; string reason; string status; uuid reviewed_by }
  USER_BLOCK { uuid blocker_id; uuid blocked_id }
  CHAT_POLICY { uuid id; int retention_days; jsonb profanity_terms; jsonb quiet_hours }
  CHAT_POLICY_RULE { uuid policy_id; string sender_role; string recipient_role; bool allowed; bool supervised; time from_time; time to_time }
```

### 3.15 notification

```mermaid
erDiagram
  NOTIFICATION_TEMPLATE ||--o{ NOTIFICATION : renders
  NOTIFICATION ||--o{ DELIVERY : "sent via"
  NOTIFICATION_PREFERENCE
  NOTIFICATION_TEMPLATE { uuid id; uuid tenant_id "null = platform default"; string event_key; string channel; string locale; string subject_tpl; text body_tpl; int version }
  NOTIFICATION { uuid id; uuid user_id; string event_key; string category; jsonb payload; jsonb rendered; string priority "NORMAL|CRITICAL"; timestamptz read_at; string dedup_key UK }
  DELIVERY { uuid id; uuid notification_id; string channel; string provider; string status "QUEUED|SENT|DELIVERED|FAILED|SUPPRESSED"; int attempts; string provider_msg_id; text error }
  NOTIFICATION_PREFERENCE { uuid user_id; string category; string[] channels; time quiet_from; time quiet_to }
```

### 3.16 analytics (read models — rebuilt from events)

```mermaid
erDiagram
  RM_STUDENT_SUBJECT_PERF { uuid tenant_id; uuid student_id; uuid subject_id; uuid assessment_id; date held_on; uuid grading_period_id; numeric pct; numeric class_avg_pct }
  RM_STUDENT_OBJECTIVE_MASTERY { uuid student_id; uuid objective_id; uuid unit_id; numeric earned; numeric possible; date last_on }
  RM_STUDENT_ENGAGEMENT_DAILY { uuid student_id; date day; int present; int absent; int hw_due; int hw_submitted; int exams_due; int exams_taken; int content_views; int app_minutes }
  RM_TEACHER_KPI_MONTHLY { uuid teacher_id; string month; numeric results_avg; numeric coverage_pct; numeric punctuality_pct; numeric grading_turnaround_h; numeric survey_score; numeric observation_score; numeric composite }
  RM_SUBJECT_STATS { uuid subject_id; uuid class_section_id; uuid teacher_id; uuid assessment_id; numeric avg; numeric pass_rate; jsonb histogram }
  RM_ITEM_ANALYSIS { uuid exam_question_id; uuid question_id; int n; numeric p_value; numeric discrimination; jsonb option_counts }
  RM_FINANCE_DAILY { uuid branch_id; date day; string fee_kind; bigint due_minor; bigint collected_minor; bigint discount_minor; string currency }
  RM_EARLY_WARNING { uuid student_id; string rule_key; string severity; jsonb evidence; timestamptz raised_at; timestamptz resolved_at }
```

### 3.17 documents, audit, cross-cutting

```mermaid
erDiagram
  DOC_TEMPLATE ||--o{ RENDER_JOB : used_by
  RENDER_JOB ||--o| GENERATED_FILE : produces
  IMPORT_JOB ||--o{ IMPORT_ROW_RESULT : reports
  DOC_TEMPLATE { uuid id; uuid tenant_id; string kind "EXAM|ANSWER_KEY|BUBBLE_SHEET|REPORT_CARD|TRANSCRIPT|RECEIPT_A4|RECEIPT_80MM|ID_CARD|CERTIFICATE|INVOICE"; string locale; text html; text css; int version; bool is_default }
  RENDER_JOB { uuid id; string kind; jsonb input_ref; string format "PDF|DOCX|XLSX"; string status; int progress; text error }
  GENERATED_FILE { uuid id; uuid job_id; string object_key; string sha256; bigint size; timestamptz expires_at }
  IMPORT_JOB { uuid id; string entity; string object_key; bool dry_run; string status; int total; int ok; int failed }
  IMPORT_ROW_RESULT { uuid job_id; int row_no; string status; jsonb errors; uuid created_id }
  AUDIT_EVENT { uuid id; uuid tenant_id; uuid actor_user_id; uuid support_session_id; string action; string entity_type; uuid entity_id; jsonb before; jsonb after; inet ip; string user_agent; string request_id; timestamptz at }
  OUTBOX_EVENT { uuid id; uuid tenant_id; string aggregate_type; uuid aggregate_id; string event_type; jsonb payload; timestamptz occurred_at; timestamptz published_at }
  IDEMPOTENCY_KEY { uuid tenant_id; uuid user_id; string key; string request_hash; int status; jsonb response; timestamptz expires_at }
```

`AUDIT_EVENT` is append-only: the application role has `INSERT` but not `UPDATE`/`DELETE` on it; it is partitioned by month.

### 3.18 vertical extensions

```mermaid
erDiagram
  DAILY_REPORT ||--o{ DAILY_REPORT_ENTRY : contains
  SKILL_AREA ||--o{ MILESTONE : groups
  MILESTONE ||--o{ MILESTONE_ASSESSMENT : rated
  PICKUP_AUTHORIZATION ||--o{ PICKUP_EVENT : verifies
  COURSE ||--o{ COURSE_PREREQUISITE : requires
  COURSE ||--o{ COURSE_SECTION : offered
  COURSE_SECTION ||--o{ COURSE_REGISTRATION : enrolls
  DAILY_REPORT { uuid id; uuid student_id; date day; string mood; text notes; string status "DRAFT|SENT"; timestamptz sent_at }
  DAILY_REPORT_ENTRY { uuid id; uuid report_id; string kind "MEAL|NAP|TOILET|ACTIVITY|PHOTO|HEALTH|INCIDENT"; time at; jsonb data; string object_key }
  SKILL_AREA { uuid id; jsonb name; int ordinal }
  MILESTONE { uuid id; uuid skill_area_id; jsonb description; int age_from_months; int age_to_months }
  MILESTONE_ASSESSMENT { uuid id; uuid milestone_id; uuid student_id; string rating "NOT_YET|EMERGING|ACHIEVED"; date on_date; uuid by_staff_id }
  PICKUP_AUTHORIZATION { uuid id; uuid student_id; jsonb person; string phone; string photo_key; date valid_to }
  PICKUP_EVENT { uuid id; uuid student_id; uuid authorization_id; uuid verified_by; string method "OTP|QR|PHOTO"; timestamptz at }
  COURSE { uuid id; uuid department_node_id; string code; jsonb title; numeric credit_hours }
  COURSE_PREREQUISITE { uuid course_id; jsonb expression "AND/OR tree of course ids + min grade" }
  COURSE_SECTION { uuid id; uuid course_id; uuid term_id; string code; uuid instructor_id; int capacity; uuid room_id }
  COURSE_REGISTRATION { uuid id; uuid section_id; uuid student_id; string status "REGISTERED|WAITLISTED|DROPPED|COMPLETED"; string final_letter; numeric gpa_points }
```

Add-on modules (M34) each own a schema (`addon_transport`, `addon_library`, `addon_inventory`, `addon_hr`, `addon_canteen`, `addon_events`, `addon_certificates`, `addon_forms`, `addon_liveclass`); their ERDs are defined in step 12 and follow the same conventions.
