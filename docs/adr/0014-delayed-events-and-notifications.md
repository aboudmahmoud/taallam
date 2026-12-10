# ADR-0014 Delayed events and notification delivery

- Status: Accepted · 2026-12-10
- Context: an absence alert must reach guardians a few minutes after a teacher marks a student absent, but not if the teacher corrects it within that window (R9.4, AT-3.2). Several later features need the same "do this later unless cancelled" shape: installment reminders, exam start notices, booking reminders. Notifications themselves must go out by push to parents who have the app, by SMS to those who do not, respect quiet hours, and be retried without being sent twice.
- Decision:
  - **Delayed events**: `platform.delayed_event` holds an event, a due time and a dedup key that is unique per tenant while pending. `DelayedEvents.schedule(key, event, dueAt)` upserts, so re-marking the same student pushes the due time instead of adding a second alert. `cancel(tenant, key)` removes it. `DelayedEventRelay.releaseDue(now)` moves due rows into the outbox in one transaction, so a released event is delivered with the outbox guarantees (ADR-0003). The table has no row-level security, like `outbox_event`: only the system relay touches it.
  - **The consumer re-checks**: the attendance absence notifier runs on the released event and checks again that the student is still recorded absent that day. Cancellation is an optimisation; the re-check is the guarantee.
  - **Notifications** (`notification` module): `NotificationApi.notify` stores one in-app notification per user (unique by user and dedup key, so redelivery is harmless) and one delivery row per channel. Channels: in-app always; push to every registered device; SMS only when the user has no device, or for categories that ask for it. Quiet hours defer non-critical deliveries. Deliveries are claimed with `SKIP LOCKED`, sent after the business transaction commits, and retried with exponential backoff (30 s × 2ⁿ, 5 attempts) before being marked FAILED.
  - **Gateways are ports**: `PushGateway` (FCM HTTP v1 with a service-account key when configured, else a logging gateway) and `SmsGateway` (logging gateway that masks the number until a vendor is chosen, open question Q3). Tests replace both with recording beans.
  - Templates are per event key, channel and language, with defaults shipped in the module and per-tenant overrides; variables use `{{name}}`.
- Consequences:
  - Delivery is at-least-once to the gateway; the user sees one in-app notification per dedup key.
  - The delay is configurable (`taallam.attendance.absence-notify-delay`, default 3 minutes); the relay polls every 5 s by default, so the effective delay is the configured value plus up to one poll interval.
  - Real SMS delivery waits for the vendor decision (Q3); until then SMS deliveries are logged with masked numbers.
