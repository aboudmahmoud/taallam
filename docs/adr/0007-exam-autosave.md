# ADR-0007 Online exam autosave via Redis Streams

- Status: Accepted · 2026-12-09
- Context: 5,000 concurrent submitters per tenant with no lost answers and fast autosave.
- Decision: Autosaves append to a per-attempt Redis Stream (AOF `everysec`, replica) and return 202; a consumer group batches them into PostgreSQL with `client_seq` monotonic upserts. Final submit is synchronous and flushes the stream. Clients keep a local journal and resend unacknowledged items, so a Redis failover loses nothing that the client cannot replay.
- Consequences: Redis becomes part of the exam write path and must be HA (Sentinel/managed) in production.
