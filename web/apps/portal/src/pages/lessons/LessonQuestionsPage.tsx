import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useLocation, useParams } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState } from "../../components/ui";
import { localized } from "../../i18n";

type Question = Schemas["LessonQuestion"];

/** Questions about one lesson (R10.2): a student asks, the class reads, the teacher answers. Classmates appear without names. */
export function LessonQuestionsPage() {
  const { t, i18n } = useTranslation();
  const { id = "" } = useParams();
  const { can, me } = useAuth();
  const qc = useQueryClient();
  const passed = (useLocation().state as { title?: string } | null)?.title;
  const [body, setBody] = useState("");
  const key = ["lesson-questions", id];
  const list = useQuery({ queryKey: key, queryFn: async () => unwrap(await api.GET("/api/v1/lessons/{id}/questions", { params: { path: { id } } })) as Question[] });
  const ask = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/lessons/{id}/questions", { params: { path: { id } }, body: { body: body.trim() } })),
    onSuccess: () => { setBody(""); void qc.invalidateQueries({ queryKey: key }); },
  });
  const when = new Intl.DateTimeFormat(i18n.language === "en" ? "en-GB" : "ar-EG", { dateStyle: "medium", timeStyle: "short" });
  const at = (iso?: string) => (iso ? when.format(new Date(iso)) : "");
  const title = passed ?? localized(list.data?.[0]?.lessonTitle, i18n.language);
  const isStudent = me?.activeContext?.roleKey === "student";
  return (
    <>
      <h1>{title ? t("lessonQa.titleOf", { lesson: title }) : t("lessonQa.title")}</h1>
      {isStudent && can("support:lesson-question:create") && (
        <form className="card" onSubmit={(e) => { e.preventDefault(); ask.mutate(); }}>
          <label className="field"><span>{t("lessonQa.ask")}</span><textarea required rows={3} maxLength={4000} value={body} onChange={(e) => setBody(e.target.value)} /></label>
          <p className="muted small">{t("lessonQa.privacy")}</p>
          <button type="submit" disabled={ask.isPending || !body.trim()}>{t("lessonQa.send")}</button>
          <ErrorText error={ask.error} />
        </form>
      )}
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("lessonQa.none")}</p> : list.data!.map((q) => (
          <section key={q.id} className="card" aria-label={q.body}>
            <div className="page-head">
              <strong>{q.mine && isStudent ? t("lessonQa.mine") : q.askedByName ?? t("lessonQa.classmate")}</strong>
              <span className={q.status === "OPEN" ? "badge warn" : "badge ok"}>{t(`lessonQa.status.${q.status}`)}</span>
            </div>
            <p className="pre">{q.body}</p>
            <p className="muted small">{at(q.createdAt)}</p>
            {(q.answers ?? []).map((a) => (
              <blockquote key={a.id} className="answer">
                <span className="pre">{a.body}</span>
                <footer className="muted small">{a.authorName} · {at(a.at)}</footer>
              </blockquote>
            ))}
            {can("support:lesson-question:answer") && q.status !== "CLOSED" && <Answer id={q.id!} onDone={() => void qc.invalidateQueries({ queryKey: key })} />}
          </section>
        ))}
      </QueryState>
    </>
  );
}

function Answer({ id, onDone }: { id: string; onDone: () => void }) {
  const { t } = useTranslation();
  const [body, setBody] = useState("");
  const send = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/lesson-questions/{id}/answers", { params: { path: { id } }, body: { body: body.trim() } })),
    onSuccess: () => { setBody(""); onDone(); },
  });
  return (
    <form onSubmit={(e) => { e.preventDefault(); send.mutate(); }}>
      <label className="field"><span>{t("lessonQa.answer")}</span><textarea required rows={2} maxLength={4000} value={body} onChange={(e) => setBody(e.target.value)} /></label>
      <button type="submit" className="secondary" disabled={send.isPending || !body.trim()}>{t("lessonQa.sendAnswer")}</button>
      <ErrorText error={send.error} />
    </form>
  );
}
