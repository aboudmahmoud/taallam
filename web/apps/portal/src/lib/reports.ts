import type { Schemas } from "../api/client";
import { formatMoney } from "./money";

export type Source = Schemas["ReportSource"];
export type Field = NonNullable<Source["fields"]>[number];
export type Definition = Schemas["ReportDefinition"];
export type Table = Schemas["TabularReport"];
export type Aggregation = "COUNT" | "SUM" | "AVG" | "MIN" | "MAX";
export type Op = "EQ" | "NE" | "IN" | "GT" | "GTE" | "LT" | "LTE" | "BETWEEN" | "CONTAINS";

/** Roles that can hold a shared report: those that may open the reports page. */
export const REPORT_ROLES = ["owner", "branch-manager", "supervisor", "accountant"];

/** The comparisons worth offering for a field, most useful first. */
export function opsFor(type: Field["type"]): Op[] {
  switch (type) {
    case "STRING": return ["CONTAINS", "EQ", "NE"];
    case "ENUM": return ["EQ", "NE"];
    default: return ["GTE", "LTE", "EQ", "GT", "LT"];
  }
}

export interface FilterDraft { field: string; op: Op; value: string }

/** What the builder edits. A list shows chosen fields row by row; a summary shows measures per group. */
export interface Draft {
  id?: string;
  version?: number;
  name: { ar: string; en?: string };
  source: string;
  mode: "list" | "summary";
  fields: string[];
  groups: string[];
  measures: { field: string; aggregation: Aggregation }[];
  from: string;
  to: string;
  filters: FilterDraft[];
  sort: { field: string; dir: "ASC" | "DESC" } | null;
  sharedWithRoles: string[];
}

export function newDraft(source: Source): Draft {
  return {
    name: { ar: "" }, source: source.key!, mode: "list", fields: (source.fields ?? []).filter((f) => !f.key!.endsWith(".month")).slice(0, 6).map((f) => f.key!),
    groups: [], measures: [], from: "", to: "", filters: [], sort: null, sharedWithRoles: [],
  };
}

const minorToText = (v: unknown) => String(Number(v) / 100);

/** The definition the server runs; unfinished filter rows are left out. Amounts are typed in pounds and sent in piastres. */
export function toDefinition(d: Draft, source: Source): Definition {
  const typeOf = new Map((source.fields ?? []).map((f) => [f.key!, f.type]));
  const period = source.dateField && (d.from || d.to)
    ? [{ field: source.dateField, ...(d.from && d.to ? { op: "BETWEEN" as const, value: [d.from, d.to] } : d.from ? { op: "GTE" as const, value: d.from } : { op: "LTE" as const, value: d.to }) }]
    : [];
  return {
    name: { ar: d.name.ar.trim(), en: d.name.en?.trim() || undefined }, source: d.source,
    columns: d.mode === "list" ? d.fields.map((field) => ({ field })) : [...d.groups.map((field) => ({ field })), ...d.measures],
    filters: [...period, ...d.filters.filter((f) => f.field && f.value.trim()).map((f) => ({ field: f.field, op: f.op, value: typeOf.get(f.field) === "MONEY" ? Math.round(Number(f.value) * 100) : f.value.trim() }))],
    groupBy: d.mode === "summary" ? d.groups : [],
    sort: d.sort ? [d.sort] : [],
    sharedWithRoles: d.sharedWithRoles,
  };
}

/** A saved report back in the builder's form. */
export function toDraft(r: Definition, source: Source): Draft {
  const typeOf = new Map((source.fields ?? []).map((f) => [f.key!, f.type]));
  const measures = r.columns.filter((c) => c.aggregation).map((c) => ({ field: c.field!, aggregation: c.aggregation as Aggregation }));
  const { from, to } = periodOf(r, source);
  return {
    id: r.id, version: r.version, name: { ar: r.name.ar, en: r.name.en ?? undefined }, source: r.source, mode: measures.length || r.groupBy?.length ? "summary" : "list",
    fields: r.columns.filter((c) => !c.aggregation).map((c) => c.field!), groups: r.groupBy ?? [], measures, from, to,
    filters: (r.filters ?? []).filter((f) => f.field !== source.dateField).map((f) => ({ field: f.field!, op: f.op!, value: typeOf.get(f.field!) === "MONEY" ? minorToText(f.value) : String(f.value ?? "") })),
    sort: r.sort?.[0] ? { field: r.sort[0].field!, dir: r.sort[0].dir ?? "ASC" } : null, sharedWithRoles: r.sharedWithRoles ?? [],
  };
}

export function periodOf(r: Definition, source: Source | undefined): { from: string; to: string } {
  const f = r.filters?.find((x) => source?.dateField && x.field === source.dateField);
  const v = f?.value;
  if (f?.op === "BETWEEN" && Array.isArray(v)) return { from: String(v[0]), to: String(v[1]) };
  return { from: f?.op === "GTE" ? String(v) : "", to: f?.op === "LTE" ? String(v) : "" };
}

/** Whether the draft says enough to be run. */
export function isComplete(d: Draft): boolean {
  return d.mode === "list" ? d.fields.length > 0 : d.measures.length > 0 && d.measures.every((m) => m.field);
}

/** The result's columns of a draft, to sort by. */
export const columnKeys = (d: Draft): { key: string; field: string; aggregation?: Aggregation }[] =>
  d.mode === "list" ? d.fields.map((f) => ({ key: f, field: f })) : [...d.groups.map((f) => ({ key: f, field: f })), ...d.measures.map((m) => ({ key: `${m.field}_${m.aggregation.toLowerCase()}`, ...m }))];

export function cellText(v: unknown, type: string | undefined, currency: string | undefined, lang: string): string {
  if (v === null || v === undefined || v === "") return "—";
  if (type === "MONEY") return formatMoney({ amountMinor: Number(v), currency: currency ?? "EGP" }, lang);
  if (type === "PERCENT") return `${Number(v)}%`;
  return String(v);
}
