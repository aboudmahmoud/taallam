import { useMemo, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import QRCode from "qrcode";
import { api, unwrap } from "../../api/client";
import { localized } from "../../i18n";
import { formatMoney } from "../../lib/money";
import type { Offering, TutoringSession } from "../../lib/tutoring";
import { formatInstant } from "../../lib/time";

export const useOfferings = () =>
  useQuery({ queryKey: ["tutoring", "offerings"], queryFn: async () => unwrap(await api.GET("/api/v1/tutoring/offerings")) as Offering[] });

/** Session times in the user's language, in the institution's time zone. */
export function useSessionTime() {
  const { i18n } = useTranslation();
  return (iso?: string) => formatInstant(iso, i18n.language, { weekday: "long", day: "numeric", month: "long", hour: "numeric", minute: "2-digit" });
}

/** A QR code drawn as one SVG path, always dark on white so any scanner reads it. */
export function QrCode({ value, label }: { value: string; label: string }) {
  const { size, path } = useMemo(() => {
    const { modules } = QRCode.create(value, { errorCorrectionLevel: "M" });
    let d = "";
    for (let y = 0; y < modules.size; y++) for (let x = 0; x < modules.size; x++) if (modules.get(y, x)) d += `M${x} ${y}h1v1h-1z`;
    return { size: modules.size, path: d };
  }, [value]);
  return (
    <svg className="qr" viewBox={`-4 -4 ${size + 8} ${size + 8}`} role="img" aria-label={label} shapeRendering="crispEdges">
      <rect x={-4} y={-4} width={size + 8} height={size + 8} fill="#fff" />
      <path d={path} fill="#000" />
    </svg>
  );
}

/** One offering with its upcoming sessions; [action] adds what the viewer can do with a session. */
export function OfferingCard({ offering: o, action, children }: { offering: Offering; action?: (s: TutoringSession) => ReactNode; children?: ReactNode }) {
  const { t, i18n } = useTranslation();
  const time = useSessionTime();
  const sessions = o.upcomingSessions ?? [];
  const free = o.price.amountMinor === 0;
  return (
    <section className="card" aria-label={localized(o.title, i18n.language)}>
      <div className="page-head">
        <h2>{localized(o.title, i18n.language)}</h2>
        <strong>{free ? t("tutoring.free") : `${formatMoney(o.price, i18n.language)} ${t(`tutoring.per.${o.pricing}`)}`}</strong>
      </div>
      <p className="muted">{o.teacherName}</p>
      {o.description && <p>{localized(o.description, i18n.language)}</p>}
      {sessions.length === 0 ? <p className="muted">{t("tutoring.noSessions")}</p> : (
        <ul className="plain">
          {sessions.map((s) => (
            <li key={s.id} className="row session-row">
              <span>{time(s.startsAt)}</span>
              <span className={`badge ${s.seatsLeft ? "ok" : "warn"}`}>{s.seatsLeft ? t("tutoring.seatsLeft", { count: s.seatsLeft }) : t("tutoring.full")}</span>
              {!!s.waitlistCount && <span className="muted small">{t("tutoring.waiting", { count: s.waitlistCount })}</span>}
              {action?.(s)}
            </li>
          ))}
        </ul>
      )}
      {o.cancellationPolicy && !free && (
        <p className="muted small">
          {t("tutoring.policy", { full: o.cancellationPolicy.fullRefundHoursBefore, partial: o.cancellationPolicy.partialRefundHoursBefore, pct: o.cancellationPolicy.partialRefundPct })}
        </p>
      )}
      {children}
    </section>
  );
}
