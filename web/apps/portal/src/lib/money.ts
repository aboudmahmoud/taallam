/** Money as the API sends it (ADR-0010): integer minor units plus an ISO currency. Never a float. */
export type Money = { amountMinor: number; currency: string };

function digits(currency: string): number {
  try {
    return new Intl.NumberFormat("en", { style: "currency", currency }).resolvedOptions().maximumFractionDigits ?? 2;
  } catch {
    return 2;
  }
}

/** Formats minor units for display in the user's language, e.g. 1234567 EGP → "12,345.67 ج.م.‏" / "EGP 12,345.67". */
export function formatMoney(m: Money | null | undefined, lang: string): string {
  if (!m) return "—";
  const d = digits(m.currency);
  const sign = m.amountMinor < 0 ? "-" : "";
  const abs = Math.abs(m.amountMinor);
  const major = Math.floor(abs / 10 ** d);
  const minor = abs % 10 ** d;
  // Format via a decimal string so values past 2^53 / 100 never pass through floating-point division.
  const value = Number(`${sign}${major}.${String(minor).padStart(d, "0")}`);
  return new Intl.NumberFormat(lang === "ar" ? "ar-EG" : "en-GB", { style: "currency", currency: m.currency, minimumFractionDigits: d, maximumFractionDigits: d }).format(value);
}

/** Plain decimal for inputs: 150000 → "1500.00". */
export function toDecimal(minor: number, currency = "EGP"): string {
  const d = digits(currency);
  const sign = minor < 0 ? "-" : "";
  const abs = Math.abs(minor);
  return d === 0 ? `${sign}${abs}` : `${sign}${Math.floor(abs / 10 ** d)}.${String(abs % 10 ** d).padStart(d, "0")}`;
}

const ARABIC_DIGITS = /[٠-٩]/g;

/**
 * Parses what a cashier types ("1500", "1,500.5", "١٥٠٠٫٥٠") into minor units without floating point.
 * Returns null for anything that is not a non-negative amount with at most the currency's decimals.
 */
export function parseMoney(text: string, currency = "EGP"): number | null {
  const d = digits(currency);
  const normalized = text
    .trim()
    .replace(ARABIC_DIGITS, (c) => String(c.charCodeAt(0) - 0x0660))
    .replace(/٫/g, ".")
    .replace(/[,\s٬]/g, "");
  const match = /^(\d+)(?:\.(\d*))?$/.exec(normalized);
  if (!match) return null;
  const frac = match[2] ?? "";
  if (frac.length > d) return null;
  const minor = Number(match[1]) * 10 ** d + Number(frac.padEnd(d, "0") || "0");
  return Number.isSafeInteger(minor) ? minor : null;
}

/** Egyptian banknotes and coins in piastres, largest first, for counting a cash drawer. */
export const EGP_DENOMINATIONS = [20_000, 10_000, 5_000, 2_000, 1_000, 500, 100, 50, 25];
