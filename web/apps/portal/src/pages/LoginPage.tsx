import { useEffect, useState, type FormEvent } from "react";
import { applyTheme } from "../lib/theme";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { api, ApiError, unwrap, type Problem, type Schemas } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import type { TokenResponse } from "../auth/tokenStore";
import { localized } from "../i18n";
import { normalizePhone, toLatinDigits } from "../lib/phone";
import { LanguageToggle } from "./LanguageToggle";
import { StageEntry } from "./StageEntry";

type Method = "otp" | "password";

function errorKey(e: unknown): string {
  // A proxy in front of a server that is off answers 5xx without a problem document.
  if (e instanceof ApiError) return e.problem?.code ?? (e.status >= 500 ? "network" : "unknown");
  return e instanceof TypeError ? "network" : "unknown";
}

function useCountdown(seconds: number): [number, (s: number) => void] {
  const [left, setLeft] = useState(seconds);
  useEffect(() => {
    if (left <= 0) return;
    const id = setTimeout(() => setLeft(left - 1), 1000);
    return () => clearTimeout(id);
  }, [left]);
  return [left, setLeft];
}

/** The institution of a link such as /?tenant=al-nour. Only children without a phone need it, for their own login code. */
function linkedTenant(): string {
  return new URLSearchParams(window.location.search).get("tenant")?.trim().toLowerCase() ?? "";
}

/** Sign-in by phone: the server finds the institution, so nobody is asked for a code of it (ADR-0025). */
export function LoginPage() {
  const { t, i18n } = useTranslation();
  const { signedIn } = useAuth();
  const tenant = linkedTenant();
  const [method, setMethod] = useState<Method>("otp");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [ordinary, setOrdinary] = useState(false);

  // Which sign-in this server offers (ADR-0024).
  const mode = useQuery({
    queryKey: ["sign-in-mode"],
    retry: false,
    staleTime: Infinity,
    queryFn: async () => unwrap(await api.GET("/api/v1/public/sign-in-mode")),
  });
  const accounts = mode.data?.mode === "STAGE" ? (mode.data.accounts ?? []) : [];

  const branding = useQuery({
    queryKey: ["branding", tenant],
    enabled: tenant.length >= 3,
    retry: false,
    queryFn: async () => unwrap(await api.GET("/api/v1/public/tenants/{code}/branding", { params: { path: { code: tenant } } })),
  });
  useEffect(() => applyTheme(branding.data?.primaryColor), [branding.data]);

  const run = async (fn: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
    } catch (e) {
      setError(errorKey(e));
    } finally {
      setBusy(false);
    }
  };
  const problem = error && <p role="alert" className="error">{t(`errors.${error}`, { defaultValue: t("errors.unknown") })}</p>;

  if (mode.isPending) return <AuthCard title={t("app.name")} subtitle={t("common.loading")}>{null}</AuthCard>;
  if (mode.isError) {
    return (
      <AuthCard title={t("login.offline")} subtitle={t("login.offlineHint")}>
        <button type="button" className="primary" disabled={mode.isFetching} onClick={() => void mode.refetch()}>{mode.isFetching ? t("common.loading") : t("login.tryAgain")}</button>
      </AuthCard>
    );
  }
  if (accounts.length > 0 && !ordinary) {
    return (
      <AuthCard title={t("login.stageTitle")} subtitle={t("login.stageHint")}>
        <StageEntry accounts={accounts} busy={busy} run={run} onDone={signedIn} />
        {problem}
        <button type="button" className="link" onClick={() => setOrdinary(true)}>{t("login.ordinary")}</button>
      </AuthCard>
    );
  }

  const change = (m: Method) => { setMethod(m); setError(null); };
  return (
    <AuthCard title={branding.data ? localized(branding.data.name, i18n.language) : t("login.title")} subtitle={t(method === "otp" ? "login.phoneHint" : "login.passwordHint")} beta={mode.data.mode === "BETA"}>
      {method === "otp" ? (
        <PhoneForm busy={busy} run={run} onDone={signedIn} onProblem={setError} />
      ) : (
        <PasswordForm tenant={branding.data ? tenant : ""} busy={busy} run={run} onDone={signedIn} onProblem={setError} needsTotp={error === "mfa-required" || error === "mfa-invalid"} />
      )}
      {problem}
      <button type="button" className="link" onClick={() => change(method === "otp" ? "password" : "otp")}>{t(method === "otp" ? "login.usePassword" : "login.usePhone")}</button>
      {accounts.length > 0 && <button type="button" className="link" onClick={() => { setOrdinary(false); setError(null); }}>{t("login.back")}</button>}
    </AuthCard>
  );
}

interface FormProps {
  busy: boolean;
  run: (fn: () => Promise<void>) => Promise<void>;
  onDone: (tenantCode: string, pair: TokenResponse) => void;
  onProblem: (error: string) => void;
}

const deviceName = () => navigator.userAgent.slice(0, 120);

