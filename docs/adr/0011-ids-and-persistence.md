# ADR-0011 UUIDv7 identifiers, soft delete, optimistic locking, immutable posted records

- Status: Accepted · 2026-12-09
- Decision: IDs are UUIDv7 generated in the application (time-ordered, index-friendly, safe to create offline). Every aggregate has `version` (optimistic locking; API uses `If-Match`/ETag), audit columns and `deleted_at`. Posted financial entries and published marks are immutable: corrections are reversal entries or audited amendments; DB triggers reject `UPDATE`/`DELETE` on posted rows.
