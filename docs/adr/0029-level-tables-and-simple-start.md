# ADR-0029: Level tables, demonstration data and a menu per role

- Status: accepted · 2026-12-28
- Context: The product is to be sold to private tutors, schools and universities. The portal showed every module to everybody, asked for an institution code nobody knows, had no data to look at, and spread a student's level over several pages.
- Decision:
  - **One table per level** under `/analytics/levels`: a student per subject, a student's attendance, and a teacher; each by week or month. They are computed on request from published marks and attendance records and stored nowhere, so they cannot disagree with their source.
    - Attendance counts present, late and early leave as attended and leaves excused days out.
    - A teacher's level is 70% the marks and 30% the attendance of the students they teach. It describes the classes, not the person's worth: the page says how it is made, and only management and the teacher see it.
    - Levels for marks: excellent from 85%, very good from 75, good from 65, acceptable from 50, weak below. Attendance is judged more strictly: 95, 90, 85 and 75.
    - A teacher sees the classes they teach, a student only themself, a parent only their children.
  - **The menu starts with at most seven entries**, chosen by role and institution type. Everything else stays under "More". The home page asks "what do you want to do?" with the same entries.
  - **Families need not say who they are.** `/results` and `/attendance/summary` without a student or class answer for the caller's own children.
  - The teacher who looks after a class sees its students in the student list too, as attendance and analytics already allowed; a nursery has no teaching assignments.
  - **`demo:seed` fills five institutions through the public API**, day by day from the start of the school year, so every rule and event of the real thing applies. It refuses to run in production mode. `--small` makes a short version.
  - **The owner of a tutoring institution may publish marks they entered.** A tutor who works alone has nobody else to review them. In schools and universities a second person is still required.
- Consequences:
  - The full demonstration takes about half an hour to make (42,541 calls), since it repeats a term of work call by call.
  - Tables over a whole branch and year read many rows; a table has at most 60 periods for that reason.

## Amendment (2026-12-28): the chart and the colours

- Above every level table a chart shows one row in full, the average beside it and the other rows faint behind them, over the bands of the scale. It draws the table's own answer, so there is no new endpoint. The trend's words come from the server's rule (the latest result against the mean of the earlier ones, two points either way) and the sentence under the name says which two numbers were compared.
- The platform's green is replaced by the colours of an exercise book: ink blue `#243B8C`, pencil yellow `#F5B82E`, margin red `#C0283C` on cool paper. The levels run from blue through grey to yellow and red, which stays readable without telling red from green. A migration moves institutions that still had the old default pair; an institution's own colours stay.
