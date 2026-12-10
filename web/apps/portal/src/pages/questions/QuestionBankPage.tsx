import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, uploadFile } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useSubjects } from "../../lib/academic";
import { useTeachingContext } from "../../lib/teaching";
import { emptyDoc, isEmptyDoc, RichDocView, type RichDoc } from "../../lib/richdoc";
import {
  docOf, etag, inlineText, isChoice, optionLetter, QUESTION_TYPES,
  type Question, type QuestionType, type QuestionWrite, type WordImportReport,
} from "../../lib/exams";
import { useSearchParams } from "react-router";
import { AiDrafts } from "./AiDrafts";
import { Pools } from "./Pools";
import { RichEditor } from "../../components/RichEditor";
import { ErrorText, QueryState } from "../../components/ui";

type Status = "DRAFT" | "APPROVED" | "RETIRED";

/** M11 question bank: browse and filter, write questions of every type with equations, review, import from Word. */
export function QuestionBankPage() {
  const { t, i18n } = useTranslation();
  const { can, me } = useAuth();
  const subjects = useSubjects();
  const [filters, setFilters] = useState({ subjectId: "", type: "", status: "", difficulty: "", q: "", mine: false });
  const [open, setOpen] = useState<string | "new" | "import" | "ai" | "pools" | null>(useSearchParams()[0].get("id"));
  const list = useQuery({
    queryKey: ["questions", filters],
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/questions", {
        params: {
          query: {
            subjectId: filters.subjectId || undefined, type: (filters.type || undefined) as QuestionType | undefined,
            status: (filters.status || undefined) as Status | undefined, difficulty: filters.difficulty ? Number(filters.difficulty) : undefined,
            q: filters.q || undefined, mine: filters.mine || undefined, limit: 100,
          },
        },
      })) as { items: Question[] }).items,
  });
  const subjectName = new Map((subjects.data ?? []).map((s) => [s.id, localized(s.name, i18n.language)]));

  if (open === "new") return <QuestionEditor onDone={(id) => setOpen(id)} onCancel={() => setOpen(null)} />;
  if (open === "import") return <WordImport onBack={() => setOpen(null)} />;
  if (open === "pools") return <Pools onBack={() => setOpen(null)} />;
  if (open === "ai") return <AiDrafts onBack={() => setOpen(null)} />;
  if (open) return <QuestionView id={open} onBack={() => setOpen(null)} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("questions.title")}</h1>
        <div className="actions">
          {can("questions:question:create") && <button onClick={() => setOpen("new")}>{t("questions.new")}</button>}
          <button className="secondary" onClick={() => setOpen("pools")}>{t("pools.title")}</button>
          {can("questions:question:import") && <button className="secondary" onClick={() => setOpen("import")}>{t("questions.importWord")}</button>}
          {me?.features?.ai && can("questions:question:ai-generate") && <button className="secondary" onClick={() => setOpen("ai")}>{t("ai.title")}</button>}
        </div>
      </div>
      <section className="card">
        <div className="row">
          <label className="field">
            <span>{t("common.search")}</span>
            <input type="search" value={filters.q} onChange={(e) => setFilters({ ...filters, q: e.target.value })} />
          </label>
          <label className="field">
            <span>{t("teaching.subject")}</span>
            <select value={filters.subjectId} onChange={(e) => setFilters({ ...filters, subjectId: e.target.value })}>
              <option value="">{t("common.all")}</option>
              {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("questions.type")}</span>
            <select value={filters.type} onChange={(e) => setFilters({ ...filters, type: e.target.value })}>
              <option value="">{t("common.all")}</option>
              {QUESTION_TYPES.map((qt) => <option key={qt} value={qt}>{t(`questions.types.${qt}`)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("questions.status")}</span>
            <select value={filters.status} onChange={(e) => setFilters({ ...filters, status: e.target.value })}>
              <option value="">{t("common.all")}</option>
              {(["DRAFT", "APPROVED", "RETIRED"] as const).map((s) => <option key={s} value={s}>{t(`questions.statuses.${s}`)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("questions.difficulty")}</span>
            <select value={filters.difficulty} onChange={(e) => setFilters({ ...filters, difficulty: e.target.value })}>
              <option value="">{t("common.all")}</option>
              {[1, 2, 3, 4, 5].map((d) => <option key={d} value={d}>{d}</option>)}
            </select>
          </label>
          <label className="check">
            <input type="checkbox" checked={filters.mine} onChange={(e) => setFilters({ ...filters, mine: e.target.checked })} />
            {t("questions.mine")}
          </label>
        </div>
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("questions.empty")}</p> : (
            <ul className="item-list" aria-label={t("questions.title")}>
              {(list.data ?? []).map((q) => (
                <li key={q.id}>
                  <button className="link" onClick={() => setOpen(q.id)}>{inlineText(q.stem as RichDoc).slice(0, 140) || t("questions.untitled")}</button>
                  <span className="muted small"> · {subjectName.get(q.subjectId) ?? ""} · {t(`questions.types.${q.type}`)} · {t("questions.difficultyN", { n: q.difficulty ?? 3 })} · {t("questions.marksN", { n: q.defaultMarks ?? 1 })}</span>
                  <span className={q.status === "APPROVED" ? "badge ok" : q.status === "RETIRED" ? "badge warn" : "badge"}>{t(`questions.statuses.${q.status}`)}</span>
                </li>
              ))}
            </ul>
          )}
        </QueryState>
      </section>
    </>
  );
}

