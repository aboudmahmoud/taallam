# ADR-0022 Platform console as a tenant of its own, support access by consent, nursery and university modules, branded apps

- Status: Accepted · 2026-12-10
- Context: Step 11 adds the platform's own administration (M33), nursery mode (M31), university mode (M32) and white-label apps. The operators of the platform must run institutions without being able to look inside them, and most of the people inside are children (Law 151/2020).
- Decision:
  - **The platform is a tenant** with the reserved code `taallam-platform`. Its users are the operators. There is no super-user that bypasses row-level security: `backoffice.is_platform()` is true only in that tenant's context, and only the `backoffice` tables ask it. An institution's `*` permission never covers `platform:*`, on the server and in the web client alike.
  - **The first operator** is created on the first start from a phone number in the environment (`taallam.platform.operator-phone`), and signs in by OTP.
  - **Onboarding is a job over templates.** One JSON document per institution type has a section per module; each module seeds its own section through `InstitutionSeeder`. The open subscription says that onboarding finished, so a run that stopped halfway can be repeated.
  - **A plan limits modules.** A feature can be switched on only if the plan contains it. Usage is metered nightly in each institution's own context, and the platform keeps counts only. A per-student plan bills the highest number of active students measured in the period.
  - **Support access needs the institution's consent.** An operator asks with a reason and a duration (5 to 240 minutes). Someone of the institution who holds `tenancy:support:consent` approves. The operator then gets a token that is checked against the support session on every request, so a revocation takes effect at once. The token carries its own list of permissions. Every request made with it, refused ones included, is written to the institution's audit log as method, path and status; query strings are left out because a search may hold a child's name.
  - **`nursery` and `university` are separate modules**, each behind its feature. Both reuse people, classes, finance and scheduling through their public APIs.
    - Nursery: families see a daily report only after it was sent. A pickup needs a person on the child's list and a one-time code sent to that person's phone, or their photo checked by staff. Refused attempts are recorded. Notifications about an incident say only that there is a note.
    - University: prerequisites are an expression that is checked at registration. A student's registrations run one at a time, then the seats of the section one at a time, always in that order. Waitlisted courses count towards credits and clashes, so a later promotion can never break a rule.
  - **White label.** On the web, the institution's colors and logo come from its branding at run time. On Android, each file in `mobile/brands/*.properties` becomes a build flavor with its own application id, name, color and fixed institution code. `.github/workflows/white-label.yml` builds the store bundles and signs them only when the signing secrets exist.
- Consequences:
  - Platform reports can show counts, never people.
  - Branded apps share the payment-return scheme `taallam://`. On a phone with two of them, Android asks which app to open after a payment. Give each brand its own scheme before two institutions with the same families publish apps.
  - Branded iOS apps need the Xcode host project, which needs a Mac, and an answer to Q10 (who owns the store accounts).
  - Platform invoices are marked as paid by hand; the platform does not collect its own fees online.
