import { useLayoutEffect, useRef, useState, type PointerEvent } from "react";
import { useTranslation } from "react-i18next";
import { ArrowDown, ArrowUp, Minus } from "lucide-react";
import type { Schemas } from "../../api/client";
import { localized } from "../../i18n";

type Table = Schemas["LevelTable"];
type Row = Schemas["LevelRow"];
type Way = Row["direction"];

/** Never rounded up: 84.7% is still "very good", so it must not read 85%. */
export const percent = (v: number | null | undefined) => (v == null ? "—" : `${Math.floor(v)}%`);

/** The periods that hold anything: a year's empty start says nothing. */
export const firstPeriod = (table: Table) => Math.max(0, table.periods.findIndex((_, i) => table.rows.some((r) => r.cells[i].percent != null)));
const lastPeriod = (table: Table) => table.periods.reduce((last, _, i) => (table.rows.some((r) => r.cells[i].percent != null) ? i : last), -1);

/** The chart starts a little under the weakest level shown, so that a change of a few points can be seen. */
export function floorOf(table: Table) {
  const all = table.rows.flatMap((r) => r.cells.map((c) => c.percent)).filter((v): v is number => v != null);
  return Math.max(0, Math.min(80, Math.floor((Math.min(100, ...all) - 5) / 10) * 10));
}

export function Direction({ way }: { way: Way }) {
  const { t } = useTranslation();
  const Icon = way === "UP" ? ArrowUp : way === "DOWN" ? ArrowDown : Minus;
  return <span className={`direction ${way}`}><Icon aria-hidden />{t(`levels.direction.${way}`)}</span>;
}

/** A row's rise and fall in miniature. Time runs the way the page reads, as in the table's columns. */
export function Spark({ row, floor }: { row: Row; floor: number }) {
  const { i18n } = useTranslation();
  const known = row.cells.map((c) => c.percent).filter((v): v is number => v != null);
  if (known.length < 2) return null;
  const W = 72, H = 28;
  const at = known.map((v, i) => {
    const x = 3 + (i * (W - 6)) / (known.length - 1);
    return [i18n.language === "ar" ? W - x : x, 3 + (1 - (v - floor) / (100 - floor)) * (H - 6)] as const;
  });
  const [x, y] = at[at.length - 1];
  return <svg className={`spark ${row.direction}`} width={W} height={H} aria-hidden><polyline points={at.map((p) => p.join(",")).join(" ")} /><circle cx={x} cy={y} r={3} /></svg>;
}

function useWidth() {
  const ref = useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(800);
  useLayoutEffect(() => {
    const el = ref.current;
    if (!el || typeof ResizeObserver === "undefined") return;
    const seen = new ResizeObserver(([e]) => setWidth(Math.max(260, Math.round(e.contentRect.width))));
    seen.observe(el);
    return () => seen.disconnect();
  }, []);
  return [ref, width] as const;
}

/**
 * The level table as a picture: the chosen row in full, the average beside it, every other row faint behind them, over
 * the bands of the scale. `chosen` is a row's place in the table, or null for the average alone.
 */
