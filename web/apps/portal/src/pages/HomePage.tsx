import type { CSSProperties } from "react";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { Link } from "react-router";
import { CalendarDays } from "lucide-react";
import { api, unwrap, type Schemas } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import { localized } from "../i18n";
import { roleName } from "../components/Layout";
import { Kpi } from "../components/charts";
import { today } from "../components/ui";
import { dailyPages, visibleAreas } from "../lib/nav";
import type { Dashboard } from "../lib/analytics";

/** Where everyone starts: the few things they come to do, each said in a line, and what is on today. The rest is in the menu. */
export function HomePage() {
  const { t, i18n } = useTranslation();
  const { me, can } = useAuth();
  if (!me) return null;
  const lng = i18n.language;
  const areas = visibleAreas(can, me.features);
  const date = new Intl.DateTimeFormat(lng === "ar" ? "ar-EG" : "en-GB", { weekday: "long", day: "numeric", month: "long", timeZone: me.tenant.timeZone }).format(new Date());
  const family = ["student", "external-learner", "parent"].includes(me.activeContext?.roleKey ?? "");
  const hasDay = can("scheduling:timetable:view");

  return (
    <div className="home">
      <section className="hero wide">
        <p>{date}</p>
        <h1>{t("home.welcome", { name: me.user.displayName ?? "" })}</h1>
        {me.activeContext ? <p className="role">{roleName(me.activeContext, t, lng)}</p> : <p>{t("home.noRole")}</p>}
      </section>
      {hasDay && me.activeContext?.roleKey !== "parent" && <Today timeZone={me.tenant.timeZone} />}
      {areas.length > 0 && (
        <section className="wide">
          <h2>{t("home.daily")}</h2>
          <div className="tiles">
            {dailyPages(areas, me.activeContext?.roleKey, me.tenant.institutionType).map((p) => (
              <Link key={p.to} to={p.to} className="tile" style={{ "--hue": p.hue } as CSSProperties}>
                <span className="tint"><p.icon aria-hidden /></span>
                <span><strong>{t(p.label)}</strong><small>{t([...(family ? [`home.family.${p.to.slice(1)}`] : []), `home.about.${p.to.slice(1).replace("/", "-")}`], { defaultValue: "" })}</small></span>
              </Link>
            ))}
          </div>
        </section>
      )}
      {can("analytics:dashboard:view") && <Numbers />}
    </div>
  );
}

/** The person's own day, from the same calendar as the calendar page. */
function Today({ timeZone }: { timeZone?: string }) {
  const { t, i18n } = useTranslation();
  const day = today();
  const view = useQuery({
    queryKey: ["calendar", "ME", "today", day],
    retry: false,
    queryFn: async () => unwrap(await api.GET("/api/v1/calendar/view", { params: { query: { ownerType: "ME", from: day, to: day } } })) as Schemas["CalendarOccurrence"][],
  });
  const time = new Intl.DateTimeFormat(i18n.language === "ar" ? "ar-EG" : "en-GB", { timeZone, hour: "2-digit", minute: "2-digit" });
  const items = [...(view.data ?? [])].sort((a, b) => Number(!a.allDay) - Number(!b.allDay) || a.startsAt!.localeCompare(b.startsAt!));
  // A day with nothing in it needs no panel.
  if (items.length === 0) return null;
  return (
    <section className="today wide">
      <header>
        <h2><CalendarDays aria-hidden /> {t("home.today")}</h2>
        <Link to="/calendar">{t("home.week")}</Link>
      </header>
      <ol>
        {items.slice(0, 5).map((o, i) => (
          <li key={i}>
            <time>{o.allDay ? t("calendar.allDay") : time.format(new Date(o.startsAt!))}</time>
            <span>{localized(o.title!, i18n.language)}</span>
          </li>
        ))}
        {items.length > 5 && <li className="muted">{t("home.more", { count: items.length - 5 })}</li>}
      </ol>
    </section>
  );
}

/** The figures of the person's own dashboard that have a value; a new institution has none yet, and then nothing shows. */
function Numbers() {
  const { i18n } = useTranslation();
  const dash = useQuery({
    queryKey: ["dashboard", "me", "home"],
    retry: false,
    staleTime: 300_000,
    queryFn: async () => unwrap(await api.GET("/api/v1/dashboards/{kind}", { params: { path: { kind: "me" } } })) as Dashboard,
  });
  const figures = (dash.data?.widgets ?? []).filter((w) => w.type === "KPI").flatMap((w) => {
    const d = w.data as { value?: number | string | null; unit?: string | null };
    return d.value ? [{ key: w.key, label: localized(w.title as { ar: string }, i18n.language), value: d.value, unit: d.unit ?? undefined }] : [];
  });
  if (figures.length === 0) return null;
  return <section className="wide kpis">{figures.map((f) => <Kpi key={f.key} label={f.label} value={f.value} unit={f.unit} />)}</section>;
}
