import { useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { isFinished, useJob, type Job } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { leaves, useSubjects, useTree } from "../../lib/academic";
import { useTeachingContext } from "../../lib/teaching";
import { RichDocView, type RichDoc } from "../../lib/richdoc";
import {
  downloadJobResult, etag, inlineText, keyLabel, optionLetter, QUESTION_TYPES,
  type BlueprintRule, type Exam, type ExamQuestion, type ExamVariant, type ExamWrite, type PrintRequest, type Question, type QuestionType, type SeatingPlan,
} from "../../lib/exams";
import { ErrorText, NameFields, QueryState, useDateFormat } from "../../components/ui";
import { QuestionBody } from "../questions/QuestionBankPage";
import { usePools } from "../questions/Pools";

type ExamStatus = Exam["status"];

/** M12/M13 exams on paper: build from the bank or a blueprint, review, preview variants and print. */
export function ExamsPage() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const subjects = useSubjects();
  const fmt = useDateFormat();
  const [status, setStatus] = useState<ExamStatus | "">("");
  const [templates, setTemplates] = useState(false);
  const [open, setOpen] = useState<string | "new" | null>(null);
  const list = useQuery({
    queryKey: ["exams", status, templates],
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/exams", { params: { query: { status: status || undefined, templates: templates || undefined, limit: 100 } } })) as { items: Exam[] }).items,
  });
  const subjectName = new Map((subjects.data ?? []).map((s) => [s.id, localized(s.name, i18n.language)]));
  if (open === "new") return <ExamForm onDone={(id) => setOpen(id)} onCancel={() => setOpen(null)} />;
  if (open) return <ExamView id={open} onBack={() => setOpen(null)} onOpen={setOpen} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("exams.title")}</h1>
        {can("exams:exam:create") && <button onClick={() => setOpen("new")}>{t("exams.new")}</button>}
      </div>
      <section className="card">
        <div className="row">
          <label className="field">
            <span>{t("questions.status")}</span>
            <select value={status} onChange={(e) => setStatus(e.target.value as ExamStatus | "")}>
              <option value="">{t("common.all")}</option>
              {(["DRAFT", "SUBMITTED", "APPROVED", "ARCHIVED"] as const).map((s) => <option key={s} value={s}>{t(`exams.statuses.${s}`)}</option>)}
            </select>
          </label>
          <label className="check">
            <input type="checkbox" checked={templates} onChange={(e) => setTemplates(e.target.checked)} />
            {t("exams.templates")}
          </label>
        </div>
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("exams.empty")}</p> : (
            <ul className="item-list" aria-label={t("exams.title")}>
              {(list.data ?? []).map((e) => (
                <li key={e.id}>
                  <button className="link" onClick={() => setOpen(e.id)}>{localized(e.title, i18n.language)}</button>
                  <span className="muted small"> · {subjectName.get(e.subjectId) ?? ""} · {t("exams.questionsN", { count: e.questionCount })} · {t("questions.marksN", { n: e.totalMarks })}{e.heldOn ? ` · ${fmt(e.heldOn)}` : ""}</span>
                  <StatusBadge status={e.status} />
                  {e.isTemplate && <span className="badge">{t("exams.template")}</span>}
                </li>
              ))}
            </ul>
          )}
        </QueryState>
      </section>
    </>
  );
}

function StatusBadge({ status }: { status: ExamStatus }) {
  const { t } = useTranslation();
  return <span className={status === "APPROVED" ? "badge ok" : status === "SUBMITTED" ? "badge warn" : "badge"}>{t(`exams.statuses.${status}`)}</span>;
}

