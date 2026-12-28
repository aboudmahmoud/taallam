import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { BranchPicker, ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";
import { LevelView } from "./LevelsPage";
import { BarChart, Kpi, LineChart, type Bar } from "../../components/charts";
import { pickYear, useClasses, useSubjects, useYears } from "../../lib/academic";
import { useGradingPeriods } from "../../lib/grading";
import { formatTime } from "../../lib/time";
import { useJob, isFinished } from "../../api/jobs";
import {
  downloadReport, periodQuery, SEVERITY_ORDER, WEIGHT_KEYS, weightsProblem,
  type Dashboard, type EarlyWarning, type EngagementSeries, type ItemAnalysisRow, type MasteryRow, type PeriodKind, type PeriodValue,
  type StudentPerformance, type SubjectAnalytics, type Survey, type TeacherEvaluation, type TeacherWeights, type Widget,
} from "../../lib/analytics";

type Tab = "dashboard" | "student" | "subject" | "teacher" | "warnings" | "surveys";
type LT = { ar: string; en?: string | null } | null | undefined;

/** Analytics (M27–M30): dashboards, a student's levels, subjects, teacher evaluation, early warnings and surveys. */
export function AnalyticsPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs: Tab[] = [
    ...(can("analytics:dashboard:view") ? (["dashboard"] as Tab[]) : []),
    ...(can("analytics:student:view") && can("people:student:view") ? (["student", "warnings"] as Tab[]) : []),
    ...(can("analytics:subject:view") ? (["subject"] as Tab[]) : []),
    ...(can("analytics:teacher:view") ? (["teacher"] as Tab[]) : []),
    ...(can("analytics:survey:respond") || can("analytics:teacher:configure") ? (["surveys"] as Tab[]) : []),
  ];
  const [tab, setTab] = useState<Tab>(tabs[0] ?? "dashboard");
  return (
    <>
      <div className="page-head"><h1>{t("analytics.title")}</h1></div>
      <div className="tabs" role="tablist">
        {tabs.map((k) => (
          <button key={k} role="tab" aria-selected={tab === k} className={`tab${tab === k ? " active" : ""}`} onClick={() => setTab(k)}>{t(`analytics.tabs.${k}`)}</button>
        ))}
      </div>
      {tab === "dashboard" && <DashboardTab />}
      {tab === "student" && <StudentTab />}
      {tab === "subject" && <SubjectTab />}
      {tab === "teacher" && <TeacherTab />}
      {tab === "warnings" && <WarningsTab />}
      {tab === "surveys" && <SurveysTab />}
    </>
  );
}

function useL() {
  const { i18n } = useTranslation();
  return (v: LT) => (v ? localized(v as { ar: string; en?: string }, i18n.language) : "");
}

