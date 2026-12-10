import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, uploadFile, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState, useDateFormat } from "../../components/ui";
import { fileUrl } from "../../lib/files";

type PrivacyRequest = Schemas["PrivacyRequest"];
const KINDS = ["ACCESS", "CORRECTION", "DELETION", "RESTRICTION", "PORTABILITY"] as const;
const closed = (r: PrivacyRequest) => r.status === "COMPLETED" || r.status === "REJECTED";

/** Requests about personal data (Law 151/2020): people ask about their own or their child's; the office answers in time. */
export function PrivacyPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const fmt = useDateFormat();
  const office = can("common:privacy:manage");
  const list = useQuery({ queryKey: ["privacy-requests"], queryFn: async () => unwrap(await api.GET("/api/v1/privacy/requests")) as PrivacyRequest[] });
  return (
    <>
      <h1>{t("privacy.title")}</h1>
      <p className="muted">{t(office ? "privacy.officeIntro" : "privacy.intro")}</p>
      {!office && <NewRequest />}
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("privacy.none")}</p> : list.data!.map((r) => (
          <section key={r.id} className="card" aria-label={`${t(`privacy.kinds.${r.kind}`)} — ${r.subjectName}`}>
            <div className="page-head">
              <h2>{t(`privacy.kinds.${r.kind}`)} — {r.subjectName}</h2>
              <span className={r.overdue ? "badge danger" : "badge"}>{r.overdue ? t("privacy.overdue") : t(`privacy.statuses.${r.status}`)}</span>
            </div>
            <p className="muted">{t("privacy.meta", { name: r.requestedByName, at: fmt(r.createdAt), due: fmt(r.dueAt) })}</p>
            {r.details && <p>{r.details}</p>}
            {r.response && <p><strong>{t("privacy.response")}:</strong> {r.response}</p>}
            {r.resultFileId && <button className="link" onClick={async () => window.open(await fileUrl(r.resultFileId!), "_blank", "noopener")}>{t("privacy.file")}</button>}
            {office && !closed(r) && <Answer request={r} />}
          </section>
        ))}
      </QueryState>
    </>
  );
}

function NewRequest() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { me } = useAuth();
  const isParent = me?.activeContext?.scopeType === "CHILDREN";
  const [kind, setKind] = useState<(typeof KINDS)[number]>("ACCESS");
  const [child, setChild] = useState("");
  const [details, setDetails] = useState("");
  const children = useQuery({
    queryKey: ["my-children"],
    enabled: isParent,
    queryFn: async () => (unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 50 } } })) as { items?: Schemas["Student"][] }).items ?? [],
  });
  const create = useMutation({
    mutationFn: async () => {
      const subject = child ? (unwrap(await api.GET("/api/v1/students/{id}", { params: { path: { id: child } } })) as Schemas["Student"]).userId : me!.user.id;
      return unwrap(await api.POST("/api/v1/privacy/requests", { body: { kind, subjectUserId: subject!, details: details.trim() || undefined } }));
    },
    onSuccess: () => { setDetails(""); void qc.invalidateQueries({ queryKey: ["privacy-requests"] }); },
  });
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
      <div className="row">
        {isParent && (
          <label className="field">
            <span>{t("privacy.about")}</span>
            <select value={child} onChange={(e) => setChild(e.target.value)}>
              <option value="">{t("privacy.me")}</option>
              {children.data?.map((s) => <option key={s.id} value={s.id}>{(i18n.language === "en" && s.fullName?.en) || s.fullName?.ar}</option>)}
            </select>
          </label>
        )}
        <label className="field">
          <span>{t("privacy.kind")}</span>
          <select value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}>{KINDS.map((k) => <option key={k} value={k}>{t(`privacy.kinds.${k}`)}</option>)}</select>
        </label>
      </div>
      <label className="field"><span>{t("privacy.details")}</span><textarea rows={3} maxLength={2000} required={kind === "CORRECTION"} value={details} onChange={(e) => setDetails(e.target.value)} /></label>
      <button type="submit" disabled={create.isPending}>{t("privacy.submit")}</button>
      <ErrorText error={create.error} />
    </form>
  );
}

function Answer({ request }: { request: PrivacyRequest }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [response, setResponse] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const move = useMutation({
    mutationFn: async (status: "IN_PROGRESS" | "COMPLETED" | "REJECTED") => unwrap(await api.PATCH("/api/v1/privacy/requests/{id}", {
      params: { path: { id: request.id! }, header: { "If-Match": `"${request.version}"` } },
      body: { status, response: response.trim() || undefined, resultFileId: file && status === "COMPLETED" ? await uploadFile(file, "DOCUMENT") : undefined },
    })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["privacy-requests"] }),
  });
  return (
    <form onSubmit={(e) => { e.preventDefault(); move.mutate("COMPLETED"); }}>
      <label className="field"><span>{t("privacy.answer")}</span><textarea required rows={3} maxLength={4000} value={response} onChange={(e) => setResponse(e.target.value)} /></label>
      <label className="field"><span>{t("privacy.attach")}</span><input type="file" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></label>
      <div className="row">
        <button type="submit" disabled={move.isPending || !response.trim()}>{t("privacy.complete")}</button>
        <button type="button" className="secondary" disabled={move.isPending || !response.trim()} onClick={() => move.mutate("REJECTED")}>{t("privacy.reject")}</button>
        {request.status === "RECEIVED" && <button type="button" className="secondary" disabled={move.isPending} onClick={() => move.mutate("IN_PROGRESS")}>{t("privacy.start")}</button>}
      </div>
      <ErrorText error={move.error} />
    </form>
  );
}
