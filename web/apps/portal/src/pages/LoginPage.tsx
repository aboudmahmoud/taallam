import { useEffect, useState, type FormEvent } from "react";
import { applyTheme } from "../lib/theme";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { api, ApiError, tokens, unwrap } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import type { TokenResponse } from "../auth/tokenStore";
import { localized } from "../i18n";
import { normalizePhone } from "../lib/phone";
import { LanguageToggle } from "./LanguageToggle";
import { StageEntry } from "./StageEntry";

type Method = "otp" | "password";

function errorKey(e: unknown): string {
  if (e instanceof ApiError) return e.status === 404 ? "tenant-not-found" : e.code;
  if (e instanceof TypeError) return "network";
  return "unknown";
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

export function LoginPage() {
  const { t, i18n } = useTranslation();
  const { signedIn } = useAuth();
  const initialTenant = new URLSearchParams(window.location.search).get("tenant") ?? tokens.tenantCode ?? "";
  const [tenantInput, setTenantInput] = useState(initialTenant);
  const [tenantCode, setTenantCode] = useState(initialTenant);
  const [method, setMethod] = useState<Method>("otp");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  // Which sign-in this server offers (ADR-0024); one that does not answer is treated as the ordinary kind.
  const mode = useQuery({
    queryKey: ["sign-in-mode"],
    retry: false,
    staleTime: Infinity,
    queryFn: async () => unwrap(await api.GET("/api/v1/public/sign-in-mode")),
  });
  const accounts = mode.data?.mode === "STAGE" ? (mode.data.accounts ?? []) : [];
  const [ordinary, setOrdinary] = useState(false);
  const beta = mode.data?.mode === "BETA";

  const branding = useQuery({
    queryKey: ["branding", tenantCode],
    enabled: tenantCode.length >= 3,
    retry: false,
    queryFn: async () => unwrap(await api.GET("/api/v1/public/tenants/{code}/branding", { params: { path: { code: tenantCode } } })),
  });

  useEffect(() => {
    applyTheme(branding.data?.primaryColor);
  }, [branding.data]);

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

  const finish = (pair: TokenResponse) => signedIn(tenantCode, pair);

  if (mode.isPending) return <AuthCard title={t("app.name")} subtitle={t("common.loading")}>{null}</AuthCard>;
  if (accounts.length > 0 && !ordinary) {
    return (
      <AuthCard title={t("login.stageTitle")} subtitle={t("app.tagline")}>
        <StageEntry accounts={accounts} busy={busy} run={run} onDone={signedIn} />
        {error && <p role="alert" className="error">{t(`errors.${error}`, { defaultValue: t("errors.unknown") })}</p>}
        <button type="button" className="link" onClick={() => setOrdinary(true)}>{t("login.ordinary")}</button>
      </AuthCard>
    );
  }
  const back = accounts.length > 0 && <button type="button" className="link" onClick={() => { setOrdinary(false); setError(null); }}>{t("login.back")}</button>;

  if (!branding.data) {
    return (
      <AuthCard title={t("app.name")} subtitle={t("login.title")} beta={beta}>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            setTenantCode(tenantInput.trim().toLowerCase());
          }}
        >
          <div className="field">
            <label htmlFor="tenant-code">{t("login.tenantCode")}</label>
            <input id="tenant-code" aria-describedby="tenant-hint" value={tenantInput} onChange={(e) => setTenantInput(e.target.value)} autoComplete="organization" dir="ltr" required minLength={3} />
            <small id="tenant-hint">{t("login.tenantHint")}</small>
          </div>
          {branding.isError && <p role="alert" className="error">{t(`errors.${errorKey(branding.error)}`)}</p>}
          <button type="submit" className="primary" disabled={branding.isFetching}>
            {branding.isFetching ? t("common.loading") : t("login.continue")}
          </button>
        </form>
        {back}
      </AuthCard>
    );
  }

  return (
    <AuthCard title={localized(branding.data.name, i18n.language)} subtitle={t("login.title")} beta={beta}>
      <div className="tabs" role="tablist">
        {(["otp", "password"] as const).map((m) => (
          <button key={m} role="tab" aria-selected={method === m} className={method === m ? "tab active" : "tab"} onClick={() => { setMethod(m); setError(null); }}>
            {t(m === "otp" ? "login.methodOtp" : "login.methodPassword")}
          </button>
        ))}
      </div>
      {method === "otp" ? (
        <OtpForm tenantCode={tenantCode} busy={busy} run={run} onDone={finish} onInvalidPhone={() => setError("invalid-phone")} />
      ) : (
        <PasswordForm tenantCode={tenantCode} busy={busy} run={run} onDone={finish} needsTotp={error === "mfa-required" || error === "mfa-invalid"} />
      )}
      {error && <p role="alert" className="error">{t(`errors.${error}`, { defaultValue: t("errors.unknown") })}</p>}
      <button className="link" onClick={() => { setTenantCode(""); setTenantInput(""); }}>
        {t("login.changeTenant")}
      </button>
      {back}
    </AuthCard>
  );
}