/** Phone, then the code, then (only for who has several) which account. */
function PhoneForm({ busy, run, onDone, onProblem }: FormProps) {
  const { t, i18n } = useTranslation();
  const [phone, setPhone] = useState("");
  const [challenge, setChallenge] = useState<{ id: string; phone: string; shown: boolean } | null>(null);
  const [code, setCode] = useState("");
  const [choices, setChoices] = useState<Schemas["QuickAccount"][]>([]);
  const [resendIn, setResendIn] = useCountdown(0);

  const send = (to: string) =>
    run(async () => {
      const res = unwrap(await api.POST("/api/v1/auth/phone/request", { body: { phone: to, locale: i18n.language as "ar" | "en" } }));
      // Outside production the server gives the code back, so nobody waits for a message (ADR-0024).
      setChallenge({ id: res.challengeId!, phone: to, shown: !!res.code });
      setCode(res.code ?? "");
      setResendIn(res.resendAfterSeconds ?? 60);
    });

  const open = async (a: Schemas["QuickAccount"]) =>
    onDone(a.tenantCode, unwrap(await api.POST("/api/v1/auth/token", { body: { grantType: "phone", tenantCode: a.tenantCode, challengeId: challenge!.id, code, userId: a.userId, deviceName: deviceName() } })));

  if (choices.length > 0) {
    return (
      <div className="stage-entry">
        <p className="hint">{t("login.chooseAccount")}</p>
        <div className="choice-grid people">
          {choices.map((a) => (
            <button type="button" key={a.userId} disabled={busy} onClick={() => void run(() => open(a))}>
              <strong>{localized(a.tenantName, i18n.language)}</strong>
              <small>{t(`roles.${a.roleKey}`, { defaultValue: localized(a.roleName, i18n.language) })}</small>
            </button>
          ))}
        </div>
      </div>
    );
  }
  if (!challenge) {
    return (
      <form
        onSubmit={(e: FormEvent) => {
          e.preventDefault();
          const to = normalizePhone(phone);
          if (to) void send(to);
          else onProblem("invalid-phone");
        }}
      >
        <label className="field">
          <span>{t("login.phone")}</span>
          <input type="tel" inputMode="tel" dir="ltr" autoComplete="tel" placeholder={t("login.phonePlaceholder")} value={phone} onChange={(e) => setPhone(e.target.value)} required autoFocus />
        </label>
        <button type="submit" className="primary" disabled={busy}>{t("login.next")}</button>
      </form>
    );
  }
  return (
    <form
      onSubmit={(e: FormEvent) => {
        e.preventDefault();
        void run(async () => {
          const { accounts } = unwrap(await api.POST("/api/v1/auth/phone/accounts", { body: { challengeId: challenge.id, code } }));
          if (accounts.length === 0) throw new ApiError(401, { code: "no-account" } as Problem);
          if (accounts.length === 1) await open(accounts[0]);
          else setChoices(accounts);
        });
      }}
    >
      <p className="hint">{challenge.shown ? t("login.betaCode") : t("login.codeSentTo", { destination: challenge.phone })}</p>
      <label className="field">
        <span>{t("login.code")}</span>
        <input inputMode="numeric" dir="ltr" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} value={code} onChange={(e) => setCode(toLatinDigits(e.target.value).replace(/\D/g, ""))} required autoFocus />
      </label>
      <button type="submit" className="primary" disabled={busy || code.length !== 6}>{t("login.verify")}</button>
      <button type="button" className="link" disabled={busy || resendIn > 0} onClick={() => void send(challenge.phone)}>
        {resendIn > 0 ? t("login.resendIn", { seconds: resendIn }) : t("login.resend")}
      </button>
      <button type="button" className="link" onClick={() => setChallenge(null)}>{t("login.otherPhone")}</button>
    </form>
  );
}

/** With a link of the institution any login works; without one it is the phone, which tells the institution. */
function PasswordForm({ tenant, busy, run, onDone, onProblem, needsTotp }: FormProps & { tenant: string; needsTotp: boolean }) {
  const { t } = useTranslation();
  const [login, setLogin] = useState("");
  const [password, setPassword] = useState("");
  const [totpCode, setTotpCode] = useState("");

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    const phone = normalizePhone(login);
    if (!phone && !tenant) return onProblem("invalid-phone");
    void run(async () => {
      const pair = unwrap(await api.POST("/api/v1/auth/token", {
        body: { grantType: "password", tenantCode: tenant || undefined, login: phone ?? login.trim(), password, totpCode: totpCode || undefined, deviceName: deviceName() },
      }));
      onDone(pair.tenantCode ?? tenant, pair);
    });
  };

  return (
    <form onSubmit={onSubmit}>
      <label className="field">
        <span>{t(tenant ? "login.login" : "login.phone")}</span>
        <input dir="ltr" autoComplete="username" placeholder={tenant ? undefined : t("login.phonePlaceholder")} value={login} onChange={(e) => setLogin(e.target.value)} required autoFocus />
      </label>
      <label className="field">
        <span>{t("login.password")}</span>
        <input type="password" dir="ltr" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />
      </label>
      {needsTotp && (
        <label className="field">
          <span>{t("login.totp")}</span>
          <input inputMode="numeric" dir="ltr" autoComplete="one-time-code" maxLength={6} value={totpCode} onChange={(e) => setTotpCode(toLatinDigits(e.target.value).replace(/\D/g, ""))} autoFocus />
        </label>
      )}
      <button type="submit" className="primary" disabled={busy}>{t("login.submit")}</button>
    </form>
  );
}

function AuthCard({ title, subtitle, beta = false, children }: { title: string; subtitle: string; beta?: boolean; children: React.ReactNode }) {
  const { t } = useTranslation();
  return (
    <main className="auth-page">
      <aside className="auth-art" aria-hidden>
        <strong>{t("app.name")}</strong>
        <p className="pitch">{t("login.pitch")}</p>
        <p>{t("login.pitchMore")}</p>
      </aside>
      <section className="auth-card">
        {beta && <p className="badge warn">{t("login.betaBadge")}</p>}
        <header>
          <h1>{title}</h1>
          <p className="muted">{subtitle}</p>
        </header>
        {children}
        <footer><LanguageToggle /></footer>
      </section>
    </main>
  );
}