/** Period kinds with the matching choice: a published assessment, a grading period, a term, the year, or dates. */
function PeriodPicker({ value, onChange, yearId, exams = [] }: { value: PeriodValue; onChange: (v: PeriodValue) => void; yearId?: string; exams?: { id: string; label: string }[] }) {
  const { t } = useTranslation();
  const l = useL();
  const periods = useGradingPeriods(yearId);
  const terms = useQuery({
    queryKey: ["terms", yearId],
    enabled: !!yearId,
    queryFn: async () => unwrap(await api.GET("/api/v1/academic-years/{id}/terms", { params: { path: { id: yearId! } } })) as Schemas["Term"][],
  });
  const kinds: PeriodKind[] = [...(exams.length ? (["EXAM"] as PeriodKind[]) : []), "MONTH", "TERM", "YEAR", "RANGE"];
  const options: { id: string; label: string }[] =
    value.periodKind === "EXAM" ? exams
      : value.periodKind === "MONTH" ? (periods.data ?? []).filter((p) => p.kind === "MONTH").map((p) => ({ id: p.id!, label: l(p.name) }))
        : value.periodKind === "TERM" ? (terms.data ?? []).map((p) => ({ id: p.id!, label: l(p.name) }))
          : value.periodKind === "YEAR" && yearId ? [{ id: yearId, label: t("analytics.period.thisYear") }] : [];
  return (
    <>
      <label className="field">
        <span>{t("analytics.period.kind")}</span>
        <select value={value.periodKind} onChange={(e) => onChange({ periodKind: e.target.value as PeriodKind, from: value.from, to: value.to })}>
          {kinds.map((k) => <option key={k} value={k}>{t(`analytics.period.kinds.${k}`)}</option>)}
        </select>
      </label>
      {value.periodKind === "RANGE" ? (
        <>
          <label className="field"><span>{t("analytics.period.from")}</span><input type="date" value={value.from ?? ""} onChange={(e) => onChange({ ...value, from: e.target.value || undefined })} /></label>
          <label className="field"><span>{t("analytics.period.to")}</span><input type="date" value={value.to ?? ""} onChange={(e) => onChange({ ...value, to: e.target.value || undefined })} /></label>
        </>
      ) : (
        <label className="field">
          <span>{t(`analytics.period.kinds.${value.periodKind}`)}</span>
          <select value={value.periodRef ?? ""} onChange={(e) => onChange({ ...value, periodRef: e.target.value || undefined })}>
            <option value="">{t("analytics.choose")}</option>
            {options.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
          </select>
        </label>
      )}
    </>
  );
}

function useYearOfBranch() {
  const branch = useBranch();
  const years = useYears(branch.branchId);
  return { ...branch, yearId: pickYear(years.data)?.id };
}

function Exports({ path, query, name }: { path: string; query: Record<string, string> | null; name: string }) {
  const { t } = useTranslation();
  const [error, setError] = useState<unknown>(null);
  if (!query) return null;
  const run = async (f: "XLSX" | "PDF") => {
    try { setError(null); await downloadReport(path, query, f, name); } catch (e) { setError(e); }
  };
  return (
    <div className="row">
      <button className="secondary" onClick={() => void run("XLSX")}>{t("analytics.exportXlsx")}</button>
      <button className="secondary" onClick={() => void run("PDF")}>{t("analytics.exportPdf")}</button>
      {error != null && <ErrorText error={error} />}
    </div>
  );
}

// ── dashboards

function WidgetView({ w }: { w: Widget }) {
  const { t } = useTranslation();
  const l = useL();
  const data = (w.data ?? {}) as { value?: number; unit?: string; points?: Record<string, unknown>[]; items?: Record<string, unknown>[] };
  const title = l(w.title as LT);
  if (w.type === "KPI") return <Kpi label={title} value={data.value} unit={data.unit} />;
  if (w.type === "LINE") {
    return <LineChart title={title} unit={data.unit} series={[{ name: title, points: (data.points ?? []).map((p) => ({ x: String(p.x), y: p.y as number | null })) }]} />;
  }
  if (w.type === "BAR" || w.type === "PIE") {
    const bars: Bar[] = (data.points ?? []).map((p) => ({
      label: typeof p.label === "string" ? p.label : l(p.label as LT),
      value: p.value as number | null, compare: p.compare as number | null | undefined,
    }));
    const hasCompare = bars.some((b) => b.compare != null);
    const money = data.unit?.startsWith("minor:");
    return <BarChart title={title} unit={money ? "count" : data.unit} bars={money ? bars.map((b) => ({ ...b, value: b.value == null ? null : b.value / 100 })) : bars} compareName={hasCompare ? t("analytics.classAverage") : undefined} />;
  }
  if (w.type === "LIST") {
    return (
      <section className="chart">
        <strong>{title}</strong>
        {(data.items ?? []).length === 0 ? <p className="muted">{t("analytics.noWarnings")}</p> : (
          <ul className="plain">
            {(data.items ?? []).map((i) => (
              <li key={String(i.id)}><span className={`badge sev-${String(i.severity)}`}>{t(`analytics.severity.${String(i.severity)}`)}</span> <strong>{l(i.studentName as LT)}</strong> — {l(i.message as LT)}</li>
            ))}
          </ul>
        )}
      </section>
    );
  }
  return null;
}

function DashboardTab() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const { branches, branchId, setBranchId, yearId } = useYearOfBranch();
  const classes = useClasses(yearId);
  const l = useL();
  const kinds = ["me", ...(can("people:student:view") ? ["class", "branch", "institution"] : []), ...(can("finance:report:view") ? ["finance"] : [])];
  const [kind, setKind] = useState(kinds[0]);
  const [classId, setClassId] = useState("");
  const [period, setPeriod] = useState<PeriodValue>({ periodKind: "RANGE" });
  const q = periodQuery(period);
  const scopeId = kind === "class" ? classId : kind === "branch" || kind === "finance" ? branchId ?? "" : "";
  const ready = q && (kind !== "class" || classId);
  const dash = useQuery({
    queryKey: ["dashboard", kind, scopeId, q],
    enabled: !!ready,
    queryFn: async () => unwrap(await api.GET("/api/v1/dashboards/{kind}", { params: { path: { kind: kind as never }, query: { ...(q as object), ...(scopeId ? { scopeId } : {}) } } })) as Dashboard,
  });
  const widgets = dash.data?.widgets ?? [];
  return (
    <section className="card">
      <div className="row end">
        <label className="field">
          <span>{t("analytics.dashboard")}</span>
          <select value={kind} onChange={(e) => setKind(e.target.value)}>{kinds.map((k) => <option key={k} value={k}>{t(`analytics.dashboards.${k}`)}</option>)}</select>
        </label>
        {(kind === "branch" || kind === "finance" || kind === "class") && <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />}
        {kind === "class" && (
          <label className="field">
            <span>{t("analytics.class")}</span>
            <select value={classId} onChange={(e) => setClassId(e.target.value)}>
              <option value="">{t("analytics.choose")}</option>
              {(classes.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.code} {l(c.name)}</option>)}
            </select>
          </label>
        )}
        <PeriodPicker value={period} onChange={setPeriod} yearId={yearId} />
        {can("analytics:model:rebuild") && <Rebuild />}
      </div>
      {!ready ? <p className="muted">{t("analytics.chooseFilter")}</p> : (
        <QueryState query={dash}>
          <div className="kpis">{widgets.filter((w) => w.type === "KPI").map((w) => <WidgetView key={w.key} w={w} />)}</div>
          {dash.data?.generatedAt && <p className="muted small">{t("analytics.asOf", { time: formatTime(dash.data.generatedAt, i18n.language) })}</p>}
          <div className="charts">{widgets.filter((w) => w.type !== "KPI").map((w) => <WidgetView key={w.key} w={w} />)}</div>
        </QueryState>
      )}
    </section>
  );
}

