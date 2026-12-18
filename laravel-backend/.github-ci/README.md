# CI for the Laravel backend

`backend-laravel.yml` is the GitHub Actions workflow for this folder. It is kept here, outside
`.github/`, so that it does not run yet. To activate it, move it from the repository root:

```bash
git mv laravel-backend/.github-ci/backend-laravel.yml .github/workflows/backend-laravel.yml
```

Jobs:

* **quality** — Pint (`--test`), Larastan level 8, Rector dry run.
* **test** — Pest (Unit, Feature, Arch, Contract suites) against MySQL 8.4 started with the
  server settings of `docker/mysql/conf.d/taallam.cnf` (04 §2) and a Redis 7 service.
