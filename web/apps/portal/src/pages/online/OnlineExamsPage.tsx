import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { RichDocView, type RichDoc } from "../../lib/richdoc";
import type { Exam } from "../../lib/exams";
import { useTeachingContext } from "../../lib/teaching";
import { parseMark, type AttemptRow, type EssayItem, type GradedAssessment, type Sitting } from "../../lib/grading";
import { ErrorText, QueryState } from "../../components/ui";
import { ExamPlayer } from "./ExamPlayer";
import { formatInstant, instantOf } from "../../lib/time";

function useDateTime() {
  const { i18n } = useTranslation();
  return (iso: string | null | undefined) => formatInstant(iso, i18n.language);
}

/** Students: the online exams open to them. Staff: schedule sittings, watch them live, mark essays (M14). */
export function OnlineExamsPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const learner = can("exams:attempt:take") && !can("exams:sitting:view");
  return (
    <>
      <div className="page-head"><h1>{t("online.title")}</h1></div>
      {learner ? <MyExams /> : <StaffExams />}
    </>
  );
}

function MyExams() {
  const { t, i18n } = useTranslation();
  const fmt = useDateTime();
  const qc = useQueryClient();
  const [taking, setTaking] = useState<{ sittingId: string; attemptId?: string | null } | null>(null);
  const list = useQuery({ queryKey: ["my-exams"], queryFn: async () => unwrap(await api.GET("/api/v1/me/exams")) as Sitting[], enabled: !taking });
  if (taking) return <ExamPlayer sittingId={taking.sittingId} attemptId={taking.attemptId} onExit={() => { setTaking(null); void qc.invalidateQueries({ queryKey: ["my-exams"] }); }} />;
  const now = Date.now();
  return (
    <section className="card">
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("online.none")}</p> : (
          <table className="table" aria-label={t("online.title")}>
            <thead><tr><th>{t("online.exam")}</th><th>{t("online.window")}</th><th>{t("online.duration")}</th><th>{t("online.status")}</th><th /></tr></thead>
            <tbody>
              {(list.data ?? []).map((s) => {
                const open = new Date(s.windowStart).getTime() <= now && now < new Date(s.windowEnd).getTime();
                const status = s.myAttemptStatus ?? "NOT_STARTED";
                return (
                  <tr key={s.id}>
                    <td>{localized(s.title, i18n.language)}</td>
                    <td>{fmt(s.windowStart)} – {fmt(s.windowEnd)}</td>
                    <td>{t("online.minutes", { n: s.durationMinutes })}</td>
                    <td><span className="badge">{t(`online.attemptStatus.${status}`)}</span></td>
                    <td>
                      {status === "NOT_STARTED" && open && <button className="small" onClick={() => setTaking({ sittingId: s.id! })}>{t("online.start")}</button>}
                      {status === "IN_PROGRESS" && <button className="small" onClick={() => setTaking({ sittingId: s.id!, attemptId: s.myAttemptId })}>{t("online.resume")}</button>}
                      {status !== "NOT_STARTED" && status !== "IN_PROGRESS" && s.myAttemptId && (
                        <button className="small secondary" onClick={() => setTaking({ sittingId: s.id!, attemptId: s.myAttemptId })}>{t("online.view")}</button>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}

function StaffExams() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const [examId, setExamId] = useState("");
  const [sittingId, setSittingId] = useState<string | null>(null);
  const [tab, setTab] = useState<"sittings" | "essays">("sittings");
  const exams = useQuery({
    queryKey: ["exams", "online"],
    queryFn: async () => ((unwrap(await api.GET("/api/v1/exams", { params: { query: { status: "APPROVED", limit: 200 } } })) as { items?: Exam[] }).items ?? [])
      .filter((e) => e.mode === "ONLINE" || e.mode === "BOTH"),
  });
  return (
    <>
      <div className="tabs" role="tablist">
        <button role="tab" aria-selected={tab === "sittings"} className={tab === "sittings" ? "" : "secondary"} onClick={() => setTab("sittings")}>{t("online.sittings")}</button>
        {can("exams:essay:grade") && <button role="tab" aria-selected={tab === "essays"} className={tab === "essays" ? "" : "secondary"} onClick={() => setTab("essays")}>{t("online.essays")}</button>}
      </div>
      {tab === "essays" ? <EssayQueue /> : sittingId ? (
        <>
          <button className="secondary" onClick={() => setSittingId(null)}>{t("library.back")}</button>
          <Monitor sittingId={sittingId} />
        </>
      ) : (
        <section className="card">
          <QueryState query={exams}>
            <label className="field inline">
              <span>{t("online.exam")}</span>
              <select value={examId} onChange={(e) => setExamId(e.target.value)}>
                <option value="">—</option>
                {(exams.data ?? []).map((e) => <option key={e.id} value={e.id}>{localized(e.title, i18n.language)}</option>)}
              </select>
            </label>
            {(exams.data ?? []).length === 0 && <p className="muted">{t("online.noOnlineExams")}</p>}
          </QueryState>
          {examId && <Sittings exam={(exams.data ?? []).find((e) => e.id === examId)!} onOpen={setSittingId} />}
        </section>
      )}
    </>
  );
}

function Sittings({ exam, onOpen }: { exam: Exam; onOpen: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const fmt = useDateTime();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const classes = (ctx.classes.data ?? []).filter((c) => c.gradeNodeId === exam.gradeNodeId);
  const list = useQuery({ queryKey: ["sittings", exam.id], queryFn: async () => unwrap(await api.GET("/api/v1/exams/{id}/sittings", { params: { path: { id: exam.id } } })) as Sitting[] });
  const assessments = useQuery({
    queryKey: ["assessments", "for-exam"],
    queryFn: async () => unwrap(await api.GET("/api/v1/assessments", { params: { query: {} } })) as GradedAssessment[],
    enabled: can("grading:assessment:view"),
  });
  const [form, setForm] = useState({ classIds: [] as string[], start: "", end: "", duration: String(exam.durationMin ?? 60), assessmentId: "", showResults: "" });
  const schedule = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/exams/{id}/sittings", {
      params: { path: { id: exam.id } },
      body: {
        classIds: form.classIds, windowStart: instantOf(form.start), windowEnd: instantOf(form.end),
        durationMinutes: parseMark(form.duration) ?? undefined, assessmentId: form.assessmentId || undefined, maxAttempts: 1, offlineGraceSeconds: 120,
        showResultsAt: form.showResults ? instantOf(form.showResults) : undefined,
      },
    })),
    onSuccess: () => { setForm({ ...form, classIds: [], start: "", end: "" }); void qc.invalidateQueries({ queryKey: ["sittings", exam.id] }); },
  });
  return (
    <>
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("online.noSittings")}</p> : (
          <table className="table" aria-label={t("online.sittings")}>
            <thead><tr><th>{t("online.window")}</th><th>{t("online.classes")}</th><th>{t("online.duration")}</th><th /></tr></thead>
            <tbody>
              {(list.data ?? []).map((s) => (
                <tr key={s.id}>
                  <td>{fmt(s.windowStart)} – {fmt(s.windowEnd)}</td>
                  <td>{(s.classIds ?? []).map((id) => localized((ctx.classes.data ?? []).find((c) => c.id === id)?.name, i18n.language)).join("، ")}</td>
                  <td>{t("online.minutes", { n: s.durationMinutes })}</td>
                  <td><button className="small" onClick={() => onOpen(s.id!)}>{t("online.monitor")}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </QueryState>
      {can("exams:sitting:create") && (
        <form className="card" onSubmit={(e) => { e.preventDefault(); schedule.mutate(); }}>
          <h2>{t("online.schedule")}</h2>
          <fieldset className="row">
            <legend>{t("online.classes")}</legend>
            {classes.map((c) => (
              <label key={c.id} className="check">
                <input type="checkbox" checked={form.classIds.includes(c.id!)}
                  onChange={(e) => setForm({ ...form, classIds: e.target.checked ? [...form.classIds, c.id!] : form.classIds.filter((x) => x !== c.id) })} />
                {localized(c.name, i18n.language)}
              </label>
            ))}
          </fieldset>
          <div className="row">
            <label className="field"><span>{t("online.opens")}</span><input type="datetime-local" required value={form.start} onChange={(e) => setForm({ ...form, start: e.target.value })} /></label>
            <label className="field"><span>{t("online.closes")}</span><input type="datetime-local" required value={form.end} onChange={(e) => setForm({ ...form, end: e.target.value })} /></label>
            <label className="field"><span>{t("online.duration")}</span><input inputMode="numeric" required value={form.duration} onChange={(e) => setForm({ ...form, duration: e.target.value })} /></label>
            <label className="field"><span>{t("online.showResults")}</span><input type="datetime-local" value={form.showResults} onChange={(e) => setForm({ ...form, showResults: e.target.value })} /></label>
          </div>
          {can("grading:assessment:view") && (
            <label className="field">
              <span>{t("online.feedsAssessment")}</span>
              <select value={form.assessmentId} onChange={(e) => setForm({ ...form, assessmentId: e.target.value })}>
                <option value="">{t("online.noAssessment")}</option>
                {(assessments.data ?? []).filter((a) => a.batchStatus === "DRAFT" || a.batchStatus === "RETURNED").map((a) => <option key={a.id} value={a.id}>{localized(a.title, i18n.language)}</option>)}
              </select>
            </label>
          )}
          <button type="submit" disabled={schedule.isPending || form.classIds.length === 0}>{t("online.schedule")}</button>
          <ErrorText error={schedule.error} />
        </form>
      )}
    </>
  );
}

function Monitor({ sittingId }: { sittingId: string }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const fmt = useDateTime();
  const qc = useQueryClient();
  const rows = useQuery({
    queryKey: ["monitor", sittingId],
    queryFn: async () => unwrap(await api.GET("/api/v1/sittings/{id}/monitor", { params: { path: { id: sittingId } } })) as AttemptRow[],
    refetchInterval: 10_000,
  });
  const [extra, setExtra] = useState<Record<string, string>>({});
  const accommodate = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/sittings/{id}/accommodations", {
      params: { path: { id: sittingId } },
      body: Object.entries(extra).filter(([, v]) => parseMark(v) != null).map(([studentId, v]) => ({ studentId, extraMinutes: parseMark(v)! })),
    })),
    onSuccess: () => { setExtra({}); void qc.invalidateQueries({ queryKey: ["monitor", sittingId] }); },
  });
  const list = rows.data ?? [];
  const counts = list.reduce<Record<string, number>>((m, r) => ({ ...m, [r.status!]: (m[r.status!] ?? 0) + 1 }), {});
  return (
    <section className="card">
      <h2>{t("online.monitor")}</h2>
      <p className="muted" role="status">{Object.entries(counts).map(([s, n]) => `${t(`online.attemptStatus.${s}`)}: ${n}`).join(" · ")}</p>
      <QueryState query={rows}>
        <table className="table" aria-label={t("online.monitor")}>
          <thead><tr><th>{t("homework.student")}</th><th>{t("online.status")}</th><th>{t("online.progress")}</th><th>{t("online.flags")}</th><th>{t("online.lastSeen")}</th><th>{t("online.score")}</th>{can("exams:sitting:update") && <th>{t("online.extraMinutes")}</th>}</tr></thead>
          <tbody>
            {list.map((r) => (
              <tr key={r.studentId}>
                <td>{localized(r.studentName, i18n.language)}</td>
                <td><span className="badge">{t(`online.attemptStatus.${r.status}`)}</span></td>
                <td>{r.answered}/{r.total}</td>
                <td>{r.integrityFlags ? <span className="badge warn">{r.integrityFlags}</span> : "0"}</td>
                <td>{fmt(r.lastSeenAt)}</td>
                <td>{r.score != null ? `${r.score} / ${r.maxScore}` : "—"}</td>
                {can("exams:sitting:update") && (
                  <td><input aria-label={t("online.extraFor", { name: localized(r.studentName, i18n.language) })} inputMode="numeric" size={4} value={extra[r.studentId!] ?? ""} onChange={(e) => setExtra({ ...extra, [r.studentId!]: e.target.value })} /></td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      {can("exams:sitting:update") && Object.keys(extra).length > 0 && <button onClick={() => accommodate.mutate()} disabled={accommodate.isPending}>{t("online.saveAccommodations")}</button>}
      <ErrorText error={accommodate.error} />
    </section>
  );
}

/** Blind essay marking: one answer at a time, labelled by a number instead of the student's name. */
function EssayQueue() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const queue = useQuery({ queryKey: ["essay-queue"], queryFn: async () => unwrap(await api.GET("/api/v1/grading-queue", { params: { query: {} } })) as EssayItem[] });
  const [marks, setMarks] = useState("");
  const [scores, setScores] = useState<Record<string, string>>({});
  const [feedback, setFeedback] = useState("");
  const item = (queue.data ?? [])[0];
  const criteria = ((item?.rubric as { criteria?: { title: string; marks: number }[] } | undefined)?.criteria) ?? [];
  const rubricTotal = criteria.length ? criteria.reduce((s, _, i) => s + (parseMark(scores[String(i)] ?? "") ?? 0), 0) : null;
  const grade = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/attempts/{id}/essay-grades", {
      params: { path: { id: item!.attemptId! } },
      body: {
        examQuestionId: item!.examQuestionId!, marks: rubricTotal ?? parseMark(marks) ?? 0, feedback: feedback || undefined,
        rubricScores: criteria.length ? Object.fromEntries(criteria.map((_, i) => [String(i), parseMark(scores[String(i)] ?? "") ?? 0])) : undefined,
      },
    })),
    onSuccess: () => { setMarks(""); setScores({}); setFeedback(""); void qc.invalidateQueries({ queryKey: ["essay-queue"] }); },
  });
  return (
    <section className="card">
      <QueryState query={queue}>
        {!item ? <p className="muted">{t("online.queueEmpty")}</p> : (
          <form onSubmit={(e) => { e.preventDefault(); grade.mutate(); }}>
            <p className="muted">{t("online.queueLeft", { count: (queue.data ?? []).length })} · {item.anonymizedStudentLabel} · {t("online.questionN", { n: item.number })}</p>
            <RichDocView doc={item.stem as RichDoc} />
            <blockquote className="pre" dir="auto">{String((item.response as { text?: string } | undefined)?.text ?? "")}</blockquote>
            {criteria.length > 0 ? criteria.map((c, i) => (
              <label key={i} className="field inline">
                <span>{c.title} ({c.marks})</span>
                <input inputMode="decimal" size={4} value={scores[String(i)] ?? ""} onChange={(e) => setScores({ ...scores, [String(i)]: e.target.value })} />
              </label>
            )) : (
              <label className="field inline"><span>{t("online.marksOutOf", { max: item.maxMarks })}</span><input inputMode="decimal" size={4} required value={marks} onChange={(e) => setMarks(e.target.value)} /></label>
            )}
            {rubricTotal != null && <p>{t("online.total", { total: rubricTotal, max: item.maxMarks })}</p>}
            <label className="field"><span>{t("homework.feedback")}</span><textarea dir="auto" rows={2} value={feedback} onChange={(e) => setFeedback(e.target.value)} /></label>
            <button type="submit" disabled={grade.isPending}>{t("online.saveAndNext")}</button>
            <ErrorText error={grade.error} />
          </form>
        )}
      </QueryState>
    </section>
  );
}

