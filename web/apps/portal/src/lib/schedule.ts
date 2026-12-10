import type { Schemas } from "../api/client";

export type PeriodTemplate = Schemas["PeriodTemplate"];
export type Slot = PeriodTemplate["slots"][number];
export type Timetable = Schemas["Timetable"];
export type Entry = Schemas["TimetableEntry"];
export type Conflict = Schemas["ScheduleConflict"];
export type Occurrence = Schemas["CalendarOccurrence"];

/** Egyptian schools start the week on Sunday or Saturday; Sunday first, Saturday last (ISO 7 → 0, 6 → 6). */
export const dayOrder = (isoDay: number) => isoDay % 7;

/** Days and periods of a template, in display order. */
export function gridOf(template: PeriodTemplate | undefined) {
  const slots = template?.slots ?? [];
  const days = [...new Set(slots.map((s) => s.dayOfWeek))].sort((a, b) => dayOrder(a) - dayOrder(b));
  const periods = [...new Set(slots.map((s) => s.periodNo))].sort((a, b) => a - b);
  const slotAt = (day: number, period: number) => slots.find((s) => s.dayOfWeek === day && s.periodNo === period);
  return { days, periods, slotAt };
}

/** Builds the slots of a regular school day: [periods] lessons of [minutes] from [start], [gap] minutes apart, on every day in [days]. */
export function buildSlots(days: number[], periods: number, start: string, minutes: number, gap: number): Slot[] {
  const [h, m] = start.split(":").map(Number);
  const at = (total: number) => `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
  return days.flatMap((dayOfWeek) =>
    Array.from({ length: periods }, (_, i) => {
      const begin = h * 60 + m + i * (minutes + gap);
      return { dayOfWeek, periodNo: i + 1, startsAt: at(begin), endsAt: at(begin + minutes), isBreak: false };
    }),
  );
}

/** Sunday of the week containing [isoDate] (yyyy-mm-dd), as yyyy-mm-dd. */
export function weekStart(isoDate: string): string {
  const d = new Date(`${isoDate}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() - d.getUTCDay());
  return d.toISOString().slice(0, 10);
}

export function addDays(isoDate: string, n: number): string {
  const d = new Date(`${isoDate}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

/** The calendar date of an instant in the school's time zone. */
export function dateIn(instant: string, timeZone: string): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone, year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date(instant));
}

/** The conflicts carried by a 409 `schedule-conflict` problem. */
export function conflictsOf(problem: unknown): Conflict[] {
  const list = (problem as { conflicts?: Conflict[] } | undefined)?.conflicts;
  return Array.isArray(list) ? list : [];
}
