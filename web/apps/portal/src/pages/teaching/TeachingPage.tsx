import { useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useSubjects, useTree, type StructureNode } from "../../lib/academic";
import { currentTerm, distribute, newKey, termWeeks, useTeachingContext, type Assignment, type CoverageRow, type Delivery, type Lesson, type Syllabus, type TeachingPlan, type Unit } from "../../lib/teaching";
import { BranchPicker, ErrorText, QueryState, today, useDateFormat } from "../../components/ui";

type Tab = "plan" | "coverage" | "syllabus";

/** Teaching (M5): the weekly plan of a class and subject, lessons taught, coverage and the syllabus tree. */
export function TeachingPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const ctx = useTeachingContext();
  const tabs: Tab[] = ["plan", "coverage", ...(can("curriculum:syllabus:view") ? (["syllabus"] as const) : [])];
  const [tab, setTab] = useState<Tab>("plan");
  return (
    <>
      <div className="page-head">
        <h1>{t("teaching.title")}</h1>
        <BranchPicker branches={ctx.branches} value={ctx.branchId} onChange={ctx.setBranchId} />
      </div>
      <div className="tabs" role="tablist">
        {tabs.map((x) => (
          <button key={x} role="tab" aria-selected={tab === x} className={tab === x ? "tab active" : "tab"} onClick={() => setTab(x)}>{t(`teaching.tab.${x}`)}</button>
        ))}
      </div>
      {tab === "plan" && <PlanTab ctx={ctx} />}
      {tab === "coverage" && <CoverageTab ctx={ctx} />}
      {tab === "syllabus" && <SyllabusTab ctx={ctx} />}
    </>
  );
}

type Ctx = ReturnType<typeof useTeachingContext>;

function useAssignmentLabel(ctx: Ctx) {
  const { i18n } = useTranslation();
  const classes = new Map((ctx.classes.data ?? []).map((c) => [c.id, c]));
  return (a: Assignment) => `${localized(classes.get(a.classSectionId ?? "")?.name, i18n.language) || "—"} · ${localized(a.subjectName, i18n.language)}`;
}

