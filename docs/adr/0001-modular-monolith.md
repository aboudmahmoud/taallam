# ADR-0001 Modular monolith with Spring Modulith

- Status: Accepted · 2026-12-09
- Context: 18+ bounded contexts, one small team, need for transactional consistency (grades → results → report cards; payments → ledger) and a path to extract services later.
- Decision: One Spring Boot deployable built from one Gradle subproject per bounded context. Spring Modulith verifies module boundaries; ArchUnit enforces hexagonal layering. Modules interact through a published `<Module>Api` interface and domain events only. The same artifact runs in `api` and `worker` profiles to scale HTTP and background work independently.
- Consequences: + simple ops, local transactions, easy refactoring. − one release train; a noisy module can affect others (mitigated by worker split, bulkheads, per-module DB schemas that make extraction mechanical).
