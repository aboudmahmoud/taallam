import i18n from "i18next";
import { initReactI18next } from "react-i18next";
import ar from "./ar.json";
import en from "./en.json";

export const LANGUAGES = ["ar", "en"] as const;
export type Language = (typeof LANGUAGES)[number];
const STORAGE_KEY = "taallam.lang";

function initialLanguage(): Language {
  const saved = localStorage.getItem(STORAGE_KEY);
  return saved === "en" || saved === "ar" ? saved : "ar";
}

/** Keeps <html lang dir> in step with the language so the whole layout mirrors (Arabic is RTL and the default). */
function applyDocumentDirection(lng: string) {
  document.documentElement.lang = lng;
  document.documentElement.dir = i18n.dir(lng);
}

i18n.on("languageChanged", (lng) => {
  localStorage.setItem(STORAGE_KEY, lng);
  applyDocumentDirection(lng);
});

void i18n.use(initReactI18next).init({
  resources: { ar: { translation: ar }, en: { translation: en } },
  lng: initialLanguage(),
  fallbackLng: "ar",
  interpolation: { escapeValue: false },
});
applyDocumentDirection(i18n.language);

/** Picks the Arabic or English text of a LocalizedText, falling back to Arabic. */
export function localized(text: { ar: string; en?: string | null } | undefined, lng: string): string {
  if (!text) return "";
  return lng === "en" && text.en ? text.en : text.ar;
}

export default i18n;
