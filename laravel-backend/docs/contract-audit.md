# Contract audit (P13-T03)

Two checks keep the HTTP surface on the frozen contract, `api/openapi/taallam.yaml`:

- **Route parity** (`tests/Contract/RouteParityTest.php`): every operation of the spec has a Laravel route with the
  same method, path and `x-permission`, and no `api/v1` route exists outside the spec (test-only routes aside).
- **Response audit**: with `TAALLAM_CONTRACT_AUDIT=<file>`, every `/api/v1` response the whole suite produces is
  validated against the spec (`Tests\TestCase::call()` → `OpenApiContract`), and each mismatch is written to `<file>`
  as one JSON line `{op, status, why, body}`:

      TAALLAM_CONTRACT_AUDIT=/tmp/contract.jsonl php8.4 vendor/bin/pest --compact

  Signed file downloads (`…/content`) and test-only routes (`/api/v1/_…`) are left out.

The validator reads OpenAPI 3.0 types; `OpenApiContract` folds the spec's 3.1 nullable type lists
(`type: [array, 'null']`) into `nullable: true` when it loads the spec, which removed the 80 false failures the first
run reported (content items, homework, exams, document-template kinds and report/export sources, whose
nullable arrays tripped it).

## Fixed

- `POST/PUT /branches`, `POST/PUT /roles`, `PATCH /tenant`: `name` (and a branch's `address`) were accepted without
  `ar`, and then served back against `LocalizedText`'s `required: [ar]`. Kotlin binds them as `LocalizedText(ar, en?)`,
  so such a body is unreadable there: Laravel now answers the same 400 `malformed-body` (`Binding::text`).

## Result

Across the full suite, the remaining mismatches are places where the Kotlin backend itself answers outside the
spec. Laravel keeps the Kotlin answer, since that is what the shipped clients read; changing either side is a
contract decision, listed here rather than made:

| Operation | What Kotlin (and Laravel) answer | What the spec says |
|---|---|---|
| `POST/GET /addons/pos/sales`, `POST …/{id}/void` | `method: "ACCOUNT"` for a sale charged to the family's ledger (`Inventory.kt` `begin(…, if (b.chargeToLedger) "ACCOUNT" else b.method)`) | `PaymentMethod` has no `ACCOUNT` |
| `POST /sync/ops` | a rejected op's `problem` is `{status, code, detail}` (`Sync.kt` `SyncProblem`) | `Problem`, which requires `type` and `title` |
| `PUT /chat/policy` 422 | `errors` is a map field → code (`Realtime.kt` `mapOf("errors" to problems)`) | `Problem.errors` is a list of `{field, code, message}` |
| `GET /permissions` | the catalogue as a list of permission strings (`UsersController.kt` `List<String> = PermissionCatalog.ALL`) | a list of `Permission` objects |
| `GET /jobs/{id}` (failed job) | `error` is `{code, detail, status}` (`Jobs.kt` `JobView.error: Map`) | `Problem`, which requires `type` and `title` |
| `GET /addons/forms/{id}/responses?format=XLSX`, `GET /analytics/students/{id}/subjects?format=XLSX` | the spreadsheet (`AddonControllers.kt`: `"XLSX" -> file(…)`) | only `application/json` |

The requests the audit sees without an operation (`/api/v1/ping-test`, `/api/v1/test/stage-only`,
`/api/v1/does-not-exist` and similar) are the routing and error-rendering tests' own probes.
