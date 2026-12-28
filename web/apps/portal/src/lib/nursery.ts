import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../api/client";
import { pickYear, useMyClasses, useYears } from "./academic";

export type DailyReport = Schemas["DailyReport"];
export type ReportEntry = NonNullable<DailyReport["entries"]>[number];
export type PickupAuthorization = Schemas["PickupAuthorization"];
export type Student = Schemas["Student"];
export const MOODS = ["HAPPY", "CALM", "TIRED", "UPSET", "SICK"] as const;
export const ENTRY_KINDS = ["MEAL", "NAP", "TOILET", "ACTIVITY", "HEALTH"] as const;
export const RATINGS = ["NOT_YET", "EMERGING", "ACHIEVED"] as const;

/** The children of a class, or (for a guardian) the guardian's own. */
export function useChildren(classId: string | null, own = false) {
  return useQuery({
    queryKey: ["nursery", "children", classId, own],
    enabled: own || !!classId,
    queryFn: async () => (unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 200, ...(classId ? { classId } : {}) } } })) as { items?: Student[] }).items ?? [],
  });
}

export function useNurseryClasses(branchId: string | null) {
  return useMyClasses(pickYear(useYears(branchId).data)?.id);
}

/** What an entry says, from its free data: the meal, the sleep times or the note. */
export function entryText(e: ReportEntry): string {
  const d = (e.data ?? {}) as Record<string, unknown>;
  return ["meal", "amount", "from", "to", "note"].map((k) => d[k]).filter((v) => v !== undefined && v !== null && v !== "").join(" · ");
}
