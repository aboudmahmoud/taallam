import { Link, NavLink, Outlet, useLocation, useNavigate } from "react-router";
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { ArrowLeftRight, Bell as BellIcon, ChevronDown, LayoutGrid, Languages, LogOut, Menu, MonitorSmartphone, Search, X } from "lucide-react";
import { ChatSocketProvider } from "../lib/chatSocket";
import { useUnreadNotifications } from "../lib/notifications";
import { applyTheme } from "../lib/theme";
import { areaOf, canAny, dailyPages, HOME, visibleAreas, type NavArea, type NavPage } from "../lib/nav";
import { useAuth, type Me } from "../auth/AuthProvider";
import { localized } from "../i18n";
import { CommandPalette } from "./CommandPalette";

/** With this many pages or fewer (parents, students), the menu lists them all instead of folding them into areas. */
const FLAT_MENU = 9;

export function Layout() {
  const { t, i18n } = useTranslation();
  const { me, can } = useAuth();
  const { pathname } = useLocation();
  const [menuOpen, setMenuOpen] = useState(false);
  const [searching, setSearching] = useState(false);
  const primary = me?.tenant.primaryColor;
  useEffect(() => applyTheme(primary), [primary]);
  useEffect(() => setMenuOpen(false), [pathname]);
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.code === "KeyK") {
        e.preventDefault();
        setSearching(true);
      } else if (e.key === "Escape") setMenuOpen(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);
  if (!me) return null;

  const areas = visibleAreas(can, me.features);
  const name = localized(me.tenant.name, i18n.language);
  const shell = (
    <div className="shell">
      <aside className={menuOpen ? "side open" : "side"}>
        <Link to="/" className="brand">
          <span className="brand-mark" aria-hidden>{initialOf(name)}</span>
          <span>
            <strong>{name}</strong>
            <small>{t(`institutionType.${me.tenant.institutionType}`)}</small>
          </span>
        </Link>
        <SideMenu areas={areas} daily={dailyPages(areas, me.activeContext?.roleKey, me.tenant.institutionType)} pathname={pathname} />
      </aside>
      {menuOpen && <div className="side-back" onClick={() => setMenuOpen(false)} />}
      <header className="topbar">
        <button type="button" className="icon-button menu-button" aria-expanded={menuOpen} aria-label={t("nav.label")} onClick={() => setMenuOpen(!menuOpen)}>
          {menuOpen ? <X aria-hidden /> : <Menu aria-hidden />}
        </button>
        <button type="button" className="search-button" onClick={() => setSearching(true)}>
          <Search aria-hidden />
          <span>{t("palette.open")}</span>
          <kbd dir="ltr">Ctrl K</kbd>
        </button>
        <div className="topbar-actions">
          <Bell />
          <AccountMenu me={me} />
        </div>
      </header>
      <main className="content">
        <Outlet />
      </main>
      {searching && <CommandPalette areas={areas} onClose={() => setSearching(false)} />}
    </div>
  );
  // One live chat connection while the app is open, for roles that may chat.
  return can("chat:conversation:view") ? <ChatSocketProvider>{shell}</ChatSocketProvider> : shell;
}

/** The letter that tells institutions apart: of the name itself, not of the word "school" before it. */
export function initialOf(name: string): string {
  const words = name.trim().split(/\s+/);
  const own = /^(مدرسة|حضانة|جامعة|مركز|أكاديمية|معهد|al|the)$/i.test(words[0]) && words[1] ? words[1] : words[0];
  return own.replace(/^ال(?=..)/, "").charAt(0).toUpperCase();
}

export function roleName(c: Me["activeContext"], t: (key: string, o: { defaultValue: string }) => string, lng: string): string {
  return c ? t(`roles.${c.roleKey}`, { defaultValue: localized(c.roleName, lng) }) : "";
}