function QuestionView({ id, onBack }: { id: string; onBack: () => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const [editing, setEditing] = useState(false);
  const [showHistory, setShowHistory] = useState(false);
  const q = useQuery({ queryKey: ["question", id], queryFn: async () => unwrap(await api.GET("/api/v1/questions/{id}", { params: { path: { id } } })) as Question });
  const history = useQuery({
    queryKey: ["question-versions", id],
    enabled: showHistory,
    queryFn: async () => unwrap(await api.GET("/api/v1/questions/{id}/versions", { params: { path: { id } } })) as Question[],
  });
  const review = useMutation({
    mutationFn: async (action: "APPROVE" | "RETIRE" | "REINSTATE") =>
      unwrap(await api.POST("/api/v1/questions/{id}/review", { params: { path: { id }, header: etag(q.data?.version) }, body: { action } })) as Question,
    onSuccess: (saved) => { qc.setQueryData(["question", id], saved); void qc.invalidateQueries({ queryKey: ["questions"] }); },
  });
  const remove = useMutation({
    mutationFn: async () => { const r = await api.DELETE("/api/v1/questions/{id}", { params: { path: { id } } }); if (!r.response.ok) unwrap(r); },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ["questions"] }); onBack(); },
  });
  const data = q.data;
  return (
    <>
      <div className="page-head"><button className="secondary" onClick={onBack}>{t("questions.back")}</button></div>
      <QueryState query={q}>
        {data && (editing ? (
          <QuestionEditor question={data} onDone={() => { setEditing(false); void qc.invalidateQueries({ queryKey: ["question", id] }); void qc.invalidateQueries({ queryKey: ["questions"] }); }} onCancel={() => setEditing(false)} />
        ) : (
          <article className="card">
            <p className="muted small">
              {t(`questions.types.${data.type}`)} · {t("questions.difficultyN", { n: data.difficulty ?? 3 })} · {t("questions.marksN", { n: data.defaultMarks ?? 1 })} · {t("questions.versionN", { n: data.versionNumber })}
              {data.authorName ? ` · ${localized(data.authorName, i18n.language)}` : ""}
            </p>
            <span className={data.status === "APPROVED" ? "badge ok" : "badge"}>{t(`questions.statuses.${data.status}`)}</span>
            <QuestionBody q={data} lang={data.lang ?? "ar"} />
            <div className="actions">
              {data.canEdit && can("questions:question:update") && <button onClick={() => setEditing(true)}>{t("common.edit")}</button>}
              {data.status === "DRAFT" && can("questions:question:approve") && <button onClick={() => review.mutate("APPROVE")}>{t("questions.approve")}</button>}
              {data.status !== "RETIRED" && (data.canEdit || can("questions:question:approve")) && <button className="secondary" onClick={() => review.mutate("RETIRE")}>{t("questions.retire")}</button>}
              {data.status === "RETIRED" && can("questions:question:approve") && <button className="secondary" onClick={() => review.mutate("REINSTATE")}>{t("questions.reinstate")}</button>}
              {data.canEdit && can("questions:question:delete") && <button className="danger" onClick={() => remove.mutate()}>{t("common.delete")}</button>}
              <button className="secondary" onClick={() => setShowHistory((v) => !v)}>{t("questions.history")}</button>
            </div>
            <ErrorText error={review.error ?? remove.error} />
            {showHistory && (
              <QueryState query={history}>
                <ol aria-label={t("questions.history")}>
                  {(history.data ?? []).map((v) => (
                    <li key={v.versionId}>{t("questions.versionN", { n: v.versionNumber })} — {inlineText(v.stem as RichDoc).slice(0, 100)}</li>
                  ))}
                </ol>
              </QueryState>
            )}
          </article>
        ))}
      </QueryState>
    </>
  );
}

