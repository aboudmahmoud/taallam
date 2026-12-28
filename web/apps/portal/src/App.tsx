import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { BrowserRouter, Navigate, Route, Routes, useLocation } from "react-router";
import { AuthProvider, useAuth } from "./auth/AuthProvider";
import { Guard, Layout } from "./components/Layout";
import { DevicesPage } from "./pages/DevicesPage";
import { HomePage } from "./pages/HomePage";
import { LoginPage } from "./pages/LoginPage";
import { SetupPage } from "./pages/setup/SetupPage";
import { StudentsPage } from "./pages/students/StudentsPage";
import { StudentProfilePage } from "./pages/students/StudentProfilePage";
import { StaffPage } from "./pages/staff/StaffPage";
import { AssignmentsPage } from "./pages/assignments/AssignmentsPage";
import { ImportsPage } from "./pages/imports/ImportsPage";
import { TimetablePage } from "./pages/timetable/TimetablePage";
import { CalendarPage } from "./pages/calendar/CalendarPage";
import { AttendancePage } from "./pages/attendance/AttendancePage";
import { FinancePage } from "./pages/finance/FinancePage";
import { Fragment, lazy, Suspense, type ReactNode } from "react";

// The editor (TipTap + KaTeX) is heavy; these pages load on first visit.
const AnalyticsPage = lazy(() => import("./pages/analytics/AnalyticsPage").then((m) => ({ default: m.AnalyticsPage })));
const LevelsPage = lazy(() => import("./pages/analytics/LevelsPage").then((m) => ({ default: m.LevelsPage })));
const TeachingPage = lazy(() => import("./pages/teaching/TeachingPage").then((m) => ({ default: m.TeachingPage })));
const LibraryPage = lazy(() => import("./pages/library/LibraryPage").then((m) => ({ default: m.LibraryPage })));
const QuestionBankPage = lazy(() => import("./pages/questions/QuestionBankPage").then((m) => ({ default: m.QuestionBankPage })));
const ExamsPage = lazy(() => import("./pages/exams/ExamsPage").then((m) => ({ default: m.ExamsPage })));
const OnlineExamsPage = lazy(() => import("./pages/online/OnlineExamsPage").then((m) => ({ default: m.OnlineExamsPage })));
const GradebookPage = lazy(() => import("./pages/grades/GradebookPage").then((m) => ({ default: m.GradebookPage })));
const ResultsPage = lazy(() => import("./pages/grades/ResultsPage").then((m) => ({ default: m.ResultsPage })));
const AppealsPage = lazy(() => import("./pages/grades/AppealsPage").then((m) => ({ default: m.AppealsPage })));
const ChatPage = lazy(() => import("./pages/chat/ChatPage").then((m) => ({ default: m.ChatPage })));
const ModerationPage = lazy(() => import("./pages/chat/ModerationPage").then((m) => ({ default: m.ModerationPage })));
const LessonQuestionsPage = lazy(() => import("./pages/lessons/LessonQuestionsPage").then((m) => ({ default: m.LessonQuestionsPage })));
const NotificationsPage = lazy(() => import("./pages/notifications/NotificationsPage").then((m) => ({ default: m.NotificationsPage })));
const TicketsPage = lazy(() => import("./pages/support/TicketsPage").then((m) => ({ default: m.TicketsPage })));
const AnnouncementsPage = lazy(() => import("./pages/notifications/AnnouncementsPage").then((m) => ({ default: m.AnnouncementsPage })));
const PrivacyPage = lazy(() => import("./pages/support/PrivacyPage").then((m) => ({ default: m.PrivacyPage })));
const PlansPage = lazy(() => import("./pages/support/PlansPage").then((m) => ({ default: m.PlansPage })));
const TutoringPage = lazy(() => import("./pages/tutoring/TutoringPage").then((m) => ({ default: m.TutoringPage })));
const CatalogPage = lazy(() => import("./pages/tutoring/CatalogPage").then((m) => ({ default: m.CatalogPage })));
const NurseryPage = lazy(() => import("./pages/nursery/NurseryPage").then((m) => ({ default: m.NurseryPage })));
const PickupPage = lazy(() => import("./pages/nursery/PickupPage").then((m) => ({ default: m.PickupPage })));
const UniversityPage = lazy(() => import("./pages/university/UniversityPage").then((m) => ({ default: m.UniversityPage })));
const PlatformPage = lazy(() => import("./pages/platform/PlatformPage").then((m) => ({ default: m.PlatformPage })));
const SupportAccessPage = lazy(() => import("./pages/platform/SupportAccessPage").then((m) => ({ default: m.SupportAccessPage })));
const HomeworkPage = lazy(() => import("./pages/homework/HomeworkPage").then((m) => ({ default: m.HomeworkPage })));

