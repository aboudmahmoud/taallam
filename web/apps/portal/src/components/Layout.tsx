import { Link, NavLink, Outlet, useNavigate } from "react-router";
import { ChatSocketProvider } from "../lib/chatSocket";
import { useUnreadNotifications } from "../lib/notifications";
import { useEffect } from "react";
import { useTranslation } from "react-i18next";
import { applyTheme } from "../lib/theme";
import { useAuth } from "../auth/AuthProvider";
import { localized } from "../i18n";
import { LanguageToggle } from "../pages/LanguageToggle";

/** Navigation entries; each shows only when the active role holds its permission. */
export const NAV: { to: string; label: string; permission: string | string[] | null; feature?: string }[] = [
  { to: "/", label: "nav.home", permission: null },
  { to: "/setup", label: "nav.setup", permission: "academic:structure:view" },
  { to: "/students", label: "nav.students", permission: "people:student:view" },
  { to: "/staff", label: "nav.staff", permission: "people:staff:view" },
  { to: "/assignments", label: "nav.assignments", permission: "curriculum:assignment:view" },
  { to: "/timetable", label: "nav.timetable", permission: "scheduling:timetable:update" },
  { to: "/calendar", label: "nav.calendar", permission: "scheduling:timetable:view" },
  { to: "/attendance", label: "nav.attendance", permission: "attendance:record:view" },
  { to: "/teaching", label: "nav.teaching", permission: "curriculum:plan:view" },
  { to: "/library", label: "nav.library", permission: "content:item:view" },
  { to: "/homework", label: "nav.homework", permission: "homework:item:view" },
  { to: "/questions", label: "nav.questions", permission: "questions:question:view" },
  { to: "/exams", label: "nav.exams", permission: "exams:exam:view" },
  { to: "/online-exams", label: "nav.onlineExams", permission: ["exams:attempt:take", "exams:sitting:view"] },
  { to: "/grades", label: "nav.grades", permission: "grading:assessment:view" },
  { to: "/results", label: "nav.results", permission: "grading:result:view" },
  { to: "/appeals", label: "nav.appeals", permission: "grading:appeal:view" },
  { to: "/chat", label: "nav.chat", permission: "chat:conversation:view" },
  { to: "/support/tickets", label: "nav.tickets", permission: "support:ticket:view" },
  { to: "/support/plans", label: "nav.plans", permission: "support:improvement-plan:view" },
  { to: "/analytics", label: "nav.analytics", permission: ["analytics:dashboard:view", "analytics:student:view", "analytics:subject:view", "analytics:teacher:view", "analytics:survey:respond"] },
  { to: "/tutoring", label: "nav.tutoring", permission: "tutoring:offering:view", feature: "tutoring" },
  { to: "/nursery", label: "nav.nursery", permission: "nursery:daily-report:view", feature: "nursery" },
  { to: "/pickup", label: "nav.pickup", permission: "nursery:pickup:verify", feature: "nursery" },
  { to: "/university", label: "nav.university", permission: "university:course:view", feature: "university" },
  { to: "/transport", label: "nav.transport", permission: "addons:transport:view", feature: "transport" },
  { to: "/school-library", label: "nav.school-library", permission: "addons:library:view", feature: "library" },
  { to: "/store", label: "nav.store", permission: "addons:inventory:view", feature: "inventory" },
  { to: "/leave", label: "nav.leave", permission: "addons:hr:view", feature: "hr" },
  { to: "/canteen", label: "nav.canteen", permission: "addons:canteen:view", feature: "canteen" },
  { to: "/events", label: "nav.events", permission: "addons:events:view", feature: "events" },
  { to: "/certificates", label: "nav.certificates", permission: "addons:certificates:view", feature: "certificates" },
  { to: "/forms", label: "nav.forms", permission: "addons:forms:view", feature: "forms" },
  { to: "/live", label: "nav.live", permission: "addons:liveclass:view", feature: "liveclass" },
  { to: "/finance", label: "nav.finance", permission: "finance:*:view" },
  { to: "/support-access", label: "nav.supportAccess", permission: "tenancy:support:consent" },
  { to: "/platform", label: "nav.platform", permission: "platform:tenant:view" },
  { to: "/imports", label: "nav.imports", permission: "common:import:run" },
];

export function Layout() {
  const { t, i18n } = useTranslation();
  const { me, can, logout } = useAuth();
  const navigate = useNavigate();
  // Whoever signs in next starts at home, not on a page of this account.
  const signOut = () => logout().then(() => navigate("/", { replace: true }));
  const primary = me?.tenant.primaryColor;
  useEffect(() => applyTheme(primary), [primary]);
  if (!me) return null;
  const shell = (
    <div className="shell">
      <header className="topbar">
        <div className="brand">
          <strong>{localized(me.tenant.name, i18n.language)}</strong>
          <span className="muted">{t(`institutionType.${me.tenant.institutionType}`)}</span>
        </div>
        <nav className="topbar-actions">
          <Bell />
          <LanguageToggle />
          <button className="secondary" onClick={() => void signOut()}>{t("home.logout")}</button>
        </nav>
      </header>
      <div className="frame">
        <nav className="sidenav" aria-label={t("nav.label")}>
          {NAV.filter((n) => (n.permission === null || canAny(can, n.permission)) && (!n.feature || me.features?.[n.feature])).map((n) => (
            <NavLink key={n.to} to={n.to} end={n.to === "/"} className={({ isActive }) => (isActive ? "active" : undefined)}>
              {t(n.label)}
            </NavLink>
          ))}
        </nav>
        <main className="content">
          <Outlet />
        </main>
      </div>
    </div>
  );
  // One live chat connection while the app is open, for roles that may chat.
  return can("chat:conversation:view") ? <ChatSocketProvider>{shell}</ChatSocketProvider> : shell;
}

/** The notification bell with the unread count (links to the notification center). */
function Bell() {
  const { t } = useTranslation();
  const unread = useUnreadNotifications();
  const n = unread.data ?? 0;
  return (
    <Link to="/notifications" className="bell" aria-label={t("notifications.bell", { count: n })}>
      🔔{n > 0 && <span className="badge unread">{n > 99 ? "99+" : n}</span>}
    </Link>
  );
}

/** Wraps a page that needs a permission, so a direct link shows a clear message instead of failing requests. */
/** Whether any of the permissions is granted. */
export function canAny(can: (p: string) => boolean, permission: string | string[]): boolean {
  return (Array.isArray(permission) ? permission : [permission]).some(can);
}

export function Guard({ permission, children }: { permission: string | string[]; children: React.ReactNode }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  return canAny(can, permission) ? <>{children}</> : <section className="card"><p className="muted">{t("common.forbidden")}</p></section>;
}
