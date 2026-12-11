import { useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link, useSearchParams } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useSubjects } from "../../lib/academic";
import { emptyDoc, isEmptyDoc, RichDocView, type RichDoc } from "../../lib/richdoc";
import { useTeachingContext, type ContentItem } from "../../lib/teaching";
import { RichEditor } from "../../components/RichEditor";
import { ErrorText, NameFields, QueryState, useDateFormat } from "../../components/ui";

type Kind = Schemas["ContentWrite"]["kind"];
type Draft = { title: { ar: string; en?: string }; kind: Kind; subjectId: string; body: RichDoc; videoUrl: string };

/** Learning content (M6): the library, the editor with equations, publishing to classes and sharing. */
export function LibraryPage() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const subjects = useSubjects();
  const [q, setQ] = useState("");
  const [link] = useSearchParams();
  const [subjectId, setSubjectId] = useState(link.get("subjectId") ?? "");
  const [open, setOpen] = useState<string | "new" | null>(link.get("item"));
  const list = useQuery({
    queryKey: ["content", q, subjectId],
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/content", { params: { query: { q: q || undefined, subjectId: subjectId || undefined, limit: 100 } } })) as { items?: ContentItem[] }).items ?? [],
  });
  const subjectName = new Map((subjects.data ?? []).map((s) => [s.id, localized(s.name, i18n.language)]));

  if (open === "new") return <Editor onDone={(id) => setOpen(id)} onCancel={() => setOpen(null)} />;
  if (open) return <ItemView id={open} onBack={() => setOpen(null)} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("library.title")}</h1>
        {can("content:item:create") && <button onClick={() => setOpen("new")}>{t("library.new")}</button>}
      </div>
      <section className="card">
        <div className="row">
          <label className="field">
            <span>{t("common.search")}</span>
            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} />
          </label>
          <label className="field">
            <span>{t("teaching.subject")}</span>
            <select value={subjectId} onChange={(e) => setSubjectId(e.target.value)}>
              <option value="">{t("common.all")}</option>
              {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
        </div>
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("library.empty")}</p> : (
            <ul className="item-list" aria-label={t("library.title")}>
              {(list.data ?? []).map((c) => (
                <li key={c.id}>
                  <button className="link" onClick={() => setOpen(c.id!)}>{localized(c.title, i18n.language)}</button>
                  <span className="muted small"> · {subjectName.get(c.subjectId) ?? ""} · {t(`library.kind.${c.kind}`)}</span>
                  {c.canEdit && (
                    <span className={c.publishedVersion ? "badge ok" : "badge"}>
                      {c.publishedVersion ? t("library.publishedV", { n: c.publishedVersion }) : t("library.draft")}
                    </span>
                  )}
                </li>
              ))}
            </ul>
          )}
        </QueryState>
      </section>
    </>
  );
}

function ItemView({ id, onBack }: { id: string; onBack: () => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const fmt = useDateFormat();
  const item = useQuery({ queryKey: ["content-item", id], queryFn: async () => unwrap(await api.GET("/api/v1/content/{id}", { params: { path: { id } } })) as ContentItem });
  const [editing, setEditing] = useState(false);
  const copy = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/content/{id}/copy", { params: { path: { id } } })) as ContentItem,
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ["content"] }); onBack(); },
  });
  const urls = useMemo(() => new Map((item.data?.attachments ?? []).map((a) => [a.fileId!, a.url ?? ""])), [item.data]);
  return (
    <>
      <div className="page-head">
        <button className="secondary" onClick={onBack}>{t("library.back")}</button>
      </div>
      <QueryState query={item}>
        {item.data && (editing ? (
          <Editor item={item.data} onDone={() => { setEditing(false); void qc.invalidateQueries({ queryKey: ["content-item", id] }); }} onCancel={() => setEditing(false)} />
        ) : (
          <>
            <article className="card">
              <h1>{localized(item.data.title, i18n.language)}</h1>
              {item.data.visibleFrom && !item.data.canEdit && <p className="muted small">{t("library.publishedOn", { date: fmt(item.data.visibleFrom) })}</p>}
              <RichDocView doc={item.data.body as RichDoc | undefined} urls={(f) => urls.get(f)} />
              {item.data.kind === "VIDEO_LINK" && item.data.videoUrl && (
                <p><a href={item.data.videoUrl} target="_blank" rel="noopener noreferrer">{t("library.watchVideo")}</a></p>
              )}
              {(item.data.attachments ?? []).filter((a) => !a.mime?.startsWith("image/") || item.data.kind !== "DOC").length > 0 && (
                <ul aria-label={t("library.attachments")}>
                  {(item.data.attachments ?? []).map((a) => <li key={a.fileId}><a href={a.url ?? "#"} target="_blank" rel="noopener noreferrer">{a.fileName}</a></li>)}
                </ul>
              )}
              {item.data.lessonId && can("support:lesson-question:view") && <p><Link to={`/lessons/${item.data.lessonId}/questions`}>{t("lessonQa.linkLong")}</Link></p>}
              <div className="actions">
                {item.data.canEdit && <button onClick={() => setEditing(true)}>{t("common.edit")}</button>}
                {!item.data.canEdit && can("content:item:create") && <button className="secondary" onClick={() => copy.mutate()}>{t("library.copy")}</button>}
              </div>
              <ErrorText error={copy.error} />
            </article>
            {item.data.canEdit && can("content:item:publish") && <PublishPanel item={item.data} />}
            {item.data.canEdit && can("content:item:share") && <SharePanel item={item.data} />}
          </>
        ))}
      </QueryState>
    </>
  );
}

