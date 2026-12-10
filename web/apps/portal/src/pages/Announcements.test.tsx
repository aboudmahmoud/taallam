import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

beforeEach(() => i18n.changeLanguage("ar"));
afterEach(cleanupApp);

describe("announcements and personal data", () => {
  it("sends to the people chosen and says how many it reached", async () => {
    const sent: Record<string, unknown>[] = [];
    renderApp("/announcements", meWith(["notifications:announcement:send"], "branch-manager"), async (req, url) => {
      if (url.pathname === "/api/v1/branches") return json([{ id: "b1", code: "main", name: { ar: "الرئيسي" } }]);
      if (url.pathname === "/api/v1/academic-years") return json([{ id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-08-31", status: "ACTIVE" }]);
      if (url.pathname === "/api/v1/classes") return json([{ id: "c1", code: "G1-A", name: { ar: "أولى أ" } }]);
      if (url.pathname === "/api/v1/announcements" && req.method === "POST") { sent.push((await req.json()) as Record<string, unknown>); return json({ id: "j1", status: "RUNNING" }, 202); }
      if (url.pathname === "/api/v1/announcements") return json([]);
      if (url.pathname === "/api/v1/jobs/j1") return json({ id: "j1", status: "SUCCEEDED", result: { recipients: 12 } });
      return undefined;
    });
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText("العنوان"), "اجتماع");
    await user.type(screen.getByLabelText("النص"), "الخميس السادسة");
    await user.click(screen.getByLabelText("أولياء الأمور"));
    await user.click(screen.getByRole("button", { name: "إرسال" }));
    expect(await screen.findByText("وصل إلى 12 شخصًا.")).toBeTruthy();
    expect(sent[0]).toMatchObject({ title: { ar: "اجتماع" }, audience: { roles: ["parent"], classIds: [] }, channels: ["IN_APP", "PUSH"] });
  });

  it("a parent asks for their child's data and cannot answer requests", async () => {
    const asked: unknown[] = [];
    const me = meWith([], "parent");
    renderApp("/privacy", { ...me, activeContext: { ...me.activeContext, scopeType: "CHILDREN" } } as typeof me, async (req, url) => {
      if (url.pathname === "/api/v1/students") return json({ items: [{ id: "s1", fullName: { ar: "ليلى" } }] });
      if (url.pathname === "/api/v1/students/s1") return json({ id: "s1", userId: "u-layla", fullName: { ar: "ليلى" } });
      if (url.pathname === "/api/v1/privacy/requests" && req.method === "POST") { asked.push(await req.json()); return json({ id: "r2" }, 201); }
      if (url.pathname === "/api/v1/privacy/requests") return json([{ id: "r1", kind: "ACCESS", status: "RECEIVED", subjectUserId: "u-layla", subjectName: "ليلى", requestedByName: "طارق", createdAt: "2026-12-10T08:00:00Z", dueAt: "2026-12-20T21:59:00Z", version: 0 }]);
      return undefined;
    });
    const user = userEvent.setup();
    await screen.findByRole("option", { name: "ليلى" });
    await user.selectOptions(screen.getByLabelText("بيانات من؟"), "s1");
    await user.click(screen.getByRole("button", { name: "إرسال الطلب" }));
    await waitFor(() => expect(asked).toEqual([{ kind: "ACCESS", subjectUserId: "u-layla" }]));
    expect(screen.queryByRole("button", { name: "تم التنفيذ" })).toBeNull();
  });
});
