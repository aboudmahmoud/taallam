import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { parseMark, type Appeal, type AppealStatus } from "../../lib/grading";
import { ErrorText, QueryState, useDateFormat } from "../../components/ui";
import { formatInstant } from "../../lib/time";

type Staff = { id: string; fullName: { ar: string; en?: string | null } };

/** Appeals (M18): families follow and withdraw theirs; reviewers assign re-markers and decide; re-markers submit. */
export function AppealsPage() {
  const { t, i18n } = useTranslation();
  const fmt = useDateFormat();
  const [status, setStatus] = useState<AppealStatus | "">("");
  const [open, setOpen] = useState<string | null>(null);
  const list = useQuery({
    queryKey: ["appeals", status],
    queryFn: async () => unwrap(await api.GET("/api/v1/appeals", { params: { query: { status: status || undefined, limit: 200 } } })).items as Appeal[] ?? [],
  });
  const current = (list.data ?? []).find((a) => a.id === open);
  return (
    <>
      <div className="page-head">
        <h1>{t("appeals.title")}</h1>
        {open && <button className="secondary" onClick={() => setOpen(null)}>{t("library.back")}</button>}
      </div>
      {current ? <AppealDetail appeal={current} /> : (
        <section className="card">
          <label className="field inline">
            <span>{t("grades.status")}</span>
            <select value={status} onChange={(e) => setStatus(e.target.value as AppealStatus | "")}>
              <option value="">{t("common.all")}</option>
              {(["SUBMITTED", "AWAITING_PAYMENT", "UNDER_REVIEW", "REMARKED", "ACCEPTED", "REJECTED", "WITHDRAWN"] as const).map((s) => <option key={s} value={s}>{t(`appeals.status.${s}`)}</option>)}
            </select>
          </label>
          <QueryState query={list}>
            {(list.data ?? []).length === 0 ? <p className="muted">{t("appeals.none")}</p> : (
              <table className="table" aria-label={t("appeals.title")}>
                <thead><tr><th>{t("grades.assessment")}</th><th>{t("appeals.mark")}</th><th>{t("appeals.filedOn")}</th><th>{t("grades.status")}</th></tr></thead>
                <tbody>
                  {(list.data ?? []).map((a) => (
                    <tr key={a.id}>
                      <td><button className="link" onClick={() => setOpen(a.id!)}>{localized(a.assessmentTitle, i18n.language)}</button></td>
                      <td>{a.currentValue ?? "—"} / {a.maxMarks}</td>
                      <td>{fmt(a.createdAt)}</td>
                      <td><span className={`badge appeal-${a.status}`}>{t(`appeals.status.${a.status}`)}</span></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </QueryState>
        </section>
      )}
    </>
  );
}

function AppealDetail({ appeal }: { appeal: Appeal }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const reviewer = can("grading:appeal:process");
  const learner = can("grading:appeal:create");
  const [remarkers, setRemarkers] = useState<string[]>([]);
  const [value, setValue] = useState("");
  const [reason, setReason] = useState("");
  const staff = useQuery({
    queryKey: ["staff", "remarkers"], enabled: reviewer && appeal.status === "UNDER_REVIEW",
    queryFn: async () => ((unwrap(await api.GET("/api/v1/staff", { params: { query: { limit: 200 } } })) as { items?: Staff[] }).items ?? []),
  });
  const move = useMutation({
    mutationFn: async (body: Record<string, unknown>) => unwrap(await api.POST("/api/v1/appeals/{id}/transition", { params: { path: { id: appeal.id! } }, body: body as never })),
    onSuccess: () => { setReason(""); setValue(""); void qc.invalidateQueries({ queryKey: ["appeals"] }); },
  });
  const s = appeal.status;
  return (
    <section className="card">
      <h2>{localized(appeal.assessmentTitle, i18n.language)}</h2>
      <p>
        <span className={`badge appeal-${s}`}>{t(`appeals.status.${s}`)}</span>{" "}
        {t("appeals.markLine", { original: appeal.originalValue ?? "—", current: appeal.currentValue ?? "—", max: appeal.maxMarks })}
        {appeal.fee && ` · ${t("appeals.fee", { amount: (appeal.fee.amountMinor / 100).toFixed(2), currency: appeal.fee.currency })}`}
      </p>
      <blockquote className="pre" dir="auto">{appeal.reason}</blockquote>
      {appeal.remarkValue != null && <p>{t("appeals.remarkValue", { value: appeal.remarkValue })}</p>}
      {appeal.decisionReason && <p>{t("appeals.decision", { reason: appeal.decisionReason })}</p>}
      <h3>{t("grades.history")}</h3>
      <ol>{(appeal.history ?? []).map((h, i) => <li key={i}>{t(`appeals.status.${h.to}`)} — {h.at ? formatInstant(h.at, i18n.language) : ""}{h.note ? `: ${h.note}` : ""}</li>)}</ol>

      {learner && (s === "SUBMITTED" || s === "AWAITING_PAYMENT" || s === "UNDER_REVIEW") && (
        <button className="secondary" disabled={move.isPending} onClick={() => move.mutate({ action: "WITHDRAW" })}>{t("appeals.withdraw")}</button>
      )}
      {reviewer && s === "SUBMITTED" && <button disabled={move.isPending} onClick={() => move.mutate({ action: "START_REVIEW" })}>{t("appeals.startReview")}</button>}
      {reviewer && s === "UNDER_REVIEW" && (
        <form onSubmit={(e) => { e.preventDefault(); move.mutate({ action: "ASSIGN_REMARKER", remarkerIds: remarkers }); }}>
          <label className="field">
            <span>{t("appeals.remarkers")}</span>
            <select multiple value={remarkers} onChange={(e) => setRemarkers([...e.target.selectedOptions].map((o) => o.value))}>
              {(staff.data ?? []).map((p) => <option key={p.id} value={p.id}>{localized(p.fullName, i18n.language)}</option>)}
            </select>
          </label>
          <p className="muted">{t("appeals.remarkerRule")}</p>
          <button type="submit" disabled={move.isPending || remarkers.length === 0}>{t("appeals.assign")}</button>
        </form>
      )}
      {!reviewer && !learner && s === "UNDER_REVIEW" && (
        <form onSubmit={(e) => { e.preventDefault(); move.mutate({ action: "SUBMIT_REMARK", remarkValue: parseMark(value), reason: reason || undefined }); }}>
          <div className="row">
            <label className="field"><span>{t("appeals.newMark", { max: appeal.maxMarks })}</span><input inputMode="decimal" required value={value} onChange={(e) => setValue(e.target.value)} /></label>
            <label className="field"><span>{t("appeals.notes")}</span><input value={reason} onChange={(e) => setReason(e.target.value)} /></label>
          </div>
          <button type="submit" disabled={move.isPending || parseMark(value) == null}>{t("appeals.submitRemark")}</button>
        </form>
      )}
      {reviewer && s === "REMARKED" && (
        <form onSubmit={(e) => e.preventDefault()}>
          <label className="field"><span>{t("appeals.decisionReason")}</span><input required minLength={5} value={reason} onChange={(e) => setReason(e.target.value)} /></label>
          <div className="actions">
            <button disabled={move.isPending || reason.trim().length < 5} onClick={() => move.mutate({ action: "DECIDE", decision: "ACCEPTED", reason })}>{t("appeals.accept")}</button>
            <button className="secondary" disabled={move.isPending || reason.trim().length < 5} onClick={() => move.mutate({ action: "DECIDE", decision: "REJECTED", reason })}>{t("appeals.reject")}</button>
          </div>
        </form>
      )}
      <ErrorText error={move.error} />
    </section>
  );
}