function Rebuild() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [jobId, setJobId] = useState<string | null>(null);
  const job = useJob(jobId);
  const start = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/analytics/rebuild")) as { id?: string },
    onSuccess: (j) => setJobId(j.id ?? null),
  });
  useEffect(() => { if (isFinished(job.data)) void qc.invalidateQueries({ queryKey: ["dashboard"] }); }, [job.data, qc]);
  return (
    <div>
      <button className="secondary" disabled={start.isPending || (!!jobId && !isFinished(job.data))} onClick={() => start.mutate()}>{t("analytics.rebuild")}</button>
      {jobId && <span className="muted small"> {isFinished(job.data) ? t(`analytics.rebuildStatus.${job.data?.status}`) : `${job.data?.progress ?? 0}%`}</span>}
      {start.error && <ErrorText error={start.error} />}
    </div>
  );
}

// ── a student

function StudentSearch({ value, onChange }: { value: { id: string; name: string } | null; onChange: (s: { id: string; name: string }) => void }) {
  const { t } = useTranslation();
  const l = useL();
  const [q, setQ] = useState("");
  const results = useQuery({
    queryKey: ["analytics-student-search", q],
    enabled: q.trim().length >= 2,
    queryFn: async () => unwrap(await api.GET("/api/v1/students", { params: { query: { q: q.trim(), limit: 10 } } })),
  });
  const items = (results.data as { items?: Schemas["Student"][] } | undefined)?.items ?? [];
  return (
    <div>
      <label className="field"><span>{t("analytics.student")}</span><input value={q} placeholder={value?.name ?? t("analytics.searchStudent")} onChange={(e) => setQ(e.target.value)} /></label>
      {q.trim().length >= 2 && (
        <ul className="plain picker">
          {items.map((s) => (
            <li key={s.id}><button className="link" onClick={() => { onChange({ id: s.id!, name: l(s.fullName) }); setQ(""); }}>{l(s.fullName)} <span className="muted">{s.studentCode}</span></button></li>
          ))}
        </ul>
      )}
    </div>
  );
}

/** Students to start from, for whoever has no name in mind. */
function FirstStudents({ onChange }: { onChange: (s: { id: string; name: string }) => void }) {
  const l = useL();
  const list = useQuery({
    queryKey: ["analytics-first-students"],
    queryFn: async () => unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 12 } } })) as { items?: Schemas["Student"][] },
  });
  return <div className="suggestions">{list.data?.items?.map((s) => <button type="button" className="secondary small" key={s.id} onClick={() => onChange({ id: s.id!, name: l(s.fullName) })}>{l(s.fullName)}</button>)}</div>;
}

/** The student's level in every subject over time: the same chart and table as the level tables. */
function StudentLevels({ studentId }: { studentId: string }) {
  const { t } = useTranslation();
  const [bucket, setBucket] = useState<"WEEK" | "MONTH">("WEEK");
  const table = useQuery({
    queryKey: ["levels", "subjects", { bucket, studentId }],
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/levels/student-subjects", { params: { query: { bucket, studentId } } })) as Schemas["LevelTable"],
  });
  return (
    <>
      <div className="tabs" role="group" aria-label={t("levels.by")}>
        {(["WEEK", "MONTH"] as const).map((b) => <button type="button" key={b} aria-pressed={bucket === b} className={bucket === b ? "tab active" : "tab"} onClick={() => setBucket(b)}>{t(`levels.${b}`)}</button>)}
      </div>
      <QueryState query={table}>{table.data && <LevelView table={table.data} tab="subjects" caption={t("levels.tabs.subjects")} first={t("levels.subject")} ofOne />}</QueryState>
    </>
  );
}

