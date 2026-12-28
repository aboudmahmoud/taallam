import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import { today } from "../components/ui";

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

/**
 * The year's classes for a picker, and its subjects when they are fewer than all: a teacher is offered what they teach
 * or, in a nursery, the class they look after, so the picker does not open on somebody else's class. Everyone else, and a teacher without assignments, gets them all.
 */
export function useMyClasses(academicYearId: string | undefined) {
  const { me } = useAuth();
  const classes = useClasses(academicYearId);
  const teacher = me?.activeContext?.roleKey === "teacher";
  const assignments = useQuery({
    queryKey: ["assignments", academicYearId, "today"],
    enabled: teacher && !!academicYearId,
    queryFn: async () =>
      unwrap(await api.GET("/api/v1/teaching-assignments", { params: { query: { academicYearId: academicYearId!, asOf: today() } } })) as Schemas["TeachingAssignment"][],
  });
  const taught = new Set(assignments.data?.map((a) => a.classSectionId));
  const mine = classes.data?.filter((c) => taught.has(c.id) || (!!me?.user.personId && c.homeroomTeacherId === me.user.personId));
  return {
    isFetching: classes.isFetching || assignments.isFetching,
    data: teacher && assignments.isPending && !!academicYearId ? undefined : mine?.length ? mine : classes.data,
    subjectIds: assignments.data?.length ? new Set(assignments.data.map((a) => a.subjectId)) : null,
  };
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
