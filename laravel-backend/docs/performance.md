# Performance (P13-T05)

## Targets (06 §P13)

| Target | Measured here | Test |
|---|---|---|
| Exam autosave p95 ≤ 150 ms | p50 34.7 ms, p95 38.4 ms, max 98 ms over 400 saves through the whole HTTP stack | `tests/Feature/Assessment/AutosaveLatencyTest.php` |
| Dashboards < 2 s for 5,000 students | **not measured on the development machine**: seeding 920,000 fact rows took 30 minutes there under memory pressure, and the access token expired before the measured part. Run it on CI or staging. | `tests/Feature/Analytics/DashboardLoadTest.php` |

Both run only with `TAALLAM_LOAD_TESTS=1`: they measure the machine as much as the code. The requests run one after
another in one PHP process. The k6 scripts (`exam-5000`, `dashboards-5000`) measure concurrency, which depends on PHP
workers and the database. k6 is not installed on the development machine, since it is a system package; run those
scripts against a staging server.

`DashboardLoadTest` had never run: MySQL cannot open one temporary table twice in a query, so the number table it
seeds from could not be filled. It now builds the digits with a CTE, and signs in again after seeding, because a slow
seed can outlast the 10-minute access token.

## Search: FULLTEXT where it can be used

The four PostgreSQL GIN searches became MySQL FULLTEXT indexes in P02 (`student_search_idx`, `guardian_search_idx`,
`question_search_idx`, `message_search_idx`). Until now the queries matched `search_words` with a word-bounded `like`
only, because InnoDB shows FULLTEXT changes only after commit.

The index now narrows first and the `like` decides (`App\Platform\Search\FullText`):

- people search (students and guardians) and the question bank: `+w*` per word (word prefix), through `SearchMatch::where`;
- chat message search: `+w` per word (whole word), as Kotlin's `plainto_tsquery`.

MATCH is given only words the index certainly holds: letters and digits only, at least `innodb_ft_min_token_size`
long, and indexed with stopwords off. So it can never drop a row the `like` would keep, and `FullTextSearchTest` checks
that both give the same rows. Shorter words, such as two-letter Arabic names on a server with the default size of 3,
are matched by the `like` alone. `TAALLAM_SEARCH_FULLTEXT=false` turns the narrowing off. The test suite does that,
because its tests run inside one transaction.

These searches stay on `like` alone, since they have no FULLTEXT index in the Kotlin schema:

- exam titles;
- library items;
- the university catalogue;
- staff names;
- finance numbers.

Each of them is either filtered to one tenant and branch first, or matched in memory over a short candidate list.

## Indexes

The MySQL schema keeps every PostgreSQL index of the Flyway migrations, and `Schema` tests check that. 209 of the 454
`*_id` columns have no index starting with them (or with `tenant_id, column`). Almost all of them are:

- optional references (`invoice_id`, `document_file_id`);
- columns read only together with a leading column that is indexed;
- fact-table dimensions that are aggregated rather than looked up.

This is the same as in Kotlin. New indexes should come from the slow-query log of the P14 rehearsals on a
production-sized copy, not from guesses on test data.
