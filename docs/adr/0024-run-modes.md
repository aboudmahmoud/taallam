# ADR-0024 Three run modes: stage, beta and production

- Status: Accepted · 2026-12-10
- Context: People who try the product should not have to find a phone number and read a code in a log. Testers need the real sign-in without its limits. Real institutions need every guard.
- Decision:
  - One setting, `taallam.mode` (`TAALLAM_MODE`; `-Pmode=` for `:app:devRun`), with three values. **A server that says nothing runs as production.** An unknown value stops the start.

    | | stage | beta | production |
    |---|---|---|---|
    | Signing in | one tap on a demonstration account (grant `quick`) | phone or password, code shown on the screen | phone or password, code by SMS |
    | Code limits, waiting time, locking after wrong passwords, two-factor code | off | off | on |
    | Signing key | made at start when none is set | same | required, the server does not start without it |
    | SMS | written to the log | written to the log | needs a provider; none is chosen yet |
    | Tenant isolation, permissions, encryption, audit log | on | on | on |

  - The one-tap grant works only for the institutions named in `taallam.stage.tenants`. A real institution on a stage server still needs its own sign-in.
  - `GET /public/sign-in-mode` tells the apps what to show. It returns accounts only in the stage mode.
  - The development server listens only on this computer (`127.0.0.1`) unless the mode is production.
- Consequences:
  - Stage and beta must never hold real data: anyone who reaches the server can enter.
  - The mode changes how people prove who they are, never what they may see afterwards, so a fault in permissions or isolation shows up in stage as well.
