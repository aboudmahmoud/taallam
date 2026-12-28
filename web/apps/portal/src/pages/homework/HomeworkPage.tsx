import { useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, uploadFile } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { emptyDoc, isEmptyDoc, RichDocView, type RichDoc } from "../../lib/richdoc";
import { newKey, useTeachingContext, type Homework, type Submission } from "../../lib/teaching";
import { RichEditor } from "../../components/RichEditor";
import { ErrorText, QueryState } from "../../components/ui";
import { formatInstant, instantOf } from "../../lib/time";

/** Homework (M7): teachers set and grade it; students hand it in. */
export function HomeworkPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const [open, setOpen] = useState<string | null>(null);
  const teacher = can("homework:item:create");
  return (
    <>
      <div className="page-head">
        <h1>{t("homework.title")}</h1>
        {open && <button className="secondary" onClick={() => setOpen(null)}>{t("library.back")}</button>}
      </div>
      {open ? (teacher ? <Grading id={open} /> : <LearnerHomework id={open} />) : (
        <>
          {teacher && <CreateHomework />}
          <HomeworkList onOpen={setOpen} />
        </>
      )}
    </>
  );
}

function useDateTime() {
  const { i18n } = useTranslation();
  return (iso: string | null | undefined) => formatInstant(iso, i18n.language);
}

function HomeworkList({ onOpen }: { onOpen: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const fmt = useDateTime();
  const [status, setStatus] = useState("");
  const list = useQuery({
    queryKey: ["homework", status],
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/homework", { params: { query: { status: (status || undefined) as Homework["status"] | undefined, limit: 100 } } })) as { items?: Homework[] }).items ?? [],
  });
  return (
    <section className="card">
      <label className="field inline">
        <span>{t("homework.statusFilter")}</span>
        <select value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t("common.all")}</option>
          {(["OPEN", "DUE_SOON", "OVERDUE", "CLOSED"] as const).map((s) => <option key={s} value={s}>{t(`homework.status.${s}`)}</option>)}
        </select>
      </label>
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("homework.empty")}</p> : (
          <table className="table" aria-label={t("homework.title")}>
            <thead><tr><th>{t("homework.titleCol")}</th><th>{t("homework.due")}</th><th>{t("homework.statusCol")}</th><th /></tr></thead>
            <tbody>
              {(list.data ?? []).map((h) => (
                <tr key={h.id}>
                  <td><button className="link" onClick={() => onOpen(h.id!)}>{localized(h.title, i18n.language)}</button></td>
                  <td>{fmt(h.dueAt)}</td>
                  <td>{/* Handed in is handed in: "late" beside it would only worry. */}{!["SUBMITTED", "GRADED"].includes(h.mySubmissionStatus ?? "") && <span className={`badge hw-${h.status}`}>{t(`homework.status.${h.status}`)}</span>}</td>
                  <td>
                    {h.mySubmissionStatus && <span className="badge">{t(`homework.mine.${h.mySubmissionStatus}`)}</span>}
                    {h.submittedCount != null && t("homework.submittedCount", { count: h.submittedCount })}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}

function CreateHomework() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const classes = new Map((ctx.classes.data ?? []).map((c) => [c.id, c]));
  const assignments = ctx.assignments.data ?? [];
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState({
    assignmentId: "", titleAr: "", due: "", maxMarks: "10", latePolicy: "ACCEPT" as Homework["latePolicy"], penalty: "10", allowResubmit: false,
  });
  const [body, setBody] = useState<RichDoc>(emptyDoc());
  const create = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/homework", {
        body: {
          teachingAssignmentId: form.assignmentId || assignments[0]!.id!,
          title: { ar: form.titleAr },
          body: isEmptyDoc(body) ? undefined : body,
          // The date-time input is local (Cairo) time; the browser converts it to an instant.
          dueAt: instantOf(form.due),
          maxMarks: Number(form.maxMarks),
          latePolicy: form.latePolicy,
          latePenaltyPctPerDay: form.latePolicy === "ACCEPT_WITH_PENALTY" ? Number(form.penalty) : undefined,
          allowResubmit: form.allowResubmit,
        },
      })),
    onSuccess: () => { setOpen(false); setBody(emptyDoc()); setForm({ ...form, titleAr: "", due: "" }); void qc.invalidateQueries({ queryKey: ["homework"] }); },
  });
  if (!open) return <div className="actions"><button onClick={() => setOpen(true)}>{t("homework.new")}</button></div>;
  return (
    <section className="card">
      <h2>{t("homework.new")}</h2>
      <form onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
        <div className="row">
          <label className="field">
            <span>{t("teaching.classSubject")}</span>
            <select value={form.assignmentId} onChange={(e) => setForm({ ...form, assignmentId: e.target.value })}>
              {assignments.map((a) => (
                <option key={a.id} value={a.id}>{localized(classes.get(a.classSectionId ?? "")?.name, i18n.language) || "—"} · {localized(a.subjectName, i18n.language)}</option>
              ))}
            </select>
          </label>
          <label className="field">
            <span>{t("homework.titleCol")}</span>
            <input dir="rtl" required value={form.titleAr} onChange={(e) => setForm({ ...form, titleAr: e.target.value })} />
          </label>
          <label className="field">
            <span>{t("homework.due")}</span>
            <input type="datetime-local" required value={form.due} onChange={(e) => setForm({ ...form, due: e.target.value })} />
          </label>
        </div>
        <div className="row">
          <label className="field">
            <span>{t("homework.maxMarks")}</span>
            <input type="number" min={1} max={1000} step="0.5" required value={form.maxMarks} onChange={(e) => setForm({ ...form, maxMarks: e.target.value })} />
          </label>
          <label className="field">
            <span>{t("homework.latePolicy")}</span>
            <select value={form.latePolicy} onChange={(e) => setForm({ ...form, latePolicy: e.target.value as Homework["latePolicy"] })}>
              {(["ACCEPT", "ACCEPT_WITH_PENALTY", "REJECT"] as const).map((p) => <option key={p} value={p}>{t(`homework.policy.${p}`)}</option>)}
            </select>
          </label>
          {form.latePolicy === "ACCEPT_WITH_PENALTY" && (
            <label className="field">
              <span>{t("homework.penalty")}</span>
              <input type="number" min={1} max={100} required value={form.penalty} onChange={(e) => setForm({ ...form, penalty: e.target.value })} />
            </label>
          )}
          <label className="check"><input type="checkbox" checked={form.allowResubmit} onChange={(e) => setForm({ ...form, allowResubmit: e.target.checked })} />{t("homework.allowResubmit")}</label>
        </div>
        <RichEditor label={t("homework.instructions")} value={body} onChange={setBody} />
        <div className="actions">
          <button type="submit" disabled={create.isPending || assignments.length === 0}>{t("homework.assign")}</button>
          <button type="button" className="secondary" onClick={() => setOpen(false)}>{t("common.cancel")}</button>
        </div>
        <ErrorText error={create.error} />
      </form>
    </section>
  );
}