/** A question as students see it on paper, with its correct answer marked (staff view). */
type Shown = {
  type: QuestionType;
  stem: unknown;
  options?: { body: unknown; correct?: boolean }[];
  answerSpec?: Record<string, unknown> | null;
  rubric?: { criteria?: { title: string; marks: number }[] } | null;
};

export function QuestionBody({ q, lang, showAnswer = true }: { q: Shown; lang: string; showAnswer?: boolean }) {
  const { t } = useTranslation();
  const spec = (q.answerSpec ?? {}) as Record<string, unknown>;
  return (
    <div className="question-body" dir={lang === "ar" ? "rtl" : "ltr"}>
      <RichDocView doc={q.stem as RichDoc} />
      {isChoice(q.type) && (
        <ol className="options" aria-label={t("questions.options")}>
          {(q.options ?? []).map((o, i) => (
            <li key={i} className={showAnswer && o.correct ? "correct" : undefined}>
              <span className="opt-letter">{optionLetter(i, lang)})</span> <RichDocView doc={o.body as RichDoc} />
              {showAnswer && o.correct && <span className="badge ok">{t("questions.correct")}</span>}
            </li>
          ))}
        </ol>
      )}
      {showAnswer && !isChoice(q.type) && q.type !== "ESSAY" && (
        <p className="muted"><strong>{t("questions.answer")}:</strong> {answerSummary(q.type, spec, t)}</p>
      )}
      {showAnswer && q.rubric && (
        <ul aria-label={t("questions.rubric")}>
          {(q.rubric.criteria ?? []).map((c, i) => <li key={i}>{c.title} — {c.marks}</li>)}
        </ul>
      )}
    </div>
  );
}

function answerSummary(type: QuestionType, spec: Record<string, unknown>, t: (k: string) => string): string {
  switch (type) {
    case "TRUE_FALSE": return spec.value ? t("questions.true") : t("questions.false");
    case "NUMERIC": return `${String(spec.value ?? "")}${spec.tolerance ? ` ± ${String(spec.tolerance)}` : ""}${spec.unit ? ` ${String(spec.unit)}` : ""}`;
    case "FILL_BLANK": return ((spec.blanks as string[][] | undefined) ?? []).map((b) => b.join(" / ")).join(" | ");
    case "SHORT_ANSWER": return ((spec.accepted as string[] | undefined) ?? []).join(" / ");
    case "MATCHING": return ((spec.pairs as { left: string; right: string }[] | undefined) ?? []).map((p) => `${p.left} = ${p.right}`).join(" | ");
    case "ORDERING": return ((spec.items as string[] | undefined) ?? []).join(" ← ");
    default: return "";
  }
}

