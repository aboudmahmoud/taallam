import {
  Award, Baby, BadgeCheck, BookMarked, BookOpen, BriefcaseBusiness, Building2, Bus, CalendarDays, CalendarRange, ChartColumn, ChartNoAxesCombined, CircleHelp, ClipboardCheck,
  DoorOpen, FileChartColumn, FileText, LayoutTemplate, GraduationCap, House, Landmark, Library, LifeBuoy, Link2, Megaphone, ListChecks, MessageSquareWarning, MessagesSquare, MonitorCheck, NotebookPen, Package, PencilLine,
  PlaneTakeoff, Scale, School, ShieldCheck, UserLock, Ticket, TrendingUp, Upload, Users, UtensilsCrossed, Video, Wallet, type LucideIcon,
} from "lucide-react";

export interface NavPage {
  to: string;
  label: string;
  icon: LucideIcon;
  permission: string | string[] | null;
  feature?: string;
}

/** An area of work. Its hue marks it in the menu, on the home page and in the search, so people find it by sight. */
export interface NavArea {
  key: string;
  icon: LucideIcon;
  hue: number;
  pages: NavPage[];
}

export const HOME: NavPage = { to: "/", label: "nav.home", icon: House, permission: null };

/** Every page, grouped by what people come to do; each shows only when the active role holds its permission. */
export const AREAS: NavArea[] = [
  {
    key: "people", icon: Users, hue: 220, pages: [
      { to: "/students", label: "nav.students", icon: Users, permission: "people:student:view" },
      { to: "/attendance", label: "nav.attendance", icon: ClipboardCheck, permission: "attendance:record:view" },
      { to: "/nursery", label: "nav.nursery", icon: Baby, permission: "nursery:daily-report:view", feature: "nursery" },
      { to: "/pickup", label: "nav.pickup", icon: DoorOpen, permission: "nursery:pickup:verify", feature: "nursery" },
      { to: "/staff", label: "nav.staff", icon: BriefcaseBusiness, permission: "people:staff:view" },
      { to: "/leave", label: "nav.leave", icon: PlaneTakeoff, permission: "addons:hr:view", feature: "hr" },
    ],
  },
  {
    key: "learning", icon: BookOpen, hue: 160, pages: [
      { to: "/calendar", label: "nav.calendar", icon: CalendarDays, permission: "scheduling:timetable:view" },
      { to: "/timetable", label: "nav.timetable", icon: CalendarRange, permission: "scheduling:timetable:update" },
      { to: "/homework", label: "nav.homework", icon: NotebookPen, permission: "homework:item:view" },
      { to: "/teaching", label: "nav.teaching", icon: BookOpen, permission: "curriculum:syllabus:view" },
      { to: "/library", label: "nav.library", icon: Library, permission: "content:item:view" },
      { to: "/live", label: "nav.live", icon: Video, permission: "addons:liveclass:view", feature: "liveclass" },
      { to: "/tutoring", label: "nav.tutoring", icon: GraduationCap, permission: "tutoring:offering:view", feature: "tutoring" },
      { to: "/university", label: "nav.university", icon: Landmark, permission: "university:course:view", feature: "university" },
    ],
  },
  {
    key: "exams", icon: PencilLine, hue: 295, pages: [
      { to: "/exams", label: "nav.exams", icon: FileText, permission: "exams:exam:view" },
      { to: "/online-exams", label: "nav.onlineExams", icon: MonitorCheck, permission: ["exams:attempt:take", "exams:sitting:view"] },
      { to: "/questions", label: "nav.questions", icon: CircleHelp, permission: "questions:question:view" },
      { to: "/grades", label: "nav.grades", icon: PencilLine, permission: "grading:assessment:view" },
      { to: "/results", label: "nav.results", icon: Award, permission: "grading:result:view" },
      { to: "/appeals", label: "nav.appeals", icon: Scale, permission: "grading:appeal:view" },
    ],
  },
  {
    key: "insight", icon: ChartColumn, hue: 265, pages: [
      { to: "/levels", label: "nav.levels", icon: ChartNoAxesCombined, permission: ["analytics:student:view", "analytics:teacher:view"] },
      { to: "/analytics", label: "nav.analytics", icon: ChartColumn, permission: ["analytics:dashboard:view", "analytics:student:view", "analytics:subject:view", "analytics:teacher:view", "analytics:survey:respond"] },
      { to: "/reports", label: "nav.reports", icon: FileChartColumn, permission: ["common:report:view", "common:export:run"] },
      { to: "/support/plans", label: "nav.plans", icon: TrendingUp, permission: "support:improvement-plan:view" },
    ],
  },
  {
    key: "contact", icon: MessagesSquare, hue: 25, pages: [
      { to: "/chat", label: "nav.chat", icon: MessagesSquare, permission: "chat:conversation:view" },
      { to: "/chat-moderation", label: "nav.moderation", icon: MessageSquareWarning, permission: ["chat:moderation:view", "chat:policy:view"] },
      { to: "/announcements", label: "nav.announcements", icon: Megaphone, permission: "notifications:announcement:send" },
      { to: "/support/tickets", label: "nav.tickets", icon: LifeBuoy, permission: "support:ticket:view" },
      { to: "/events", label: "nav.events", icon: Ticket, permission: "addons:events:view", feature: "events" },
      { to: "/forms", label: "nav.forms", icon: ListChecks, permission: "addons:forms:view", feature: "forms" },
      { to: "/privacy", label: "nav.privacy", icon: UserLock, permission: null },
    ],
  },
  {
    key: "money", icon: Wallet, hue: 75, pages: [
      { to: "/finance", label: "nav.finance", icon: Wallet, permission: "finance:*:view" },
      { to: "/canteen", label: "nav.canteen", icon: UtensilsCrossed, permission: "addons:canteen:view", feature: "canteen" },
      { to: "/store", label: "nav.store", icon: Package, permission: "addons:inventory:view", feature: "inventory" },
    ],
  },
  {
    key: "services", icon: Bus, hue: 350, pages: [
      { to: "/transport", label: "nav.transport", icon: Bus, permission: "addons:transport:view", feature: "transport" },
      { to: "/school-library", label: "nav.school-library", icon: BookMarked, permission: "addons:library:view", feature: "library" },
      { to: "/certificates", label: "nav.certificates", icon: BadgeCheck, permission: "addons:certificates:view", feature: "certificates" },
    ],
  },
  {
    key: "admin", icon: School, hue: 195, pages: [
      { to: "/setup", label: "nav.setup", icon: School, permission: "academic:structure:view" },
      { to: "/assignments", label: "nav.assignments", icon: Link2, permission: "curriculum:assignment:view" },
      { to: "/imports", label: "nav.imports", icon: Upload, permission: "common:import:run" },
      { to: "/document-templates", label: "nav.templates", icon: LayoutTemplate, permission: "common:template:view" },
      { to: "/support-access", label: "nav.supportAccess", icon: ShieldCheck, permission: "tenancy:support:consent" },
      { to: "/platform", label: "nav.platform", icon: Building2, permission: "platform:tenant:view" },
    ],
  },
];

