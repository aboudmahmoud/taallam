import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState, useDateFormat } from "../../components/ui";
import { formatMoney } from "../../lib/money";
import { formatInstant } from "../../lib/time";

export const useSupportSessions = () => useQuery({ queryKey: ["support-access"], refetchInterval: 30_000, queryFn: async () => unwrap(await api.GET("/api/v1/support-access/requests")) as Schemas["SupportSession"][] });

/** Who from support may look inside this institution (R33.3): approve, refuse or end it. Everything done is in the audit log. */
export function SupportAccessPage() {
  const { t, i18n } = useTranslation();
  const date = useDateFormat();
  const { can } = useAuth();
  const qc = useQueryClient();
  const list = useSupportSessions();
  const refresh = () => qc.invalidateQueries({ queryKey: ["support-access"] });
  const decide = useMutation({ mutationFn: async (x: { id: string; decision: "APPROVE" | "REJECT" }) => unwrap(await api.POST("/api/v1/support-access/requests/{id}/decision", { params: { path: { id: x.id } }, body: { decision: x.decision } })), onSuccess: refresh });
  const revoke = useMutation({ mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/support-access/requests/{id}/revoke", { params: { path: { id } } })), onSuccess: refresh });
  const invoices = useQuery({ queryKey: ["subscription-invoices"], enabled: can("tenancy:settings:view"), queryFn: async () => unwrap(await api.GET("/api/v1/subscription/invoices")) as Schemas["PlatformInvoice"][] });
  const time = (iso?: string) => formatInstant(iso, i18n.language);
  return (
    <>
      <div className="page-head"><h1>{t("platform.accessTitle")}</h1></div>
      <section className="card">
        <p className="muted">{t("platform.accessHint")}</p>
        <QueryState query={list}>
          {list.data?.length === 0 && <p className="muted">{t("platform.noRequests")}</p>}
          <ul className="item-list">
            {list.data?.map((s) => (
              <li key={s.id}>
                <strong>{s.operatorName}</strong> <span className={`badge${s.status === "ACTIVE" ? " ok" : ""}`}>{t(`platform.sessions.${s.status}`)}</span> <span className="muted">{time(s.requestedAt)} · {t("platform.minutes", { count: s.durationMinutes })}{s.endsAt && ` · ${t("platform.endsAt", { at: time(s.endsAt) })}`}</span>
                <p>{s.reason}</p>
                {s.status === "PENDING" && <div className="actions"><button disabled={decide.isPending} onClick={() => decide.mutate({ id: s.id!, decision: "APPROVE" })}>{t("platform.approve", { count: s.durationMinutes })}</button><button className="secondary" disabled={decide.isPending} onClick={() => decide.mutate({ id: s.id!, decision: "REJECT" })}>{t("platform.reject")}</button></div>}
                {s.status === "ACTIVE" && <button className="secondary" disabled={revoke.isPending} onClick={() => revoke.mutate(s.id!)}>{t("platform.revoke")}</button>}
              </li>
            ))}
          </ul>
        </QueryState>
        <ErrorText error={decide.error ?? revoke.error} />
      </section>
      {!!invoices.data?.length && (
        <section className="card"><h2>{t("platform.ourInvoices")}</h2>
          <table className="table"><thead><tr><th>{t("platform.period")}</th><th>{t("platform.amount")}</th><th>{t("platform.dueOn")}</th><th>{t("platform.status")}</th></tr></thead>
            <tbody>{invoices.data.map((i) => <tr key={i.id}><td><bdi dir="ltr">{i.period}</bdi></td><td>{formatMoney(i.amount!, i18n.language)}</td><td>{date(i.dueOn)}</td><td>{t(`platform.invoiceStatus.${i.status}`)}</td></tr>)}</tbody></table>
        </section>
      )}
    </>
  );
}