interface FormProps {
  tenantCode: string;
  busy: boolean;
  run: (fn: () => Promise<void>) => Promise<void>;
  onDone: (pair: TokenResponse) => void;
}

function OtpForm({ tenantCode, busy, run, onDone, onInvalidPhone }: FormProps & { onInvalidPhone: () => void }) {
  const { t, i18n } = useTranslation();
  const [phone, setPhone] = useState("");
  const [challenge, setChallenge] = useState<{ id: string; destination: string; shown: boolean } | null>(null);
  const [code, setCode] = useState("");
  const [resendIn, setResendIn] = useCountdown(0);

  const send = (destination: string) =>
    run(async () => {
      const res = unwrap(await api.POST("/api/v1/auth/otp/request", { body: { tenantCode, destination, channel: "SMS", purpose: "LOGIN", locale: i18n.language as "ar" | "en" } }));
      // Outside production the server gives the code back, so nobody waits for a message (ADR-0024).
      setChallenge({ id: res.challengeId!, destination, shown: !!res.code });
      setCode(res.code ?? "");
      setResendIn(res.resendAfterSeconds ?? 60);
    });

  const onSend = (e: FormEvent) => {
    e.preventDefault();
    const normalized = normalizePhone(phone);
    if (!normalized) return onInvalidPhone();
    void send(normalized);
  };

  const onVerify = (e: FormEvent) => {
    e.preventDefault();
    void run(async () => {
      onDone(unwrap(await api.POST("/api/v1/auth/token", { body: { grantType: "otp", tenantCode, challengeId: challenge!.id, code, deviceName: navigator.userAgent.slice(0, 120) } })));
    });
  };

  if (!challenge) {
    return (
      <form onSubmit={onSend}>
        <label className="field">
          <span>{t("login.phone")}</span>
          <input type="tel" inputMode="tel" dir="ltr" autoComplete="tel" placeholder={t("login.phonePlaceholder")} value={phone} onChange={(e) => setPhone(e.target.value)} required />
        </label>
        <button type="submit" className="primary" disabled={busy}>{t("login.sendCode")}</button>
      </form>
    );
  }
  return (
    <form onSubmit={onVerify}>
      <p className="hint">{challenge.shown ? t("login.betaCode") : t("login.codeSentTo", { destination: challenge.destination })}</p>
      <label className="field">
        <span>{t("login.code")}</span>
        <input inputMode="numeric" dir="ltr" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))} required autoFocus />
      </label>
      <button type="submit" className="primary" disabled={busy || code.length !== 6}>{t("login.verify")}</button>
      <button type="button" className="link" disabled={busy || resendIn > 0} onClick={() => void send(challenge.destination)}>
        {resendIn > 0 ? t("login.resendIn", { seconds: resendIn }) : t("login.resend")}
      </button>
    </form>
  );
}

function PasswordForm({ tenantCode, busy, run, onDone, needsTotp }: FormProps & { needsTotp: boolean }) {
  const { t } = useTranslation();
  const [login, setLogin] = useState("");
  const [password, setPassword] = useState("");
  const [totpCode, setTotpCode] = useState("");

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    const normalized = normalizePhone(login);
    void run(async () => {
      onDone(
        unwrap(
          await api.POST("/api/v1/auth/token", {
            body: { grantType: "password", tenantCode, login: normalized ?? login.trim(), password, totpCode: totpCode || undefined, deviceName: navigator.userAgent.slice(0, 120) },
          }),
        ),
      );
    });
  };

  return (
    <form onSubmit={onSubmit}>
      <label className="field">
        <span>{t("login.login")}</span>
        <input dir="ltr" autoComplete="username" value={login} onChange={(e) => setLogin(e.target.value)} required />
      </label>
      <label className="field">
        <span>{t("login.password")}</span>
        <input type="password" dir="ltr" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />
      </label>
      {needsTotp && (
        <label className="field">
          <span>{t("login.totp")}</span>
          <input inputMode="numeric" dir="ltr" autoComplete="one-time-code" maxLength={6} value={totpCode} onChange={(e) => setTotpCode(e.target.value.replace(/\D/g, ""))} autoFocus />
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
