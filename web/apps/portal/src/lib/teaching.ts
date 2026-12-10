import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../api/client";
import { useBranch, today } from "../components/ui";
import { pickYear, useClasses, useYears } from "./academic";

export type Assignment = Schemas["TeachingAssignment"];
export type Syllabus = Schemas["Syllabus"];
export type Unit = Schemas["Unit"];
export type Lesson = Schemas["Lesson"];
export type TeachingPlan = Schemas["TeachingPlan"];
export type CoverageRow = Schemas["CoverageRow"];
export type Delivery = Schemas["LessonDelivery"];
export type Term = Schemas["Term"];
export type ContentItem = Schemas["ContentItem"];
export type Homework = Schemas["Homework"];
export type Submission = Schemas["Submission"];
export type Attachment = Schemas["Attachment"];

/** Branch → active year → its classes and the teaching assignments the caller can see today (a teacher sees their own). */
export function useTeachingContext() {
  const branch = useBranch();
  const years = useYears(branch.branchId);
  const year = pickYear(years.data);
  const classes = useClasses(year?.id);
  const assignments = useQuery({
    queryKey: ["assignments", year?.id, "today"],
    enabled: !!year,
    queryFn: async () =>
      unwrap(await api.GET("/api/v1/teaching-assignments", { params: { query: { academicYearId: year!.id, asOf: today() } } })) as Assignment[],
  });
  const terms = useQuery({
    queryKey: ["terms", year?.id],
    enabled: !!year,
    queryFn: async () => unwrap(await api.GET("/api/v1/academic-years/{id}/terms", { params: { path: { id: year!.id! } } })) as Term[],
  });
  return { ...branch, year, classes, assignments, terms };
}

/** The term containing [day], else the first one. */
export function currentTerm(terms: Term[] | undefined, day = today()): Term | undefined {
  if (!terms?.length) return undefined;
  return terms.find((t) => t.startsOn <= day && day <= t.endsOn) ?? terms[0];
}

const DAY = 86_400_000;
const parse = (d: string) => Date.UTC(Number(d.slice(0, 4)), Number(d.slice(5, 7)) - 1, Number(d.slice(8, 10)));
const format = (ms: number) => new Date(ms).toISOString().slice(0, 10);

/** Week starts of a term: the term's first day, then every 7 days while inside the term. */
export function termWeeks(term: Term): string[] {
  const out: string[] = [];
  for (let d = parse(term.startsOn); d <= parse(term.endsOn); d += 7 * DAY) out.push(format(d));
  return out;
}

/** Spreads lessons over the weeks in order, as evenly as possible (the plan builder's starting point). */
export function distribute(lessonIds: string[], weeks: string[]): { lessonId: string; weekStart: string; ordinal: number }[] {
  if (!weeks.length) return [];
  const perWeek = Math.max(1, Math.ceil(lessonIds.length / weeks.length));
  return lessonIds.map((lessonId, i) => {
    const w = Math.min(Math.floor(i / perWeek), weeks.length - 1);
    return { lessonId, weekStart: weeks[w]!, ordinal: (i % perWeek) + 1 };
  });
}

/** A fresh key per attempt (retries of the same attempt reuse it). */
export function newKey(): string {
  return typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
}