type OptionRow = { text: string; correct: boolean; fixed: boolean };
type Draft = {
  subjectId: string; type: QuestionType; difficulty: number; marks: string; lang: "ar" | "en"; tags: string; stem: RichDoc;
  options: OptionRow[]; tf: boolean; numeric: { value: string; tolerance: string; unit: string };
  lines: string; pairs: { left: string; right: string }[]; rubric: { title: string; marks: string }[];
};

function initialDraft(q: Question | undefined, subjectId: string): Draft {
  const spec = (q?.answerSpec ?? {}) as Record<string, unknown>;
  const type = q?.type ?? "SINGLE_CHOICE";
  const lines = type === "FILL_BLANK" ? ((spec.blanks as string[][] | undefined) ?? []).map((b) => b.join(" / ")).join("\n")
    : type === "SHORT_ANSWER" ? ((spec.accepted as string[] | undefined) ?? []).join("\n")
    : type === "ORDERING" ? ((spec.items as string[] | undefined) ?? []).join("\n") : "";
  return {
    subjectId: q?.subjectId ?? subjectId, type, difficulty: q?.difficulty ?? 3, marks: String(q?.defaultMarks ?? 1), lang: (q?.lang as "ar" | "en") ?? "ar",
    tags: (q?.tags ?? []).join("، "), stem: (q?.stem as RichDoc | undefined) ?? emptyDoc(),
    options: q?.options?.length ? q.options.map((o) => ({ text: inlineText(o.body as RichDoc), correct: !!o.correct, fixed: !!o.fixed }))
      : [0, 1, 2, 3].map((i) => ({ text: "", correct: i === 0, fixed: false })),
    tf: spec.value === true,
    numeric: { value: spec.value !== undefined && type === "NUMERIC" ? String(spec.value) : "", tolerance: spec.tolerance ? String(spec.tolerance) : "", unit: (spec.unit as string) ?? "" },
    lines,
    pairs: ((spec.pairs as { left: string; right: string }[] | undefined) ?? [{ left: "", right: "" }, { left: "", right: "" }]).map((p) => ({ ...p })),
    rubric: ((q?.rubric as { criteria?: { title: string; marks: number }[] } | undefined)?.criteria ?? []).map((c) => ({ title: c.title, marks: String(c.marks) })),
  };
}

/** Builds the request; numbers accept Arabic digits and the Arabic decimal comma. */
export function toWrite(d: Draft): QuestionWrite {
  const num = (s: string) => Number(s.replace(/[٠-٩]/g, (c) => String(c.charCodeAt(0) - 0x660)).replace("٫", ".").replace(",", "."));
  const lines = d.lines.split("\n").map((l) => l.trim()).filter(Boolean);
  const answerSpec: Record<string, unknown> | undefined =
    d.type === "TRUE_FALSE" ? { value: d.tf }
    : d.type === "NUMERIC" ? { value: num(d.numeric.value), ...(d.numeric.tolerance ? { tolerance: num(d.numeric.tolerance) } : {}), ...(d.numeric.unit ? { unit: d.numeric.unit } : {}) }
    : d.type === "FILL_BLANK" ? { blanks: lines.map((l) => l.split("/").map((a) => a.trim()).filter(Boolean)) }
    : d.type === "SHORT_ANSWER" ? { accepted: lines }
    : d.type === "ORDERING" ? { items: lines }
    : d.type === "MATCHING" ? { pairs: d.pairs.filter((p) => p.left.trim() || p.right.trim()).map((p) => ({ left: p.left.trim(), right: p.right.trim() })) }
    : undefined;
  return {
    subjectId: d.subjectId, type: d.type, difficulty: d.difficulty, defaultMarks: num(d.marks), lang: d.lang,
    tags: d.tags.split(/[,،]/).map((s) => s.trim()).filter(Boolean), stem: d.stem,
    options: isChoice(d.type) ? d.options.filter((o) => o.text.trim()).map((o) => ({ body: docOf(o.text), correct: o.correct, fixed: o.fixed })) : [],
    answerSpec,
    rubric: d.type === "ESSAY" && d.rubric.length ? { criteria: d.rubric.filter((c) => c.title.trim()).map((c) => ({ title: c.title.trim(), marks: num(c.marks) })) } : undefined,
  };
}

