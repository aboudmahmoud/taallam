import { afterEach, describe, expect, it } from "vitest";
import { formatTime, instantOf, localOf, schoolZone, setSchoolZone } from "./time";

afterEach(() => setSchoolZone("Africa/Cairo"));

describe("the institution's clock", () => {
  it("reads and writes wall-clock times in the institution's zone on both sides of a clock change", () => {
    // Egypt moves from UTC+2 to UTC+3 at the end of April.
    expect(instantOf("2026-04-20T17:00")).toBe("2026-04-20T15:00:00.000Z");
    expect(instantOf("2026-04-27T17:00")).toBe("2026-04-27T14:00:00.000Z");
    for (const t of ["2026-01-01T00:00", "2026-04-24T01:30", "2026-10-29T22:15", "2026-12-31T23:59"]) expect(localOf(instantOf(t))).toBe(t);
  });

  it("follows the institution, not the device, and ignores a zone the browser does not know", () => {
    setSchoolZone("Asia/Riyadh");
    expect(instantOf("2026-12-11T17:00")).toBe("2026-12-11T14:00:00.000Z");
    expect(formatTime("2026-12-11T14:00:00Z", "en")).toBe("17:00");
    setSchoolZone("Nowhere/Land");
    expect(schoolZone()).toBe("Asia/Riyadh");
  });
});
