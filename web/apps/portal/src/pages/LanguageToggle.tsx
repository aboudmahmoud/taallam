import { useTranslation } from "react-i18next";

export function LanguageToggle() {
  const { t, i18n } = useTranslation();
  return (
    <button type="button" className="link" lang={i18n.language === "ar" ? "en" : "ar"} onClick={() => void i18n.changeLanguage(i18n.language === "ar" ? "en" : "ar")}>
      {t("lang.switch")}
    </button>
  );
}