function useHomework(id: string) {
  return useQuery({ queryKey: ["homework-item", id], queryFn: async () => unwrap(await api.GET("/api/v1/homework/{id}", { params: { path: { id } } })) as Homework });
}

function useSubmissions(id: string) {
  return useQuery({ queryKey: ["submissions", id], queryFn: async () => unwrap(await api.GET("/api/v1/homework/{id}/submissions", { params: { path: { id } } })) as Submission[] });
}

function HomeworkHeader({ h }: { h: Homework }) {
  const { t, i18n } = useTranslation();
  const fmt = useDateTime();
  const urls = useMemo(() => new Map((h.attachments ?? []).map((a) => [a.fileId!, a.url ?? ""])), [h]);
  return (
    <article className="card">
      <h2>{localized(h.title, i18n.language)}</h2>
      <p className="muted">
        {t("homework.dueAt", { date: fmt(h.dueAt) })} · {t("homework.outOf", { marks: h.maxMarks })} · {t(`homework.policy.${h.latePolicy}`)}
        {h.latePolicy === "ACCEPT_WITH_PENALTY" ? ` (${h.latePenaltyPctPerDay}% / ${t("homework.day")})` : ""}
      </p>
      <RichDocView doc={h.body as RichDoc | undefined} urls={(f) => urls.get(f)} />
    </article>
  );
}