function StudentTab() {
  const { t } = useTranslation();
  const l = useL();
  const { yearId } = useYearOfBranch();
  const [student, setStudent] = useState<{ id: string; name: string } | null>(null);
  const [period, setPeriod] = useState<PeriodValue>({ periodKind: "RANGE" });
  const [subjectId, setSubjectId] = useState("");
  const q = periodQuery(period);
  const perf = useQuery({
    queryKey: ["student-subjects", student?.id, q],
    enabled: !!student && !!q,
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/students/{id}/subjects", { params: { path: { id: student!.id }, query: q as never } })) as StudentPerformance,
  });
  const mastery = useQuery({
    queryKey: ["student-mastery", student?.id, q, subjectId],
    enabled: !!student && !!q,
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/students/{id}/mastery", { params: { path: { id: student!.id }, query: { ...(q as object), ...(subjectId ? { subjectId } : {}) } as never } })) as MasteryRow[],
  });
  const engagement = useQuery({
    queryKey: ["student-engagement", student?.id],
    enabled: !!student,
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/students/{id}/engagement", { params: { path: { id: student!.id }, query: { bucket: "WEEK" } } })) as EngagementSeries,
  });
  const subjects = perf.data?.subjects ?? [];
  const [trendOf, setTrendOf] = useState("");
  const shown = subjects.find((s) => s.subjectId === trendOf) ?? subjects[0];
  return (
    <section className="card">
      <div className="row end">
        <StudentSearch value={student} onChange={setStudent} />
        {student && <PeriodPicker value={period} onChange={setPeriod} yearId={yearId} />}
      </div>
      {!student ? <><p className="muted">{t("analytics.chooseStudent")}</p><FirstStudents onChange={setStudent} /></> : (
        <>
          <h2>{student.name}</h2>
          <StudentLevels key={student.id} studentId={student.id} />
          <h3>{t("analytics.details")}</h3>
          <Exports path={`/api/v1/analytics/students/${student.id}/subjects`} query={q} name="student-subjects" />
          <QueryState query={perf}>
            <BarChart
              title={t("analytics.levelBySubject")}
              bars={subjects.map((s) => ({ label: l(s.subjectName as LT), value: s.percent, compare: s.classAverage }))}
              valueName={student.name} compareName={t("analytics.classAverage")}
            />
            {shown && (
              <>
                <label className="field inline">
                  <span>{t("analytics.trendOf")}</span>
                  <select value={shown.subjectId} onChange={(e) => setTrendOf(e.target.value)}>
                    {subjects.map((s) => <option key={s.subjectId} value={s.subjectId}>{l(s.subjectName as LT)}</option>)}
                  </select>
                  <span className="badge">{t(`analytics.direction.${shown.direction ?? "FLAT"}`)}</span>
                </label>
                <LineChart
                  title={t("analytics.trend")}
                  series={[
                    { name: student.name, points: (shown.trend ?? []).map((p) => ({ x: p.x ?? "", y: p.y })) },
                    { name: t("analytics.classAverage"), points: (shown.classAverageTrend ?? []).map((p) => ({ x: p.x ?? "", y: p.y })) },
                  ]}
                />
              </>
            )}
          </QueryState>
          <h3>{t("analytics.mastery")}</h3>
          <SubjectSelect value={subjectId} onChange={setSubjectId} />
          <QueryState query={mastery}><MasteryTable rows={mastery.data ?? []} /></QueryState>
          <h3>{t("analytics.engagement")}</h3>
          <QueryState query={engagement}>
            <div className="kpis">
              <Kpi label={t("analytics.engagementScore")} value={engagement.data?.score} unit="percent" />
              {(["attendance", "homework", "exams", "contentViews", "appUsage"] as const).map((k) => <Kpi key={k} label={t(`analytics.components.${k}`)} value={engagement.data?.components?.[k]} unit="percent" />)}
            </div>
            <LineChart title={t("analytics.engagementTrend")} series={[{ name: t("analytics.engagementScore"), points: (engagement.data?.series ?? []).map((b) => ({ x: b.bucket ?? "", y: b.score })) }]} />
          </QueryState>
        </>
      )}
    </section>
  );
}

function SubjectSelect({ value, onChange, required }: { value: string; onChange: (v: string) => void; required?: boolean }) {
  const { t } = useTranslation();
  const l = useL();
  const subjects = useSubjects();
  return (
    <label className="field">
      <span>{t("analytics.subject")}</span>
      <select value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">{required ? t("analytics.choose") : t("analytics.allSubjects")}</option>
        {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{l(s.name)}</option>)}
      </select>
    </label>
  );
}

