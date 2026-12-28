# ADR-0025 Student and parent apps that find the institution from the phone number

- Status: Accepted · 2026-12-10
- Context: A student or parent installs one app from the store. They know their phone number; they do not know an institution code. A parent may have children in two institutions.
- Decision:
  - **The phone is proven first, the institution is found afterwards.** `POST /auth/phone/request` sends a code, `POST /auth/phone/accounts` returns the accounts of that phone once the code is right, and the grant `phone` opens one of them. With a single account the app opens it directly.
  - **Nothing about accounts is said before the code is right.** The answer for an unknown number is the same; it only never receives a code. Wrong codes are counted in their own transaction. In production at most five codes an hour go to one number.
  - The lookup across institutions is one database function with the owner's rights (`V2200__phone_sign_in.sql`) that takes a phone number and returns institution and user ids. Everything else stays behind row-level security.
  - **One code base, three Android apps** (flavor dimension `audience`): `all`, `student` and `parent`, with their own names and package ids. The audience goes with the sign-in, so the student app opens only student accounts and the parent app only guardians. White-label brands get the same three, and theirs open only their own institution.
  - The session is kept on the phone in the Android Keystore or the iOS Keychain, and Android backups are off.
  - `GET /students/{id}/exams` lets a parent see their child's exams. It never carries the attempt, so a parent cannot enter an exam.
  - **Amended 2026-12-28:** no app and no portal asks for an institution code any more. The phone (or phone and password) finds the accounts everywhere; whoever has several chooses from a list. The code stays an internal name of the institution.
- Consequences:
  - Students need a phone number on their account to use the app. Students without one are followed by their parents' app.
  - Publishing needs the owner's store accounts and signing keys. The iOS project still has to be created on a Mac.