export function LevelChart({ table, chosen, onChoose, averageName, pickLabel, fallbackName }: {
  table: Table; chosen: number | null; onChoose: (i: number | null) => void; averageName: string; pickLabel: string; fallbackName: string;
}) {
  const { t, i18n } = useTranslation();
  const [box, W] = useWidth();
  const [hover, setHover] = useState<number | null>(null);
  const start = firstPeriod(table);
  const periods = table.periods.slice(start, lastPeriod(table) + 1);
  const ar = i18n.language === "ar";
  const date = new Intl.DateTimeFormat(ar ? "ar-EG" : "en-GB", table.bucket === "WEEK" ? { day: "numeric", month: "short", timeZone: "UTC" } : { month: "long", timeZone: "UTC" });
  const when = (i: number) => date.format(new Date(`${periods[i].startsOn}T00:00:00Z`));
  const nameOf = (r: Row) => (r.name ? localized(r.name as { ar: string; en?: string }, i18n.language) : fallbackName);
  if (periods.length === 0) return null;

  const single = table.rows.length === 1;
  const row = single ? table.rows[0] : chosen == null ? null : table.rows[chosen];
  const main = row ?? table.average;
  const mainName = row ? nameOf(row) : averageName;
  const values = (r: { cells: Row["cells"] }) => r.cells.slice(start, start + periods.length).map((c) => c.percent ?? null);
  const points = values(main);
  const average = row && !single ? values(table.average) : null;

  const narrow = W < 560;
  const H = narrow ? 240 : 300, top = 22, bottom = 30, axis = 44, end = narrow ? 18 : 78;
  const floor = floorOf(table);
  const step = periods.length < 2 ? 0 : (W - axis - end - 24) / (periods.length - 1);
  const mirror = (x: number) => (ar ? W - x : x);
  const xAt = (i: number) => mirror(periods.length < 2 ? (axis + W - end) / 2 : axis + 12 + i * step);
  const yAt = (v: number) => top + (1 - (Math.min(100, v) - floor) / (100 - floor)) * (H - top - bottom);
  const line = (vs: (number | null)[]) => vs.map((v, i) => (v == null ? null : `${xAt(i)},${yAt(v)}`)).filter(Boolean).join(" ");
  const left = Math.min(mirror(axis), mirror(W - end)), wide = W - axis - end;
  const every = Math.max(1, Math.ceil(periods.length / Math.max(2, Math.floor(wide / 78))));

  const known = points.filter((v): v is number => v != null);
  const before = known.slice(0, -1);
  const mean = before.reduce((a, b) => a + b, 0) / (before.length || 1);
  const why = known.length < 2 ? t("levels.chart.oneOnly") : t(`levels.chart.why.${main.direction}`, { last: percent(known[known.length - 1]), before: percent(mean) });
  const counts = (["UP", "FLAT", "DOWN"] as const).map((way) => [way, table.rows.filter((r) => r.direction === way && r.cells.filter((c) => c.percent != null).length > 1).length] as const);

  const track = (e: PointerEvent<SVGSVGElement>) => {
    const x = e.clientX - e.currentTarget.getBoundingClientRect().left;
    setHover(periods.reduce((best, _, i) => (Math.abs(xAt(i) - x) < Math.abs(xAt(best) - x) ? i : best), 0));
  };

  return (
    <figure className="level-chart">
      <figcaption>
        <div>
          <h2>{mainName} {known.length > 1 && <Direction way={main.direction} />}</h2>
          <p className="muted">{why}</p>
        </div>
        {!single && (
          <label className="field">
            <span>{pickLabel}</span>
            <select value={chosen ?? ""} onChange={(e) => onChoose(e.target.value === "" ? null : Number(e.target.value))}>
              <option value="">{averageName}</option>
              {table.rows.map((r, i) => <option key={r.id ?? i} value={i}>{nameOf(r)}</option>)}
            </select>
          </label>
        )}
      </figcaption>
      <div className="level-plot" ref={box}>
        <svg width={W} height={H} role="img" aria-label={`${mainName}: ${why}`} onPointerMove={track} onPointerDown={track} onPointerLeave={() => setHover(null)}>
          {table.scale.map((s, i) => {
            const high = i === 0 ? 100 : table.scale[i - 1].from, low = Math.max(floor, s.from);
            if (high <= floor) return null;
            return (
              <g key={s.level}>
                <rect className={`band ${s.level}`} x={left} width={wide} y={yAt(high)} height={yAt(low) - yAt(high)} />
                {!narrow && <text className="axis" x={mirror(W - end + 8)} y={(yAt(high) + yAt(low)) / 2 + 4} textAnchor="start">{t(`levels.level.${s.level}`)}</text>}
                {low > floor && <text className="axis" x={mirror(axis - 8)} y={yAt(low) + 4} textAnchor="end">{low}%</text>}
              </g>
            );
          })}
          <text className="axis" x={mirror(axis - 8)} y={yAt(100) + 4} textAnchor="end">100%</text>
          <text className="axis" x={mirror(axis - 8)} y={yAt(floor) + 4} textAnchor="end">{floor}%</text>
          {periods.map((p, i) => (periods.length - 1 - i) % every === 0 && <text key={p.key} className="axis" x={xAt(i)} y={H - 8} textAnchor="middle">{when(i)}</text>)}
          {hover != null && <line className="crosshair" x1={xAt(hover)} x2={xAt(hover)} y1={top} y2={H - bottom} />}
          {!single && table.rows.map((r, i) => i !== chosen && (
            <g key={r.id ?? i} className={table.rows.length > 12 ? "other many" : "other"} onClick={() => onChoose(i)}>
              <title>{nameOf(r)}</title>
              <polyline className="reach" points={line(values(r))} />
              <polyline className="line" points={line(values(r))} />
            </g>
          ))}
          {average && <polyline className="average" points={line(average)} />}
          <polyline className="main" points={line(points)} />
          {points.map((v, i) => v != null && (
            <g key={periods[i].key}>
              <circle className="main" cx={xAt(i)} cy={yAt(v)} r={hover === i ? 6 : 4.5} />
              {step >= 40 && <text className="value" x={xAt(i)} y={yAt(v) - 10} textAnchor="middle">{percent(v)}</text>}
            </g>
          ))}
        </svg>
        {hover != null && (
          <div className="chart-tip" style={{ insetInlineStart: "auto", insetInlineEnd: "auto", left: Math.max(0, Math.min(W - 170, xAt(hover) - 85)), top: H - bottom - 8 }}>
            <strong>{when(hover)}</strong>
            <span>{mainName}: {percent(points[hover])}</span>
            {average && <span>{averageName}: {percent(average[hover])}</span>}
          </div>
        )}
      </div>
      <ul className="level-key">
        <li><span className="stroke main" aria-hidden />{mainName}</li>
        {average && <li><span className="stroke average" aria-hidden />{averageName}</li>}
        {!single && counts.map(([way, n]) => <li key={way} className="count"><Direction way={way} /> <strong>{n}</strong></li>)}
      </ul>
    </figure>
  );
}