function MasteryTable({ rows }: { rows: MasteryRow[] }) {
  const { t } = useTranslation();
  const l = useL();
  if (rows.length === 0) return <p className="muted">{t("analytics.noMastery")}</p>;
  return (
    <table className="table">
      <thead><tr><th>{t("analytics.level")}</th><th>{t("analytics.topic")}</th><th>{t("analytics.percent")}</th><th>{t("analytics.classPercent")}</th><th>{t("analytics.items")}</th><th /></tr></thead>
      <tbody>
        {rows.map((r) => (
          <tr key={`${r.level}-${r.refId}`}>
            <td>{t(`analytics.levels.${r.level}`)}</td><td>{l(r.label as LT)}</td><td>{r.percent ?? "—"}%</td><td>{r.classPercent ?? "—"}%</td><td>{r.itemsAttempted}</td>
            <td><span className={`badge cls-${r.classification}`}>{t(`analytics.classification.${r.classification}`)}</span></td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

// ── a subject

function SubjectTab() {
  const { t } = useTranslation();
  const l = useL();
  const { can } = useAuth();
  const { yearId } = useYearOfBranch();
  const classes = useClasses(yearId);
  const [subjectId, setSubjectId] = useState("");
  const [classId, setClassId] = useState("");
  const [period, setPeriod] = useState<PeriodValue>({ periodKind: "RANGE" });
  const [examId, setExamId] = useState("");
  const exams = useQuery({
    queryKey: ["analytics-exams"],
    enabled: can("exams:exam:view"),
    queryFn: async () => unwrap(await api.GET("/api/v1/exams", { params: { query: {} as never } })),
  });
  const examList = ((exams.data as { items?: Schemas["Exam"][] } | Schemas["Exam"][] | undefined) ?? []);
  const examItems = (Array.isArray(examList) ? examList : examList.items ?? []).map((e) => ({ id: e.id!, label: l(e.title as LT) }));
  const q = periodQuery(period);
  const query = subjectId && q ? { subjectId, ...(classId ? { classId } : {}), ...q } : null;
  const data = useQuery({
    queryKey: ["subject-analytics", query],
    enabled: !!query,
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/subjects", { params: { query: query as never } })) as SubjectAnalytics,
  });
  const items = useQuery({
    queryKey: ["item-analysis", examId],
    enabled: !!examId,
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/exams/{id}/item-analysis", { params: { path: { id: examId } } })) as ItemAnalysisRow[],
  });
  return (
    <section className="card">
      <div className="row end">
        <SubjectSelect value={subjectId} onChange={setSubjectId} required />
        <label className="field">
          <span>{t("analytics.class")}</span>
          <select value={classId} onChange={(e) => setClassId(e.target.value)}>
            <option value="">{t("analytics.allClasses")}</option>
            {(classes.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.code}</option>)}
          </select>
        </label>
        <PeriodPicker value={period} onChange={setPeriod} yearId={yearId} />
      </div>
      {!query ? <p className="muted">{t("analytics.chooseSubject")}</p> : (
        <QueryState query={data}>
          <Exports path="/api/v1/analytics/subjects" query={query} name="subject-analytics" />
          <div className="kpis">
            <Kpi label={t("analytics.students")} value={data.data?.students} />
            <Kpi label={t("analytics.average")} value={data.data?.average} unit="percent" />
            <Kpi label={t("analytics.passRate")} value={data.data?.passRate} unit="percent" />
          </div>
          <div className="charts">
            <BarChart title={t("analytics.distribution")} unit="count" valueName={t("analytics.students")} bars={(data.data?.distribution ?? []).map((b) => ({ label: b.bucket ?? "", value: b.count }))} />
            <BarChart title={t("analytics.byClass")} bars={(data.data?.byClass ?? []).map((c) => ({ label: `${c.classCode ?? ""} ${l(c.teacherName as LT)}`, value: c.average }))} />
          </div>
          <h3>{t("analytics.hardestTopics")}</h3>
          <MasteryTable rows={data.data?.hardestTopics ?? []} />
        </QueryState>
      )}
      {examItems.length > 0 && (
        <>
          <h3>{t("analytics.itemAnalysis")}</h3>
          <label className="field">
            <span>{t("analytics.exam")}</span>
            <select value={examId} onChange={(e) => setExamId(e.target.value)}>
              <option value="">{t("analytics.choose")}</option>
              {examItems.map((e) => <option key={e.id} value={e.id}>{e.label}</option>)}
            </select>
          </label>
          {examId && (
            <QueryState query={items}>
              <table className="table">
                <thead><tr><th>#</th><th>n</th><th>{t("analytics.difficulty")}</th><th>{t("analytics.discrimination")}</th><th>{t("analytics.options")}</th><th /></tr></thead>
                <tbody>
                  {(items.data ?? []).map((r, i) => (
                    <tr key={r.examQuestionId}>
                      <td>{i + 1}</td><td>{r.n}</td><td>{r.difficultyIndex?.toFixed(2)}</td><td>{r.discrimination?.toFixed(2)}</td>
                      <td className="small">{Object.entries(r.optionCounts ?? {}).map(([k, v]) => `${k === "blank" ? t("analytics.blank") : String.fromCharCode(65 + Number(k))}: ${v}`).join(" · ")}</td>
                      <td><span className={`badge flag-${r.flag}`}>{t(`analytics.flags.${r.flag}`)}</span></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </QueryState>
          )}
        </>
      )}
    </section>
  );
}

// ── teacher evaluation

function TeacherTab() {
  const { t } = useTranslation();
  const l = useL();
  const { can, me } = useAuth();
  const { branchId, yearId } = useYearOfBranch();
  const staff = useQuery({
    queryKey: ["analytics-staff", branchId],
    enabled: !!branchId && can("people:staff:view"),
    queryFn: async () => (unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, limit: 200 } } })) as { items?: Schemas["Staff"][] }).items ?? [],
  });
  const own = me?.activeContext?.scopeType === "ASSIGNMENTS" ? me.activeContext.scopeId : undefined;
  const [teacherId, setTeacherId] = useState(own ?? "");
  const [period, setPeriod] = useState<PeriodValue>({ periodKind: "RANGE" });
  const q = periodQuery(period);
  const evaluation = useQuery({
    queryKey: ["teacher-eval", teacherId, q],
    enabled: !!teacherId && !!q,
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/teachers/{id}/evaluation", { params: { path: { id: teacherId }, query: q as never } })) as TeacherEvaluation,
  });
  return (
    <section className="card">
      <div className="row end">
        {(staff.data ?? []).length > 0 && (
          <label className="field">
            <span>{t("analytics.teacher")}</span>
            <select value={teacherId} onChange={(e) => setTeacherId(e.target.value)}>
              <option value="">{t("analytics.choose")}</option>
              {(staff.data ?? []).map((s) => <option key={s.id} value={s.id}>{l(s.fullName)}</option>)}
            </select>
          </label>
        )}
        <PeriodPicker value={period} onChange={setPeriod} yearId={yearId} />
      </div>
      {!teacherId ? <p className="muted">{t("analytics.chooseTeacher")}</p> : (
        <QueryState query={evaluation}>
          <Exports path={`/api/v1/analytics/teachers/${teacherId}/evaluation`} query={q} name="teacher-evaluation" />
          <div className="kpis"><Kpi label={t("analytics.composite")} value={evaluation.data?.composite} /></div>
          <div className="charts">
            <BarChart
              title={t("analytics.components.title")}
              unit="count"
              valueName={t("analytics.score")}
              bars={(evaluation.data?.components ?? []).map((c) => ({ label: `${t(`analytics.weights.${c.key}`)} (${evaluation.data?.weights?.[c.key as keyof TeacherWeights] ?? 0}%)`, value: c.score }))}
            />
            <LineChart title={t("analytics.resultsByMonth")} series={[{ name: t("analytics.weights.results"), points: (evaluation.data?.trend ?? []).map((p) => ({ x: p.x ?? "", y: p.y })) }]} />
          </div>
          <p className="muted small">{t("analytics.missingComponents")}</p>
        </QueryState>
      )}
      {can("analytics:teacher:configure") && <WeightsEditor />}
      {can("analytics:teacher:observe") && teacherId && <ObservationForm teacherId={teacherId} />}
    </section>
  );
}

function WeightsEditor() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const weights = useQuery({ queryKey: ["teacher-weights"], queryFn: async () => unwrap(await api.GET("/api/v1/analytics/teacher-evaluation/weights")) as TeacherWeights });
  const [draft, setDraft] = useState<TeacherWeights | null>(null);
  const w = draft ?? weights.data;
  const save = useMutation({
    mutationFn: async (b: TeacherWeights) => unwrap(await api.PUT("/api/v1/analytics/teacher-evaluation/weights", { body: b })),
    onSuccess: () => { setDraft(null); void qc.invalidateQueries({ queryKey: ["teacher-weights"] }); void qc.invalidateQueries({ queryKey: ["teacher-eval"] }); },
  });
  if (!w) return null;
  const problem = weightsProblem(w);
  const total = WEIGHT_KEYS.reduce((a, k) => a + (w[k] ?? 0), 0);
  return (
    <details className="card">
      <summary>{t("analytics.weights.title")}</summary>
      <div className="row">
        {WEIGHT_KEYS.map((k) => (
          <label key={k} className="field">
            <span>{t(`analytics.weights.${k}`)}</span>
            <input type="number" min={0} max={100} value={w[k] ?? 0} onChange={(e) => setDraft({ ...w, [k]: Number(e.target.value) })} />
          </label>
        ))}
      </div>
      <p className={problem ? "error" : "muted"}>{t("analytics.weights.total", { total })}{problem && ` — ${t(`analytics.weights.problem.${problem}`)}`}</p>
      <button disabled={!!problem || !draft || save.isPending} onClick={() => save.mutate(w)}>{t("analytics.save")}</button>
      {save.error && <ErrorText error={save.error} />}
    </details>
  );
}

function ObservationForm({ teacherId }: { teacherId: string }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const criteria = ["planning", "delivery", "engagement", "management", "assessment"] as const;
  const [scores, setScores] = useState<Record<string, number>>({});
  const [notes, setNotes] = useState("");
  const [on, setOn] = useState(today());
  const save = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/observations", { body: { teacherId, observedOn: on, scores, notes: notes || undefined, sharedWithTeacher: true } })),
    onSuccess: () => { setScores({}); setNotes(""); void qc.invalidateQueries({ queryKey: ["teacher-eval"] }); },
  });
  return (
    <details className="card">
      <summary>{t("analytics.observation.title")}</summary>
      <label className="field"><span>{t("analytics.observation.on")}</span><input type="date" value={on} max={today()} onChange={(e) => setOn(e.target.value)} /></label>
      {criteria.map((c) => (
        <label key={c} className="field inline">
          <span>{t(`analytics.observation.criteria.${c}`)}</span>
          <select value={scores[c] ?? ""} onChange={(e) => setScores({ ...scores, [c]: Number(e.target.value) })}>
            <option value="">—</option>
            {[1, 2, 3, 4, 5].map((n) => <option key={n} value={n}>{n}</option>)}
          </select>
        </label>
      ))}
      <label className="field"><span>{t("analytics.observation.notes")}</span><textarea value={notes} onChange={(e) => setNotes(e.target.value)} /></label>
      <button disabled={Object.keys(scores).length === 0 || save.isPending} onClick={() => save.mutate()}>{t("analytics.save")}</button>
      {save.isSuccess && <span className="muted"> {t("analytics.saved")}</span>}
      {save.error && <ErrorText error={save.error} />}
    </details>
  );
}

