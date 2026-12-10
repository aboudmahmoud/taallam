import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../api/client";

export type AcademicYear = Schemas["AcademicYear"];
export type ClassSection = Schemas["ClassSection"];
export type Subject = Schemas["Subject"];
export type StructureNode = Schemas["StructureNode"];

export function useYears(branchId: string | null) {
  return useQuery({
    queryKey: ["years", branchId],
    enabled: !!branchId,
    queryFn: async () => unwrap(await api.GET("/api/v1/academic-years", { params: { query: { branchId: branchId! } } })) as AcademicYear[],
  });
}

/** The ACTIVE year of the branch, else the latest planned one. */
export function pickYear(years: AcademicYear[] | undefined): AcademicYear | undefined {
  if (!years?.length) return undefined;
  return years.find((y) => y.status === "ACTIVE") ?? [...years].sort((a, b) => b.startsOn.localeCompare(a.startsOn))[0];
}

export function useClasses(academicYearId: string | undefined) {
  return useQuery({
    queryKey: ["classes", academicYearId],
    enabled: !!academicYearId,
    queryFn: async () => unwrap(await api.GET("/api/v1/classes", { params: { query: { academicYearId: academicYearId! } } })) as ClassSection[],
  });
}

export function useSubjects() {
  return useQuery({ queryKey: ["subjects"], queryFn: async () => unwrap(await api.GET("/api/v1/subjects")) as Subject[] });
}

export function useTree(branchId: string | null) {
  return useQuery({
    queryKey: ["tree", branchId],
    enabled: !!branchId,
    queryFn: async () => unwrap(await api.GET("/api/v1/structure/nodes", { params: { query: { branchId: branchId! } } })) as StructureNode[],
  });
}

/** Leaves of the structure tree (the grades classes hang from), in tree order. */
export function leaves(nodes: StructureNode[] | undefined): StructureNode[] {
  const out: StructureNode[] = [];
  const walk = (list: StructureNode[]) =>
    list.forEach((n) => (n.children?.length ? walk(n.children) : out.push(n)));
  walk(nodes ?? []);
  return out;
}
