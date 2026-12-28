import { useEffect, useMemo, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useTeachingContext, type Assignment } from "../../lib/teaching";
import {
  CATEGORY_KEYS, parseMark, SPECIALS, useGradingPeriods,
  type BatchEvent, type GradedAssessment, type MarkAmendment, type MarkRow, type MarkSheet, type MarkWrite,
} from "../../lib/grading";
import { ErrorText, QueryState, today, useDateFormat } from "../../components/ui";
import { formatInstant } from "../../lib/time";

const PAGE = 30;

type Cell = { value: string; special: string; comment: string };

/** The grade book (M15): assessments per class and subject, the mark grid, the review workflow and amendments. */
export function GradebookPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const [open, setOpen] = useState<string | null>(null);
  return (
    <>
      <div className="page-head">
        <h1>{t("grades.title")}</h1>
        {open && <button className="secondary" onClick={() => setOpen(null)}>{t("library.back")}</button>}
      </div>
      {open ? <MarkGrid id={open} /> : (
        <>
          {can("grading:assessment:create") && <CreateAssessment />}
          <AssessmentList onOpen={setOpen} />
          {can("grading:mark:workflow") && <PendingAmendments />}
        </>
      )}
    </>
  );
}

function AssessmentList({ onOpen }: { onOpen: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const fmt = useDateFormat();
  const ctx = useTeachingContext();
  const [status, setStatus] = useState("");
  const [assignmentId, setAssignmentId] = useState("");
  const [shown, setShown] = useState(PAGE);
  const list = useQuery({
    queryKey: ["assessments", status, assignmentId],
    queryFn: async () => unwrap(await api.GET("/api/v1/assessments", { params: { query: { status: (status || undefined) as GradedAssessment["batchStatus"], teachingAssignmentId: assignmentId || undefined } } })) as GradedAssessment[],
  });
  const taught = new Map((ctx.assignments.data ?? []).map((a) => [a.id, a]));
  const label = (a: Assignment | undefined) => (a ? `${localized(a.className, i18n.language) || "—"} · ${localized(a.subjectName, i18n.language)}` : "—");
  const rows = [...(list.data ?? [])].sort((a, b) => (b.heldOn ?? "").localeCompare(a.heldOn ?? ""));
  return (
    <section className="card">
      <div className="filters">
      <label className="field">
        <span>{t("teaching.classSubject")}</span>
        <select value={assignmentId} onChange={(e) => { setAssignmentId(e.target.value); setShown(PAGE); }}>
          <option value="">{t("common.all")}</option>
          {(ctx.assignments.data ?? []).map((a) => <option key={a.id} value={a.id}>{label(a)}</option>)}
        </select>
      </label>
      <label className="field">
        <span>{t("grades.status")}</span>
        <select value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t("common.all")}</option>
          {(["DRAFT", "SUBMITTED", "APPROVED", "RETURNED", "PUBLISHED"] as const).map((s) => <option key={s} value={s}>{t(`grades.batch.${s}`)}</option>)}
        </select>
      </label>
      </div>
      <QueryState query={list}>
        {rows.length === 0 ? <p className="muted">{t("grades.none")}</p> : (
          <table className="table" aria-label={t("grades.title")}>
            <thead><tr><th>{t("grades.assessment")}</th><th>{t("teaching.classSubject")}</th><th>{t("grades.category")}</th><th>{t("grades.heldOn")}</th><th>{t("grades.max")}</th><th>{t("grades.status")}</th></tr></thead>
            <tbody>
              {rows.slice(0, shown).map((a) => (
                <tr key={a.id}>
                  <td><button className="link" onClick={() => onOpen(a.id!)}>{localized(a.title, i18n.language)}</button>{a.source === "ONLINE" && <span className="badge">{t("grades.online")}</span>}</td>
                  <td>{label(taught.get(a.teachingAssignmentId))}</td>
                  <td>{t(`grades.categories.${a.categoryKey}`)}</td>
                  <td>{fmt(a.heldOn)}</td>
                  <td>{a.maxMarks}</td>
                  <td><span className={`badge batch-${a.batchStatus}`}>{t(`grades.batch.${a.batchStatus}`)}</span></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {rows.length > shown && <div className="actions"><button className="secondary" onClick={() => setShown(shown + PAGE)}>{t("common.more")}</button></div>}
      </QueryState>
    </section>
  );
}

function CreateAssessment() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const periods = useGradingPeriods(ctx.year?.id);
  const classes = new Map((ctx.classes.data ?? []).map((c) => [c.id, c]));
  const assignments = ctx.assignments.data ?? [];
  const day = today();
  const current = (periods.data ?? []).find((p) => p.startsOn <= day && day <= p.endsOn);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState({ assignmentId: "", periodId: "", category: "QUIZ" as (typeof CATEGORY_KEYS)[number], titleAr: "", heldOn: day, max: "10" });
  const create = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/assessments", {
      body: {
        teachingAssignmentId: form.assignmentId || assignments[0]!.id!, gradingPeriodId: form.periodId || current?.id || periods.data![0]!.id!,
        categoryKey: form.category, title: { ar: form.titleAr }, heldOn: form.heldOn || undefined, maxMarks: parseMark(form.max) ?? 0,
      },
    })),
    onSuccess: () => { setOpen(false); setForm({ ...form, titleAr: "" }); void qc.invalidateQueries({ queryKey: ["assessments"] }); },
  });
  if (!open) return <div className="actions"><button onClick={() => setOpen(true)}>{t("grades.new")}</button></div>;
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
      <h2>{t("grades.new")}</h2>
      <div className="row">
        <label className="field">
          <span>{t("teaching.classSubject")}</span>
          <select value={form.assignmentId} onChange={(e) => setForm({ ...form, assignmentId: e.target.value })}>
            {assignments.map((a) => <option key={a.id} value={a.id}>{localized(classes.get(a.classSectionId ?? "")?.name, i18n.language) || "—"} · {localized(a.subjectName, i18n.language)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("grades.period")}</span>
          <select value={form.periodId || current?.id || ""} onChange={(e) => setForm({ ...form, periodId: e.target.value })}>
            {(periods.data ?? []).map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("grades.category")}</span>
          <select value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value as typeof form.category })}>
            {CATEGORY_KEYS.map((k) => <option key={k} value={k}>{t(`grades.categories.${k}`)}</option>)}
          </select>
        </label>
      </div>
      <div className="row">
        <label className="field"><span>{t("grades.assessment")}</span><input dir="rtl" required value={form.titleAr} onChange={(e) => setForm({ ...form, titleAr: e.target.value })} /></label>
        <label className="field"><span>{t("grades.heldOn")}</span><input type="date" value={form.heldOn} onChange={(e) => setForm({ ...form, heldOn: e.target.value })} /></label>
        <label className="field"><span>{t("grades.max")}</span><input inputMode="decimal" required value={form.max} onChange={(e) => setForm({ ...form, max: e.target.value })} /></label>
      </div>
      <div className="actions">
        <button type="submit" disabled={create.isPending || assignments.length === 0 || (periods.data ?? []).length === 0}>{t("common.save")}</button>
        <button type="button" className="secondary" onClick={() => setOpen(false)}>{t("common.cancel")}</button>
      </div>
      <ErrorText error={create.error} />
    </form>
  );
}

