# Permission Matrix (role × module × action)

Status: Draft 1 · 2026-12-09

## 1. Model

- **Permission** = `module:resource:action`, e.g. `grading:grade:approve`. The canonical list lives in
  `backend/modules/identity/src/main/resources/permissions.yaml` and is generated into the web, mobile and desktop clients.
- **Role** = named set of permissions. System roles below are templates seeded per tenant; tenants may clone and edit them or create custom roles.
- **Role assignment** = (user, role, scope). Scope is one of `PLATFORM`, `TENANT`, `BRANCH(id)`, `DEPARTMENT(id)`, `SELF`, `CHILDREN`, `ASSIGNMENTS`.
- **Effective access** = permission granted by *any* active assignment **and** the row passes that assignment's scope filter (ABAC).
  A user holding Teacher + Parent sees the union, but each request is evaluated in the **active context** chosen in the context switcher
  (the context is a claim in the access token: `ctx=role_assignment_id`). This prevents a teacher-parent from seeing other parents' data through a teacher screen.

### Actions

| Code | Meaning |
|---|---|
| V | View / list (within scope) |
| C | Create |
| U | Update |
| D | Delete (soft) / archive |
| A | Approve / reject |
| P | Publish / post / release |
| X | Export / print |
| I | Import |
| — | No access |

### Scope legend

`T` tenant-wide · `B` own branch · `Dp` own department/subjects in charge · `As` own teaching assignments · `Ch` linked children · `S` self only · `Pl` platform-wide

## 2. System roles

| Key | Role |
|---|---|
| SA | Platform super admin |
| OW | Institution owner / admin |
| BM | Branch manager |
| SV | Academic supervisor / HoD |
| TE | Teacher / assistant teacher |
| ST | Student |
| PA | Parent / guardian |
| AC | Accountant / cashier |
| RG | Registrar / receptionist |
| EX | External learner |

## 3. Matrix

Cell format: `actions@scope`. `SA` only has tenant data access through **audited impersonation** (`*` = via impersonation with consent).