function ExamForm({ exam, onDone, onCancel }: { exam?: Exam; onDone: (id: string) => void; onCancel: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const subjects = useSubjects();
  const ctx = useTeachingContext();
  const tree = useTree(ctx.branchId);
  const grades = leaves(tree.data);
  const mySubjects = new Set((ctx.assignments.data ?? []).map((a) => a.subjectId));
  const choices = (subjects.data ?? []).filter((s) => mySubjects.size === 0 || mySubjects.has(s.id!));
  const [w, setW] = useState<ExamWrite>(() => ({
    title: exam?.title ?? { ar: "" }, subjectId: exam?.subjectId ?? "", gradeNodeId: exam?.gradeNodeId ?? "",
    durationMin: exam?.durationMin ?? 60, variantCount: exam?.variantCount ?? 1, heldOn: exam?.heldOn ?? undefined,
    shuffleQuestions: exam?.shuffleQuestions ?? true, shuffleOptions: exam?.shuffleOptions ?? true, lang: exam?.lang ?? "ar", isTemplate: exam?.isTemplate ?? false,
    mode: "PAPER", instructions: exam?.instructions ?? undefined,
  }));
  const [instructions, setInstructions] = useState(() => inlineText(exam?.instructions as RichDoc | undefined));
  const subjectId = w.subjectId || choices[0]?.id || "";
  const gradeNodeId = w.gradeNodeId || grades[0]?.id || "";
  const save = useMutation({
    mutationFn: async () => {
      const body: ExamWrite = {
        ...w, subjectId, gradeNodeId, academicYearId: exam?.academicYearId ?? ctx.year?.id, heldOn: w.heldOn || undefined,
        instructions: instructions.trim() ? { type: "doc", content: instructions.split("\n").filter(Boolean).map((l) => ({ type: "paragraph", content: [{ type: "text", text: l }] })) } : undefined,
      };
      return exam
        ? (unwrap(await api.PUT("/api/v1/exams/{id}", { params: { path: { id: exam.id }, header: etag(exam.version) }, body })) as Exam)
        : (unwrap(await api.POST("/api/v1/exams", { body })) as Exam);
    },
    onSuccess: (saved) => { void qc.invalidateQueries({ queryKey: ["exams"] }); void qc.invalidateQueries({ queryKey: ["exam", saved.id] }); onDone(saved.id); },
  });
  return (
    <section className="card">
      <h1>{exam ? t("exams.editTitle") : t("exams.new")}</h1>
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        <NameFields value={w.title} onChange={(title) => setW({ ...w, title })} />
        <div className="row">
          <label className="field">
            <span>{t("teaching.subject")}</span>
            <select value={subjectId} disabled={!!exam} onChange={(e) => setW({ ...w, subjectId: e.target.value })}>
              {choices.map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("exams.grade")}</span>
            <select value={gradeNodeId} disabled={!!exam} onChange={(e) => setW({ ...w, gradeNodeId: e.target.value })}>
              {grades.map((g) => <option key={g.id} value={g.id}>{localized(g.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("exams.duration")}</span>
            <input type="number" min={5} max={600} value={w.durationMin} onChange={(e) => setW({ ...w, durationMin: Number(e.target.value) })} />
          </label>
          <label className="field">
            <span>{t("exams.heldOn")}</span>
            <input type="date" value={w.heldOn ?? ""} onChange={(e) => setW({ ...w, heldOn: e.target.value || undefined })} />
          </label>
          <label className="field">
            <span>{t("exams.variantCount")}</span>
            <select value={w.variantCount} onChange={(e) => setW({ ...w, variantCount: Number(e.target.value) })}>
              {[1, 2, 3, 4, 5, 6].map((n) => <option key={n} value={n}>{n}</option>)}
            </select>
          </label>
        </div>
        <div className="row">
          <label className="check"><input type="checkbox" checked={w.shuffleQuestions} onChange={(e) => setW({ ...w, shuffleQuestions: e.target.checked })} />{t("exams.shuffleQuestions")}</label>
          <label className="check"><input type="checkbox" checked={w.shuffleOptions} onChange={(e) => setW({ ...w, shuffleOptions: e.target.checked })} />{t("exams.shuffleOptions")}</label>
          <label className="check"><input type="checkbox" checked={w.isTemplate} onChange={(e) => setW({ ...w, isTemplate: e.target.checked })} />{t("exams.template")}</label>
        </div>
        <label className="field">
          <span>{t("exams.instructions")}</span>
          <textarea rows={2} value={instructions} onChange={(e) => setInstructions(e.target.value)} />
        </label>
        <div className="actions">
          <button type="submit" disabled={save.isPending || !w.title.ar.trim() || !subjectId || !gradeNodeId}>{t("common.save")}</button>
          <button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button>
        </div>
        <ErrorText error={save.error} />
      </form>
    </section>
  );
}

type Tab = "builder" | "blueprint" | "variants" | "print";

function ExamView({ id, onBack, onOpen }: { id: string; onBack: () => void; onOpen: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const fmt = useDateFormat();
  const exam = useQuery({ queryKey: ["exam", id], queryFn: async () => unwrap(await api.GET("/api/v1/exams/{id}", { params: { path: { id } } })) as Exam });
  const [tab, setTab] = useState<Tab>("builder");
  const [editing, setEditing] = useState(false);
  const [note, setNote] = useState("");
  const refresh = (e: Exam) => { qc.setQueryData(["exam", id], e); void qc.invalidateQueries({ queryKey: ["exams"] }); void qc.invalidateQueries({ queryKey: ["variants", id] }); };
  const review = useMutation({
    mutationFn: async (action: "SUBMIT" | "APPROVE" | "RETURN" | "ARCHIVE") =>
      unwrap(await api.POST("/api/v1/exams/{id}/review", { params: { path: { id }, header: etag(exam.data?.version) }, body: { action, note: note || undefined } })) as Exam,
    onSuccess: (e) => { setNote(""); refresh(e); },
  });
  const copy = useMutation({
    mutationFn: async (asTemplate: boolean) => unwrap(await api.POST("/api/v1/exams/{id}/copy", { params: { path: { id } }, body: { asTemplate } })) as Exam,
    onSuccess: (e) => { void qc.invalidateQueries({ queryKey: ["exams"] }); onOpen(e.id); },
  });
  const e = exam.data;
  if (e && editing) return <ExamForm exam={e} onDone={() => setEditing(false)} onCancel={() => setEditing(false)} />;
  const tabs: Tab[] = ["builder", ...(e?.status === "DRAFT" && e.canEdit ? (["blueprint"] as Tab[]) : []), "variants", ...(e?.canPrint ? (["print"] as Tab[]) : [])];
  return (
    <>
      <div className="page-head"><button className="secondary" onClick={onBack}>{t("exams.back")}</button></div>
      <QueryState query={exam}>
        {e && (
          <>
            <section className="card">
              <h1>{localized(e.title, i18n.language)} <StatusBadge status={e.status} /></h1>
              <p className="muted">
                {t("exams.questionsN", { count: e.questionCount })} · {t("questions.marksN", { n: e.totalMarks })} · {t("exams.minutesN", { n: e.durationMin })} · {t("exams.variantsN", { n: e.variantCount })}
                {e.heldOn ? ` · ${fmt(e.heldOn)}` : ""}{e.authorName ? ` · ${localized(e.authorName, i18n.language)}` : ""}
              </p>
              {e.reviewNote && e.status === "DRAFT" && <p className="warn" role="note">{t("exams.returnedNote", { note: e.reviewNote })}</p>}
              <div className="actions">
                {e.status === "DRAFT" && e.canEdit && <button className="secondary" onClick={() => setEditing(true)}>{t("common.edit")}</button>}
                {e.status === "DRAFT" && e.canEdit && <button disabled={e.questionCount === 0 || review.isPending} onClick={() => review.mutate("SUBMIT")}>{t("exams.submit")}</button>}
                {e.status === "SUBMITTED" && e.canApprove && (
                  <>
                    <button disabled={review.isPending} onClick={() => review.mutate("APPROVE")}>{t("exams.approve")}</button>
                    <input aria-label={t("exams.returnNote")} placeholder={t("exams.returnNote")} value={note} onChange={(ev) => setNote(ev.target.value)} />
                    <button className="secondary" disabled={!note.trim() || review.isPending} onClick={() => review.mutate("RETURN")}>{t("exams.return")}</button>
                  </>
                )}
                {e.status === "APPROVED" && e.canApprove && <button className="secondary" onClick={() => review.mutate("ARCHIVE")}>{t("exams.archive")}</button>}
                {can("exams:exam:create") && <button className="secondary" onClick={() => copy.mutate(false)}>{t("exams.copy")}</button>}
                {can("exams:exam:create") && !e.isTemplate && <button className="secondary" onClick={() => copy.mutate(true)}>{t("exams.saveTemplate")}</button>}
              </div>
              <ErrorText error={review.error ?? copy.error} />
            </section>
            <div role="tablist" className="tabs">
              {tabs.map((k) => <button key={k} role="tab" aria-selected={tab === k} className={tab === k ? "tab active" : "tab"} onClick={() => setTab(k)}>{t(`exams.tabs.${k}`)}</button>)}
            </div>
            {tab === "builder" && <Builder exam={e} onSaved={refresh} />}
            {tab === "blueprint" && <Blueprint exam={e} onSaved={(x) => { refresh(x); setTab("builder"); }} />}
            {tab === "variants" && <Variants exam={e} />}
            {tab === "print" && e.canPrint && <PrintPanel exam={e} />}
          </>
        )}
      </QueryState>
    </>
  );
}

type SectionDraft = { title: { ar: string; en?: string }; questions: { questionId: string; questionVersionId?: string; marks: number; preview: string; type: QuestionType; outdated: boolean }[] };

function sectionsOf(e: Exam): SectionDraft[] {
  return (e.sections ?? []).map((s) => ({
    title: { ar: s.title.ar, en: s.title.en ?? undefined },
    questions: s.questions.map((q: ExamQuestion) => ({
      questionId: q.questionId, questionVersionId: q.questionVersionId, marks: q.marks, preview: inlineText(q.stem as RichDoc).slice(0, 120), type: q.type,
      outdated: q.latestVersionNumber > q.versionNumber,
    })),
  }));
}

function Builder({ exam, onSaved }: { exam: Exam; onSaved: (e: Exam) => void }) {
  const { t } = useTranslation();
  const editable = exam.status === "DRAFT" && exam.canEdit;
  const [sections, setSections] = useState<SectionDraft[]>(() => sectionsOf(exam));
  const [dirty, setDirty] = useState(false);
  const [picking, setPicking] = useState<number | null>(null);
  useEffect(() => { setSections(sectionsOf(exam)); setDirty(false); }, [exam]);
  const update = (next: SectionDraft[]) => { setSections(next); setDirty(true); };
  const save = useMutation({
    mutationFn: async () =>
      unwrap(await api.PUT("/api/v1/exams/{id}/structure", {
        params: { path: { id: exam.id }, header: etag(exam.version) },
        body: { sections: sections.map((s) => ({ title: s.title, questions: s.questions.map((q) => ({ questionId: q.questionId, questionVersionId: q.outdated ? q.questionVersionId : undefined, marks: q.marks })) })) },
      })) as Exam,
    onSuccess: onSaved,
  });
  const total = sections.reduce((a, s) => a + s.questions.reduce((b, q) => b + (Number(q.marks) || 0), 0), 0);
  const used = new Set(sections.flatMap((s) => s.questions.map((q) => q.questionId)));
  if (!editable) return <Paper exam={exam} />;
  const move = (si: number, qi: number, by: number) => {
    const qs = [...sections[si]!.questions];
    const [x] = qs.splice(qi, 1);
    qs.splice(Math.max(0, Math.min(qs.length, qi + by)), 0, x!);
    update(sections.map((s, i) => (i === si ? { ...s, questions: qs } : s)));
  };
  return (
    <section className="card" aria-label={t("exams.tabs.builder")}>
      {sections.map((s, si) => (
        <fieldset key={si} className="exam-section">
          <legend>{t("exams.sectionN", { n: si + 1 })}</legend>
          <NameFields value={s.title} onChange={(title) => update(sections.map((x, i) => (i === si ? { ...x, title } : x)))} />
          <ol>
            {s.questions.map((q, qi) => (
              <li key={q.questionId} className="row">
                <span className="grow">{q.preview} <span className="muted small">({t(`questions.types.${q.type}`)})</span>{q.outdated && <span className="badge warn" title={t("exams.outdatedHint")}>{t("exams.outdated")}</span>}</span>
                <input aria-label={t("exams.marksOf", { n: qi + 1 })} className="narrow" inputMode="decimal" value={q.marks}
                  onChange={(ev) => update(sections.map((x, i) => (i === si ? { ...x, questions: x.questions.map((y, j) => (j === qi ? { ...y, marks: Number(ev.target.value) || 0 } : y)) } : x)))} />
                <button type="button" className="link" aria-label={t("exams.moveUp")} disabled={qi === 0} onClick={() => move(si, qi, -1)}>↑</button>
                <button type="button" className="link" aria-label={t("exams.moveDown")} disabled={qi === s.questions.length - 1} onClick={() => move(si, qi, 1)}>↓</button>
                <button type="button" className="link" onClick={() => update(sections.map((x, i) => (i === si ? { ...x, questions: x.questions.filter((_, j) => j !== qi) } : x)))}>{t("common.remove")}</button>
              </li>
            ))}
          </ol>
          <div className="actions">
            <button type="button" className="secondary" onClick={() => setPicking(si)}>{t("exams.addQuestions")}</button>
            <button type="button" className="link" onClick={() => update(sections.filter((_, i) => i !== si))}>{t("exams.removeSection")}</button>
          </div>
          {picking === si && (
            <BankPicker subjectId={exam.subjectId} exclude={used} onClose={() => setPicking(null)}
              onAdd={(qs) => update(sections.map((x, i) => (i === si ? { ...x, questions: [...x.questions, ...qs.map((q) => ({ questionId: q.id, marks: q.defaultMarks ?? 1, preview: inlineText(q.stem as RichDoc).slice(0, 120), type: q.type, outdated: false }))] } : x)))} />
          )}
        </fieldset>
      ))}
      <button type="button" className="secondary" onClick={() => update([...sections, { title: { ar: t("exams.newSectionTitle") }, questions: [] }])}>{t("exams.addSection")}</button>
      <p className="muted" role="status">{t("exams.totalN", { n: total })}</p>
      <div className="actions">
        <button disabled={!dirty || save.isPending} onClick={() => save.mutate()}>{t("exams.saveStructure")}</button>
      </div>
      <ErrorText error={save.error} />
    </section>
  );
}

function BankPicker({ subjectId, exclude, onAdd, onClose }: { subjectId: string; exclude: Set<string>; onAdd: (qs: Question[]) => void; onClose: () => void }) {
  const { t } = useTranslation();
  const [q, setQ] = useState("");
  const [type, setType] = useState<QuestionType | "">("");
  const [chosen, setChosen] = useState<Set<string>>(new Set());
  const list = useQuery({
    queryKey: ["questions", "picker", subjectId, q, type],
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/questions", { params: { query: { subjectId, q: q || undefined, type: type || undefined, status: "APPROVED", limit: 100 } } })) as { items: Question[] }).items,
  });
  const items = (list.data ?? []).filter((x) => !exclude.has(x.id));
  return (
    <div className="picker" role="dialog" aria-label={t("exams.addQuestions")}>
      <div className="row">
        <input type="search" aria-label={t("common.search")} placeholder={t("common.search")} value={q} onChange={(e) => setQ(e.target.value)} />
        <select aria-label={t("questions.type")} value={type} onChange={(e) => setType(e.target.value as QuestionType | "")}>
          <option value="">{t("common.all")}</option>
          {QUESTION_TYPES.map((x) => <option key={x} value={x}>{t(`questions.types.${x}`)}</option>)}
        </select>
      </div>
      <QueryState query={list}>
        {items.length === 0 ? <p className="muted">{t("exams.noApproved")}</p> : (
          <ul className="item-list">
            {items.map((x) => (
              <li key={x.id}>
                <label className="check">
                  <input type="checkbox" checked={chosen.has(x.id)} onChange={(e) => { const n = new Set(chosen); if (e.target.checked) n.add(x.id); else n.delete(x.id); setChosen(n); }} />
                  {inlineText(x.stem as RichDoc).slice(0, 120)} <span className="muted small">· {t(`questions.types.${x.type}`)} · {t("questions.difficultyN", { n: x.difficulty ?? 3 })}</span>
                </label>
              </li>
            ))}
          </ul>
        )}
      </QueryState>
      <div className="actions">
        <button disabled={chosen.size === 0} onClick={() => { onAdd(items.filter((x) => chosen.has(x.id))); onClose(); }}>{t("exams.addN", { count: chosen.size })}</button>
        <button className="secondary" onClick={onClose}>{t("common.cancel")}</button>
      </div>
    </div>
  );
}

/** The exam as written (author's order), with answers, for reviewers and frozen exams. */
function Paper({ exam }: { exam: Exam }) {
  const { t, i18n } = useTranslation();
  let n = 0;
  return (
    <section className="card paper" aria-label={t("exams.paper")}>
      {exam.instructions && <RichDocView doc={exam.instructions as RichDoc} />}
      {(exam.sections ?? []).map((s) => (
        <div key={s.id}>
          <h2>{localized(s.title, i18n.language)}</h2>
          {s.questions.map((q) => (
            <div key={q.id} className="paper-question">
              <strong>{++n}.</strong> <span className="muted small">({t("questions.marksN", { n: q.marks })})</span>
              <QuestionBody q={q} lang={exam.lang ?? "ar"} />
            </div>
          ))}
        </div>
      ))}
    </section>
  );
}

function Blueprint({ exam, onSaved }: { exam: Exam; onSaved: (e: Exam) => void }) {
  const { t, i18n } = useTranslation();
  const pools = usePools(exam.subjectId).data ?? [];
  const [rules, setRules] = useState<(BlueprintRule & { key: number })[]>([{ key: 0, type: "SINGLE_CHOICE", count: 10 }]);
  const [seed, setSeed] = useState("");
  const generate = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/exams/{id}/blueprint", {
        params: { path: { id: exam.id }, header: etag(exam.version) },
        body: { rules: rules.map(({ key: _key, ...r }) => r), seed: seed ? Number(seed) : undefined },
      })) as Exam,
    onSuccess: onSaved,
  });
  const set = (i: number, patch: Partial<BlueprintRule>) => setRules(rules.map((r, j) => (j === i ? { ...r, ...patch } : r)));
  return (
    <section className="card" aria-label={t("exams.tabs.blueprint")}>
      <p className="muted">{t("exams.blueprintHelp")}</p>
      <table className="table" aria-label={t("exams.rules")}>
        <thead><tr>{pools.length > 0 && <th>{t("pools.from")}</th>}<th>{t("questions.type")}</th><th>{t("questions.difficulty")}</th><th>{t("exams.count")}</th><th>{t("exams.marksEach")}</th><th /></tr></thead>
        <tbody>
          {rules.map((r, i) => (
            <tr key={r.key}>
              {pools.length > 0 && (
                <td>
                  <select aria-label={t("pools.from")} value={r.poolId ?? ""} onChange={(e) => set(i, { poolId: e.target.value || undefined })}>
                    <option value="">{t("pools.wholeBank")}</option>
                    {pools.map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)} ({p.approved ?? 0})</option>)}
                  </select>
                </td>
              )}
              <td>
                <select aria-label={t("questions.type")} value={r.type ?? ""} onChange={(e) => set(i, { type: (e.target.value || undefined) as QuestionType | undefined })}>
                  <option value="">{t("common.all")}</option>
                  {QUESTION_TYPES.map((x) => <option key={x} value={x}>{t(`questions.types.${x}`)}</option>)}
                </select>
              </td>
              <td>
                <select aria-label={t("questions.difficulty")} value={r.difficulty ?? ""} onChange={(e) => set(i, { difficulty: e.target.value ? Number(e.target.value) : undefined })}>
                  <option value="">{t("common.all")}</option>
                  {[1, 2, 3, 4, 5].map((d) => <option key={d} value={d}>{d}</option>)}
                </select>
              </td>
              <td><input aria-label={t("exams.count")} type="number" min={1} max={100} className="narrow" value={r.count} onChange={(e) => set(i, { count: Number(e.target.value) })} /></td>
              <td><input aria-label={t("exams.marksEach")} inputMode="decimal" className="narrow" value={r.marks ?? ""} onChange={(e) => set(i, { marks: e.target.value ? Number(e.target.value) : undefined })} /></td>
              <td>{rules.length > 1 && <button className="link" onClick={() => setRules(rules.filter((_, j) => j !== i))}>{t("common.remove")}</button>}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="row">
        <button className="secondary" onClick={() => setRules([...rules, { key: Date.now(), count: 5 }])}>{t("exams.addRule")}</button>
        <label className="field inline"><span>{t("exams.seed")}</span><input dir="ltr" inputMode="numeric" value={seed} onChange={(e) => setSeed(e.target.value.replace(/\D/g, ""))} /></label>
      </div>
      <p className="warn small">{t("exams.blueprintReplaces")}</p>
      <button disabled={generate.isPending || rules.some((r) => !r.count)} onClick={() => generate.mutate()}>{t("exams.generate")}</button>
      <ErrorText error={generate.error} />
    </section>
  );
}

