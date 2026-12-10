# ADR-0006 Offline sync with operation log and explicit conflict rules

- Status: Accepted · 2026-12-09
- Decision: Pull sync by per-collection monotonic `change_seq` cursors with tombstones; push sync as a batch of client operations identified by UUIDv7 `opId` (idempotency key). Conflict rules are defined per entity (see 04-architecture §6.3), never generic last-writer-wins. CRDTs were considered and rejected: our offline writes are few, structured and governed by workflows (locked batches, deadlines) that CRDTs cannot express.
