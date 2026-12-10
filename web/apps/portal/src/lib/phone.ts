/**
 * Normalizes what people type for an Egyptian mobile number to E.164.
 * Accepts 01xxxxxxxxx, 1xxxxxxxxx, 00201xxxxxxxxx, +201xxxxxxxxx and Arabic-Indic digits.
 * Numbers already in international form for other countries are kept as they are. Returns null when invalid.
 */
export function normalizePhone(input: string): string | null {
  const digits = toLatinDigits(input).replace(/[\s\-()]/g, "");
  if (/^\+[1-9]\d{7,14}$/.test(digits)) return digits;
  if (/^00[1-9]\d{7,14}$/.test(digits)) return "+" + digits.slice(2);
  if (/^01[0125]\d{8}$/.test(digits)) return "+2" + digits;
  if (/^1[0125]\d{8}$/.test(digits)) return "+20" + digits;
  return null;
}

/** Converts Arabic-Indic (٠-٩) and Eastern Arabic-Indic (۰-۹) digits to Latin digits. */
export function toLatinDigits(s: string): string {
  return s
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0));
}