/** The few pages a role lives in; everything else waits, by area, under one button. */
function SideMenu({ areas, daily, pathname }: { areas: NavArea[]; daily: (NavPage & { hue: number })[]; pathname: string }) {
  const { t } = useTranslation();
  const everyday = new Set(daily.map((p) => p.to));
  const rest = areas.map((a) => ({ ...a, pages: a.pages.filter((p) => !everyday.has(p.to)) })).filter((a) => a.pages.length > 0);
  const here = areaOf(rest, pathname)?.key;
  const [more, setMore] = useState(!!here);
  const [open, setOpen] = useState<string | undefined>(here);
  useEffect(() => {
    setOpen(here);
    if (here) setMore(true);
  }, [here]);
  if (areas.reduce((n, a) => n + a.pages.length, 0) <= FLAT_MENU) {
    return (
      <nav className="sidenav" aria-label={t("nav.label")}>
        <PageLink page={HOME} hue={268} />
        {[...daily, ...rest.flatMap((a) => a.pages.map((p) => ({ ...p, hue: a.hue })))].map((p) => <PageLink key={p.to} page={p} hue={p.hue} />)}
      </nav>
    );
  }
  return (
    <nav className="sidenav" aria-label={t("nav.label")}>
      <PageLink page={HOME} hue={268} />
      {daily.map((p) => <PageLink key={p.to} page={p} hue={p.hue} />)}
      <div className={more ? "area more open" : "area more"} style={{ "--hue": 268 } as CSSProperties}>
        <button type="button" aria-expanded={more} onClick={() => setMore(!more)}>
          <LayoutGrid aria-hidden />
          <span>{t("nav.more")}</span>
          <ChevronDown aria-hidden className="chevron" />
        </button>
      </div>
      {more && rest.map((a) => {
        const isOpen = open === a.key;
        return (
          <div key={a.key} className={isOpen ? "area open" : "area"} style={{ "--hue": a.hue } as CSSProperties}>
            <button type="button" aria-expanded={isOpen} className={here === a.key ? "here" : undefined} onClick={() => setOpen(isOpen ? undefined : a.key)}>
              <a.icon aria-hidden />
              <span>{t(`nav.areas.${a.key}`)}</span>
              <ChevronDown aria-hidden className="chevron" />
            </button>
            {isOpen && <div className="area-pages">{a.pages.map((p) => <PageLink key={p.to} page={p} hue={a.hue} />)}</div>}
          </div>
        );
      })}
    </nav>
  );
}

function PageLink({ page, hue }: { page: NavPage; hue: number }) {
  const { t } = useTranslation();
  return (
    <NavLink to={page.to} end={page.to === "/"} className={({ isActive }) => (isActive ? "active" : undefined)} style={{ "--hue": hue } as CSSProperties}>
      <page.icon aria-hidden />
      <span>{t(page.label)}</span>
    </NavLink>
  );
}

/** The person's own corner: role, language, devices and signing out. */
function AccountMenu({ me }: { me: Me }) {
  const { t, i18n } = useTranslation();
  const { logout, switchContext } = useAuth();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const away = (e: MouseEvent | KeyboardEvent) => {
      if (e instanceof KeyboardEvent ? e.key === "Escape" : !box.current?.contains(e.target as Node)) setOpen(false);
    };
    window.addEventListener("mousedown", away);
    window.addEventListener("keydown", away);
    return () => {
      window.removeEventListener("mousedown", away);
      window.removeEventListener("keydown", away);
    };
  }, [open]);
  const other = i18n.language === "ar" ? "en" : "ar";
  return (
    <div className="account" ref={box}>
      <button type="button" className="avatar" aria-expanded={open} aria-label={t("account.menu", { name: me.user.displayName ?? "" })} onClick={() => setOpen(!open)}>
        {(me.user.displayName ?? "").charAt(0)}
      </button>
      {open && (
        <div className="account-menu">
          <p><strong>{me.user.displayName}</strong><span className="muted small">{roleName(me.activeContext, t, i18n.language)}</span></p>
          {me.contexts.filter((c) => c.assignmentId !== me.activeContext?.assignmentId).map((c) => (
            <button type="button" key={c.assignmentId} onClick={() => { setOpen(false); void switchContext(c.assignmentId!); }}>
              <ArrowLeftRight aria-hidden /> {t("account.actAs", { role: roleName(c, t, i18n.language) })}
            </button>
          ))}
          <button type="button" lang={other} onClick={() => void i18n.changeLanguage(other)}><Languages aria-hidden /> {t("lang.switch")}</button>
          <Link to="/devices" onClick={() => setOpen(false)}><MonitorSmartphone aria-hidden /> {t("home.sessions")}</Link>
          {/* Whoever signs in next starts at home, not on a page of this account. */}
          <button type="button" className="leave" onClick={() => void logout().then(() => navigate("/", { replace: true }))}><LogOut aria-hidden /> {t("home.logout")}</button>
        </div>
      )}
    </div>
  );
}

/** The notification bell with the unread count (links to the notification center). */
function Bell() {
  const { t } = useTranslation();
  const unread = useUnreadNotifications();
  const n = unread.data ?? 0;
  return (
    <Link to="/notifications" className="icon-button" aria-label={t("notifications.bell", { count: n })}>
      <BellIcon aria-hidden />
      {n > 0 && <span className="badge unread">{n > 99 ? "99+" : n}</span>}
    </Link>
  );
}

/** Wraps a page that needs a permission, so a direct link shows a clear message instead of failing requests. */
export function Guard({ permission, children }: { permission: string | string[]; children: ReactNode }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  return canAny(can, permission) ? <>{children}</> : <section className="card"><p className="muted">{t("common.forbidden")}</p></section>;
}
