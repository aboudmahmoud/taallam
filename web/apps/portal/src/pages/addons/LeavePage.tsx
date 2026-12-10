import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState, today, useDateFormat } from "../../components/ui";
import { LEAVE_KINDS, type LeaveRequest } from "../../lib/addons";
import { useL } from "./common";

/** M34 HR: staff ask for leave and follow it; a manager decides. Approved leave reaches payroll by itself. */
export function LeavePage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const date = useDateFormat();
  const qc = useQueryClient();
  const approver = can("addons:hr:approve");
  const [status, setStatus] = useState<"" | "PENDING" | "APPROVED" | "REJECTED" | "CANCELLED">(approver ? "PENDING" : "");
  const [comments, setComments] = useState<Record<string, string>>({});
  const list = useQuery({ queryKey: ["leave", status], queryFn: async () => unwrap(await api.GET("/api/v1/addons/hr/leave-requests", { params: { query: { status: status || undefined } } })) as LeaveRequest[] });
  const refresh = () => { void qc.invalidateQueries({ queryKey: ["leave"] }); void qc.invalidateQueries({ queryKey: ["leave-balance"] }); };
  const review = useMutation({
    mutationFn: async (v: { id: string; decision: "APPROVE" | "REJECT" }) => unwrap(await api.POST("/api/v1/addons/hr/leave-requests/{id}/review", { params: { path: { id: v.id } }, body: { decision: v.decision, comment: comments[v.id] || undefined } })),
    onSuccess: refresh,
  });
  const cancel = useMutation({ mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/addons/hr/leave-requests/{id}/cancel", { params: { path: { id } } })), onSuccess: refresh });
  return (
    <>
      <div className="page-head"><h1>{t("addons.leave.title")}</h1></div>
      {can("addons:hr:request") && <RequestForm onDone={refresh} />}
      <section className="card">
        <label className="field inline"><span>{t("addons.leave.show")}</span>
          <select value={status} onChange={(e) => setStatus(e.target.value as "PENDING")}><option value="">{t("common.all")}</option>{(["PENDING", "APPROVED", "REJECTED", "CANCELLED"] as const).map((s) => <option key={s} value={s}>{t(`addons.leave.statuses.${s}`)}</option>)}</select>
        </label>
        <ErrorText error={review.error ?? cancel.error} />
        <QueryState query={list}>
          {list.data?.length === 0 ? <p className="muted">{t("addons.leave.empty")}</p> : (
            <table className="table">
              <thead><tr><th>{t("addons.staffMember")}</th><th>{t("addons.leave.kind")}</th><th>{t("addons.leave.dates")}</th><th>{t("addons.leave.days")}</th><th>{t("addons.leave.status")}</th><th /></tr></thead>
              <tbody>
                {list.data?.map((r) => (
                  <tr key={r.id}>
                    <td>{l(r.staffName)}{r.reason && <small className="muted"> · {r.reason}</small>}</td>
                    <td>{t(`addons.leave.kinds.${r.kind}`)}</td>
                    <td>{date(r.from)} – {date(r.to)}</td>
                    <td>{r.workingDays}</td>
                    <td><span className={r.status === "APPROVED" ? "badge ok" : r.status === "REJECTED" ? "badge warn" : "badge"}>{t(`addons.leave.statuses.${r.status}`)}</span>{r.comment && <small className="muted"> {r.comment}</small>}</td>
                    <td>
                      {approver && !r.mine && r.status === "PENDING" && (
                        <span className="actions">
                          <input aria-label={t("addons.leave.comment", { name: l(r.staffName) })} placeholder={t("addons.leave.commentHint")} value={comments[r.id!] ?? ""} onChange={(e) => setComments({ ...comments, [r.id!]: e.target.value })} />
                          <button disabled={review.isPending} onClick={() => review.mutate({ id: r.id!, decision: "APPROVE" })}>{t("addons.leave.approve")}</button>
                          <button className="secondary" disabled={review.isPending} onClick={() => review.mutate({ id: r.id!, decision: "REJECT" })}>{t("addons.leave.reject")}</button>
                        </span>
                      )}
                      {r.mine && (r.status === "PENDING" || (r.status === "APPROVED" && r.from > today())) && <button className="link" disabled={cancel.isPending} onClick={() => cancel.mutate(r.id!)}>{t("addons.leave.cancel")}</button>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
      </section>
      {approver && <Settings />}
    </>
  );
}

function RequestForm({ onDone }: { onDone: () => void }) {
  const { t } = useTranslation();
  const [form, setForm] = useState({ kind: "ANNUAL" as (typeof LEAVE_KINDS)[number], from: "", to: "", reason: "" });
  const year = Number((form.from || today()).slice(0, 4));
  const balance = useQuery({ queryKey: ["leave-balance", year], retry: false, queryFn: async () => unwrap(await api.GET("/api/v1/addons/hr/leave-balance", { params: { query: { year } } })) });
  const ask = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/addons/hr/leave-requests", { body: { kind: form.kind, from: form.from, to: form.to, reason: form.reason || undefined } })),
    onSuccess: () => { setForm({ ...form, from: "", to: "", reason: "" }); onDone(); },
  });
  // An account without a staff file (an owner, say) has no leave of its own to ask for.
  if (balance.error) return null;
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); ask.mutate(); }}>
      <h2>{t("addons.leave.ask")}</h2>
      {balance.data && <p className="muted">{t("addons.leave.balance", { remaining: balance.data.remaining, total: balance.data.annualDays, year })}{balance.data.pending > 0 && ` · ${t("addons.leave.pendingDays", { count: balance.data.pending })}`}</p>}
      <div className="row end">
        <label className="field"><span>{t("addons.leave.kind")}</span><select value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as "ANNUAL" })}>{LEAVE_KINDS.map((k) => <option key={k} value={k}>{t(`addons.leave.kinds.${k}`)}</option>)}</select></label>
        <label className="field"><span>{t("common.from")}</span><input required type="date" value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value, to: form.to < e.target.value ? e.target.value : form.to })} /></label>
        <label className="field"><span>{t("common.to")}</span><input required type="date" min={form.from} value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} /></label>
        <label className="field grow"><span>{t("addons.reason")}</span><input maxLength={500} value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} /></label>
        <button type="submit" disabled={ask.isPending}>{t("addons.leave.send")}</button>
      </div>
      <ErrorText error={ask.error} />
      {ask.isSuccess && <p className="success" role="status">{t("addons.leave.sent")}</p>}
    </form>
  );
}

function Settings() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const settings = useQuery({ queryKey: ["hr-settings"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/hr/settings")) });
  const [days, setDays] = useState("");
  useEffect(() => { if (settings.data) setDays(String(settings.data.annualDays)); }, [settings.data]);
  const save = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/addons/hr/settings", { body: { annualDays: Number(days) } })),
    onSuccess: (s) => { qc.setQueryData(["hr-settings"], s); void qc.invalidateQueries({ queryKey: ["leave-balance"] }); },
  });
  return (
    <section className="card">
      <form className="row end" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        <label className="field"><span>{t("addons.leave.annualDays")}</span><input required type="number" min={0} max={365} value={days} onChange={(e) => setDays(e.target.value)} /></label>
        <button type="submit" disabled={save.isPending}>{t("common.save")}</button>
        {save.isSuccess && <span className="success" role="status">{t("addons.saved")}</span>}
      </form>
      <ErrorText error={save.error} />
    </section>
  );
}
