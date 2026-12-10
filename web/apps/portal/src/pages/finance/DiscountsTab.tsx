import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { ErrorText, NameFields, QueryState } from "../../components/ui";
import { formatMoney } from "../../lib/money";

type Rule = Schemas["DiscountRule"];
type Grant = Schemas["DiscountGrant"];
type Reversal = Schemas["PaymentReversal"];
type Decision = Schemas["ReviewDecision"]["decision"];

/** Discount rules, discount requests and the approvals queue (four-eyes: R19.3, R20.5). */
export function DiscountsTab() {
  const { can } = useAuth();
  return (
    <>
      <Rules />
      <Grants />
      {can("finance:payment:reverse-approve") && <Reversals />}
    </>
  );
}

function Rules() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const rules = useQuery({ queryKey: ["discount-rules"], queryFn: async () => unwrap(await api.GET("/api/v1/discount-rules")) as Rule[] });
  const [kind, setKind] = useState<Rule["kind"]>("SIBLING");
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [valueType, setValueType] = useState<Rule["valueType"]>("PERCENT");
  const [value, setValue] = useState("10");
  const [from, setFrom] = useState("2");
  const [requiresApproval, setRequiresApproval] = useState(true);
  const create = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/discount-rules", {
          body: { kind, name, valueType, value: Number(value), requiresApproval, conditions: kind === "SIBLING" ? { siblingOrderFrom: Number(from) } : {} },
        }),
      ),
    onSuccess: () => { setName({ ar: "" }); void qc.invalidateQueries({ queryKey: ["discount-rules"] }); },
  });
  return (
    <section className="card">
      <h2>{t("finance.discounts.rules")}</h2>
      <QueryState query={rules}>
        <table className="table">
          <thead><tr><th>{t("common.name")}</th><th>{t("finance.discounts.kind")}</th><th>{t("finance.discounts.value")}</th><th>{t("finance.discounts.approval")}</th></tr></thead>
          <tbody>
            {rules.data?.map((r) => (
              <tr key={r.id}>
                <td>{localized(r.name, i18n.language)}</td>
                <td>{t(`finance.discountKind.${r.kind}`)}</td>
                <td>{r.valueType === "PERCENT" ? `${r.value}%` : r.value}</td>
                <td>{r.requiresApproval ? t("finance.discounts.needsApproval") : t("finance.discounts.automatic")}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      {can("finance:discount:create") && (
        <form onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
          <div className="row end">
            <label className="field">
              <span>{t("finance.discounts.kind")}</span>
              <select value={kind} onChange={(e) => setKind(e.target.value as Rule["kind"])}>
                {(["SIBLING", "STAFF_CHILD", "MERIT", "EARLY_PAYMENT", "MANUAL"] as const).map((k) => <option key={k} value={k}>{t(`finance.discountKind.${k}`)}</option>)}
              </select>
            </label>
            <label className="field">
              <span>{t("finance.discounts.valueType")}</span>
              <select value={valueType} onChange={(e) => setValueType(e.target.value as Rule["valueType"])}>
                <option value="PERCENT">%</option>
                <option value="FIXED">{t("finance.discounts.fixed")}</option>
              </select>
            </label>
            <label className="field"><span>{t("finance.discounts.value")}</span><input inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} /></label>
            {kind === "SIBLING" && <label className="field"><span>{t("finance.discounts.siblingFrom")}</span><input type="number" min={2} value={from} onChange={(e) => setFrom(e.target.value)} /></label>}
            <label className="field inline"><input type="checkbox" checked={requiresApproval} onChange={(e) => setRequiresApproval(e.target.checked)} /><span>{t("finance.discounts.needsApproval")}</span></label>
          </div>
          <NameFields value={name} onChange={setName} />
          <button type="submit" disabled={!name.ar.trim() || !(Number(value) > 0) || create.isPending}>{t("common.add")}</button>
          <ErrorText error={create.error} />
        </form>
      )}
    </section>
  );
}

function Review({ onDecide, pending }: { onDecide: (d: Decision, comment?: string) => void; pending: boolean }) {
  const { t } = useTranslation();
  const [comment, setComment] = useState("");
  return (
    <span className="row">
      <input aria-label={t("finance.comment")} placeholder={t("finance.comment")} value={comment} onChange={(e) => setComment(e.target.value)} />
      <button disabled={pending} onClick={() => onDecide("APPROVE", comment || undefined)}>{t("finance.approve")}</button>
      <button className="secondary" disabled={pending} onClick={() => onDecide("REJECT", comment || undefined)}>{t("finance.reject")}</button>
    </span>
  );
}

function Grants() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const grants = useQuery({
    queryKey: ["discount-grants", "PENDING"],
    queryFn: async () => unwrap(await api.GET("/api/v1/discount-grants", { params: { query: { status: "PENDING" } } })) as Grant[],
  });
  const rules = useQuery({ queryKey: ["discount-rules"], queryFn: async () => unwrap(await api.GET("/api/v1/discount-rules")) as Rule[] });
  const ruleName = (id: string) => localized(rules.data?.find((r) => r.id === id)?.name, i18n.language);
  const review = useMutation({
    mutationFn: async ({ id, decision, comment }: { id: string; decision: Decision; comment?: string }) =>
      unwrap(await api.POST("/api/v1/discount-grants/{id}/review", { params: { path: { id } }, body: { decision, comment } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["discount-grants"] }),
  });
  return (
    <section className="card">
      <h2>{t("finance.discounts.pending")}</h2>
      <QueryState query={grants}>
        {grants.data?.length ? (
          <table className="table">
            <thead><tr><th>{t("finance.discounts.rule")}</th><th>{t("finance.student")}</th><th>{t("finance.amount")}</th><th>{t("finance.discounts.justification")}</th><th /></tr></thead>
            <tbody>
              {grants.data.map((g) => (
                <tr key={g.id}>
                  <td>{ruleName(g.ruleId)}</td>
                  <td><a href={`/students/${g.studentId}`}>{t("finance.openStudent")}</a></td>
                  <td>{formatMoney(g.amount, i18n.language)}</td>
                  <td>{g.justification}</td>
                  <td>{can("finance:discount:approve") && <Review pending={review.isPending} onDecide={(decision, comment) => review.mutate({ id: g.id!, decision, comment })} />}</td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : <p className="muted">{t("finance.nothingPending")}</p>}
      </QueryState>
      <ErrorText error={review.error} />
    </section>
  );
}

function Reversals() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const reversals = useQuery({
    queryKey: ["payment-reversals", "REQUESTED"],
    queryFn: async () => unwrap(await api.GET("/api/v1/payment-reversals", { params: { query: { status: "REQUESTED" } } })) as Reversal[],
  });
  const review = useMutation({
    mutationFn: async ({ id, decision, comment }: { id: string; decision: Decision; comment?: string }) =>
      unwrap(await api.POST("/api/v1/payment-reversals/{id}/review", { params: { path: { id } }, body: { decision, comment } })),
    onSuccess: () => { for (const k of ["payment-reversals", "payments", "ledger", "invoices"]) void qc.invalidateQueries({ queryKey: [k] }); },
  });
  return (
    <section className="card">
      <h2>{t("finance.reversals")}</h2>
      <QueryState query={reversals}>
        {reversals.data?.length ? (
          <table className="table">
            <thead><tr><th>{t("finance.reversalKind")}</th><th>{t("finance.amount")}</th><th>{t("finance.reason")}</th><th /></tr></thead>
            <tbody>
              {reversals.data.map((r) => (
                <tr key={r.id}>
                  <td>{t(r.kind === "VOID" ? "finance.void" : "finance.refund")}</td>
                  <td>{formatMoney(r.amount, i18n.language)}</td>
                  <td>{r.reason}</td>
                  <td><Review pending={review.isPending} onDecide={(decision, comment) => review.mutate({ id: r.id!, decision, comment })} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : <p className="muted">{t("finance.nothingPending")}</p>}
      </QueryState>
      <ErrorText error={review.error} />
    </section>
  );
}
