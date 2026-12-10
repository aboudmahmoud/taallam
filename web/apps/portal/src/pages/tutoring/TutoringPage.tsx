import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, ApiError, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState } from "../../components/ui";
import { localized } from "../../i18n";
import { formatMoney } from "../../lib/money";
import { cancellable, holdMinutesLeft, startPayment, type Booking, type LearnerProfile, type TutoringSession } from "../../lib/tutoring";
import { OfferingCard, QrCode, useOfferings, useSessionTime } from "./parts";
import { DeskTab, OfferingsTab, SettlementsTab } from "./StaffTabs";

type Tab = "book" | "mine" | "offerings" | "desk" | "settlements";

/** Tutoring (M26): learners and guardians book seats; the centre runs offerings, the check-in desk and settlements. */
export function TutoringPage() {
  const { t } = useTranslation();
  const { can, me } = useAuth();
  const scope = me?.activeContext?.scopeType;
  const learner = scope === "SELF" || scope === "CHILDREN";
  const tabs: Tab[] = learner
    ? ["book", "mine"]
    : [
        "offerings",
        ...(can("tutoring:booking:check-in") ? (["desk"] as Tab[]) : []),
        ...(can("tutoring:settlement:view") ? (["settlements"] as Tab[]) : []),
      ];
  const [tab, setTab] = useState<Tab>(tabs[0]);
  return (
    <>
      <div className="page-head"><h1>{t("tutoring.title")}</h1></div>
      {scope === "SELF" && <GuardianConsent />}
      <div className="tabs" role="tablist">
        {tabs.map((k) => (
          <button key={k} role="tab" aria-selected={tab === k} className={`tab${tab === k ? " active" : ""}`} onClick={() => setTab(k)}>{t(`tutoring.tabs.${k}`)}</button>
        ))}
      </div>
      {tab === "book" && <BookTab onBooked={() => setTab("mine")} />}
      {tab === "mine" && <MineTab />}
      {tab === "offerings" && <OfferingsTab />}
      {tab === "desk" && <DeskTab />}
      {tab === "settlements" && <SettlementsTab />}
    </>
  );
}

/** An external learner under 18 enters the code their guardian received (C14). Enrolled students have no such profile. */
function GuardianConsent() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [code, setCode] = useState("");
  const profile = useQuery({
    queryKey: ["tutoring", "learner"],
    retry: false,
    queryFn: async () => {
      try {
        return unwrap(await api.GET("/api/v1/tutoring/learners/me")) as LearnerProfile;
      } catch (e) {
        if (e instanceof ApiError && e.status === 404) return null;
        throw e;
      }
    },
  });
  const save = (p: LearnerProfile) => qc.setQueryData(["tutoring", "learner"], p);
  const confirm = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/tutoring/learners/me/guardian-consent", { body: { code } })) as LearnerProfile,
    onSuccess: save,
  });
  const resend = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/tutoring/learners/me/guardian-consent/resend")) as LearnerProfile,
    onSuccess: save,
  });
  if (profile.data?.guardianConsent !== "PENDING") return null;
  return (
    <section className="card" aria-label={t("tutoring.consentTitle")}>
      <h2>{t("tutoring.consentTitle")}</h2>
      <p>{t("tutoring.consentText")} <bdi dir="ltr">{profile.data.guardianPhone}</bdi></p>
      <form className="row" onSubmit={(e) => { e.preventDefault(); confirm.mutate(); }}>
        <label className="field inline"><span>{t("tutoring.consentCode")}</span><input required inputMode="numeric" dir="ltr" maxLength={6} value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))} /></label>
        <button type="submit" disabled={confirm.isPending || code.length !== 6}>{t("tutoring.consentConfirm")}</button>
        <button type="button" className="link" disabled={resend.isPending} onClick={() => resend.mutate()}>{t("login.resend")}</button>
      </form>
      <ErrorText error={confirm.error ?? resend.error} />
    </section>
  );
}

function BookTab({ onBooked }: { onBooked: () => void }) {
  const { t, i18n } = useTranslation();
  const { me, can } = useAuth();
  const qc = useQueryClient();
  const offerings = useOfferings();
  const parent = me?.activeContext?.scopeType === "CHILDREN";
  const canPay = can("finance:payment:pay-online");
  const [learnerId, setLearnerId] = useState("");
  const [payAt, setPayAt] = useState<"ONLINE" | "CENTER">(canPay ? "ONLINE" : "CENTER");
  const children = useQuery({
    queryKey: ["tutoring", "children"],
    enabled: parent,
    queryFn: async () => (unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 50 } } })) as { items?: Schemas["Student"][] }).items ?? [],
  });
  const child = learnerId || (children.data?.length === 1 ? children.data[0].id! : "");
  // One key per session and choice, so a repeated tap after a lost answer returns the same booking.
  const keys = useRef(new Map<string, string>());
  const book = useMutation({
    mutationFn: async (s: TutoringSession) => {
      const attempt = `${s.id}:${child}:${payAt}`;
      const key = keys.current.get(attempt) ?? crypto.randomUUID();
      keys.current.set(attempt, key);
      return unwrap(
        await api.POST("/api/v1/tutoring/bookings", {
          params: { header: { "Idempotency-Key": key } },
          body: { sessionId: s.id!, learnerId: parent ? child : undefined, payAt },
        }),
      ) as Booking;
    },
    onSuccess: () => {
      keys.current.clear();
      void qc.invalidateQueries({ queryKey: ["tutoring"] });
      onBooked();
    },
  });
  return (
    <>
      <div className="row">
        {parent && (
          <label className="field inline">
            <span>{t("tutoring.child")}</span>
            <select value={child} onChange={(e) => setLearnerId(e.target.value)}>
              <option value="">{t("tutoring.chooseChild")}</option>
              {(children.data ?? []).map((c) => <option key={c.id} value={c.id}>{localized(c.fullName, i18n.language)}</option>)}
            </select>
          </label>
        )}
        {canPay && (
          <label className="field inline">
            <span>{t("tutoring.payment")}</span>
            <select value={payAt} onChange={(e) => setPayAt(e.target.value as "ONLINE" | "CENTER")}>
              <option value="ONLINE">{t("tutoring.payAt.ONLINE")}</option>
              <option value="CENTER">{t("tutoring.payAt.CENTER")}</option>
            </select>
          </label>
        )}
      </div>
      <ErrorText error={book.error} />
      <QueryState query={offerings}>
        {(offerings.data ?? []).length === 0 && <p className="muted">{t("tutoring.emptyCatalog")}</p>}
        {(offerings.data ?? []).map((o) => (
          <OfferingCard
            key={o.id}
            offering={o}
            action={(s) => <button disabled={book.isPending || (parent && !child)} onClick={() => book.mutate(s)}>{t(s.seatsLeft ? "tutoring.book" : "tutoring.joinWaitlist")}</button>}
          />
        ))}
      </QueryState>
    </>
  );
}