/** What each role opens most: all it sees at first in the menu and on its home page. Other roles get the first pages they may see. */
const DAILY: Record<string, string[]> = {
  owner: ["/platform", "/students", "/attendance", "/levels", "/grades", "/finance", "/calendar"],
  "branch-manager": ["/students", "/attendance", "/levels", "/calendar", "/announcements", "/support/tickets"],
  supervisor: ["/levels", "/attendance", "/teaching", "/grades", "/calendar", "/support/plans"],
  teacher: ["/attendance", "/grades", "/levels", "/homework", "/calendar", "/chat"],
  student: ["/calendar", "/homework", "/levels", "/online-exams", "/results", "/chat"],
  parent: ["/levels", "/attendance", "/results", "/homework", "/finance", "/chat"],
  accountant: ["/finance", "/students", "/canteen", "/store", "/reports", "/chat"],
  registrar: ["/students", "/attendance", "/setup", "/imports", "/staff", "/support/tickets"],
};

/** Where the kind of institution changes what comes first: a tutor's groups, a university's courses, a nursery's day. */
const DAILY_AT: Record<string, Record<string, string[]>> = {
  TUTORING: {
    owner: ["/tutoring", "/students", "/attendance", "/grades", "/levels", "/finance", "/calendar"],
    teacher: ["/tutoring", "/attendance", "/grades", "/levels", "/homework", "/calendar"],
    registrar: ["/tutoring", "/students", "/attendance", "/chat"],
    student: ["/calendar", "/tutoring", "/homework", "/levels", "/online-exams", "/chat"],
  },
  UNIVERSITY: {
    owner: ["/university", "/students", "/attendance", "/levels", "/grades", "/finance", "/calendar"],
    teacher: ["/university", "/attendance", "/grades", "/levels", "/exams", "/calendar"],
    registrar: ["/university", "/students", "/imports", "/setup", "/support/tickets"],
    student: ["/university", "/calendar", "/levels", "/results", "/online-exams", "/chat"],
  },
  NURSERY: {
    owner: ["/nursery", "/students", "/attendance", "/pickup", "/finance", "/chat", "/calendar"],
    teacher: ["/nursery", "/attendance", "/pickup", "/calendar", "/chat"],
    parent: ["/nursery", "/attendance", "/levels", "/finance", "/calendar", "/chat"],
  },
};

/** Whether any of the permissions is granted. */
export function canAny(can: (p: string) => boolean, permission: string | string[]): boolean {
  return (Array.isArray(permission) ? permission : [permission]).some(can);
}

export function visibleAreas(can: (p: string) => boolean, features: Record<string, boolean> | undefined): NavArea[] {
  return AREAS.map((a) => ({
    ...a,
    pages: a.pages.filter((p) => (p.permission === null || canAny(can, p.permission)) && (!p.feature || features?.[p.feature])),
  })).filter((a) => a.pages.length > 0);
}

export function dailyPages(areas: NavArea[], roleKey: string | undefined, institutionType?: string, count = 6): (NavPage & { hue: number })[] {
  const all = areas.flatMap((a) => a.pages.map((p) => ({ ...p, hue: a.hue })));
  const first = (DAILY_AT[institutionType ?? ""]?.[roleKey ?? ""] ?? DAILY[roleKey ?? ""] ?? []).flatMap((to) => all.filter((p) => p.to === to));
  return [...first, ...all.filter((p) => !first.includes(p))].slice(0, count);
}

/** The area of an address, so the menu opens where the person is. */
export function areaOf(areas: NavArea[], pathname: string): NavArea | undefined {
  return areas.find((a) => a.pages.some((p) => pathname === p.to || pathname.startsWith(`${p.to}/`)));
}

/** Folds spelling variants people do not type consistently: hamzas, alef maqsura, ta marbuta, diacritics and case. */
export function foldForSearch(s: string): string {
  return s.toLowerCase().replace(/[ً-ْـ]/g, "").replace(/[أإآ]/g, "ا").replace(/ى/g, "ي").replace(/ة/g, "ه").trim();
}
