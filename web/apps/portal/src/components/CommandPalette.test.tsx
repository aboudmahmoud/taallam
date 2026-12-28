import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

describe("menu and quick search", () => {
  beforeEach(async () => void (await i18n.changeLanguage("ar")));
  afterEach(cleanupApp);

  it("shows a full role its daily pages, and the rest under more, one area at a time", async () => {
    renderApp("/", meWith(["*"]), () => undefined);
    const user = userEvent.setup();
    const menu = await screen.findByRole("navigation", { name: "القائمة الرئيسية" });
    expect(menu.textContent).toContain("المستويات");
    expect(menu.textContent).not.toContain("الامتحانات والدرجات");
    await user.click(screen.getByRole("button", { name: "المزيد" }));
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

  it("finds records of every kind and opens the place a result names", async () => {
    const { calls } = renderApp("/", meWith(["people:student:view", "content:item:view"], "registrar"), (_, url) =>
      url.pathname === "/api/v1/search"
        ? json([
            { type: "STUDENT", id: "s1", title: "ليلى طارق", subtitle: "S-1", deepLink: "/students/s1", score: 1 },
            { type: "GUARDIAN", id: "g1", title: "طارق محمود", subtitle: "ليلى طارق", deepLink: "/students/s1", score: 0.5 },
            { type: "CONTENT", id: "c1", title: "ليلى والكتاب", subtitle: "اللغة العربية", deepLink: "/library?item=c1", score: 0.4 },
          ])
        : undefined);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: /ابحث عن أي شيء/ }));
    await user.type(screen.getByRole("combobox"), "ليلى");
    expect(await screen.findByRole("option", { name: /طالب · S-1/ })).toBeTruthy();
    expect(screen.getByRole("option", { name: /ولي أمر · ليلى طارق/ })).toBeTruthy();
    await user.click(screen.getByRole("option", { name: /ليلى والكتاب/ }));
    await waitFor(() => expect(calls).toContain("GET /api/v1/content/c1"));
    expect(calls.filter((c) => c.startsWith("GET /api/v1/search?"))).toHaveLength(1);
  });

  it("asks the server only from the second letter and says when nothing is found", async () => {
    const { calls } = renderApp("/", meWith(["homework:item:view"], "student"), (_, url) => (url.pathname === "/api/v1/search" ? json([]) : undefined));
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: /ابحث عن أي شيء/ }));
    await user.type(screen.getByRole("combobox"), "ظ");
    await new Promise((r) => setTimeout(r, 400));
    expect(calls.some((c) => c.includes("/search"))).toBe(false);
    await user.type(screen.getByRole("combobox"), "ظظ");
    expect(await screen.findByText("لا توجد نتائج. جرّب كلمة أقصر.")).toBeTruthy();
  });
});