const ReportsPage = lazy(() => import("./pages/reports/ReportsPage").then((m) => ({ default: m.ReportsPage })));
const TemplatesPage = lazy(() => import("./pages/templates/TemplatesPage").then((m) => ({ default: m.TemplatesPage })));
const TransportPage = lazy(() => import("./pages/addons/TransportPage").then((m) => ({ default: m.TransportPage })));
const SchoolLibraryPage = lazy(() => import("./pages/addons/SchoolLibraryPage").then((m) => ({ default: m.SchoolLibraryPage })));
const StorePage = lazy(() => import("./pages/addons/StorePage").then((m) => ({ default: m.StorePage })));
const LeavePage = lazy(() => import("./pages/addons/LeavePage").then((m) => ({ default: m.LeavePage })));
const CanteenPage = lazy(() => import("./pages/addons/CanteenPage").then((m) => ({ default: m.CanteenPage })));
const EventsPage = lazy(() => import("./pages/addons/EventsPage").then((m) => ({ default: m.EventsPage })));
const CertificatesPage = lazy(() => import("./pages/addons/CertificatesPage").then((m) => ({ default: m.CertificatesPage })));
const FormsPage = lazy(() => import("./pages/addons/FormsPage").then((m) => ({ default: m.FormsPage })));
const LiveClassesPage = lazy(() => import("./pages/addons/LiveClassesPage").then((m) => ({ default: m.LiveClassesPage })));
const VerifyPage = lazy(() => import("./pages/addons/CertificatesPage").then((m) => ({ default: m.VerifyPage })));

function Lazy({ children }: { children: ReactNode }) {
  const { t } = useTranslation();
  return <Suspense fallback={<p className="muted">{t("common.loading")}</p>}>{children}</Suspense>;
}

/** A page that reads its address (a class, an item, a student) starts afresh when a search result opens it again. */
function ByLink({ children }: { children: ReactNode }) {
  return <Fragment key={useLocation().search}>{children}</Fragment>;
}

