import { useState, type FormEvent } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery } from "@tanstack/react-query";
import { useNavigate, useSearchParams } from "react-router";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import type { TokenResponse } from "../../auth/tokenStore";
import { ErrorText, QueryState, today } from "../../components/ui";
import { localized } from "../../i18n";
import { normalizePhone } from "../../lib/phone";
import { ageOn, type Offering } from "../../lib/tutoring";
import { LanguageToggle } from "../LanguageToggle";
import { OfferingCard } from "./parts";
import { setSchoolZone } from "../../lib/time";

/** The public catalog (R26.1) at /catalog?tenant=<code>: no account needed to look; booking starts with signup. */
export function CatalogPage() {
  const { t, i18n } = useTranslation();
  const [params] = useSearchParams();
  const tenantCode = (params.get("tenant") ?? "").trim().toLowerCase();
  const [signup, setSignup] = useState(false);
  const branding = useQuery({
    queryKey: ["branding", tenantCode],
    enabled: !!tenantCode,
    retry: false,
    queryFn: async () => {
      const b = unwrap(await api.GET("/api/v1/public/tenants/{code}/branding", { params: { path: { code: tenantCode } } }));
      setSchoolZone(b.timeZone);
      return b;
    },
  });
  const catalog = useQuery({
    queryKey: ["catalog", tenantCode],
    enabled: !!tenantCode,
    retry: false,
    queryFn: async () => unwrap(await api.GET("/api/v1/public/tutoring/catalog", { params: { header: { "X-Tenant-Code": tenantCode } } })) as Offering[],
  });
  return (
    <main className="content public">
      <div className="page-head">
        <h1>{branding.data ? localized(branding.data.name, i18n.language) : t("tutoring.catalog")}</h1>
        <div className="row"><LanguageToggle /><a href={`/?tenant=${encodeURIComponent(tenantCode)}`}>{t("tutoring.haveAccount")}</a></div>
      </div>
      {!tenantCode ? <p className="error" role="alert">{t("errors.tenant-not-found")}</p> : signup ? (
        <Signup tenantCode={tenantCode} onCancel={() => setSignup(false)} />
      ) : (
        <QueryState query={catalog}>
          <p><button onClick={() => setSignup(true)}>{t("tutoring.signupToBook")}</button></p>
          {(catalog.data ?? []).length === 0 && <p className="muted">{t("tutoring.emptyCatalog")}</p>}
          {(catalog.data ?? []).map((o) => <OfferingCard key={o.id} offering={o} />)}
        </QueryState>
      )}
    </main>
  );
}

/** Signup by phone code (R26.2): the fewest details that booking needs; a learner under 18 adds a guardian's number. */
function Signup({ tenantCode, onCancel }: { tenantCode: string; onCancel: () => void }) {
  const { t, i18n } = useTranslation();
  const { signedIn } = useAuth();
  const navigate = useNavigate();
  const [form, setForm] = useState({ phone: "", fullName: "", birthDate: "", guardianPhone: "" });
  const [challenge, setChallenge] = useState<{ id: string; phone: string } | null>(null);
  const [code, setCode] = useState("");
  const [invalid, setInvalid] = useState<string | null>(null);
  const minor = !!form.birthDate && ageOn(form.birthDate, today()) < 18;
  const locale = i18n.language as "ar" | "en";
  const send = useMutation({
    mutationFn: async (phone: string) => {
      const r = unwrap(await api.POST("/api/v1/auth/otp/request", { body: { tenantCode, destination: phone, channel: "SMS", purpose: "SIGNUP", locale } }));
      return { id: r.challengeId!, phone };
    },
    onSuccess: setChallenge,
  });
  const register = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/public/learners/register", {
          body: {
            tenantCode, challengeId: challenge!.id, code, fullName: form.fullName.trim(), birthDate: form.birthDate,
            guardianPhone: minor ? (normalizePhone(form.guardianPhone) ?? undefined) : undefined, locale,
          },
        }),
      ) as TokenResponse,
    onSuccess: (pair) => {
      signedIn(tenantCode, pair);
      void navigate("/tutoring");
    },
  });
  const submit = (e: FormEvent) => {
    e.preventDefault();
    const phone = normalizePhone(form.phone);
    const guardian = minor ? normalizePhone(form.guardianPhone) : null;
    if (!phone) return setInvalid("errors.invalid-phone");
    if (minor && (!guardian || guardian === phone)) return setInvalid("tutoring.guardianPhoneWrong");
    setInvalid(null);
    send.mutate(phone);
  };
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value });
  return (
    <section className="card auth-card">
      <h2>{t("tutoring.signup")}</h2>
      {!challenge ? (
        <form onSubmit={submit}>
          <label className="field"><span>{t("tutoring.fullName")}</span><input required minLength={3} maxLength={120} autoComplete="name" value={form.fullName} onChange={set("fullName")} /></label>
          <label className="field"><span>{t("login.phone")}</span><input required type="tel" dir="ltr" autoComplete="tel" value={form.phone} onChange={set("phone")} /></label>
          <label className="field"><span>{t("tutoring.birthDate")}</span><input required type="date" max={today()} value={form.birthDate} onChange={set("birthDate")} /></label>
          {minor && (
            <>
              <label className="field"><span>{t("tutoring.guardianPhone")}</span><input required type="tel" dir="ltr" value={form.guardianPhone} onChange={set("guardianPhone")} /></label>
              <p className="hint">{t("tutoring.guardianHint")}</p>
            </>
          )}
          {invalid && <p className="error" role="alert">{t(invalid)}</p>}
          <ErrorText error={send.error} />
          <button type="submit" disabled={send.isPending}>{t("login.sendCode")}</button>
          <button type="button" className="link" onClick={onCancel}>{t("common.cancel")}</button>
        </form>
      ) : (
        <form onSubmit={(e) => { e.preventDefault(); register.mutate(); }}>
          <p className="hint">{t("login.codeSentTo", { destination: challenge.phone })}</p>
          <label className="field"><span>{t("login.code")}</span><input required inputMode="numeric" dir="ltr" autoComplete="one-time-code" maxLength={6} value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))} /></label>
          <ErrorText error={register.error} />
          <button type="submit" disabled={register.isPending || code.length !== 6}>{t("tutoring.createAccount")}</button>
          {/* A code works once, so details the server refused are corrected with a new one. */}
          <button type="button" className="link" onClick={() => { setChallenge(null); setCode(""); register.reset(); }}>{t("tutoring.changeDetails")}</button>
        </form>
      )}
    </section>
  );
}