function Editor({ item, onDone, onCancel }: { item?: ContentItem; onDone: (id: string) => void; onCancel: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const subjects = useSubjects();
  const ctx = useTeachingContext();
  // Teachers write for the subjects they teach; office roles for any subject.
  const mySubjects = new Set((ctx.assignments.data ?? []).map((a) => a.subjectId));
  const choices = (subjects.data ?? []).filter((s) => mySubjects.size === 0 || mySubjects.has(s.id!));
  const [draft, setDraft] = useState<Draft>(() => ({
    title: { ar: item?.title.ar ?? "", en: item?.title.en ?? undefined },
    kind: item?.kind ?? "DOC",
    subjectId: item?.subjectId ?? "",
    body: (item?.body as RichDoc | undefined) ?? emptyDoc(),
    videoUrl: item?.videoUrl ?? "",
  }));
  const subjectId = draft.subjectId || choices[0]?.id || "";
  const urls = useMemo(() => new Map((item?.attachments ?? []).map((a) => [a.fileId!, a.url ?? ""])), [item]);
  const save = useMutation({
    mutationFn: async () => {
      const body = {
        title: draft.title, kind: draft.kind, subjectId, unitId: item?.unitId, lessonId: item?.lessonId,
        body: draft.kind === "DOC" || !isEmptyDoc(draft.body) ? draft.body : undefined,
        fileIds: item?.fileIds ?? [], videoUrl: draft.kind === "VIDEO_LINK" ? draft.videoUrl : undefined,
      };
      return item?.id
        ? (unwrap(await api.PUT("/api/v1/content/{id}", { params: { path: { id: item.id }, header: { "If-Match": `"${item.version}"` } }, body })) as ContentItem)
        : (unwrap(await api.POST("/api/v1/content", { body })) as ContentItem);
    },
    onSuccess: (saved) => { void qc.invalidateQueries({ queryKey: ["content"] }); onDone(saved.id!); },
  });
  return (
    <section className="card">
      <h1>{item ? t("library.editTitle") : t("library.new")}</h1>
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        <NameFields value={draft.title} onChange={(v) => setDraft({ ...draft, title: v })} />
        <div className="row">
          <label className="field">
            <span>{t("teaching.subject")}</span>
            <select value={subjectId} onChange={(e) => setDraft({ ...draft, subjectId: e.target.value })}>
              {choices.map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("library.kindLabel")}</span>
            <select value={draft.kind} onChange={(e) => setDraft({ ...draft, kind: e.target.value as Kind })}>
              {(["DOC", "VIDEO_LINK"] as const).map((k) => <option key={k} value={k}>{t(`library.kind.${k}`)}</option>)}
            </select>
          </label>
        </div>
        {draft.kind === "VIDEO_LINK" && (
          <label className="field">
            <span>{t("library.videoUrl")}</span>
            <input dir="ltr" type="url" required value={draft.videoUrl} onChange={(e) => setDraft({ ...draft, videoUrl: e.target.value })} />
          </label>
        )}
        <RichEditor label={t("library.body")} value={draft.body} imageUrls={urls} onChange={(body) => setDraft((d) => ({ ...d, body }))} />
        <div className="actions">
          <button type="submit" disabled={save.isPending}>{t("library.saveDraft")}</button>
          <button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button>
        </div>
        <ErrorText error={save.error} />
      </form>
    </section>
  );
}

function PublishPanel({ item }: { item: ContentItem }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const mine = (ctx.assignments.data ?? []).filter((a) => a.subjectId === item.subjectId && a.classSectionId).map((a) => a.classSectionId!);
  const classes = (ctx.classes.data ?? []).filter((c) => mine.length === 0 || mine.includes(c.id!));
  const [chosen, setChosen] = useState<Set<string>>(new Set(item.publishedTo ?? []));
  useEffect(() => setChosen(new Set(item.publishedTo ?? [])), [item.publishedTo]);
  const publish = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/content/{id}/publish", { params: { path: { id: item.id! } }, body: { classIds: [...chosen] } })),
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ["content-item", item.id] }); void qc.invalidateQueries({ queryKey: ["content"] }); },
  });
  const changed = item.currentVersion !== item.publishedVersion;
  return (
    <section className="card">
      <h2>{t("library.publish")}</h2>
      <p className="muted">
        {item.publishedVersion ? t("library.publishedV", { n: item.publishedVersion }) : t("library.draft")}
        {item.publishedVersion && changed ? ` · ${t("library.unpublishedChanges")}` : ""}
      </p>
      <fieldset aria-label={t("library.classes")}>
        {classes.map((c) => (
          <label key={c.id} className="check">
            <input type="checkbox" checked={chosen.has(c.id!)} onChange={(e) => {
              const next = new Set(chosen);
              if (e.target.checked) next.add(c.id!); else next.delete(c.id!);
              setChosen(next);
            }} />
            {localized(c.name, i18n.language)}
          </label>
        ))}
      </fieldset>
      <button disabled={chosen.size === 0 || publish.isPending} onClick={() => publish.mutate()}>{t("library.publishTo", { count: chosen.size })}</button>
      <ErrorText error={publish.error} />
      {publish.isSuccess && <p className="ok" role="status">{t("library.publishedOk")}</p>}
    </section>
  );
}

