# Monorepo Layout

```
taallam/
├─ README.md
├─ .editorconfig  .gitignore  .gitattributes
├─ .github/workflows/
│   ├─ backend.yml        Pint, Larastan, Rector, Pest on MySQL (unit, feature, arch, isolation, contract)
│   ├─ web.yml            lint, typecheck, unit, Playwright e2e against docker-compose stack
│   ├─ mobile.yml         shared tests, Android build, iOS build (macOS runner)
│   ├─ desktop.yml        build, test, MSIX/Velopack package, signing
│   ├─ contract.yml       OpenAPI lint (Spectral), breaking-change check, client regeneration check
│   └─ security.yml       gitleaks, dependency scan, SBOM
├─ api/
│   └─ openapi/
│       ├─ taallam.yaml           single contract (bundled), source of truth
│       └─ spectral.yaml          lint rules (problem+json, ids, pagination, tags)
├─ laravel-backend/               the API (Laravel 13, PHP 8.3+, MySQL 8.4 or MariaDB; ADR-0028)
│   ├─ app/Platform/               shared kernel: tenancy, HTTP, outbox, jobs, crypto, money, search
│   ├─ app/Modules/<Module>/       one folder per bounded context
│   ├─ routes/  database/  config/  resources/  tests/
│   └─ deploy/hostinger/           deployment on shared hosting
├─ web/
│   ├─ package.json  pnpm-workspace.yaml  tsconfig.base.json
│   ├─ packages/
│   │   ├─ api-client/            generated from api/openapi (openapi-typescript + openapi-fetch) + TanStack Query hooks
│   │   ├─ ui/                    RTL-first design system (tokens, components, charts wrappers, rich-text + math editor)
│   │   ├─ i18n/                  ar.json / en.json, ICU message format, number/date formatting (Arabic-Indic, Hijri)
│   │   └─ auth/                  OIDC PKCE client, route guards, permission hooks
│   └─ apps/
│       ├─ portal/                admin, teacher, student, parent portals (role-based routing, code-split)
│       └─ platform-console/      super admin
├─ mobile/
│   ├─ settings.gradle.kts  gradle/libs.versions.toml
│   ├─ composeApp/                Android/iOS entry, navigation host, DI root
│   ├─ core/{designsystem,network,database,sync,auth,i18n,common,testing}
│   ├─ feature/{auth,home,timetable,attendance,content,homework,exams,results,chat,notifications,fees,tutoring,nursery,analytics,profile}
│   │   └─ each: presentation (MVI store + screens) / domain (use cases) / data (repositories, remote, local)
│   ├─ androidApp/  iosApp/       platform shells, white-label flavors
│   └─ api-client/                generated Kotlin (OpenAPI Generator, kotlin multiplatform + ktor)
├─ desktop/
│   ├─ Taallam.Desktop.sln  Directory.Packages.props (central package management)  global.json
│   ├─ src/
│   │   ├─ Taallam.Desktop/               Avalonia app, generic host, DI, navigation
│   │   ├─ Taallam.Desktop.Core/          ViewModels (CommunityToolkit.Mvvm), services, sync engine
│   │   ├─ Taallam.Desktop.ApiClient/     generated (NSwag/Kiota) from OpenAPI
│   │   ├─ Taallam.Desktop.Data/          SQLite cache (EF Core), outbox
│   │   ├─ Taallam.Desktop.Devices/       ESC/POS printing, barcode/QR HID scanners, Windows print spooler
│   │   └─ Taallam.Desktop.Localization/  ar/en .resx
│   └─ tests/{Taallam.Desktop.Core.Tests,Taallam.Desktop.Devices.Tests}
└─ docs/
    ├─ 01-requirements.md  02-permission-matrix.md  03-domain-model.md  04-architecture.md
    ├─ 05-monorepo-layout.md  06-task-breakdown.md
    ├─ adr/                       0001-… short ADRs
    └─ PROGRESS.md
```

## Versioning and pinning
- One version catalog per project: `laravel-backend/composer.lock`, `mobile/gradle/libs.versions.toml`, `web/package.json` + `pnpm-lock.yaml`, `desktop/Directory.Packages.props`.
- Exact versions are pinned when each project is scaffolded, after checking the official release pages; Renovate keeps them current.

## Contract flow
`api/openapi/taallam.yaml` → CI generates:
- The Laravel routes and answers are checked against it by the contract tests.
- TypeScript types → `web/packages/api-client`.
- Kotlin Multiplatform client → `mobile/api-client`.
- C# client → `desktop/src/Taallam.Desktop.ApiClient`.
A PR that changes the contract without regenerated clients fails `contract.yml`; breaking changes in `/api/v1` fail unless labeled `api-breaking` and accompanied by a `/api/v2` route.
