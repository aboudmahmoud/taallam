# ADR-0021 Tutoring: seats decided under one lock, money through finance, settlements per teacher

- Status: Accepted · 2026-12-10
- Context: Step 10 adds tutoring (M26). A centre, or a school with the `tutoring` feature, sells places in sessions to its own students and to outside learners. Two people must never get the last seat, a paid place must never be lost, and most outside learners are minors.
- Decision:
  - **One module, `booking`,** owns offerings, sessions, bookings, packages and settlements (`booking.*`).
  - **Seats are decided under a row lock.** Every change that takes or frees a seat first runs `select … for update` on the session row, then counts. `WaitlistIT` runs the race.
  - **The waitlist is bookings with status `WAITLISTED`, ordered by `waitlisted_at`.** The domain model drafted a separate `WAITLIST_ENTRY`. One table means a person can never be booked and waiting at the same time, and promotion is a status change.
  - **States.** Paying online gives `HELD` for 10 minutes. Paying at the centre, or a free session, gives `CONFIRMED`. A full session gives `WAITLISTED`. A freed seat goes to the first person waiting, held for 120 minutes. A sweep every 60 seconds releases expired holds. A payment that arrives after its hold expired takes a free seat if there is one; otherwise the money goes back (`PAID_AFTER_EXPIRY`).
  - **Money belongs to finance.** Booking raises charges and listens for payments. Refunds go through finance's reversal, which a second person approves; an unpaid invoice is voided. Finance reaches outside learners through the `ExternalPayers` port, so it does not depend on this module.
  - **Outside learners have an account, not a student file.** They sign up with a phone and OTP, and get the role `external-learner` with SELF scope. For a minor, a code is sent to the guardian's phone, and the consent is recorded in the identity consent ledger before any booking (Law 151/2020).
  - **Check-in** reads a signed code (`TQ1.<claims>.<hmac>`) that names the booking, not the person. It opens 60 minutes before the session starts and closes when it ends. `GET /tutoring/bookings/{id}/qr` gives the code as an image to clients without an encoder.
  - **Settlements** are computed per teacher and month by a background job from attended and paid seats and the teacher's share: DRAFT → APPROVED → PAID.
- Consequences:
  - Bookings of one session run one after another. That is fine for rooms of tens of seats; it is not a design for selling thousands of seats in one session.
  - A monthly package is one booking row per session sharing a `package_id`, so cancelling a single session needs no special case.
  - The guardian's code proves control of the phone number the learner entered, not the guardian's identity.
