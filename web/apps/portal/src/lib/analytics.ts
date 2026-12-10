import { fetchBlob, saveBlob, type Schemas } from "../api/client";

export type PeriodKind = Schemas["PeriodKind"];
export type StudentPerformance = Schemas["StudentPerformance"];
export type MasteryRow = Schemas["MasteryRow"];
export type EngagementSeries = Schemas["EngagementSeries"];
export type EarlyWarning = Schemas["EarlyWarning"];
export type TeacherEvaluation = Schemas["TeacherEvaluation"];
export type TeacherWeights = Schemas["TeacherEvaluationWeights"];
export type SubjectAnalytics = Schemas["SubjectAnalytics"];
export type ItemAnalysisRow = Schemas["ItemAnalysisRow"];
export type Dashboard = Schemas["Dashboard"];
export type Widget = NonNullable<Dashboard["widgets"]>[number];
export type Survey = Schemas["Survey"];

/** The period a report covers, as the analytics endpoints take it. */
export type PeriodValue = { periodKind: PeriodKind; periodRef?: string; from?: string; to?: string };

export const WEIGHT_KEYS = ["results", "resultsTrend", "coverage", "punctuality", "gradingTurnaround", "surveys", "observations"] as const;

/** Query parameters for a period; incomplete choices (a grading period not yet picked) give null. */
export function periodQuery(p: PeriodValue): Record<string, string> | null {
  if (p.periodKind === "RANGE") {
    if (p.from && p.to && p.from > p.to) return null;
    return { periodKind: "RANGE", ...(p.from ? { from: p.from } : {}), ...(p.to ? { to: p.to } : {}) };
  }
  if (!p.periodRef) return null;
  return { periodKind: p.periodKind, periodRef: p.periodRef };
}

/** Weights are valid when each lies in 0–100 and together they make 100. */
export function weightsProblem(w: TeacherWeights): string | null {
  const values = WEIGHT_KEYS.map((k) => w[k] ?? 0);
  if (values.some((v) => !Number.isFinite(v) || v < 0 || v > 100)) return "range";
  if (Math.abs(values.reduce((a, b) => a + b, 0) - 100) > 0.01) return "total";
  return null;
}

export const SEVERITY_ORDER: Record<string, number> = { CRITICAL: 0, WARNING: 1, INFO: 2 };

/** Downloads an analytics report as XLSX or PDF with the same filter. */
export async function downloadReport(path: string, query: Record<string, string>, format: "XLSX" | "PDF", name: string) {
  const params = new URLSearchParams({ ...query, format });
  const { blob, fileName } = await fetchBlob(`${path}?${params}`);
  saveBlob(blob, fileName ?? `${name}.${format.toLowerCase()}`);
}