/** Rows whose cell differs from the sheet, as the save request expects them. */
export function changedMarks(rows: MarkRow[], cells: Record<string, Cell>): MarkWrite[] | { invalid: string[] } {
  const out: MarkWrite[] = [];
  const invalid: string[] = [];
  for (const r of rows) {
    const id = r.student!.id!;
    const c = cells[id];
    if (!c) continue;
    const value = c.special ? null : parseMark(c.value);
    if (!c.special && c.value.trim() !== "" && value == null) { invalid.push(id); continue; }
    const same = (r.special ?? "") === c.special && (c.special || (r.value ?? null) === value) && (r.comment ?? "") === c.comment;
    if (same) continue;
    out.push({ studentId: id, value, special: (c.special || null) as MarkWrite["special"], comment: c.comment || undefined, baseVersion: r.version ?? undefined });
  }
  return invalid.length ? { invalid } : out;
}

function MarkGrid({ id }: { id: string }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const sheet = useQuery({ queryKey: ["mark-sheet", id], queryFn: async () => unwrap(await api.GET("/api/v1/assessments/{id}/marks", { params: { path: { id } } })) as MarkSheet });
  const events = useQuery({ queryKey: ["batch-events", id], queryFn: async () => unwrap(await api.GET("/api/v1/assessments/{id}/workflow", { params: { path: { id } } })) as BatchEvent[] });
  const [cells, setCells] = useState<Record<string, Cell>>({});
  const [invalid, setInvalid] = useState<string[]>([]);
  const [comment, setComment] = useState("");
  const [releaseOn, setReleaseOn] = useState("");
  const [amending, setAmending] = useState<MarkRow | null>(null);
  const inputs = useRef<(HTMLInputElement | null)[]>([]);
  const s = sheet.data;
  const editable = s && (s.status === "DRAFT" || s.status === "RETURNED") && can("grading:mark:enter");
  const rows = useMemo(() => s?.rows ?? [], [s]);
  useEffect(() => { setCells({}); setInvalid([]); }, [s?.etag]);
  const cell = (r: MarkRow): Cell => cells[r.student!.id!] ?? { value: r.value != null ? String(r.value) : "", special: r.special ?? "", comment: r.comment ?? "" };
  const edit = (r: MarkRow, patch: Partial<Cell>) => setCells({ ...cells, [r.student!.id!]: { ...cell(r), ...patch } });
  const changes = changedMarks(rows, Object.fromEntries(rows.map((r) => [r.student!.id!, cell(r)])));
  const dirty = Array.isArray(changes) ? changes.length > 0 : true;
  const refresh = () => { void qc.invalidateQueries({ queryKey: ["mark-sheet", id] }); void qc.invalidateQueries({ queryKey: ["batch-events", id] }); void qc.invalidateQueries({ queryKey: ["assessments"] }); };
  const save = useMutation({
    mutationFn: async () => {
      if (!Array.isArray(changes)) { setInvalid(changes.invalid); throw new Error("invalid"); }
      return unwrap(await api.PUT("/api/v1/assessments/{id}/marks", { params: { path: { id }, header: { "If-Match": s!.etag! } }, body: changes }));
    },
    onSuccess: (next) => { qc.setQueryData(["mark-sheet", id], next); setInvalid([]); },
  });
  const transition = useMutation({
    mutationFn: async (action: "SUBMIT" | "APPROVE" | "RETURN" | "PUBLISH") => unwrap(await api.POST("/api/v1/assessments/{id}/workflow", {
      params: { path: { id } }, body: { action, comment: comment || undefined, releaseOn: action === "PUBLISH" && releaseOn ? releaseOn : undefined },
    })),
    onSuccess: () => { setComment(""); refresh(); },
  });
  /** Enter and arrow keys move down and up the column, as in a spreadsheet. */
  const keys = (i: number) => (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === "Enter" || e.key === "ArrowDown") { e.preventDefault(); inputs.current[i + 1]?.focus(); }
    if (e.key === "ArrowUp") { e.preventDefault(); inputs.current[i - 1]?.focus(); }
  };
  if (!s) return <QueryState query={sheet}>{null}</QueryState>;
  const max = s.assessment!.maxMarks;
  return (
    <>
      <section className="card">
        <h2>{localized(s.assessment!.title, i18n.language)}</h2>
        <p className="muted">
          {t(`grades.categories.${s.assessment!.categoryKey}`)} · {t("grades.outOf", { max })} · <span className={`badge batch-${s.status}`}>{t(`grades.batch.${s.status}`)}</span>
        </p>
        {s.stats && <p className="muted">{t("grades.stats", { avg: s.stats.average ?? "—", min: s.stats.min ?? "—", max: s.stats.max ?? "—", pass: s.stats.passRate ?? "—" })}</p>}
        <table aria-label={t("grades.marks")} className="table grid">
          <thead><tr><th>#</th><th>{t("homework.student")}</th><th>{t("grades.mark")}</th><th>{t("grades.special")}</th><th>{t("grades.comment")}</th>{s.status === "PUBLISHED" && <th />}</tr></thead>
          <tbody>
            {rows.map((r, i) => {
              const c = cell(r);
              const name = localized(r.student!.fullName, i18n.language);
              const bad = invalid.includes(r.student!.id!) || (!c.special && parseMark(c.value) != null && parseMark(c.value)! > Number(max));
              return (
                <tr key={r.student!.id} className={bad ? "invalid" : undefined}>
                  <td>{i + 1}</td>
                  <td>{name}{r.source === "ONLINE" && <span className="badge">{t("grades.online")}</span>}</td>
                  <td>
                    <input ref={(el) => { inputs.current[i] = el; }} aria-label={t("grades.markFor", { name })} aria-invalid={bad || undefined} inputMode="decimal" size={6}
                      disabled={!editable || !!c.special} value={c.special ? "" : c.value} onChange={(e) => edit(r, { value: e.target.value })} onKeyDown={keys(i)} />
                  </td>
                  <td>
                    <select aria-label={t("grades.specialFor", { name })} disabled={!editable} value={c.special} onChange={(e) => edit(r, { special: e.target.value })}>
                      <option value="">—</option>
                      {SPECIALS.map((k) => <option key={k} value={k}>{t(`grades.specials.${k}`)}</option>)}
                    </select>
                  </td>
                  <td><input aria-label={t("grades.commentFor", { name })} disabled={!editable} maxLength={500} value={c.comment} onChange={(e) => edit(r, { comment: e.target.value })} /></td>
                  {s.status === "PUBLISHED" && <td>{can("grading:mark:amend") && r.markId && <button className="small secondary" onClick={() => setAmending(r)}>{t("grades.amend")}</button>}</td>}
                </tr>
              );
            })}
          </tbody>
        </table>
        {editable && <button onClick={() => save.mutate()} disabled={save.isPending || !dirty}>{t("common.save")}</button>}
        {save.error && !(save.error instanceof Error && save.error.message === "invalid") && <ErrorText error={save.error} />}
        {invalid.length > 0 && <p className="error" role="alert">{t("grades.invalidMarks", { count: invalid.length })}</p>}
      </section>
      {amending && <AmendForm row={amending} max={Number(max)} onDone={() => { setAmending(null); refresh(); }} />}
      {can("grading:mark:workflow") && s.status !== "PUBLISHED" && (
        <section className="card">
          <h2>{t("grades.workflow")}</h2>
          <label className="field"><span>{t("grades.workflowComment")}</span><input value={comment} onChange={(e) => setComment(e.target.value)} /></label>
          {s.status === "APPROVED" && <label className="field inline"><span>{t("grades.releaseOn")}</span><input type="date" value={releaseOn} onChange={(e) => setReleaseOn(e.target.value)} /></label>}
          <div className="actions">
            {(s.status === "DRAFT" || s.status === "RETURNED") && <button disabled={dirty || transition.isPending} onClick={() => transition.mutate("SUBMIT")}>{t("grades.actions.SUBMIT")}</button>}
            {s.status === "SUBMITTED" && <button disabled={transition.isPending} onClick={() => transition.mutate("APPROVE")}>{t("grades.actions.APPROVE")}</button>}
            {(s.status === "SUBMITTED" || s.status === "APPROVED") && <button className="secondary" disabled={transition.isPending || !comment} onClick={() => transition.mutate("RETURN")}>{t("grades.actions.RETURN")}</button>}
            {s.status === "APPROVED" && <button disabled={transition.isPending} onClick={() => transition.mutate("PUBLISH")}>{t("grades.actions.PUBLISH")}</button>}
          </div>
          <ErrorText error={transition.error} />
        </section>
      )}
      <section className="card">
        <h2>{t("grades.history")}</h2>
        <QueryState query={events}>
          <ol>{(events.data ?? []).map((e, i) => <li key={i}>{t(`grades.actions.${e.action}`, { defaultValue: e.action })} — {formatInstant(e.at, i18n.language)}{e.comment ? `: ${e.comment}` : ""}</li>)}</ol>
        </QueryState>
      </section>
    </>
  );
}

