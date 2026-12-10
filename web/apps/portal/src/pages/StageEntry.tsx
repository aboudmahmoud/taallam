import { useState } from "react";
import { useTranslation } from "react-i18next";
import { ArrowLeft } from "lucide-react";
import { api, unwrap, type Schemas } from "../api/client";
import type { TokenResponse } from "../auth/tokenStore";
import { localized } from "../i18n";

type Account = Schemas["QuickAccount"];

/** One account of each role: several students of a demonstration school all show the same screens. */
export function onePerRole(accounts: Account[]): Account[] {
  return accounts.filter((a, i) => accounts.findIndex((b) => b.tenantCode === a.tenantCode && b.roleKey === a.roleKey) === i);
}

/** The stage mode's sign-in (ADR-0024): one button, with nothing to type; the demonstration institutions and their roles below it. */
export function StageEntry({ accounts, busy, run, onDone }: {
  accounts: Account[];
  busy: boolean;
  run: (fn: () => Promise<void>) => Promise<void>;
  onDone: (tenantCode: string, pair: TokenResponse) => void;
}) {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const tenants = [...new Map(accounts.map((a) => [a.tenantCode, a.tenantName])).entries()];
  const [tenant, setTenant] = useState(tenants[0][0]);
  const roles = onePerRole(accounts.filter((a) => a.tenantCode === tenant));
  const [first, ...others] = roles;
  const role = (a: Account) => t(`roles.${a.roleKey}`, { defaultValue: localized(a.roleName, lng) });
  const enter = (a: Account) =>
    void run(async () =>
      onDone(a.tenantCode, unwrap(await api.POST("/api/v1/auth/token", { body: { grantType: "quick", tenantCode: a.tenantCode, userId: a.userId, deviceName: navigator.userAgent.slice(0, 120) } }))),
    );

  return (
    <div className="stage-entry">
      <button type="button" className="primary enter" autoFocus disabled={busy} onClick={() => enter(first)}>
        {t("login.submit")} <ArrowLeft aria-hidden className="forward" />
      </button>
      <p className="hint">{t("login.stageHint")}</p>
      <fieldset>
        <legend>{t("login.institutions")}</legend>
        <div className="choice-grid">
          {tenants.map(([code, name]) => (
            <button type="button" key={code} aria-pressed={tenant === code} onClick={() => setTenant(code)}>
              {localized(name, lng)}
            </button>
          ))}
        </div>
      </fieldset>
      {others.length > 0 && (
        <fieldset>
          <legend>{t("login.enterAs")}</legend>
          <div className="choice-grid people">
            {others.map((a) => (
              <button type="button" key={a.userId} disabled={busy} onClick={() => enter(a)}>
                <strong>{role(a)}</strong>
                <small>{a.displayName}</small>
              </button>
            ))}
          </div>
        </fieldset>
      )}
    </div>
  );
}
