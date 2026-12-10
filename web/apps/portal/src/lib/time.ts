/**
 * Times belong to the institution, not to the device: a parent abroad, or a computer with the wrong zone, reads and
 * enters the same hour the school does. Everything that shows or reads a time goes through here.
 */
let zone = "Africa/Cairo";

/** Set when the institution is known (its branding or the signed-in account). An unknown zone keeps the current one. */
export function setSchoolZone(timeZone: string | null | undefined) {
  if (!timeZone) return;
  try {
    new Intl.DateTimeFormat("en", { timeZone });
    zone = timeZone;
  } catch {
    /* not known to this browser */
  }
}

export const schoolZone = () => zone;

const locale = (language: string) => (language === "ar" ? "ar-EG" : "en-GB");

/** An instant in the institution's zone, in the reader's language; date and time unless told otherwise. */
export function formatInstant(iso: string | Date | null | undefined, language: string, options: Intl.DateTimeFormatOptions = { dateStyle: "medium", timeStyle: "short" }): string {
  if (!iso) return "—";
  return new Intl.DateTimeFormat(locale(language), { ...options, timeZone: zone }).format(new Date(iso));
}

export const formatTime = (iso: string | null | undefined, language: string) => formatInstant(iso, language, { hour: "2-digit", minute: "2-digit" });

/** The institution's wall clock at an instant, as a `datetime-local` value (yyyy-MM-ddTHH:mm). */
export function localOf(instant: string | Date): string {
  const parts = new Intl.DateTimeFormat("en-US", { timeZone: zone, hourCycle: "h23", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" }).formatToParts(new Date(instant));
  const p = (type: string) => parts.find((x) => x.type === type)!.value;
  return `${p("year")}-${p("month")}-${p("day")}T${p("hour")}:${p("minute")}`;
}

const asUtc = (local: string) => Date.parse(`${local.slice(0, 16)}:00Z`);

/** The instant a `datetime-local` value names on the institution's wall clock, as ISO-8601. */
export function instantOf(local: string): string {
  const wall = asUtc(local);
  const offsetAt = (ms: number) => asUtc(localOf(new Date(ms))) - ms;
  // The offset is read twice because the first guess may fall on the other side of a clock change.
  const first = wall - offsetAt(wall);
  return new Date(wall - offsetAt(first)).toISOString();
}

/** Today's date at the institution (yyyy-MM-dd). */
export const schoolToday = () => localOf(new Date()).slice(0, 10);