function AmendForm({ row, max, onDone }: { row: MarkRow; max: number; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const [value, setValue] = useState(row.value != null ? String(row.value) : "");
  const [reason, setReason] = useState("");
  const amend = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/marks/{id}/amendments", { params: { path: { id: row.markId! } }, body: { newValue: parseMark(value), reason } })) as MarkAmendment,
  });
  const done = amend.data;
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); amend.mutate(); }}>
      <h2>{t("grades.amendFor", { name: localized(row.student!.fullName, i18n.language) })}</h2>
      {done ? (
        <>
          <p role="status">{t(done.status === "PENDING" ? "grades.amendPending" : "grades.amendApplied")}</p>
          <button type="button" onClick={onDone}>{t("common.close")}</button>
        </>
      ) : (
        <>
          <div className="row">
            <label className="field"><span>{t("grades.newMark", { max })}</span><input inputMode="decimal" required value={value} onChange={(e) => setValue(e.target.value)} /></label>
            <label className="field"><span>{t("grades.reason")}</span><input required minLength={5} value={reason} onChange={(e) => setReason(e.target.value)} /></label>
          </div>
          <div className="actions">
            <button type="submit" disabled={amend.isPending || parseMark(value) == null || parseMark(value)! > max}>{t("grades.amend")}</button>
            <button type="button" className="secondary" onClick={onDone}>{t("common.cancel")}</button>
          </div>
          <ErrorText error={amend.error} />
        </>
      )}
    </form>
  );
}

