import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useAuth } from "../../auth/AuthProvider";
import { CollectTab } from "./CollectTab";
import { FeesTab } from "./FeesTab";
import { DiscountsTab } from "./DiscountsTab";
import { ReportsTab } from "./ReportsTab";
import { OfficeTab } from "./OfficeTab";

type Tab = "collect" | "fees" | "discounts" | "reports" | "office";

/** Finance (M19–M22): the cashier's counter, fee setup, discounts, reports and the back office. */
export function FinancePage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs: Tab[] = [
    ...(can("finance:ledger:view") ? (["collect"] as const) : []),
    ...(can("finance:fee:view") ? (["fees"] as const) : []),
    ...(can("finance:discount:view") ? (["discounts"] as const) : []),
    ...(can("finance:report:view") ? (["reports"] as const) : []),
    ...(can("finance:expense:view") || can("finance:payroll:view") ? (["office"] as const) : []),
  ];
  const [tab, setTab] = useState<Tab>(tabs[0] ?? "collect");
  return (
    <>
      <div className="page-head">
        <h1>{t("finance.title")}</h1>
      </div>
      {tabs.length > 1 && <div className="tabs" role="tablist">
        {tabs.map((x) => (
          <button key={x} role="tab" aria-selected={tab === x} className={tab === x ? "tab active" : "tab"} onClick={() => setTab(x)}>
            {t(`finance.tab.${x}`)}
          </button>
        ))}
      </div>}
      {tab === "collect" && <CollectTab />}
      {tab === "fees" && <FeesTab />}
      {tab === "discounts" && <DiscountsTab />}
      {tab === "reports" && <ReportsTab />}
      {tab === "office" && <OfficeTab />}
    </>
  );
}