function Variants({ exam }: { exam: Exam }) {
  const { t, i18n } = useTranslation();
  const variants = useQuery({
    queryKey: ["variants", exam.id, exam.version],
    queryFn: async () => unwrap(await api.GET("/api/v1/exams/{id}/variants", { params: { path: { id: exam.id } } })) as ExamVariant[],
  });
  const [label, setLabel] = useState("A");
  const byId = useMemo(() => new Map((exam.sections ?? []).flatMap((s) => s.questions).map((q) => [q.id, q])), [exam]);
  const v = (variants.data ?? []).find((x) => x.label === label) ?? variants.data?.[0];
  const lang = exam.lang ?? "ar";
  return (
    <section className="card" aria-label={t("exams.tabs.variants")}>
      <QueryState query={variants}>
        {v && (
          <>
            <p className="muted">{v.frozen ? t("exams.frozen") : t("exams.preview")}</p>
            <div role="tablist" className="tabs">
              {(variants.data ?? []).map((x) => (
                <button key={x.label} role="tab" aria-selected={x.label === v.label} className={x.label === v.label ? "tab active" : "tab"} onClick={() => setLabel(x.label)}>
                  {t("exams.variantL", { l: x.label })}
                </button>
              ))}
            </div>
            <div className="split">
              <ol className="paper" aria-label={t("exams.variantL", { l: v.label })}>
                {v.questions.map((vq) => {
                  const q = byId.get(vq.examQuestionId);
                  if (!q) return null;
                  const options = vq.options?.length ? vq.options.map((i) => q.options[i]!) : q.options;
                  return (
                    <li key={vq.examQuestionId} value={vq.number}>
                      <QuestionBody q={{ ...q, options }} lang={lang} showAnswer={false} />
                    </li>
                  );
                })}
              </ol>
              <table className="table key" aria-label={t("exams.answerKey")}>
                <thead><tr><th>#</th><th>{t("questions.answer")}</th><th>{t("questions.marks")}</th></tr></thead>
                <tbody>
                  {v.answerKey.map((k) => (
                    <tr key={k.number}>
                      <td>{k.number}</td>
                      <td>{keyLabel(k, lang, (b) => (b ? t("questions.true") : t("questions.false")))}</td>
                      <td>{k.marks}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        )}
      </QueryState>
      <p className="muted small">{t("exams.lettersNote", { letters: [0, 1, 2, 3].map((i) => optionLetter(i, lang)).join(" ") })} · {localized(exam.title, i18n.language)}</p>
    </section>
  );
}

type Doc = PrintRequest["document"];
const DOCS: Doc[] = ["EXAM", "ANSWER_KEY", "RUBRIC", "BUBBLE_SHEETS", "SEATING_PLAN", "HALL_LIST"];
const DOCX: Doc[] = ["EXAM", "ANSWER_KEY", "HALL_LIST"];
const NEEDS_CLASSES: Doc[] = ["BUBBLE_SHEETS", "SEATING_PLAN", "HALL_LIST"];
const NEEDS_ROOMS: Doc[] = ["SEATING_PLAN", "HALL_LIST"];

function PrintPanel({ exam }: { exam: Exam }) {
  const { t, i18n } = useTranslation();
  const ctx = useTeachingContext();
  const labels = "ABCDEF".slice(0, exam.variantCount).split("");
  const [doc, setDoc] = useState<Doc>("EXAM");
  const [format, setFormat] = useState<"PDF" | "DOCX">("PDF");
  const [variants, setVariants] = useState<string[]>([]);
  const [classIds, setClassIds] = useState<string[]>([]);
  const [roomIds, setRoomIds] = useState<string[]>([]);
  const [mixClasses, setMix] = useState(true);
  const [blankSheets, setBlank] = useState(0);
  const [jobId, setJobId] = useState<string | null>(null);
  const job = useJob(jobId);
  const rooms = useQuery({
    queryKey: ["rooms", ctx.branchId],
    enabled: NEEDS_ROOMS.includes(doc) && !!ctx.branchId,
    queryFn: async () => unwrap(await api.GET("/api/v1/rooms", { params: { query: { branchId: ctx.branchId! } } })) as { id: string; name: { ar: string; en?: string }; capacity?: number | null }[],
  });
  const classes = (ctx.classes.data ?? []).filter((c) => c.gradeNodeId === exam.gradeNodeId);
  const request = (): PrintRequest => ({
    document: doc, format: DOCX.includes(doc) ? format : "PDF", variants,
    classIds: NEEDS_CLASSES.includes(doc) ? classIds : [], roomIds: NEEDS_ROOMS.includes(doc) ? roomIds : [], mixClasses, blankSheets: doc === "BUBBLE_SHEETS" ? blankSheets : 0,
  });
  const start = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/exams/{id}/print", { params: { path: { id: exam.id } }, body: request() })) as Job,
    onSuccess: (j) => setJobId(j.id!),
  });
  const seating = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/exams/{id}/seating", { params: { path: { id: exam.id } }, body: request() })) as SeatingPlan,
  });
  const download = useMutation({ mutationFn: async (fileId: string) => downloadJobResult(fileId) });
  const done = job.data && isFinished(job.data) ? job.data : undefined;
  useEffect(() => {
    if (done?.status === "SUCCEEDED" && done.resultFileId) download.mutate(done.resultFileId);
    // Download once per finished job.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [done?.id, done?.status]);
  const toggle = (list: string[], set: (v: string[]) => void, id: string, on: boolean) => set(on ? [...list, id] : list.filter((x) => x !== id));
  const missing = (NEEDS_CLASSES.includes(doc) && classIds.length === 0 && !(doc === "BUBBLE_SHEETS" && blankSheets > 0)) || (NEEDS_ROOMS.includes(doc) && roomIds.length === 0);
  return (
    <section className="card" aria-label={t("exams.tabs.print")}>
      {exam.status !== "APPROVED" && <p className="warn" role="note">{t("exams.draftWatermark")}</p>}
      <div className="row">
        <label className="field">
          <span>{t("exams.document")}</span>
          <select value={doc} onChange={(e) => { setDoc(e.target.value as Doc); setJobId(null); }}>
            {DOCS.map((d) => <option key={d} value={d}>{t(`exams.docs.${d}`)}</option>)}
          </select>
        </label>
        {DOCX.includes(doc) && (
          <label className="field">
            <span>{t("exams.format")}</span>
            <select value={format} onChange={(e) => setFormat(e.target.value as "PDF" | "DOCX")}>
              <option value="PDF">PDF</option>
              <option value="DOCX">Word</option>
            </select>
          </label>
        )}
      </div>
      {labels.length > 1 && doc !== "SEATING_PLAN" && doc !== "HALL_LIST" && (
        <fieldset aria-label={t("exams.variants")}>
          <legend>{t("exams.variants")} <span className="muted small">({t("exams.allWhenNone")})</span></legend>
          {labels.map((l) => (
            <label key={l} className="check"><input type="checkbox" checked={variants.includes(l)} onChange={(e) => toggle(variants, setVariants, l, e.target.checked)} />{t("exams.variantL", { l })}</label>
          ))}
        </fieldset>
      )}
      {NEEDS_CLASSES.includes(doc) && (
        <fieldset aria-label={t("library.classes")}>
          <legend>{t("library.classes")}</legend>
          {classes.map((c) => (
            <label key={c.id} className="check"><input type="checkbox" checked={classIds.includes(c.id!)} onChange={(e) => toggle(classIds, setClassIds, c.id!, e.target.checked)} />{localized(c.name, i18n.language)}</label>
          ))}
        </fieldset>
      )}
      {NEEDS_ROOMS.includes(doc) && (
        <fieldset aria-label={t("exams.rooms")}>
          <legend>{t("exams.rooms")}</legend>
          <QueryState query={rooms}>
            {(rooms.data ?? []).map((r) => (
              <label key={r.id} className="check">
                <input type="checkbox" checked={roomIds.includes(r.id)} onChange={(e) => toggle(roomIds, setRoomIds, r.id, e.target.checked)} />
                {localized(r.name, i18n.language)} {r.capacity ? <span className="muted small">({t("exams.seatsN", { n: r.capacity })})</span> : null}
              </label>
            ))}
          </QueryState>
          <label className="check"><input type="checkbox" checked={mixClasses} onChange={(e) => setMix(e.target.checked)} />{t("exams.mixClasses")}</label>
        </fieldset>
      )}
      {doc === "BUBBLE_SHEETS" && (
        <label className="field inline">
          <span>{t("exams.blankSheets")}</span>
          <input type="number" min={0} max={500} className="narrow" value={blankSheets} onChange={(e) => setBlank(Number(e.target.value))} />
        </label>
      )}
      <div className="actions">
        <button disabled={missing || start.isPending || (!!jobId && !done)} onClick={() => { setJobId(null); start.mutate(); }}>{t("exams.print")}</button>
        {NEEDS_ROOMS.includes(doc) && <button className="secondary" disabled={missing || seating.isPending} onClick={() => seating.mutate()}>{t("exams.previewSeating")}</button>}
      </div>
      <ErrorText error={start.error ?? seating.error ?? download.error} />
      {jobId && (
        <div role="status">
          {!done && <p className="muted">{t("exams.rendering", { p: job.data?.progress ?? 0 })}</p>}
          {done?.status === "SUCCEEDED" && (
            <p className="ok">{t("exams.printed")} <button className="link" onClick={() => download.mutate(done.resultFileId!)}>{t("exams.downloadAgain")}</button></p>
          )}
          {done && done.status !== "SUCCEEDED" && <p className="error">{t(`errors.${(done.error as { code?: string } | null)?.code ?? "unknown"}`, { defaultValue: t("errors.unknown") })}</p>}
        </div>
      )}
      {seating.data && (
        <div aria-label={t("exams.docs.SEATING_PLAN")}>
          {seating.data.rooms.map((r) => (
            <table key={r.roomId} className="table" aria-label={localized(r.roomName, i18n.language)}>
              <caption>{localized(r.roomName, i18n.language)} — {t("exams.seatedOf", { n: r.seats.length, cap: r.capacity })}</caption>
              <thead><tr><th>{t("exams.seat")}</th><th>{t("exams.student")}</th><th>{t("exams.klass")}</th><th>{t("exams.variant")}</th></tr></thead>
              <tbody>
                {r.seats.map((s) => (
                  <tr key={s.studentId}><td>{s.seatNo}</td><td>{localized(s.studentName, i18n.language)}</td><td>{s.className ? localized(s.className, i18n.language) : ""}</td><td>{s.variant}</td></tr>
                ))}
              </tbody>
            </table>
          ))}
        </div>
      )}
    </section>
  );
}