| Module | SA | OW | BM | SV | TE | ST | PA | AC | RG | EX |
|---|---|---|---|---|---|---|---|---|---|---|
| M1 Setup (structure, years, rooms, subjects) | VCUD@Pl* | VCUDX@T | VU@B | V@Dp | V@As | V@S | V@Ch | V@T | V@B | — |
| M1 Branding & tenant settings | VCU@Pl | VU@T | V@B | — | — | — | — | — | — | — |
| M2 Student records | V@Pl* | VCUDXI@T | VCUDX@B | V@Dp | V@As | V@S | VU(contact)@Ch | V@T | VCUDXI@B | — |
| M2 Medical notes | — | VU@T | V@B | — | V(flag only)@As | V@S | VU@Ch | — | VU@B | — |
| M2 Admissions pipeline | — | VCUDAX@T | VCUDA@B | V@Dp | — | — | C(apply)/V@Ch | V@T | VCUDX@B | C(apply)@S |
| M2 Promotion / transfer / withdrawal | — | VCUAP@T | VCUA@B | V@Dp | — | — | — | V@T | VCU@B | — |
| M3 Staff | V@Pl* | VCUDXI@T | VCUX@B | V@Dp | V@S | — | — | V(pay)@T | V@B | — |
| M4 Assignments | — | VCUD@T | VCUD@B | VCU@Dp | V@As | V@S | V@Ch | — | V@B | — |
| M5 Curriculum & plans | — | VCUD@T | V@B | VCUDA@Dp | VCU@As | V@S | V@Ch | — | — | — |
| M5 Mark lesson taught | — | U@T | — | U@Dp | U@As | — | — | — | — | — |
| M6 Content | — | VCUDP@T | V@B | VCUDP@Dp | VCUDP@As | V@S | V@Ch | — | — | V(booked)@S |
| M7 Homework | — | V@T | V@B | V@Dp | VCUDP@As | V+submit@S | V@Ch | — | — | — |
| M8 Timetable | — | VCUDP@T | VCUDP@B | V@Dp | V@As | V@S | V@Ch | — | V@B | — |
| M8 Substitutions | — | VCU@T | VCU@B | VCU@Dp | V@As | V@S | V@Ch | — | — | — |
| M9 Student attendance | — | VCUX@T | VCUX@B | V@Dp | VCU@As | V@S | V+excuse@Ch | — | VCU@B | — |
| M9 Staff attendance | — | VCUX@T | VCUX@B | V@Dp | V/check-in@S | — | — | V@T | — | — |
| M10 Tickets | — | VUA@T | VUA@B | VU@Dp | VU(assigned)@As | VC@S | VC@Ch | VU(assigned)@T | VCU@B | VC@S |
| M10 Lesson Q&A | — | V@T | — | V@Dp | VU(answer)@As | VC@S | V@Ch | — | — | — |
| M10 Improvement plans | — | VCU@T | VCU@B | VCUA@Dp | VCU@As | V@S | V@Ch | — | — | — |
| M11 Question bank | — | V@T | — | VCUDAI@Dp | VCUI(own)/V(shared)@As | — | — | — | — | — |
| M12 Exam builder | — | V@T | V@B | VCUDA@Dp | VCU@As | — | — | — | — | — |
| M13 Exam printing | — | X@T | X@B | X@Dp | X(approved)@As | — | — | — | X@B | — |
| M14 Online exams (schedule/monitor) | — | V@T | V@B | VCUA@Dp | VCU@As | take@S | V(status)@Ch | — | — | take(booked)@S |
| M14 Essay grading | — | — | — | VU@Dp | VU@As | — | — | — | — | — |
| M15 Grade entry | — | V@T | V@B | VUA@Dp | VCU+submit@As | — | — | — | — | — |
| M15 Publish grades | — | P@T | P@B | — | — | — | — | — | — | — |
| M15 Amend published grade | — | U(audited)@T | — | A@Dp | request@As | — | — | — | — | — |
| M16 Grading schemes | — | VCUD@T | V@B | VCU@Dp | V@As | — | — | — | — | — |
| M17 Results & report cards | — | VPX@T | VPX@B | VX@Dp | VX@As | VX@S | VX@Ch | — | X@B | V@S |
| M18 Appeals | — | VA@T | VA@B | VUA@Dp | VU(remark assigned)@As | VC@S | VC@Ch | V(fee)@T | — | — |
| M19 Fee structures & discounts | V@Pl* | VCUDA@T | V@B | — | — | — | — | VCU@T | V@B | — |
| M20 Payments, receipts, shifts | — | VAX@T | VX@B | — | — | — | V+pay online@Ch | VCX+refund(req)@T | C(collect)@B | pay@S |
| M20 Refund / void approval | — | A@T | A@B | — | — | — | — | — | — | — |
| M21 Exchange rates | VCU@Pl | VCU@T | — | — | — | — | — | VCU@T | — | — |
| M22 Financial reports, expenses, payroll | — | VCUAX@T | VX@B | — | V(own payslip)@S | — | V(statement)@Ch | VCUX@T | — | — |
| M23 Chat | — | VC@T | VC@B | VC@Dp | VC@As | VC(policy)@S | VC(policy)@Ch | VC@T | VC@B | VC(booked teacher)@S |
| M24 Chat moderation & export | — | VX@T | V@B | V(student–teacher)@Dp | report/block@S | report/block@S | report/block@S | — | — | report/block@S |
| M24 Chat policy | — | VCU@T | — | — | — | — | — | — | — | — |
| M25 Notification templates | VCU@Pl | VCU@T | — | — | — | — | — | — | — | — |
| M25 Own preferences | VU@S | VU@S | VU@S | VU@S | VU@S | VU@S | VU@S | VU@S | VU@S | VU@S |
| M26 Tutoring catalog | — | VCUDP@T | VCUDP@B | V@Dp | VCU(own)@As | V+book@S | V+book@Ch | V@T | VCU+check-in@B | V+book@S |
| M26 Teacher settlement | — | VAX@T | VX@B | — | V@S | — | — | VCUX@T | — | — |
| M27 Student analytics | — | VX@T | VX@B | VX@Dp | VX@As | V@S | V@Ch | — | — | V@S |
| M28 Teacher evaluation | — | VCUX@T | VCUX@B | VCUX@Dp | V@S | — | — | — | — | — |
| M28 Survey feedback | — | VCU@T | — | — | — | C@S | C@Ch | — | — | — |
| M29 Subject analytics | — | VX@T | VX@B | VX@Dp | VX@As | — | — | — | — | — |
| M30 Dashboards | VX@Pl | VX@T | VX@B | VX@Dp | V@As | V@S | V@Ch | VX(finance)@T | V@B | V@S |
| M31 Nursery daily reports & milestones | — | VCUX@T | VCUX@B | VCUA@Dp | VCUP@As | — | V@Ch | — | — | — |
| M31 Pickup verification | — | VCU@T | VCU@B | — | VU@As | — | VCU(authorized list)@Ch | — | VU@B | — |
| M32 University registration | — | VCUDA@T | VCUA@B | VCUA@Dp | V@As | VC(register)@S | V@Ch | V@T | VCU@B | — |
| M33 Platform administration | VCUDAX@Pl | V(subscription)@T | — | — | — | — | — | V(invoices)@T | — | — |
| M33 Support impersonation | C(with consent)@Pl | A(grant consent)@T | — | — | — | — | — | — | — | — |
| M34 Add-ons (per add-on) | flags@Pl | VCUDX@T | VCU@B | per add-on | per add-on | V@S | V@Ch | POS/canteen@T | V@B | — |
| M35 Audit log | V@Pl | VX@T | V@B | — | — | — | — | — | — | — |
| M35 Import / export | — | IX@T | IX@B | X@Dp | X@As | — | — | IX@T | IX@B | — |
| M35 Report builder | V@Pl | VCUX@T | VCX@B | VCX@Dp | — | — | — | VCX@T | — | — |
| Roles & permissions admin | VCU(templates)@Pl | VCUD@T | — | — | — | — | — | — | — | — |

## 4. Scope resolution rules (implemented in `identity` + `ScopeFilter` per module)

| Scope | SQL predicate appended by the repository adapter (in addition to RLS `tenant_id`) |
|---|---|
| T | none |
| B | `branch_id = ANY(:ctxBranchIds)` |
| Dp | `subject_id = ANY(:ctxSubjectIds) AND branch_id = ANY(:ctxBranchIds)` |
| As | `(class_id, subject_id) IN (active assignments of :userId at :asOf)` — via `assignment_scope` read model |
| Ch | `student_id = ANY(:ctxChildIds)` (guardian links with `can_view = true`) |
| S | `owner_user_id = :userId` or `student_id = :ctxStudentId` |

## 5. Invariants enforced by tests

1. Every REST endpoint declares exactly one permission (`@RequiresPermission`) — an ArchUnit test fails on any unannotated controller method.
2. Every repository query over a scoped aggregate goes through `ScopedQuery` — tested with a "cross-scope probe" integration test per module that logs in as each role and asserts `404` for out-of-scope IDs (not `403`, to avoid enumeration).
3. Platform staff can only read tenant rows with an active `support_session` (RLS policy checks `app.support_session_id`).
4. Grade publication and payment refund are **four-eyes**: the approver cannot be the creator.
