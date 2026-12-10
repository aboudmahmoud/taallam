import { useId, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";

/**
 * Small SVG charts for analytics. Colour follows the series' role, never its rank: series 1 is the subject of the
 * chart (the student, the class), series 2 its comparison (the class average). At most two series per chart; text
 * uses the page's text colours and every chart has a table view, so nothing is told by colour alone.
 */
export type Point = { x: string; y: number | null | undefined; label?: string };
export type Series = { name: string; points: Point[] };

const fmt = (v: number | null | undefined, unit?: string) =>
  v == null ? "—" : `${Number.isInteger(v) ? v : v.toFixed(1)}${unit === "percent" ? "%" : ""}`;

function rtl() {
  return typeof document !== "undefined" && document.documentElement.dir === "rtl";
}

function ChartFrame({ title, table, children }: { title: string; table: ReactNode; children: ReactNode }) {
  const { t } = useTranslation();
  const [asTable, setAsTable] = useState(false);
  return (
    <figure className="chart">
      <figcaption>
        <strong>{title}</strong>
        <button type="button" className="link small" onClick={() => setAsTable((v) => !v)}>{asTable ? t("charts.showChart") : t("charts.showTable")}</button>
      </figcaption>
      {asTable ? table : children}
    </figure>
  );
}

function Legend({ series }: { series: Series[] }) {
  if (series.length < 2) return null;
  return (
    <ul className="chart-legend">
      {series.map((s, i) => <li key={s.name}><span className={`swatch s${i + 1}`} aria-hidden />{s.name}</li>)}
    </ul>
  );
}

/** A line per series over shared x labels (dates or periods), 0–100 by default, with a crosshair tooltip. */
export function LineChart({ title, series, unit = "percent", max }: { title: string; series: Series[]; unit?: string; max?: number }) {
  const { t } = useTranslation();
  const id = useId();
  const [hover, setHover] = useState<number | null>(null);
  const xs = Array.from(new Set(series.flatMap((s) => s.points.map((p) => p.x))));
  const values = series.flatMap((s) => s.points.map((p) => p.y).filter((v): v is number => v != null));
  const top = max ?? (unit === "percent" ? 100 : Math.max(1, ...values) * 1.1);
  const W = 560, H = 220, L = 36, R = 12, T = 12, B = 28;
  const flip = rtl();
  const xAt = (i: number) => {
    const x = xs.length < 2 ? (L + W - R) / 2 : L + (i * (W - L - R)) / (xs.length - 1);
    return flip ? W - x + L - R : x;
  };
  const yAt = (v: number) => T + (1 - v / top) * (H - T - B);
  const table = (
    <table className="table small">
      <thead><tr><th>{t("charts.when")}</th>{series.map((s) => <th key={s.name}>{s.name}</th>)}</tr></thead>
      <tbody>{xs.map((x) => <tr key={x}><td>{x}</td>{series.map((s) => <td key={s.name}>{fmt(s.points.find((p) => p.x === x)?.y, unit)}</td>)}</tr>)}</tbody>
    </table>
  );
  if (xs.length === 0) return <ChartFrame title={title} table={table}><p className="muted">{t("charts.noData")}</p></ChartFrame>;
  return (
    <ChartFrame title={title} table={table}>
      <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-labelledby={`${id}-d`} className="chart-svg" onMouseLeave={() => setHover(null)}>
        <desc id={`${id}-d`}>{title}</desc>
        {[0, 0.5, 1].map((f) => (
          <g key={f}>
            <line x1={L} x2={W - R} y1={yAt(top * f)} y2={yAt(top * f)} className="grid" />
            <text x={flip ? W - R + 4 : L - 6} y={yAt(top * f) + 4} className="axis" textAnchor={flip ? "start" : "end"}>{fmt(Math.round(top * f), unit)}</text>
          </g>
        ))}
        {series.map((s, si) => {
          const pts = xs.map((x, i) => [i, s.points.find((p) => p.x === x)?.y] as const).filter((p): p is readonly [number, number] => p[1] != null);
          return (
            <g key={s.name} className={`series s${si + 1}`}>
              <polyline fill="none" points={pts.map(([i, v]) => `${xAt(i)},${yAt(v)}`).join(" ")} />
              {pts.map(([i, v]) => <circle key={i} cx={xAt(i)} cy={yAt(v)} r={4} />)}
            </g>
          );
        })}
        {[0, xs.length - 1].filter((i, k, a) => a.indexOf(i) === k).map((i) => (
          <text key={i} x={xAt(i)} y={H - 8} className="axis" textAnchor="middle">{xs[i]}</text>
        ))}
        {xs.map((x, i) => {
          const band = xs.length < 2 ? W - L - R : (W - L - R) / (xs.length - 1);
          return <rect key={x} x={xAt(i) - band / 2} y={T} width={band} height={H - T - B} fill="transparent" onMouseEnter={() => setHover(i)} onFocus={() => setHover(i)} tabIndex={0} aria-label={x} />;
        })}
        {hover != null && <line x1={xAt(hover)} x2={xAt(hover)} y1={T} y2={H - B} className="crosshair" />}
      </svg>
      {hover != null && (
        <div className="chart-tip" role="status">
          <strong>{xs[hover]}</strong>
          {series.map((s) => <span key={s.name}>{s.name}: {fmt(s.points.find((p) => p.x === xs[hover])?.y, unit)}</span>)}
        </div>
      )}
      <Legend series={series} />
    </ChartFrame>
  );
}

export type Bar = { label: string; value: number | null | undefined; compare?: number | null };

/** Horizontal bars, labelled at the end; an optional comparison (class average) is drawn as a thin tick. */
export function BarChart({ title, bars, unit = "percent", compareName, valueName }: { title: string; bars: Bar[]; unit?: string; compareName?: string; valueName?: string }) {
  const { t } = useTranslation();
  const [hover, setHover] = useState<number | null>(null);
  const top = unit === "percent" ? 100 : Math.max(1, ...bars.map((b) => Math.max(b.value ?? 0, b.compare ?? 0)));
  const table = (
    <table className="table small">
      <thead><tr><th />{<th>{valueName ?? t("charts.value")}</th>}{compareName && <th>{compareName}</th>}</tr></thead>
      <tbody>{bars.map((b) => <tr key={b.label}><td>{b.label}</td><td>{fmt(b.value, unit)}</td>{compareName && <td>{fmt(b.compare, unit)}</td>}</tr>)}</tbody>
    </table>
  );
  if (bars.length === 0) return <ChartFrame title={title} table={table}><p className="muted">{t("charts.noData")}</p></ChartFrame>;
  return (
    <ChartFrame title={title} table={table}>
      <ul className="bars" onMouseLeave={() => setHover(null)}>
        {bars.map((b, i) => (
          <li key={b.label} onMouseEnter={() => setHover(i)} title={`${b.label}: ${fmt(b.value, unit)}${compareName ? ` · ${compareName}: ${fmt(b.compare, unit)}` : ""}`}>
            <span className="bar-label">{b.label}</span>
            <span className="bar-track">
              <span className="bar-fill s1" style={{ inlineSize: `${Math.max(0, Math.min(100, ((b.value ?? 0) / top) * 100))}%` }} />
              {b.compare != null && <span className="bar-compare" style={{ insetInlineStart: `${Math.min(100, (b.compare / top) * 100)}%` }} aria-hidden />}
            </span>
            <span className={`bar-value${hover === i ? " strong" : ""}`}>{fmt(b.value, unit)}</span>
          </li>
        ))}
      </ul>
      {compareName && <ul className="chart-legend"><li><span className="swatch s1" aria-hidden />{valueName ?? t("charts.value")}</li><li><span className="swatch tick" aria-hidden />{compareName}</li></ul>}
    </ChartFrame>
  );
}

/** A headline number. */
export function Kpi({ label, value, unit }: { label: string; value: number | string | null | undefined; unit?: string }) {
  const { i18n } = useTranslation();
  let text: string;
  if (value == null) text = "—";
  else if (typeof value === "string") text = value;
  else if (unit?.startsWith("minor:")) text = new Intl.NumberFormat(i18n.language === "ar" ? "ar-EG" : "en-GB", { style: "currency", currency: unit.slice(6) }).format(value / 100);
  else text = fmt(value, unit);
  return (
    <div className="kpi">
      <span className="kpi-value">{text}</span>
      <span className="kpi-label">{label}</span>
    </div>
  );
}