// ── early warnings

function WarningsTab() {
  const { t } = useTranslation();
  const l = useL();
  const fmt = useDateFormat();
  const { yearId } = useYearOfBranch();
  const classes = useClasses(yearId);
  const [classId, setClassId] = useState("");
  const [open, setOpen] = useState(true);
  const list = useQuery({
    queryKey: ["early-warnings", classId, open],
    queryFn: async () => unwrap(await api.GET("/api/v1/analytics/early-warnings", { params: { query: { ...(classId ? { classId } : {}), open } } })) as EarlyWarning[],
  });
  const rows = [...(list.data ?? [])].sort((a, b) => (SEVERITY_ORDER[a.severity ?? "INFO"] ?? 3) - (SEVERITY_ORDER[b.severity ?? "INFO"] ?? 3));
  return (
    <section className="card">
      <div className="row end">
        <label className="field">
          <span>{t("analytics.class")}</span>
          <select value={classId} onChange={(e) => setClassId(e.target.value)}>
            <option value="">{t("analytics.allClasses")}</option>
            {(classes.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.code}</option>)}
          </select>
        </label>
        <label className="field inline"><input type="checkbox" checked={open} onChange={(e) => setOpen(e.target.checked)} /><span>{t("analytics.openOnly")}</span></label>
      </div>
      <QueryState query={list}>
        {rows.length === 0 ? <p className="muted">{t("analytics.noWarnings")}</p> : (
          <table className="table">
            <thead><tr><th>{t("analytics.severityLabel")}</th><th>{t("analytics.student")}</th><th>{t("analytics.warning")}</th><th>{t("analytics.raisedAt")}</th></tr></thead>
            <tbody>
              {rows.map((w) => (
                <tr key={w.id}>
                  <td><span className={`badge sev-${w.severity}`}>{t(`analytics.severity.${w.severity}`)}</span></td>
                  <td>{l(w.studentName as LT)}</td>
                  <td>{l(w.message as LT)}{w.resolvedAt && <span className="muted"> ({t("analytics.resolved")} {fmt(w.resolvedAt)})</span>}</td>
                  <td>{fmt(w.raisedAt)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}

// ── surveys

function SurveysTab() {
  const { t } = useTranslation();
  const l = useL();
  const { can } = useAuth();
  const list = useQuery({ queryKey: ["surveys"], queryFn: async () => unwrap(await api.GET("/api/v1/surveys")) as Survey[] });
  const [answering, setAnswering] = useState<Survey | null>(null);
  if (answering) return <SurveyAnswer survey={answering} onDone={() => setAnswering(null)} />;
  return (
    <section className="card">
      {can("analytics:teacher:configure") && <SurveyCreate />}
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("analytics.surveys.none")}</p> : (
          <ul className="list">
            {(list.data ?? []).map((s) => (
              <li key={s.id}>
                <span><strong>{l(s.title)}</strong> <span className="muted small">{s.opensOn} → {s.closesOn} · {t(`analytics.surveys.audience.${s.audience}`)}</span></span>
                {s.responses != null ? <span className="badge">{t("analytics.surveys.responses", { count: s.responses })}</span>
                  : can("analytics:survey:respond") && <button onClick={() => setAnswering(s)}>{t("analytics.surveys.answer")}</button>}
              </li>
            ))}
          </ul>
        )}
      </QueryState>
    </section>
  );
}

function SurveyCreate() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [title, setTitle] = useState("");
  const [questions, setQuestions] = useState("");
  const [audience, setAudience] = useState<"STUDENT" | "PARENT" | "BOTH">("BOTH");
  const [opensOn, setOpensOn] = useState(today());
  const [closesOn, setClosesOn] = useState(today());
  const lines = questions.split("\n").map((s) => s.trim()).filter(Boolean);
  const create = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/surveys", {
      body: { title: { ar: title.trim() }, audience, opensOn, closesOn, questions: lines.map((text, i) => ({ key: `q${i + 1}`, text: { ar: text } })) },
    })),
    onSuccess: () => { setTitle(""); setQuestions(""); void qc.invalidateQueries({ queryKey: ["surveys"] }); },
  });
  return (
    <details className="card">
      <summary>{t("analytics.surveys.new")}</summary>
      <label className="field"><span>{t("analytics.surveys.title")}</span><input value={title} onChange={(e) => setTitle(e.target.value)} /></label>
      <label className="field"><span>{t("analytics.surveys.questions")}</span><textarea rows={5} value={questions} onChange={(e) => setQuestions(e.target.value)} /><small>{t("analytics.surveys.questionsHint")}</small></label>
      <div className="row">
        <label className="field">
          <span>{t("analytics.surveys.audienceLabel")}</span>
          <select value={audience} onChange={(e) => setAudience(e.target.value as typeof audience)}>{(["STUDENT", "PARENT", "BOTH"] as const).map((a) => <option key={a} value={a}>{t(`analytics.surveys.audience.${a}`)}</option>)}</select>
        </label>
        <label className="field"><span>{t("analytics.period.from")}</span><input type="date" value={opensOn} onChange={(e) => setOpensOn(e.target.value)} /></label>
        <label className="field"><span>{t("analytics.period.to")}</span><input type="date" value={closesOn} onChange={(e) => setClosesOn(e.target.value)} /></label>
      </div>
      <button disabled={!title.trim() || lines.length === 0 || closesOn < opensOn || create.isPending} onClick={() => create.mutate()}>{t("analytics.save")}</button>
      {create.error && <ErrorText error={create.error} />}
    </details>
  );
}

