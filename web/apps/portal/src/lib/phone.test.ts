import { describe, expect, it } from "vitest";
import { normalizePhone, toLatinDigits } from "./phone";

describe("normalizePhone", () => {
  it.each([
    ["01012345678", "+201012345678"],
    ["1012345678", "+201012345678"],
    ["00201012345678", "+201012345678"],
    ["+201012345678", "+201012345678"],
    ["٠١٠١٢٣٤٥٦٧٨", "+201012345678"],
    ["010 1234 5678", "+201012345678"],
    ["+966501234567", "+966501234567"],
  ])("%s → %s", (input, expected) => {
    expect(normalizePhone(input)).toBe(expected);
  });

  it.each(["", "0123", "01312345678", "abc"])("rejects %s", (input) => {
    expect(normalizePhone(input)).toBeNull();
  });

  it("converts Eastern Arabic-Indic digits", () => {
    expect(toLatinDigits("۱۲۳")).toBe("123");
  });
});