function QuestionEditor({ question, onDone, onCancel }: { question?: Question; onDone: (id: string) => void; onCancel: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const subjects = useSubjects();
  const ctx = useTeachingContext();
  const mySubjects = new Set((ctx.assignments.data ?? []).map((a) => a.subjectId));
  const choices = (subjects.data ?? []).filter((s) => mySubjects.size === 0 || mySubjects.has(s.id!));
  const [d, setD] = useState<Draft>(() => initialDraft(question, ""));
  const subjectId = d.subjectId || choices[0]?.id || "";
  const set = (patch: Partial<Draft>) => setD((cur) => ({ ...cur, ...patch }));
  const save = useMutation({
    mutationFn: async () => {
      const body = toWrite({ ...d, subjectId });
      return question
        ? (unwrap(await api.PUT("/api/v1/questions/{id}", { params: { path: { id: question.id }, header: etag(question.version) }, body })) as Question)
        : (unwrap(await api.POST("/api/v1/questions", { body })) as Question);
    },
    onSuccess: (saved) => { void qc.invalidateQueries({ queryKey: ["questions"] }); onDone(saved.id); },
  });
  const setOption = (i: number, patch: Partial<OptionRow>) =>
    set({ options: d.options.map((o, j) => (j === i ? { ...o, ...patch } : d.type === "SINGLE_CHOICE" && patch.correct ? { ...o, correct: false } : o)) });
  const rubricSum = d.rubric.reduce((a, c) => a + (Number(c.marks) || 0), 0);
  return (
    <section className="card">
      <h1>{question ? t("questions.editTitle") : t("questions.new")}</h1>
      {question?.status === "APPROVED" && <p className="muted" role="note">{t("questions.newVersionNote")}</p>}
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        <div className="row">
          <label className="field">
            <span>{t("teaching.subject")}</span>
            <select value={subjectId} onChange={(e) => set({ subjectId: e.target.value })}>
              {choices.map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("questions.type")}</span>
            <select value={d.type} onChange={(e) => set({ type: e.target.value as QuestionType })}>
              {QUESTION_TYPES.map((qt) => <option key={qt} value={qt}>{t(`questions.types.${qt}`)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("questions.difficulty")}</span>
            <select value={d.difficulty} onChange={(e) => set({ difficulty: Number(e.target.value) })}>
              {[1, 2, 3, 4, 5].map((n) => <option key={n} value={n}>{t(`questions.levels.${n}`)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("questions.marks")}</span>
            <input inputMode="decimal" required value={d.marks} onChange={(e) => set({ marks: e.target.value })} />
          </label>
          <label className="field">
            <span>{t("questions.lang")}</span>
            <select value={d.lang} onChange={(e) => set({ lang: e.target.value as "ar" | "en" })}>
              <option value="ar">العربية</option>
              <option value="en">English</option>
            </select>
          </label>
        </div>
        <RichEditor label={t("questions.stem")} value={d.stem} onChange={(stem) => setD((cur) => ({ ...cur, stem }))} />
        <p className="muted small">{t("questions.mathHint")}</p>

        {isChoice(d.type) && (
          <fieldset>
            <legend>{t("questions.options")}</legend>
            {d.options.map((o, i) => (
              <div className="row" key={i}>
                <span className="opt-letter">{optionLetter(i, d.lang)})</span>
                <input aria-label={t("questions.optionN", { n: i + 1 })} value={o.text} onChange={(e) => setOption(i, { text: e.target.value })} />
                <label className="check">
                  <input type={d.type === "SINGLE_CHOICE" ? "radio" : "checkbox"} name="correct" checked={o.correct} onChange={(e) => setOption(i, { correct: e.target.checked })} />
                  {t("questions.correct")}
                </label>
                <label className="check" title={t("questions.fixedHint")}>
                  <input type="checkbox" checked={o.fixed} onChange={(e) => setOption(i, { fixed: e.target.checked })} />
                  {t("questions.fixed")}
                </label>
                {d.options.length > 2 && <button type="button" className="link" onClick={() => set({ options: d.options.filter((_, j) => j !== i) })}>{t("common.remove")}</button>}
              </div>
            ))}
            {d.options.length < 6 && <button type="button" className="secondary" onClick={() => set({ options: [...d.options, { text: "", correct: false, fixed: false }] })}>{t("questions.addOption")}</button>}
          </fieldset>
        )}
        {d.type === "TRUE_FALSE" && (
          <fieldset>
            <legend>{t("questions.answer")}</legend>
            <label className="check"><input type="radio" name="tf" checked={d.tf} onChange={() => set({ tf: true })} />{t("questions.true")}</label>
            <label className="check"><input type="radio" name="tf" checked={!d.tf} onChange={() => set({ tf: false })} />{t("questions.false")}</label>
          </fieldset>
        )}
        {d.type === "NUMERIC" && (
          <div className="row">
            <label className="field"><span>{t("questions.value")}</span><input dir="ltr" inputMode="decimal" required value={d.numeric.value} onChange={(e) => set({ numeric: { ...d.numeric, value: e.target.value } })} /></label>
            <label className="field"><span>{t("questions.tolerance")}</span><input dir="ltr" inputMode="decimal" value={d.numeric.tolerance} onChange={(e) => set({ numeric: { ...d.numeric, tolerance: e.target.value } })} /></label>
            <label className="field"><span>{t("questions.unit")}</span><input value={d.numeric.unit} onChange={(e) => set({ numeric: { ...d.numeric, unit: e.target.value } })} /></label>
          </div>
        )}
        {(d.type === "FILL_BLANK" || d.type === "SHORT_ANSWER" || d.type === "ORDERING") && (
          <label className="field">
            <span>{t(`questions.linesLabel.${d.type}`)}</span>
            <textarea rows={4} value={d.lines} onChange={(e) => set({ lines: e.target.value })} />
          </label>
        )}
        {d.type === "MATCHING" && (
          <fieldset>
            <legend>{t("questions.pairs")}</legend>
            {d.pairs.map((p, i) => (
              <div className="row" key={i}>
                <input aria-label={t("questions.leftN", { n: i + 1 })} value={p.left} onChange={(e) => set({ pairs: d.pairs.map((x, j) => (j === i ? { ...x, left: e.target.value } : x)) })} />
                <span>=</span>
                <input aria-label={t("questions.rightN", { n: i + 1 })} value={p.right} onChange={(e) => set({ pairs: d.pairs.map((x, j) => (j === i ? { ...x, right: e.target.value } : x)) })} />
              </div>
            ))}
            {d.pairs.length < 10 && <button type="button" className="secondary" onClick={() => set({ pairs: [...d.pairs, { left: "", right: "" }] })}>{t("questions.addPair")}</button>}
          </fieldset>
        )}
        {d.type === "ESSAY" && (
          <fieldset>
            <legend>{t("questions.rubric")}</legend>
            {d.rubric.map((c, i) => (
              <div className="row" key={i}>
                <input aria-label={t("questions.criterionN", { n: i + 1 })} value={c.title} onChange={(e) => set({ rubric: d.rubric.map((x, j) => (j === i ? { ...x, title: e.target.value } : x)) })} />
                <input aria-label={t("questions.criterionMarksN", { n: i + 1 })} inputMode="decimal" className="narrow" value={c.marks} onChange={(e) => set({ rubric: d.rubric.map((x, j) => (j === i ? { ...x, marks: e.target.value } : x)) })} />
                <button type="button" className="link" onClick={() => set({ rubric: d.rubric.filter((_, j) => j !== i) })}>{t("common.remove")}</button>
              </div>
            ))}
            <button type="button" className="secondary" onClick={() => set({ rubric: [...d.rubric, { title: "", marks: "1" }] })}>{t("questions.addCriterion")}</button>
            {d.rubric.length > 0 && rubricSum !== Number(d.marks) && <p className="warn small">{t("questions.rubricSum", { sum: rubricSum, marks: d.marks })}</p>}
          </fieldset>
        )}
        <label className="field">
          <span>{t("questions.tags")}</span>
          <input value={d.tags} onChange={(e) => set({ tags: e.target.value })} />
        </label>
        <div className="actions">
          <button type="submit" disabled={save.isPending || isEmptyDoc(d.stem)}>{t("common.save")}</button>
          <button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button>
        </div>
        <ErrorText error={save.error} />
      </form>
    </section>
  );
}

function WordImport({ onBack }: { onBack: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const subjects = useSubjects();
  const [subjectId, setSubjectId] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [fileId, setFileId] = useState<string | null>(null);
  const [report, setReport] = useState<WordImportReport | null>(null);
  const subject = subjectId || subjects.data?.[0]?.id || "";
  const template = useMutation({
    mutationFn: async () => {
      const { blob, fileName } = await fetchBlob("/api/v1/questions/import/word-template");
      saveBlob(blob, fileName ?? "taallam-questions-template.docx");
    },
  });
  const run = useMutation({
    mutationFn: async (commit: boolean) => {
      const id = fileId ?? (await uploadFile(file!, "IMPORT"));
      setFileId(id);
      return unwrap(await api.POST("/api/v1/questions/import/word", { body: { fileId: id, subjectId: subject, commit } })) as WordImportReport;
    },
    onSuccess: (r) => { setReport(r); if (r.committed) void qc.invalidateQueries({ queryKey: ["questions"] }); },
  });
  return (
    <section className="card">
      <div className="page-head">
        <h1>{t("questions.importWord")}</h1>
        <button className="secondary" onClick={onBack}>{t("questions.back")}</button>
      </div>
      <p>{t("questions.importHelp")}</p>
      <button className="secondary" onClick={() => template.mutate()}>{t("questions.downloadTemplate")}</button>
      <ErrorText error={template.error} />
      <div className="row">
        <label className="field">
          <span>{t("teaching.subject")}</span>
          <select value={subject} onChange={(e) => setSubjectId(e.target.value)}>
            {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("questions.wordFile")}</span>
          <input type="file" accept=".docx" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setFileId(null); setReport(null); }} />
        </label>
      </div>
      <div className="actions">
        <button disabled={!file || run.isPending} onClick={() => run.mutate(false)}>{t("questions.validate")}</button>
        {report && !report.committed && report.problems.length === 0 && (
          <button disabled={run.isPending} onClick={() => run.mutate(true)}>{t("questions.importN", { count: report.valid })}</button>
        )}
      </div>
      <ErrorText error={run.error} />
      {report && (
        <div role="status">
          {report.committed ? <p className="ok">{t("questions.imported", { count: report.createdIds.length })}</p>
            : <p>{t("questions.reportSummary", { total: report.questions, valid: report.valid })}</p>}
          {report.problems.length > 0 && (
            <table className="table" aria-label={t("questions.problems")}>
              <thead><tr><th>{t("questions.questionNo")}</th><th>{t("questions.problem")}</th></tr></thead>
              <tbody>
                {report.problems.map((p, i) => (
                  <tr key={i}><td>{p.question}</td><td>{t(`errors.${p.code}`, { defaultValue: p.message })}{p.field ? ` (${p.field})` : ""}</td></tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      )}
    </section>
  );
}