export function AppRoutes() {
  return (
    <Routes>
      <Route element={<Layout />}>
        <Route index element={<HomePage />} />
        <Route path="devices" element={<DevicesPage />} />
        <Route path="setup" element={<Guard permission="academic:structure:view"><SetupPage /></Guard>} />
        <Route path="students" element={<Guard permission="people:student:view"><ByLink><StudentsPage /></ByLink></Guard>} />
        <Route path="students/:id" element={<Guard permission="people:student:view"><StudentProfilePage /></Guard>} />
        <Route path="staff" element={<Guard permission="people:staff:view"><ByLink><StaffPage /></ByLink></Guard>} />
        <Route path="assignments" element={<Guard permission="curriculum:assignment:view"><AssignmentsPage /></Guard>} />
        <Route path="imports" element={<Guard permission="common:import:run"><ImportsPage /></Guard>} />
        <Route path="timetable" element={<Guard permission="scheduling:timetable:update"><TimetablePage /></Guard>} />
        <Route path="calendar" element={<Guard permission="scheduling:timetable:view"><CalendarPage /></Guard>} />
        <Route path="attendance" element={<Guard permission="attendance:record:view"><AttendancePage /></Guard>} />
        <Route path="finance" element={<Guard permission="finance:*:view"><ByLink><FinancePage /></ByLink></Guard>} />
        <Route path="teaching" element={<Guard permission="curriculum:syllabus:view"><Lazy><TeachingPage /></Lazy></Guard>} />
        <Route path="library" element={<Guard permission="content:item:view"><Lazy><ByLink><LibraryPage /></ByLink></Lazy></Guard>} />
        <Route path="homework" element={<Guard permission="homework:item:view"><Lazy><HomeworkPage /></Lazy></Guard>} />
        <Route path="questions" element={<Guard permission="questions:question:view"><Lazy><ByLink><QuestionBankPage /></ByLink></Lazy></Guard>} />
        <Route path="exams" element={<Guard permission="exams:exam:view"><Lazy><ExamsPage /></Lazy></Guard>} />
        <Route path="online-exams" element={<Guard permission={["exams:attempt:take", "exams:sitting:view"]}><Lazy><OnlineExamsPage /></Lazy></Guard>} />
        <Route path="grades" element={<Guard permission="grading:assessment:view"><Lazy><GradebookPage /></Lazy></Guard>} />
        <Route path="results" element={<Guard permission="grading:result:view"><Lazy><ResultsPage /></Lazy></Guard>} />
        <Route path="appeals" element={<Guard permission="grading:appeal:view"><Lazy><AppealsPage /></Lazy></Guard>} />
        <Route path="chat" element={<Guard permission="chat:conversation:view"><Lazy><ChatPage /></Lazy></Guard>} />
        <Route path="chat-moderation" element={<Guard permission={["chat:moderation:view", "chat:policy:view"]}><Lazy><ModerationPage /></Lazy></Guard>} />
        <Route path="lessons/:id/questions" element={<Guard permission="support:lesson-question:view"><Lazy><LessonQuestionsPage /></Lazy></Guard>} />
        <Route path="notifications" element={<Lazy><NotificationsPage /></Lazy>} />
        <Route path="announcements" element={<Guard permission="notifications:announcement:send"><Lazy><AnnouncementsPage /></Lazy></Guard>} />
        <Route path="privacy" element={<Lazy><PrivacyPage /></Lazy>} />
        <Route path="support/tickets" element={<Guard permission="support:ticket:view"><Lazy><TicketsPage /></Lazy></Guard>} />
        <Route path="support/tickets/:id" element={<Guard permission="support:ticket:view"><Lazy><TicketsPage /></Lazy></Guard>} />
        <Route path="support/plans" element={<Guard permission="support:improvement-plan:view"><Lazy><PlansPage /></Lazy></Guard>} />
        <Route path="analytics" element={<Guard permission={["analytics:dashboard:view", "analytics:student:view", "analytics:subject:view", "analytics:teacher:view", "analytics:survey:respond"]}><Lazy><AnalyticsPage /></Lazy></Guard>} />
        <Route path="levels" element={<Guard permission={["analytics:student:view", "analytics:teacher:view"]}><Lazy><LevelsPage /></Lazy></Guard>} />
        <Route path="reports" element={<Guard permission={["common:report:view", "common:export:run"]}><Lazy><ReportsPage /></Lazy></Guard>} />
        <Route path="document-templates" element={<Guard permission="common:template:view"><Lazy><TemplatesPage /></Lazy></Guard>} />
        <Route path="tutoring" element={<Guard permission="tutoring:offering:view"><Lazy><TutoringPage /></Lazy></Guard>} />
        <Route path="nursery" element={<Guard permission="nursery:daily-report:view"><Lazy><NurseryPage /></Lazy></Guard>} />
        <Route path="nursery/:studentId" element={<Guard permission="nursery:daily-report:view"><Lazy><NurseryPage /></Lazy></Guard>} />
        <Route path="nursery/:studentId/:day" element={<Guard permission="nursery:daily-report:view"><Lazy><NurseryPage /></Lazy></Guard>} />
        <Route path="pickup" element={<Guard permission="nursery:pickup:verify"><Lazy><PickupPage /></Lazy></Guard>} />
        <Route path="university" element={<Guard permission="university:course:view"><Lazy><UniversityPage /></Lazy></Guard>} />
        <Route path="transport" element={<Guard permission="addons:transport:view"><Lazy><TransportPage /></Lazy></Guard>} />
        <Route path="school-library" element={<Guard permission="addons:library:view"><Lazy><SchoolLibraryPage /></Lazy></Guard>} />
        <Route path="store" element={<Guard permission="addons:inventory:view"><Lazy><StorePage /></Lazy></Guard>} />
        <Route path="leave" element={<Guard permission="addons:hr:view"><Lazy><LeavePage /></Lazy></Guard>} />
        <Route path="canteen" element={<Guard permission="addons:canteen:view"><Lazy><CanteenPage /></Lazy></Guard>} />
        <Route path="events" element={<Guard permission="addons:events:view"><Lazy><EventsPage /></Lazy></Guard>} />
        <Route path="certificates" element={<Guard permission="addons:certificates:view"><Lazy><CertificatesPage /></Lazy></Guard>} />
        <Route path="forms" element={<Guard permission="addons:forms:view"><Lazy><FormsPage /></Lazy></Guard>} />
        <Route path="live" element={<Guard permission="addons:liveclass:view"><Lazy><LiveClassesPage /></Lazy></Guard>} />
        <Route path="platform" element={<Guard permission="platform:tenant:view"><Lazy><PlatformPage /></Lazy></Guard>} />
        <Route path="support-access" element={<Guard permission="tenancy:support:consent"><Lazy><SupportAccessPage /></Lazy></Guard>} />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Route>
    </Routes>
  );
}

function Gate() {
  const { status } = useAuth();
  const { t } = useTranslation();
  if (status === "loading") return <main className="auth-page"><p className="muted">{t("common.loading")}</p></main>;
  return status === "authenticated" ? <AppRoutes /> : <LoginPage />;
}

export function App({ queryClient = new QueryClient() }: { queryClient?: QueryClient }) {
  return (
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <BrowserRouter>
          <Routes>
            {/* The public catalog needs no account (R26.1). */}
            <Route path="/catalog" element={<Lazy><CatalogPage /></Lazy>} />
            {/* Where a certificate's QR code leads (M34). */}
            <Route path="/verify/:code" element={<Lazy><VerifyPage /></Lazy>} />
            <Route path="*" element={<Gate />} />
          </Routes>
        </BrowserRouter>
      </AuthProvider>
    </QueryClientProvider>
  );
}