function PendingAmendments() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const list = useQuery({ queryKey: ["mark-amendments"], queryFn: async () => unwrap(await api.GET("/api/v1/mark-amendments")) as MarkAmendment[] });
  const decide = useMutation({
    mutationFn: async ({ id, approve }: { id: string; approve: boolean }) => unwrap(await api.POST("/api/v1/mark-amendments/{id}/decision", { params: { path: { id } }, body: { approve } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["mark-amendments"] }),
  });
  if ((list.data ?? []).length === 0) return null;
  return (
    <section className="card">
      <h2>{t("grades.pendingAmendments")}</h2>
      <table className="table" aria-label={t("grades.pendingAmendments")}>
        <thead><tr><th>{t("grades.oldMark")}</th><th>{t("grades.newMarkCol")}</th><th>{t("grades.reason")}</th><th /></tr></thead>
        <tbody>
          {(list.data ?? []).map((a) => (
            <tr key={a.id}>
              <td>{a.oldValue ?? a.oldSpecial ?? "—"}</td>
              <td>{a.newValue ?? a.newSpecial ?? "—"}</td>
              <td>{a.reason}</td>
              <td>
                <button className="small" disabled={decide.isPending} onClick={() => decide.mutate({ id: a.id!, approve: true })}>{t("grades.approve")}</button>
                <button className="small secondary" disabled={decide.isPending} onClick={() => decide.mutate({ id: a.id!, approve: false })}>{t("grades.reject")}</button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <ErrorText error={decide.error} />
    </section>
  );
}
