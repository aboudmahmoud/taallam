import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";
import { formatMoney, parseMoney, toDecimal } from "../../lib/money";

type Expense = Schemas["Expense"];
type Category = Schemas["ExpenseCategory"];
type Run = Schemas["PayrollRun"];
type Settings = Schemas["FinanceSettings"];

/** Expenses with approval, payroll runs and the late-fee policy (R19.6, R22.1–R22.2). */
export function OfficeTab() {
  const { can } = useAuth();
  return (
    <>
      {can("finance:expense:view") && <Expenses />}
      {can("finance:payroll:view") && <Payroll />}
      {can("finance:fee:view") && <Policy />}
    </>
  );
}

function Expenses() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const date = useDateFormat();
  const qc = useQueryClient();
  const { branchId } = useBranch();
  const monthStart = `${today().slice(0, 8)}01`;
  const categories = useQuery({ queryKey: ["expense-categories"], queryFn: async () => unwrap(await api.GET("/api/v1/expense-categories")) as Category[] });
  const expenses = useQuery({
    queryKey: ["expenses", monthStart],
    queryFn: async () => unwrap(await api.GET("/api/v1/expenses", { params: { query: { from: monthStart, to: today() } } })) as Expense[],
  });
  const [categoryId, setCategory] = useState("");
  const [newCategory, setNewCategory] = useState("");
  const [amount, setAmount] = useState("");
  const [spentOn, setSpentOn] = useState(today());
  const [description, setDescription] = useState("");
  const refresh = () => { for (const k of ["expenses", "expense-categories"]) void qc.invalidateQueries({ queryKey: [k] }); };
  const addCategory = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/expense-categories", { body: { name: { ar: newCategory.trim() } } })) as Category,
    onSuccess: (c) => { setCategory(c.id!); setNewCategory(""); refresh(); },
  });
  const create = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/expenses", { body: { branchId: branchId!, categoryId, amount: { amountMinor: parseMoney(amount)!, currency: "EGP" }, spentOn, description: description || undefined } })),
    onSuccess: () => { setAmount(""); setDescription(""); refresh(); },
  });
  const review = useMutation({
    mutationFn: async ({ id, decision }: { id: string; decision: "APPROVE" | "REJECT" }) =>
      unwrap(await api.POST("/api/v1/expenses/{id}/review", { params: { path: { id } }, body: { decision } })),
    onSuccess: refresh,
  });
  const categoryName = (id: string) => localized(categories.data?.find((c) => c.id === id)?.name, i18n.language);
  return (
    <section className="card">
      <h2>{t("finance.office.expenses")}</h2>
      <QueryState query={expenses}>
        <table className="table">
          <thead><tr><th>{t("finance.office.spentOn")}</th><th>{t("finance.office.category")}</th><th>{t("finance.amount")}</th><th>{t("finance.office.description")}</th><th>{t("finance.invoice.status")}</th><th /></tr></thead>
          <tbody>
            {expenses.data?.map((e) => (
              <tr key={e.id}>
                <td>{date(e.spentOn)}</td>
                <td>{categoryName(e.categoryId)}</td>
                <td>{formatMoney(e.amount, i18n.language)}</td>
                <td>{e.description}</td>
                <td><span className="badge">{t(`finance.expenseStatus.${e.status}`)}</span></td>
                <td>
                  {e.status === "PENDING" && can("finance:expense:approve") && (
                    <span className="row">
                      <button onClick={() => review.mutate({ id: e.id!, decision: "APPROVE" })}>{t("finance.approve")}</button>
                      <button className="secondary" onClick={() => review.mutate({ id: e.id!, decision: "REJECT" })}>{t("finance.reject")}</button>
                    </span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      <ErrorText error={review.error} />
      {can("finance:expense:create") && (
        <form onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
          <div className="row end">
            <label className="field">
              <span>{t("finance.office.category")}</span>
              <select required value={categoryId} onChange={(e) => setCategory(e.target.value)}>
                <option value="" />
                {categories.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}
              </select>
            </label>
            <label className="field"><span>{t("finance.office.newCategory")}</span><input value={newCategory} onChange={(e) => setNewCategory(e.target.value)} /></label>
            <button type="button" className="secondary" disabled={!newCategory.trim()} onClick={() => addCategory.mutate()}>{t("common.add")}</button>
          </div>
          <div className="row end">
            <label className="field"><span>{t("finance.amount")}</span><input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></label>
            <label className="field"><span>{t("finance.office.spentOn")}</span><input type="date" max={today()} value={spentOn} onChange={(e) => setSpentOn(e.target.value)} /></label>
            <label className="field grow"><span>{t("finance.office.description")}</span><input value={description} onChange={(e) => setDescription(e.target.value)} /></label>
            <button type="submit" disabled={!categoryId || !parseMoney(amount) || !branchId || create.isPending}>{t("finance.office.record")}</button>
          </div>
          <ErrorText error={create.error ?? addCategory.error} />
        </form>
      )}
    </section>
  );
}

function Payroll() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const { branchId } = useBranch();
  const runs = useQuery({ queryKey: ["payroll-runs"], queryFn: async () => unwrap(await api.GET("/api/v1/payroll-runs")) as Run[] });
  const [period, setPeriod] = useState(today().slice(0, 7));
  const [open, setOpen] = useState<string | null>(null);
  const prepare = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/payroll-runs", { body: { period, branchId: branchId ?? undefined } })) as Run,
    onSuccess: (r) => { setOpen(r.id ?? null); void qc.invalidateQueries({ queryKey: ["payroll-runs"] }); },
  });
  const act = useMutation({
    mutationFn: async ({ id, action }: { id: string; action: "APPROVE" | "POST" | "RETURN" }) =>
      unwrap(await api.POST("/api/v1/payroll-runs/{id}/workflow", { params: { path: { id } }, body: { action } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["payroll-runs"] }),
  });
  const shown = runs.data?.find((r) => r.id === open);
  return (
    <section className="card">
      <h2>{t("finance.office.payroll")}</h2>
      <QueryState query={runs}>
        <table className="table">
          <thead><tr><th>{t("finance.office.period")}</th><th>{t("finance.invoice.status")}</th><th>{t("finance.office.net")}</th><th /></tr></thead>
          <tbody>
            {runs.data?.map((r) => (
              <tr key={r.id}>
                <td><button className="link" onClick={() => setOpen(r.id ?? null)}>{r.period}</button></td>
                <td><span className="badge">{t(`finance.payrollStatus.${r.status}`)}</span></td>
                <td>{formatMoney(r.total, i18n.language)}</td>
                <td className="row">
                  {can("finance:payroll:approve") && r.status === "DRAFT" && <button onClick={() => act.mutate({ id: r.id!, action: "APPROVE" })}>{t("finance.approve")}</button>}
                  {can("finance:payroll:approve") && r.status === "APPROVED" && (
                    <>
                      <button onClick={() => act.mutate({ id: r.id!, action: "POST" })}>{t("finance.office.post")}</button>
                      <button className="secondary" onClick={() => act.mutate({ id: r.id!, action: "RETURN" })}>{t("finance.office.return")}</button>
                    </>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      <ErrorText error={act.error} />
      {shown && (
        <table className="table" aria-label={shown.period}>
          <thead><tr>{["staff", "base", "sessions", "sessionsPay", "deductions", "net"].map((c) => <th key={c}>{t(`finance.office.line.${c}`)}</th>)}</tr></thead>
          <tbody>
            {shown.lines?.map((l) => (
              <tr key={l.staffId}>
                <td>{l.staffId?.slice(0, 8)}</td>
                <td>{formatMoney(l.base, i18n.language)}</td>
                <td>{l.sessions}</td>
                <td>{formatMoney(l.sessionsPay, i18n.language)}</td>
                <td>{formatMoney(l.deductions, i18n.language)}</td>
                <td><strong>{formatMoney(l.net, i18n.language)}</strong></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {can("finance:payroll:create") && (
        <form className="row end" onSubmit={(e) => { e.preventDefault(); prepare.mutate(); }}>
          <label className="field"><span>{t("finance.office.period")}</span><input type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></label>
          <button type="submit" disabled={!/^\d{4}-\d{2}$/.test(period) || prepare.isPending}>{t("finance.office.prepare")}</button>
          <ErrorText error={prepare.error} />
        </form>
      )}
    </section>
  );
}

function Policy() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const settings = useQuery({ queryKey: ["finance-settings"], queryFn: async () => unwrap(await api.GET("/api/v1/finance/settings")) as Settings });
  const [draft, setDraft] = useState<{ fee: string; grace: string; remind: string; footer: string } | null>(null);
  const value = draft ?? (settings.data
    ? { fee: toDecimal(settings.data.lateFee.amountMinor), grace: String(settings.data.lateFeeGraceDays), remind: String(settings.data.reminderDaysBefore), footer: settings.data.receiptFooter ?? "" }
    : null);
  const save = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.PUT("/api/v1/finance/settings", {
          body: { lateFee: { amountMinor: parseMoney(value!.fee) ?? 0, currency: "EGP" }, lateFeeGraceDays: Number(value!.grace), reminderDaysBefore: Number(value!.remind), receiptFooter: value!.footer || undefined },
        }),
      ),
    onSuccess: () => { setDraft(null); void qc.invalidateQueries({ queryKey: ["finance-settings"] }); },
  });
  return (
    <section className="card">
      <h2>{t("finance.office.policy")}</h2>
      <QueryState query={settings}>
        {value && (
          <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
            <fieldset disabled={!can("finance:fee:create")} className="row end">
              <label className="field"><span>{t("finance.office.lateFee")}</span><input inputMode="decimal" value={value.fee} onChange={(e) => setDraft({ ...value, fee: e.target.value })} /></label>
              <label className="field"><span>{t("finance.office.grace")}</span><input type="number" min={0} value={value.grace} onChange={(e) => setDraft({ ...value, grace: e.target.value })} /></label>
              <label className="field"><span>{t("finance.office.remind")}</span><input type="number" min={0} value={value.remind} onChange={(e) => setDraft({ ...value, remind: e.target.value })} /></label>
              <label className="field grow"><span>{t("finance.office.footer")}</span><input maxLength={200} value={value.footer} onChange={(e) => setDraft({ ...value, footer: e.target.value })} /></label>
              <button type="submit" disabled={!draft || parseMoney(value.fee) == null || save.isPending}>{t("common.save")}</button>
            </fieldset>
            <ErrorText error={save.error} />
          </form>
        )}
      </QueryState>
    </section>
  );
}