function SurveyAnswer({ survey, onDone }: { survey: Survey; onDone: () => void }) {
  const { t } = useTranslation();
  const l = useL();
  const qc = useQueryClient();
  const [teacherId, setTeacherId] = useState("");
  const [answers, setAnswers] = useState<Record<string, number>>({});
  const teachers = useQuery({
    queryKey: ["survey-teachers", survey.id],
    queryFn: async () => unwrap(await api.GET("/api/v1/surveys/{id}/teachers", { params: { path: { id: survey.id! } } })),
  });
  const send = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/surveys/{id}/responses", { params: { path: { id: survey.id! } }, body: { subjectTeacherId: teacherId, answers } })),
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ["surveys"] }); onDone(); },
  });
  return (
    <section className="card">
      <h2>{l(survey.title)}</h2>
      <p className="muted">{t("analytics.surveys.private")}</p>
      <label className="field">
        <span>{t("analytics.teacher")}</span>
        <select value={teacherId} onChange={(e) => setTeacherId(e.target.value)}>
          <option value="">{t("analytics.choose")}</option>
          {(teachers.data ?? []).map((c) => (
            <option key={c.teacherId} value={c.teacherId} disabled={c.answered}>{l(c.name)}{c.subjects?.length ? ` — ${c.subjects.map((x) => l(x)).join("، ")}` : ""}{c.answered ? ` ✓` : ""}</option>
          ))}
        </select>
      </label>
      {survey.questions.map((q) => (
        <fieldset key={q.key} className="field">
          <legend>{l(q.text)}</legend>
          <div className="row">
            {[1, 2, 3, 4, 5].map((n) => (
              <label key={n} className="inline"><input type="radio" name={q.key} checked={answers[q.key] === n} onChange={() => setAnswers({ ...answers, [q.key]: n })} /> {n}</label>
            ))}
          </div>
        </fieldset>
      ))}
      <div className="row">
        <button disabled={!teacherId || Object.keys(answers).length === 0 || send.isPending} onClick={() => send.mutate()}>{t("analytics.surveys.send")}</button>
        <button className="secondary" onClick={onDone}>{t("analytics.cancel")}</button>
      </div>
      {send.error && <ErrorText error={send.error} />}
    </section>
  );
}
