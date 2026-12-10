import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useSubjects } from "../../lib/academic";
import { useTeachingContext } from "../../lib/teaching";
import { etag, inlineText, type Question } from "../../lib/exams";
import type { RichDoc } from "../../lib/richdoc";
import { ErrorText, NameFields, QueryState } from "../../components/ui";

export type Pool = Schemas["QuestionPool"];

export function usePools(subjectId?: string) {
  return useQuery({ queryKey: ["question-pools", subjectId ?? ""], queryFn: async () => unwrap(await api.GET("/api/v1/question-pools", { params: { query: { subjectId } } })) as Pool[] });
}

/** R14.4 question pools: sets of a subject's questions that an exam's blueprint can draw from. */
export function Pools({ onBack }: { onBack: () => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const subjects = useSubjects();
  const pools = usePools();
  const [open, setOpen] = useState<Pool | "new" | null>(null);
  const subjectName = new Map((subjects.data ?? []).map((s) => [s.id, localized(s.name, i18n.language)]));
  if (open) return <PoolEditor pool={open === "new" ? null : open} onDone={() => setOpen(null)} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("pools.title")}</h1>
        <div className="actions">
          {can("questions:question:create") && <button onClick={() => setOpen("new")}>{t("pools.new")}</button>}
          <button className="secondary" onClick={onBack}>{t("questions.back")}</button>
        </div>
      </div>
      <section className="card">
        <p className="muted">{t("pools.intro")}</p>
        <QueryState query={pools}>
          {(pools.data ?? []).length === 0 ? <p className="muted">{t("pools.empty")}</p> : (
            <ul className="item-list" aria-label={t("pools.title")}>
              {(pools.data ?? []).map((p) => (
                <li key={p.id}>
                  <button className="link" onClick={() => setOpen(p)}>{localized(p.name, i18n.language)}</button>
                  <span className="muted small"> · {subjectName.get(p.subjectId) ?? ""} · {t("pools.count", { count: p.questionIds?.length ?? 0 })} · {t("pools.approved", { n: p.approved ?? 0 })}</span>
                </li>
              ))}
            </ul>
          )}
        </QueryState>
      </section>
    </>
  );
}

function PoolEditor({ pool, onDone }: { pool: Pool | null; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { can, me } = useAuth();
  // A teacher picks from the subjects they teach; the office from all of them.
  const { assignments } = useTeachingContext();
  const all = useSubjects().data ?? [];
  const taught = new Set(me?.activeContext?.scopeType === "ASSIGNMENTS" ? (assignments.data ?? []).map((a) => a.subjectId) : []);
  const subjects = taught.size ? all.filter((s) => taught.has(s.id!)) : all;
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: pool?.name.ar ?? "", en: pool?.name.en ?? undefined });
  const [chosenSubject, setSubject] = useState(pool?.subjectId ?? "");
  const subjectId = chosenSubject || subjects[0]?.id || "";
  const [ids, setIds] = useState<string[]>(pool?.questionIds ?? []);
  const [q, setQ] = useState("");
  const [onlyChosen, setOnlyChosen] = useState(false);
  const editable = !pool || (pool.canEdit && can("questions:question:create"));
  const questions = useQuery({
    queryKey: ["questions", "pool", subjectId, q],
    enabled: !!subjectId,
    queryFn: async () => (unwrap(await api.GET("/api/v1/questions", { params: { query: { subjectId, q: q || undefined, limit: 200 } } })) as { items: Question[] }).items,
  });
  const body = { subjectId, name: { ar: name.ar.trim(), en: name.en?.trim() || undefined }, questionIds: ids };
  const done = () => { void qc.invalidateQueries({ queryKey: ["question-pools"] }); onDone(); };
  const save = useMutation({
    mutationFn: async () =>
      unwrap(pool ? await api.PUT("/api/v1/question-pools/{id}", { params: { path: { id: pool.id! }, header: etag(pool.version) }, body }) : await api.POST("/api/v1/question-pools", { body })),
    onSuccess: done,
  });
  const remove = useMutation({
    mutationFn: async () => { const r = await api.DELETE("/api/v1/question-pools/{id}", { params: { path: { id: pool!.id! } } }); if (!r.response.ok) unwrap(r); },
    onSuccess: done,
  });
  const shown = (questions.data ?? []).filter((x) => x.status !== "RETIRED" || ids.includes(x.id)).filter((x) => !onlyChosen || ids.includes(x.id));
  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="page-head">
        <h1>{pool ? localized(pool.name, i18n.language) : t("pools.new")}</h1>
        <div className="actions">
          {editable && <button type="submit" disabled={save.isPending || !name.ar.trim() || !subjectId}>{t("common.save")}</button>}
          {pool && editable && <button type="button" className="secondary" onClick={() => remove.mutate()}>{t("common.delete")}</button>}
          <button type="button" className="secondary" onClick={onDone}>{t("common.close")}</button>
        </div>
      </div>
      <ErrorText error={save.error ?? remove.error} />
      <section className="card">
        <NameFields value={name} onChange={setName} />
        <div className="row">
          <label className="field">
            <span>{t("teaching.subject")}</span>
            <select value={subjectId} disabled={!!pool} onChange={(e) => { setSubject(e.target.value); setIds([]); }}>
              {subjects.map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field"><span>{t("common.search")}</span><input type="search" value={q} onChange={(e) => setQ(e.target.value)} /></label>
          <label className="check"><input type="checkbox" checked={onlyChosen} onChange={(e) => setOnlyChosen(e.target.checked)} />{t("pools.onlyChosen")}</label>
        </div>
        <p role="status">{t("pools.count", { count: ids.length })}</p>
        <QueryState query={questions}>
          <ul className="item-list" aria-label={t("pools.questions")}>
            {shown.map((x) => (
              <li key={x.id}>
                <label className="check">
                  <input type="checkbox" checked={ids.includes(x.id)} disabled={!editable} onChange={() => setIds(ids.includes(x.id) ? ids.filter((i) => i !== x.id) : [...ids, x.id])} />
                  <span>{inlineText(x.stem as RichDoc).slice(0, 140) || t("questions.untitled")}</span>
                </label>
                <span className="muted small"> · {t(`questions.types.${x.type}`)} · {t("questions.difficultyN", { n: x.difficulty ?? 3 })}</span>{" "}
                {x.status !== "APPROVED" && <span className="badge">{t(`questions.statuses.${x.status}`)}</span>}
              </li>
            ))}
            {shown.length === 0 && <li className="muted">{t("questions.empty")}</li>}
          </ul>
        </QueryState>
      </section>
    </form>
  );
}