function PlanTab({ ctx }: { ctx: Ctx }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const fmt = useDateFormat();
  const label = useAssignmentLabel(ctx);
  const list = (ctx.assignments.data ?? []).filter((a) => a.classSectionId);
  const [assignmentId, setAssignmentId] = useState("");
  const a = list.find((x) => x.id === assignmentId) ?? list[0];
  const [termId, setTermId] = useState("");
  const term = ctx.terms.data?.find((x) => x.id === termId) ?? currentTerm(ctx.terms.data);
  const cls = ctx.classes.data?.find((c) => c.id === a?.classSectionId);

  const syllabus = useQuery({
    queryKey: ["syllabus-of", a?.subjectId, cls?.gradeNodeId, ctx.year?.id],
    enabled: !!a && !!cls && !!ctx.year,
    queryFn: async () => {
      const found = unwrap(await api.GET("/api/v1/syllabi", { params: { query: { subjectId: a!.subjectId, gradeNodeId: cls!.gradeNodeId, academicYearId: ctx.year!.id } } })) as Syllabus[];
      return found[0]?.id ? (unwrap(await api.GET("/api/v1/syllabi/{id}", { params: { path: { id: found[0].id } } })) as Syllabus) : null;
    },
  });
  const plan = useQuery({
    queryKey: ["plan", a?.classSectionId, a?.subjectId, term?.id],
    enabled: !!a && !!term,
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/teaching-plans", { params: { query: { classId: a!.classSectionId!, subjectId: a!.subjectId, termId: term!.id } } })) as TeachingPlan[])[0] ?? null,
  });
  const deliveries = useQuery({
    queryKey: ["deliveries", plan.data?.id],
    enabled: !!plan.data?.id,
    queryFn: async () => unwrap(await api.GET("/api/v1/teaching-plans/{id}/deliveries", { params: { path: { id: plan.data!.id! } } })) as Delivery[],
  });

  const lessons: (Lesson & { unit: Unit })[] = useMemo(
    () => (syllabus.data?.units ?? []).flatMap((u) => (u.lessons ?? []).map((l) => ({ ...l, unit: u }))),
    [syllabus.data],
  );
  const weeks = term ? termWeeks(term) : [];
  const [draft, setDraft] = useState<Map<string, string> | null>(null);
  useEffect(() => setDraft(null), [plan.data?.id, a?.id, term?.id]);
  const saved = new Map((plan.data?.items ?? []).map((i) => [i.lessonId, i.weekStart]));
  const weekOf = draft ?? saved;
  const editable = can("curriculum:plan:create");

  const save = useMutation({
    mutationFn: async () => {
      const items = lessons.filter((l) => weekOf.get(l.id!)).map((l, i) => ({ lessonId: l.id!, weekStart: weekOf.get(l.id!)!, ordinal: i + 1 }));
      if (plan.data?.id) {
        return unwrap(await api.PUT("/api/v1/teaching-plans/{id}", {
          params: { path: { id: plan.data.id }, header: { "If-Match": `"${plan.data.version}"` } },
          body: { syllabusId: plan.data.syllabusId, classSectionId: plan.data.classSectionId, termId: plan.data.termId, items },
        }));
      }
      return unwrap(await api.POST("/api/v1/teaching-plans", { body: { syllabusId: syllabus.data!.id!, classSectionId: a!.classSectionId!, termId: term!.id!, items } }));
    },
    onSuccess: () => { setDraft(null); void qc.invalidateQueries({ queryKey: ["plan"] }); void qc.invalidateQueries({ queryKey: ["coverage"] }); },
  });

  const taught = new Map<string, Delivery[]>();
  (deliveries.data ?? []).forEach((d) => taught.set(d.lessonId, [...(taught.get(d.lessonId) ?? []), d]));
  const [teachOn, setTeachOn] = useState(today());
  const [attempt, setAttempt] = useState<{ lessonId: string; key: string } | null>(null);
  const mark = useMutation({
    mutationFn: async (lessonId: string) => {
      // The same key is reused if this attempt is retried, so a lost response never records the lesson twice.
      const key = attempt?.lessonId === lessonId ? attempt.key : newKey();
      setAttempt({ lessonId, key });
      return unwrap(await api.POST("/api/v1/teaching-plans/{id}/deliveries", {
        params: { path: { id: plan.data!.id! }, header: { "Idempotency-Key": key } },
        body: { lessonId, taughtOn: teachOn },
      }));
    },
    onSuccess: () => { setAttempt(null); void qc.invalidateQueries({ queryKey: ["deliveries"] }); void qc.invalidateQueries({ queryKey: ["coverage"] }); },
  });

  if (!ctx.assignments.isPending && list.length === 0) return <section className="card"><p className="muted">{t("teaching.noAssignments")}</p></section>;
  return (
    <section className="card">
      <div className="row">
        <label className="field">
          <span>{t("teaching.classSubject")}</span>
          <select value={a?.id ?? ""} onChange={(e) => setAssignmentId(e.target.value)}>
            {list.map((x) => <option key={x.id} value={x.id}>{label(x)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("teaching.term")}</span>
          <select value={term?.id ?? ""} onChange={(e) => setTermId(e.target.value)}>
            {(ctx.terms.data ?? []).map((x) => <option key={x.id} value={x.id}>{localized(x.name, i18n.language)}</option>)}
          </select>
        </label>
        {plan.data && (
          <label className="field">
            <span>{t("teaching.taughtOn")}</span>
            <input type="date" value={teachOn} max={today()} onChange={(e) => setTeachOn(e.target.value)} />
          </label>
        )}
      </div>
      <QueryState query={syllabus}>
        {!syllabus.data ? (
          <p className="muted">{t("teaching.noSyllabus")}</p>
        ) : (
          <>
            {plan.data && <CoverageBadge classId={a!.classSectionId!} subjectId={a!.subjectId} />}
            <table className="table" aria-label={t("teaching.planTable")}>
              <thead>
                <tr><th>{t("teaching.unit")}</th><th>{t("teaching.lesson")}</th><th>{t("teaching.week")}</th><th>{t("teaching.taught")}</th></tr>
              </thead>
              <tbody>
                {lessons.map((l) => {
                  const done = taught.get(l.id!) ?? [];
                  return (
                    <tr key={l.id}>
                      <td>{l.unit.code}</td>
                      <td>
                        {l.code} — {localized(l.title, i18n.language)}{" "}
                        {can("support:lesson-question:view") && <Link className="small" to={`/lessons/${l.id}/questions`} state={{ title: localized(l.title, i18n.language) }}>{t("lessonQa.link")}</Link>}
                      </td>
                      <td>
                        {editable ? (
                          <select aria-label={t("teaching.weekOf", { lesson: l.code })} value={weekOf.get(l.id!) ?? ""}
                            onChange={(e) => { const next = new Map(weekOf); if (e.target.value) next.set(l.id!, e.target.value); else next.delete(l.id!); setDraft(next); }}>
                            <option value="">{t("teaching.unplanned")}</option>
                            {weeks.map((w, i) => <option key={w} value={w}>{t("teaching.weekN", { n: i + 1, date: fmt(w) })}</option>)}
                          </select>
                        ) : (weekOf.get(l.id!) ? fmt(weekOf.get(l.id!)) : "—")}
                      </td>
                      <td>
                        {done.length > 0 ? <span className="badge ok">{fmt(done[done.length - 1]!.taughtOn)}</span> : null}
                        {plan.data && can("curriculum:plan:mark-taught") && weekOf.has(l.id!) && (
                          <button className="secondary small" disabled={mark.isPending} onClick={() => mark.mutate(l.id!)}>
                            {t("teaching.markTaught")}
                          </button>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
            <ErrorText error={mark.error} />
            {editable && (
              <div className="actions">
                <button className="secondary" onClick={() => setDraft(new Map(distribute(lessons.map((l) => l.id!), weeks).map((i) => [i.lessonId, i.weekStart])))}>
                  {t("teaching.distribute")}
                </button>
                <button disabled={save.isPending || (!draft && !!plan.data)} onClick={() => save.mutate()}>{plan.data ? t("common.save") : t("teaching.createPlan")}</button>
              </div>
            )}
            <ErrorText error={save.error} />
          </>
        )}
      </QueryState>
    </section>
  );
}

function CoverageBadge({ classId, subjectId }: { classId: string; subjectId: string }) {
  const { t } = useTranslation();
  const q = useQuery({
    queryKey: ["coverage", classId, subjectId],
    queryFn: async () => unwrap(await api.GET("/api/v1/coverage", { params: { query: { classId, subjectId } } })) as CoverageRow[],
  });
  const row = q.data?.[0];
  if (!row) return null;
  return (
    <p className="coverage-line" role="status">
      <span className={`badge cov-${row.status}`}>{t(`teaching.status.${row.status}`)}</span>{" "}
      {t("teaching.coverageLine", { taught: row.taughtToDate, planned: row.plannedToDate, total: row.totalLessons, weeks: row.weeksDelta })}
    </p>
  );
}

function CoverageTab({ ctx }: { ctx: Ctx }) {
  const { t, i18n } = useTranslation();
  const subjects = useSubjects();
  const [asOf, setAsOf] = useState(today());
  const q = useQuery({
    queryKey: ["coverage", "all", asOf],
    queryFn: async () => unwrap(await api.GET("/api/v1/coverage", { params: { query: { asOf } } })) as CoverageRow[],
  });
  const classes = new Map((ctx.classes.data ?? []).map((c) => [c.id, c]));
  const subjectNames = new Map((subjects.data ?? []).map((s) => [s.id, s]));
  const teachers = new Map((ctx.assignments.data ?? []).map((a) => [a.teacherId, a.teacherName]));
  return (
    <section className="card">
      <label className="field inline"><span>{t("teaching.asOf")}</span><input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></label>
      <QueryState query={q}>
        {(q.data ?? []).length === 0 ? <p className="muted">{t("teaching.noPlans")}</p> : (
          <table className="table" aria-label={t("teaching.coverageTable")}>
            <thead><tr><th>{t("timetable.class")}</th><th>{t("teaching.subject")}</th><th>{t("teaching.teacher")}</th><th>{t("teaching.progress")}</th><th>{t("teaching.statusCol")}</th></tr></thead>
            <tbody>
              {(q.data ?? []).map((r) => (
                <tr key={r.planId ?? `${r.classSectionId}-${r.subjectId}`}>
                  <td>{localized(classes.get(r.classSectionId ?? "")?.name, i18n.language) || "—"}</td>
                  <td>{localized(subjectNames.get(r.subjectId ?? "")?.name, i18n.language) || "—"}</td>
                  <td>{localized(teachers.get(r.teacherId ?? ""), i18n.language) || "—"}</td>
                  <td>
                    <progress max={r.totalLessons ?? 0} value={r.taughtToDate ?? 0} aria-label={t("teaching.progress")} />{" "}
                    {r.taughtToDate}/{r.plannedToDate} ({r.totalLessons})
                  </td>
                  <td><span className={`badge cov-${r.status}`}>{t(`teaching.status.${r.status}`)}</span> {Number(r.weeksDelta) > 0 ? "+" : ""}{r.weeksDelta}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}

type EditLesson = { id?: string; code: string; title: { ar: string; en?: string }; plannedPeriods: number; objectives: Lesson["objectives"] };
type EditUnit = { id?: string; code: string; title: { ar: string; en?: string }; lessons: EditLesson[] };

function SyllabusTab({ ctx }: { ctx: Ctx }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const subjects = useSubjects();
  const tree = useTree(ctx.branchId);
  // Grades are the structure nodes that have classes this year.
  const grades = useMemo(() => {
    const names = new Map<string, string>();
    const walk = (nodes: StructureNode[] | undefined) => nodes?.forEach((n) => { names.set(n.id!, localized(n.name, i18n.language)); walk(n.children); });
    walk(tree.data);
    return [...new Set((ctx.classes.data ?? []).map((c) => c.gradeNodeId))].map((id) => [id, names.get(id) ?? "—"] as const);
  }, [ctx.classes.data, tree.data, i18n.language]);
  const [subjectId, setSubjectId] = useState("");
  const [gradeId, setGradeId] = useState("");
  const subject = subjectId || subjects.data?.[0]?.id || "";
  const grade = gradeId || grades[0]?.[0] || "";
  const editable = can("curriculum:syllabus:update");

  const found = useQuery({
    queryKey: ["syllabus-of", subject, grade, ctx.year?.id],
    enabled: !!subject && !!grade && !!ctx.year,
    queryFn: async () => {
      const list = unwrap(await api.GET("/api/v1/syllabi", { params: { query: { subjectId: subject, gradeNodeId: grade, academicYearId: ctx.year!.id } } })) as Syllabus[];
      return list[0]?.id ? (unwrap(await api.GET("/api/v1/syllabi/{id}", { params: { path: { id: list[0].id } } })) as Syllabus) : null;
    },
  });
  const [units, setUnits] = useState<EditUnit[]>([]);
  useEffect(() => {
    setUnits((found.data?.units ?? []).map((u) => ({
      id: u.id, code: u.code ?? "", title: u.title ?? { ar: "" },
      lessons: (u.lessons ?? []).map((l) => ({ id: l.id, code: l.code ?? "", title: l.title ?? { ar: "" }, plannedPeriods: l.plannedPeriods ?? 1, objectives: l.objectives })),
    })));
  }, [found.data]);

  const save = useMutation({
    mutationFn: async () => {
      const body = { subjectId: subject, gradeNodeId: grade, academicYearId: ctx.year!.id!, units: units.map((u) => ({ ...u, lessons: u.lessons.map((l) => ({ ...l, objectives: l.objectives ?? [] })) })) };
      if (found.data?.id) {
        return unwrap(await api.PUT("/api/v1/syllabi/{id}", { params: { path: { id: found.data.id }, header: { "If-Match": `"${found.data.version}"` } }, body }));
      }
      return unwrap(await api.POST("/api/v1/syllabi", { body }));
    },
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["syllabus-of"] }),
  });

  const setUnit = (i: number, u: EditUnit) => setUnits(units.map((x, j) => (j === i ? u : x)));
  return (
    <section className="card">
      <div className="row">
        <label className="field">
          <span>{t("teaching.subject")}</span>
          <select value={subject} onChange={(e) => setSubjectId(e.target.value)}>
            {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("teaching.grade")}</span>
          <select value={grade} onChange={(e) => setGradeId(e.target.value)}>
            {grades.map(([id, name]) => <option key={id} value={id}>{name}</option>)}
          </select>
        </label>
      </div>
      <QueryState query={found}>
        {units.map((u, i) => (
          <fieldset key={u.id ?? `new-${i}`} className="unit">
            <legend>{t("teaching.unitN", { n: i + 1 })}</legend>
            <div className="row">
              <input aria-label={t("teaching.unitCode")} value={u.code} disabled={!editable} onChange={(e) => setUnit(i, { ...u, code: e.target.value })} />
              <input aria-label={t("teaching.unitTitle")} dir="rtl" value={u.title.ar} disabled={!editable} onChange={(e) => setUnit(i, { ...u, title: { ...u.title, ar: e.target.value } })} />
              {editable && <button className="secondary small" onClick={() => setUnits(units.filter((_, j) => j !== i))}>{t("common.remove")}</button>}
            </div>
            {u.lessons.map((l, k) => {
              const setLesson = (next: EditLesson) => setUnit(i, { ...u, lessons: u.lessons.map((x, j) => (j === k ? next : x)) });
              return (
                <div className="row lesson" key={l.id ?? `new-${k}`}>
                  <input aria-label={t("teaching.lessonCode")} value={l.code} disabled={!editable} onChange={(e) => setLesson({ ...l, code: e.target.value })} />
                  <input aria-label={t("teaching.lessonTitle")} dir="rtl" value={l.title.ar} disabled={!editable} onChange={(e) => setLesson({ ...l, title: { ...l.title, ar: e.target.value } })} />
                  <input aria-label={t("teaching.periods")} type="number" min={1} max={100} value={l.plannedPeriods} disabled={!editable}
                    onChange={(e) => setLesson({ ...l, plannedPeriods: Math.max(1, Number(e.target.value) || 1) })} />
                  <span className="muted small">{t("teaching.objectives", { count: l.objectives?.length ?? 0 })}</span>
                  {editable && <button className="secondary small" onClick={() => setUnit(i, { ...u, lessons: u.lessons.filter((_, j) => j !== k) })}>{t("common.remove")}</button>}
                </div>
              );
            })}
            {editable && (
              <button className="secondary small" onClick={() => setUnit(i, { ...u, lessons: [...u.lessons, { code: `${u.code}-L${u.lessons.length + 1}`, title: { ar: "" }, plannedPeriods: 1, objectives: [] }] })}>
                {t("teaching.addLesson")}
              </button>
            )}
          </fieldset>
        ))}
        {units.length === 0 && <p className="muted">{t("teaching.emptySyllabus")}</p>}
        {editable && (
          <div className="actions">
            <button className="secondary" onClick={() => setUnits([...units, { code: `U${units.length + 1}`, title: { ar: "" }, lessons: [] }])}>{t("teaching.addUnit")}</button>
            <button disabled={save.isPending || !ctx.year} onClick={() => save.mutate()}>{t("common.save")}</button>
          </div>
        )}
        <ErrorText error={save.error} />
        {save.isSuccess && <p className="ok" role="status">{t("teaching.saved")}</p>}
      </QueryState>
    </section>
  );
}