function SharePanel({ item }: { item: ContentItem }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const teachers = new Map<string, string>();
  (ctx.assignments.data ?? []).forEach((a) => { if (a.teacherId !== item.ownerTeacherId) teachers.set(a.teacherId, localized(a.teacherName, i18n.language)); });
  const [teacherId, setTeacherId] = useState("");
  const [mode, setMode] = useState<"VIEW" | "COPY">("VIEW");
  const share = useMutation({
    mutationFn: async () => {
      const res = await api.POST("/api/v1/content/{id}/shares", { params: { path: { id: item.id! } }, body: { teacherId: teacherId || [...teachers.keys()][0]!, mode } });
      if (!res.response.ok) unwrap(res);
    },
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["content-item", item.id] }),
  });
  if (teachers.size === 0) return null;
  return (
    <section className="card">
      <h2>{t("library.share")}</h2>
      {(item.shares ?? []).length > 0 && (
        <ul>{(item.shares ?? []).map((s) => <li key={s.teacherId}>{teachers.get(s.teacherId!) ?? s.teacherId} · {t(`library.mode.${s.mode}`)}</li>)}</ul>
      )}
      <div className="row">
        <select aria-label={t("teaching.teacher")} value={teacherId} onChange={(e) => setTeacherId(e.target.value)}>
          {[...teachers.entries()].map(([id, name]) => <option key={id} value={id}>{name}</option>)}
        </select>
        <select aria-label={t("library.shareMode")} value={mode} onChange={(e) => setMode(e.target.value as "VIEW" | "COPY")}>
          <option value="VIEW">{t("library.mode.VIEW")}</option>
          <option value="COPY">{t("library.mode.COPY")}</option>
        </select>
        <button disabled={share.isPending} onClick={() => share.mutate()}>{t("library.share")}</button>
      </div>
      <ErrorText error={share.error} />
    </section>
  );
}
