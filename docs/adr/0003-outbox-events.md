# ADR-0003 Domain events with transactional outbox and RabbitMQ

- Status: Accepted · 2026-12-09
- Decision: Modules write events to `<schema>.outbox_event` in the business transaction. A relay (worker profile, `SKIP LOCKED`) publishes to a RabbitMQ topic exchange. Consumers are idempotent by `eventId`. In-process reactions use Spring Modulith's event publication registry. RabbitMQ is chosen over Kafka because we need routing, per-consumer queues, delayed retries and a STOMP relay for chat, not log retention; event replay for projections uses an `event_archive` table.
- Consequences: at-least-once delivery; ordering per aggregate guaranteed by single-active-consumer queues where required.
