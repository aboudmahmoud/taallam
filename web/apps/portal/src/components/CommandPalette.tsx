import { useEffect, useMemo, useRef, useState, type CSSProperties } from "react";
import { useTranslation } from "react-i18next";
import { useNavigate } from "react-router";
import { useQuery } from "@tanstack/react-query";
import { Search, UserRound, type LucideIcon } from "lucide-react";
import { api, unwrap } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import { localized } from "../i18n";
import { foldForSearch, HOME, type NavArea } from "../lib/nav";

interface Hit {
  to: string;
  label: string;
  hint: string;
  icon: LucideIcon;
  hue: number;
}

/** One box that reaches every page and every student the person may see (Ctrl+K). */
export function CommandPalette({ areas, onClose }: { areas: NavArea[]; onClose: () => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const navigate = useNavigate();
  const [text, setText] = useState("");
  const [active, setActive] = useState(0);
  const [wanted, setWanted] = useState("");
  const listRef = useRef<HTMLUListElement>(null);

  useEffect(() => {
    const id = setTimeout(() => setWanted(text.trim()), 250);
    return () => clearTimeout(id);
  }, [text]);

  const students = useQuery({
    queryKey: ["palette-students", wanted],
    enabled: wanted.length >= 2 && can("people:student:view"),
    queryFn: async () => unwrap(await api.GET("/api/v1/students", { params: { query: { q: wanted, limit: 6 } } })).items ?? [],
    staleTime: 30_000,
  });

  const pages = useMemo<Hit[]>(() => {
    const q = foldForSearch(text);
    const every = [
      { to: HOME.to, label: t(HOME.label), hint: "", icon: HOME.icon, hue: 160 },
      ...areas.flatMap((a) => a.pages.map((p) => ({ to: p.to, label: t(p.label), hint: t(`nav.areas.${a.key}`), icon: p.icon, hue: a.hue }))),
    ];
    return q ? every.filter((p) => foldForSearch(`${p.label} ${p.hint}`).includes(q)) : every.slice(0, 8);
  }, [areas, text, t]);
  const people: Hit[] = wanted && text.trim()
    ? (students.data ?? []).map((s) => ({ to: `/students/${s.id}`, label: localized(s.fullName, i18n.language), hint: s.studentCode ?? "", icon: UserRound, hue: 220 }))
    : [];
  const hits = [...people, ...pages];
  const current = Math.min(active, Math.max(hits.length - 1, 0));

  useEffect(() => {
    listRef.current?.querySelector('[aria-selected="true"]')?.scrollIntoView?.({ block: "nearest" });
  }, [current]);

  const open = (h: Hit | undefined) => {
    if (!h) return;
    onClose();
    void navigate(h.to);
  };

  return (
    <div className="palette-back" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div
        className="palette" role="dialog" aria-modal="true" aria-label={t("palette.title")}
        onKeyDown={(e) => {
          if (e.key === "Escape") onClose();
          else if (e.key === "ArrowDown") { e.preventDefault(); setActive(Math.min(current + 1, hits.length - 1)); }
          else if (e.key === "ArrowUp") { e.preventDefault(); setActive(Math.max(current - 1, 0)); }
          else if (e.key === "Enter") { e.preventDefault(); open(hits[current]); }
          // The box is the only thing to focus here; Tab must not reach the page behind.
          else if (e.key === "Tab") e.preventDefault();
        }}
      >
        <label className="palette-box">
          <Search aria-hidden />
          <input
            autoFocus role="combobox" aria-expanded="true" aria-controls="palette-hits" aria-label={t("palette.title")}
            aria-activedescendant={hits.length ? `hit-${current}` : undefined}
            placeholder={can("people:student:view") ? t("palette.placeholder") : t("palette.placeholderPages")}
            value={text} onChange={(e) => { setText(e.target.value); setActive(0); }}
          />
        </label>
        <ul id="palette-hits" role="listbox" ref={listRef} aria-label={t("palette.results")}>
          {hits.map((h, i) => (
            <li key={h.to} id={`hit-${i}`} role="option" aria-selected={i === current} onMouseMove={() => i !== current && setActive(i)} onClick={() => open(h)} style={{ "--hue": h.hue } as CSSProperties}>
              <span className="tint"><h.icon aria-hidden /></span>
              <span>{h.label}</span>
              <small>{h.hint}</small>
            </li>
          ))}
        </ul>
        {hits.length === 0 && <p className="muted palette-none">{students.isFetching || wanted !== text.trim() ? t("common.loading") : t("palette.none")}</p>}
      </div>
    </div>
  );
}