function Grading({ id }: { id: string }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const fmt = useDateTime();
  const h = useHomework(id);
  const subs = useSubmissions(id);
  const [marks, setMarks] = useState<Record<string, string>>({});
  const [feedback, setFeedback] = useState<Record<string, string>>({});
  const grade = useMutation({
    mutationFn: async ({ s, revise }: { s: Submission; revise: boolean }) => {
      const text = feedback[s.id!]?.trim();
      return unwrap(await api.POST("/api/v1/submissions/{id}/grade", {
        params: { path: { id: s.id! } },
        body: {
          marks: revise ? undefined : Number(marks[s.id!] ?? s.rawMarks ?? ""),
          returnForRevision: revise,
          feedback: text ? { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text }] }] } : undefined,
        },
      }));
    },
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["submissions", id] }),
  });
  return (
    <QueryState query={h}>
      {h.data && <HomeworkHeader h={h.data} />}
      <section className="card">
        <h2>{t("homework.submissions")}</h2>
        <QueryState query={subs}>
          {(subs.data ?? []).length === 0 ? <p className="muted">{t("homework.noSubmissions")}</p> : (
            <table className="table" aria-label={t("homework.submissions")}>
              <thead><tr><th>{t("homework.student")}</th><th>{t("homework.answer")}</th><th>{t("homework.submittedAt")}</th><th>{t("homework.marks")}</th><th /></tr></thead>
              <tbody>
                {(subs.data ?? []).map((s) => (
                  <tr key={s.id}>
                    <td>{localized(s.studentName, i18n.language)}</td>
                    <td>
                      {s.text && <p className="pre">{s.text}</p>}
                      {(s.attachments ?? []).map((a) => <a key={a.fileId} href={a.url ?? "#"} target="_blank" rel="noopener noreferrer">{a.fileName}</a>)}
                    </td>
                    <td>{fmt(s.submittedAt)} {s.late && <span className="badge warn">{t("homework.late")}</span>} {s.attempt && s.attempt > 1 ? `(${t("homework.attempt", { n: s.attempt })})` : ""}</td>
                    <td>
                      {s.status === "GRADED" && <strong>{s.marks}{Number(s.penaltyApplied) > 0 ? ` (−${s.penaltyApplied})` : ""} </strong>}
                      {s.status === "RETURNED" && <span className="badge">{t("homework.mine.RETURNED")}</span>}
                      <input aria-label={t("homework.marksFor", { name: localized(s.studentName, i18n.language) })} type="number" min={0} max={h.data?.maxMarks} step="0.25"
                        value={marks[s.id!] ?? (s.rawMarks != null ? String(s.rawMarks) : "")} onChange={(e) => setMarks({ ...marks, [s.id!]: e.target.value })} />
                      <input aria-label={t("homework.feedback")} value={feedback[s.id!] ?? ""} onChange={(e) => setFeedback({ ...feedback, [s.id!]: e.target.value })} />
                    </td>
                    <td>
                      <button className="small" disabled={grade.isPending || !(marks[s.id!] ?? s.rawMarks)} onClick={() => grade.mutate({ s, revise: false })}>{t("homework.grade")}</button>
                      <button className="secondary small" disabled={grade.isPending} onClick={() => grade.mutate({ s, revise: true })}>{t("homework.return")}</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
        <ErrorText error={grade.error} />
      </section>
    </QueryState>
  );
}

function LearnerHomework({ id }: { id: string }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const h = useHomework(id);
  const subs = useSubmissions(id);
  const mine = subs.data?.[0];
  const [text, setText] = useState("");
  const [files, setFiles] = useState<File[]>([]);
  const [key, setKey] = useState<string | null>(null);
  const submit = useMutation({
    mutationFn: async () => {
      const attempt = key ?? newKey();
      setKey(attempt);
      const fileIds: string[] = [];
      for (const f of files) fileIds.push(await uploadFile(f, "SUBMISSION"));
      return unwrap(await api.POST("/api/v1/homework/{id}/submissions", { params: { path: { id }, header: { "Idempotency-Key": attempt } }, body: { text: text || undefined, fileIds } }));
    },
    onSuccess: () => { setKey(null); setText(""); setFiles([]); void qc.invalidateQueries({ queryKey: ["submissions", id] }); void qc.invalidateQueries({ queryKey: ["homework-item", id] }); void qc.invalidateQueries({ queryKey: ["homework"] }); },
  });
  const status = h.data?.mySubmissionStatus;
  const canSubmit = can("homework:submission:create") && h.data && h.data.status !== "CLOSED" &&
    (status === "NOT_SUBMITTED" || status === "RETURNED" || ((status === "SUBMITTED") && h.data.allowResubmit && h.data.status !== "OVERDUE"));
  return (
    <QueryState query={h}>
      {h.data && <HomeworkHeader h={h.data} />}
      {mine && (
        <section className="card">
          <h2>{t("homework.mySubmission")}</h2>
          <p>{t(`homework.mine.${status ?? "SUBMITTED"}`)}{mine.late ? ` · ${t("homework.late")}` : ""}</p>
          {mine.text && <p className="pre">{mine.text}</p>}
          {mine.status === "GRADED" && (
            <p className="grade" role="status">
              {t("homework.yourMarks", { marks: mine.marks, max: h.data?.maxMarks })}
              {Number(mine.penaltyApplied) > 0 ? ` · ${t("homework.penaltyApplied", { amount: mine.penaltyApplied })}` : ""}
            </p>
          )}
          {mine.feedback && <RichDocView doc={mine.feedback as RichDoc} />}
        </section>
      )}
      {canSubmit && (
        <section className="card">
          <h2>{status === "NOT_SUBMITTED" ? t("homework.submit") : t("homework.resubmit")}</h2>
          <form onSubmit={(e) => { e.preventDefault(); submit.mutate(); }}>
            <label className="field">
              <span>{t("homework.answer")}</span>
              <textarea dir="auto" rows={5} value={text} onChange={(e) => setText(e.target.value)} />
            </label>
            <label className="field">
              <span>{t("homework.attachFiles")}</span>
              <input type="file" multiple accept="image/*,application/pdf" capture="environment" onChange={(e) => setFiles([...(e.target.files ?? [])])} />
            </label>
            <button type="submit" disabled={submit.isPending || (!text.trim() && files.length === 0)}>{t("homework.submit")}</button>
            <ErrorText error={submit.error} />
          </form>
        </section>
      )}
    </QueryState>
  );
}
