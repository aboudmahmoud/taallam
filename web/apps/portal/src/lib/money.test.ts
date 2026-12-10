import { describe, expect, it } from "vitest";
import { EGP_DENOMINATIONS, formatMoney, parseMoney, toDecimal } from "./money";

describe("money", () => {
  it("parses typed amounts into minor units exactly", () => {
    expect(parseMoney("1500")).toBe(150000);
    expect(parseMoney("1,500.5")).toBe(150050);
    expect(parseMoney("0.07")).toBe(7);
    expect(parseMoney("١٥٠٠٫٢٥")).toBe(150025);
    expect(parseMoney("12.345")).toBeNull();
    expect(parseMoney("-5")).toBeNull();
    expect(parseMoney("abc")).toBeNull();
    expect(parseMoney("")).toBeNull();
  });

  it("round-trips through the input format", () => {
    for (const minor of [0, 1, 99, 100, 150050, 123456789]) expect(parseMoney(toDecimal(minor))).toBe(minor);
    expect(toDecimal(-150)).toBe("-1.50");
  });

  it("formats in both languages with two decimals", () => {
    expect(formatMoney({ amountMinor: 1234567, currency: "EGP" }, "en")).toContain("12,345.67");
    expect(formatMoney({ amountMinor: 5, currency: "EGP" }, "en")).toContain("0.05");
    expect(formatMoney(null, "ar")).toBe("—");
    expect(formatMoney({ amountMinor: 150000, currency: "EGP" }, "ar")).toMatch(/[٠-٩]/);
  });

  it("lists denominations largest first", () => {
    expect([...EGP_DENOMINATIONS].sort((a, b) => b - a)).toEqual(EGP_DENOMINATIONS);
  });
});
