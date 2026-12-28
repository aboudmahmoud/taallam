import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, type Schemas } from "../../api/client";
import { localized } from "../../i18n";
import { BranchPicker, ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";
import { formatMoney } from "../../lib/money";

type Report = Schemas["TabularReport"];
const REPORTS = ["daily-collections", "outstanding", "aging", "revenue-by-fee-type", "discounts", "cashier-reconciliation", "expenses", "payroll"] as const;
type ReportKey = (typeof REPORTS)[number];
const GROUPS: Partial<Record<ReportKey, string[]>> = {
  "daily-collections": ["DAY", "CASHIER", "BRANCH", "STUDENT"],
  outstanding: ["STUDENT", "CLASS", "GRADE", "BRANCH"],
};

/** Finance reports (R22.3) with XLSX and PDF export. */
export function ReportsTab() {
  const { t, i18n } = useTranslation();
  const fmt = useDateFormat();
  const { branches, branchId, setBranchId } = useBranch();
  const monthStart = `${today().slice(0, 8)}01`;
  const [report, setReport] = useState<ReportKey>("daily-collections");
  const [from, setFrom] = useState(monthStart);
  const [to, setTo] = useState(today());
  const [groupBy, setGroupBy] = useState<string>("");
  const [exportError, setExportError] = useState<unknown>(null);
  const groups = GROUPS[report];
  const query = { from, to, branchId: branchId ?? undefined, groupBy: (groups && groupBy ? groupBy : undefined) as never };
  const data = useQuery({
    queryKey: ["finance-report", report, from, to, branchId, groupBy],
    queryFn: async () => unwrap(await api.GET("/api/v1/finance/reports/{report}", { params: { path: { report }, query } })) as Report,
  });
  const download = async (format: "XLSX" | "PDF") => {
    try {
      setExportError(null);
      const params = new URLSearchParams({ from, to, format, ...(branchId ? { branchId } : {}), ...(groups && groupBy ? { groupBy } : {}) });
      const { blob, fileName } = await fetchBlob(`/api/v1/finance/reports/${report}?${params}`);
      saveBlob(blob, fileName ?? `${report}.${format.toLowerCase()}`);
    } catch (e) {
      setExportError(e);
    }
  };
  const cell = (value: unknown, type: string | undefined, currency: string) =>
    value == null ? "" : type === "MONEY" && typeof value === "number" ? formatMoney({ amountMinor: value, currency }, i18n.language) : /^\d{4}-\d\d-\d\d$/.test(String(value)) ? fmt(String(value)) : String(value);
  // Payment methods nobody used are left out; the exported file keeps every column.
  const columns = data.data?.columns?.filter((c, i) => i < 5 || c.type !== "MONEY" || !data.data.rows?.length || !!data.data.totals?.[c.key!]) ?? [];
  const currency = (data.data as { currency?: string } | undefined)?.currency ?? "EGP";

  return (
    <section className="card">
      <div className="row end">
        <label className="field">
          <span>{t("finance.reports.report")}</span>
          <select value={report} onChange={(e) => { setReport(e.target.value as ReportKey); setGroupBy(""); }}>
            {REPORTS.map((r) => <option key={r} value={r}>{t(`finance.reports.names.${r}`)}</option>)}
          </select>
        </label>
        <label className="field"><span>{t("finance.reports.from")}</span><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="field"><span>{t("finance.reports.to")}</span><input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label>
        {groups && (
          <label className="field">
            <span>{t("finance.reports.groupBy")}</span>
            <select value={groupBy} onChange={(e) => setGroupBy(e.target.value)}>
              <option value="">{t(`finance.reports.groups.${groups[0]}`)}</option>
              {groups.slice(1).map((g) => <option key={g} value={g}>{t(`finance.reports.groups.${g}`)}</option>)}
            </select>
          </label>
        )}
        <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
        <button className="secondary" onClick={() => void download("XLSX")}>{t("finance.reports.xlsx")}</button>
        <button className="secondary" onClick={() => void download("PDF")}>{t("finance.reports.pdf")}</button>
      </div>
      <ErrorText error={exportError} />
      <QueryState query={data}>
        {data.data && (
          <table className="table">
            <thead><tr>{columns.map((c) => <th key={c.key}>{localized(c.label, i18n.language)}</th>)}</tr></thead>
            <tbody>
              {data.data.rows?.map((row, i) => (
                <tr key={i}>{columns.map((c) => <td key={c.key}>{cell(row[c.key!], c.type, currency)}</td>)}</tr>
              ))}
              {!data.data.rows?.length && <tr><td colSpan={columns.length || 1} className="muted">{t("finance.reports.empty")}</td></tr>}
            </tbody>
            {!!data.data.rows?.length && (
              <tfoot>
                <tr>{columns.map((c, i) => <th key={c.key}>{i === 0 ? t("finance.reports.total") : cell(data.data.totals?.[c.key!], c.type, currency)}</th>)}</tr>
              </tfoot>
            )}
          </table>
        )}
      </QueryState>
    </section>
  );
}
