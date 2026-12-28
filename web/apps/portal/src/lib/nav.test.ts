import { describe, expect, it } from "vitest";
import { AREAS, areaOf, dailyPages, foldForSearch, visibleAreas } from "./nav";

const features = Object.fromEntries(AREAS.flatMap((a) => a.pages.map((p) => [p.feature ?? "", true])));
const all = visibleAreas(() => true, features);

describe("navigation", () => {
  it("lists each page once and hides what the role or the institution does not have", () => {
    const paths = all.flatMap((a) => a.pages.map((p) => p.to));
    expect(paths).toHaveLength(AREAS.flatMap((a) => a.pages).length);
    expect(new Set(paths).size).toBe(paths.length);
    const parent = visibleAreas((p) => p === "homework:item:view" || p === "addons:transport:view", {});
    expect(parent.flatMap((a) => a.pages.map((p) => p.to))).toEqual(["/homework", "/privacy"]);
  });

  it("puts a role's daily pages first and fills the rest", () => {
    expect(dailyPages(all, "accountant")[0].to).toBe("/finance");
    expect(dailyPages(all, "owner", "TUTORING")[0].to).toBe("/tutoring");
    expect(dailyPages(all, "owner", "UNIVERSITY")[0].to).toBe("/university");
    expect(dailyPages(all, "unknown-role")).toHaveLength(6);
  });

  it("knows the area of a page and of the pages under it", () => {
    expect(areaOf(all, "/students/42")?.key).toBe("people");
    expect(areaOf(all, "/support/tickets")?.key).toBe("contact");
    expect(areaOf(all, "/")).toBeUndefined();
  });

  it("finds Arabic words whatever the spelling of their letters", () => {
    expect(foldForSearch("الإِجازات")).toBe(foldForSearch("الاجازات"));
    expect(foldForSearch("المكتبة")).toBe(foldForSearch("المكتبه"));
  });
});
