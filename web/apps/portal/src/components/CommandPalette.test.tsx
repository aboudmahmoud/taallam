import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

describe("menu and quick search", () => {
  beforeEach(async () => void (await i18n.changeLanguage("ar")));
  afterEach(cleanupApp);

  it("folds a full role's pages into areas and opens one at a time", async () => {
    renderApp("/", meWith(["*"]), () => undefined);
    const user = userEvent.setup();
    const menu = await screen.findByRole("navigation", { name: "القائمة الرئيسية" });
    expect(menu.textContent).not.toContain("بنك الأسئلة");
    await user.click(screen.getByRole("button", { name: "الامتحانات والدرجات" }));
    expect(menu.textContent).toContain("بنك الأسئلة");
    await user.click(screen.getByRole("button", { name: "الدراسة" }));
    expect(menu.textContent).not.toContain("بنك الأسئلة");
  });

  it("finds a page by keyboard, whatever the spelling", async () => {
    renderApp("/", meWith(["attendance:record:view", "homework:item:view"], "teacher"), () => undefined);
    const user = userEvent.setup();
    await screen.findByRole("navigation", { name: "القائمة الرئيسية" });
    await user.keyboard("{Control>}k{/Control}");
    await user.type(screen.getByRole("combobox"), "واجبات");
    expect(screen.getAllByRole("option")).toHaveLength(1);
    await user.keyboard("{Enter}");
    expect(await screen.findByRole("heading", { name: "الواجبات" })).toBeTruthy();
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("finds students, only for roles that may see them", async () => {
    const { calls } = renderApp("/", meWith(["people:student:view"], "registrar"), (_, url) =>
      url.pathname === "/api/v1/students" ? json({ items: [{ id: "s1", studentCode: "S-1", fullName: { ar: "ليلى طارق" } }] }) : undefined);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: /ابحث عن صفحة أو طالب/ }));
    await user.type(screen.getByRole("combobox"), "ليلى");
    expect(await screen.findByRole("option", { name: /ليلى طارق/ })).toBeTruthy();
    cleanupApp();
    expect(calls.some((c) => c.startsWith("GET /api/v1/students?"))).toBe(true);
  });

  it("asks for no students without the permission", async () => {
    const { calls } = renderApp("/", meWith(["homework:item:view"], "student"), () => undefined);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: /ابحث عن صفحة/ }));
    await user.type(screen.getByRole("combobox"), "ليلى");
    await waitFor(() => expect(screen.getByText("لا توجد نتائج. جرّب كلمة أقصر.")).toBeTruthy());
    expect(calls.some((c) => c.includes("/students"))).toBe(false);
  });
});