function MineTab() {
  const { t } = useTranslation();
  // A hold runs out and a payment confirms in the background, so the list refreshes itself while open.
  const list = useQuery({
    queryKey: ["tutoring", "mine"],
    refetchInterval: 30_000,
    queryFn: async () => unwrap(await api.GET("/api/v1/tutoring/bookings", { params: { query: { mine: true } } })) as Booking[],
  });
  return (
    <QueryState query={list}>
      {(list.data ?? []).length === 0 ? <p className="muted">{t("tutoring.noBookings")}</p> : (list.data ?? []).map((b) => <BookingCard key={b.id} booking={b} />)}
    </QueryState>
  );
}

function BookingCard({ booking: b }: { booking: Booking }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const time = useSessionTime();
  const [now, setNow] = useState(() => Date.now());
  const [asking, setAsking] = useState(false);
  const key = useRef(crypto.randomUUID());
  useEffect(() => {
    const id = setInterval(() => setNow(Date.now()), 10_000);
    return () => clearInterval(id);
  }, []);
  const pay = useMutation({
    mutationFn: () => startPayment(b.invoiceId!, key.current),
    onSuccess: (s) => { if (s.redirectUrl) window.location.assign(s.redirectUrl); },
  });
  const cancel = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/tutoring/bookings/{id}/cancel", { params: { path: { id: b.id! } } })),
    onSuccess: () => {
      setAsking(false);
      void qc.invalidateQueries({ queryKey: ["tutoring"] });
    },
  });
  const title = localized(b.offeringTitle, i18n.language);
  const due = !b.paid && !!b.invoiceId && (b.status === "HELD" || b.status === "CONFIRMED");
  const tone = b.status === "CONFIRMED" || b.status === "ATTENDED" ? "ok" : b.status === "CANCELLED" ? "" : "warn";
  return (
    <section className="card" aria-label={title}>
      <div className="page-head">
        <h2>{title}</h2>
        <span className={`badge ${tone}`}>{t(`tutoring.statuses.${b.status}`)}</span>
      </div>
      <p>{time(b.sessionStartsAt)} — {b.learnerName}</p>
      {(b.packageSessions ?? 1) > 1 && <p className="muted">{t("tutoring.package", { count: b.packageSessions })}</p>}
      {b.status === "WAITLISTED" && <p>{t("tutoring.position", { position: b.waitlistPosition })}</p>}
      {b.status === "HELD" && <p role="status">{t("tutoring.holdLeft", { count: holdMinutesLeft(b, now) })}</p>}
      {b.status === "CANCELLED" && (
        <p className="muted">
          {b.cancelReason && t(`tutoring.reasons.${b.cancelReason}`)}
          {!!b.refund?.amountMinor && ` ${t("tutoring.refund", { amount: formatMoney(b.refund, i18n.language) })}`}
        </p>
      )}
      {b.onlineUrl && <p><a href={b.onlineUrl} target="_blank" rel="noreferrer">{t("tutoring.join")}</a></p>}
      {b.checkInQr && b.status === "CONFIRMED" && (
        <>
          <QrCode value={b.checkInQr} label={t("tutoring.qr")} />
          <p className="muted small">{t("tutoring.qrHint")}</p>
        </>
      )}
      <div className="row">
        {due && can("finance:payment:pay-online") && <button disabled={pay.isPending} onClick={() => pay.mutate()}>{t("tutoring.payNow", { amount: formatMoney(b.price, i18n.language) })}</button>}
        {due && b.status === "CONFIRMED" && <span className="muted">{t("tutoring.payAtDesk")}</span>}
        {cancellable(b, now) && !asking && <button className="secondary" onClick={() => setAsking(true)}>{t("tutoring.cancel")}</button>}
        {asking && (
          <>
            <span>{t("tutoring.cancelAsk")}</span>
            <button className="danger" disabled={cancel.isPending} onClick={() => cancel.mutate()}>{t("tutoring.cancelYes")}</button>
            <button className="secondary" onClick={() => setAsking(false)}>{t("tutoring.cancelNo")}</button>
          </>
        )}
      </div>
      {pay.data?.referenceCode && <p role="status">{t("tutoring.reference")} <bdi dir="ltr">{pay.data.referenceCode}</bdi></p>}
      <ErrorText error={pay.error ?? cancel.error} />
    </section>
  );
}
