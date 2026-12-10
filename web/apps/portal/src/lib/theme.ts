/** White-label colours (R0.4): the institution's primary colour, with text on it that stays readable. */
export function contrastText(hex: string): "#ffffff" | "#1c2321" {
  const n = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
  const l = 0.2126 * n[0] + 0.7152 * n[1] + 0.0722 * n[2];
  // White on the colour against dark on the colour: the higher WCAG contrast wins.
  return 1.05 / (l + 0.05) >= (l + 0.05) / (0.0168 + 0.05) ? "#ffffff" : "#1c2321";
}

export function applyTheme(primary: string | null | undefined, root: HTMLElement = document.documentElement) {
  if (!primary || !/^#[0-9a-f]{6}$/i.test(primary)) return;
  root.style.setProperty("--brand", primary);
  root.style.setProperty("--brand-contrast", contrastText(primary));
}
