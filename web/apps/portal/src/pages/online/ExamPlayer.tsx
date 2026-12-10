import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { api, ApiError, unwrap } from "../../api/client";
import { localized } from "../../i18n";
import { RichDocView, type RichDoc } from "../../lib/richdoc";
import { optionLetter } from "../../lib/exams";
import {
  acknowledge, answered, clearJournal, clock, deviceId, loadJournal, parseMark, pending, record, remainingMs, saveJournal, seedFromPaper,
  type AttemptPaper, type Journal, type PaperQuestion, type Response,
} from "../../lib/grading";
import { ErrorText } from "../../components/ui";

const SAVE_EVERY_MS = 3000;

type Phase = { kind: "loading" } | { kind: "error"; error: unknown } | { kind: "taking" } | { kind: "done"; status: string };

/**
 * The online exam player (M14). Every change goes to a local journal first (so nothing is lost when the tab closes or
 * the connection drops), then to the server in batches; the server keeps the newest answer per question by sequence
 * number. The countdown follows the server's clock. Focus changes are reported as integrity events.
 */
export function ExamPlayer({ sittingId, attemptId, onExit }: { sittingId: string; attemptId?: string | null; onExit: () => void }) {
  const { t, i18n } = useTranslation();
  const device = useMemo(() => deviceId(), []);
  const [paper, setPaper] = useState<AttemptPaper | null>(null);
  const [phase, setPhase] = useState<Phase>({ kind: "loading" });
  const [journal, setJournal] = useState<Journal | null>(null);
  const [index, setIndex] = useState(0);
  const [offset, setOffset] = useState(0);
  const [now, setNow] = useState(() => Date.now());
  const [online, setOnline] = useState(true);
  const [saveError, setSaveError] = useState<unknown>(null);
  const [confirm, setConfirm] = useState(false);
  const journalRef = useRef<Journal | null>(null);
  const events = useRef<{ kind: string; at: string }[]>([]);
  const flushing = useRef(false);
  const submitting = useRef(false);

  const update = useCallback((j: Journal) => { journalRef.current = j; saveJournal(j); setJournal(j); }, []);

  const open = useCallback((p: AttemptPaper) => {
    setPaper(p);
    setOffset(new Date(p.serverTime!).getTime() - Date.now());
    setNow(Date.now());
    if (p.status !== "IN_PROGRESS") { clearJournal(p.attemptId!); setPhase({ kind: "done", status: p.status! }); return; }
    update(seedFromPaper(loadJournal(p.attemptId!), p));
    setPhase({ kind: "taking" });
  }, [update]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const p = attemptId
          ? unwrap(await api.GET("/api/v1/attempts/{id}", { params: { path: { id: attemptId } } }))
          : unwrap(await api.POST("/api/v1/sittings/{id}/attempts", { params: { path: { id: sittingId } }, body: { deviceId: device, clientTime: new Date().toISOString() } }));
        if (!cancelled) open(p as AttemptPaper);
      } catch (e) {
        if (!cancelled) setPhase({ kind: "error", error: e });
      }
    })();
    return () => { cancelled = true; };
  }, [sittingId, attemptId, device, open]);

  /** Sends unacknowledged answers and queued events; a 409 means the attempt closed or moved to another device. */
  const flush = useCallback(async () => {
    const j = journalRef.current;
    if (!j || flushing.current || submitting.current) return;
    flushing.current = true;
    try {
      const items = pending(j).slice(0, 100);
      if (items.length) {
        const res = unwrap(await api.POST("/api/v1/attempts/{id}/answers", { params: { path: { id: j.attemptId }, header: { "X-Device-Id": device } }, body: items }));
        if (res.serverTime) setOffset(new Date(res.serverTime).getTime() - Date.now());
        update(acknowledge(journalRef.current!, (res.acknowledged ?? {}) as Record<string, number>));
      }
      if (events.current.length) {
        const batch = events.current.splice(0);
        await api.POST("/api/v1/attempts/{id}/events", { params: { path: { id: j.attemptId }, header: { "X-Device-Id": device } }, body: batch as never });
      }
      setOnline(true);
      setSaveError(null);
    } catch (e) {
      if (e instanceof ApiError && e.status === 409) {
        // Closed (deadline passed or submitted elsewhere) or taken over by another device: show where it stands.
        const res = await api.GET("/api/v1/attempts/{id}", { params: { path: { id: j.attemptId } } }).catch(() => null);
        const p = res?.data as AttemptPaper | undefined;
        if (p && p.status !== "IN_PROGRESS") { clearJournal(j.attemptId); setPaper(p); setPhase({ kind: "done", status: p.status! }); return; }
        setSaveError(e);
      } else {
        setOnline(false); // kept in the journal; sent when the connection returns
      }
    } finally {
      flushing.current = false;
    }
  }, [device, update]);

  const submit = useCallback(async () => {
    const j = journalRef.current;
    if (!j || submitting.current) return;
    submitting.current = true;
    try {
      const res = unwrap(await api.POST("/api/v1/attempts/{id}/submit", { params: { path: { id: j.attemptId }, header: { "X-Device-Id": device } }, body: pending(j) }));
      clearJournal(j.attemptId);
      setPhase({ kind: "done", status: res.status ?? "SUBMITTED" });
    } catch (e) {
      submitting.current = false;
      setSaveError(e);
    }
  }, [device]);

  // The save loop, the clock, reconnects and focus reporting.
  useEffect(() => {
    if (phase.kind !== "taking") return;
    const saver = setInterval(() => void flush(), SAVE_EVERY_MS);
    const ticker = setInterval(() => setNow(Date.now()), 500);
    const back = () => void flush();
    const visibility = () => {
      events.current.push({ kind: document.hidden ? "FOCUS_LOST" : "FOCUS_RETURNED", at: new Date().toISOString() });
      if (!document.hidden) void flush();
    };
    const offline = () => { setOnline(false); events.current.push({ kind: "NETWORK_LOST", at: new Date().toISOString() }); };
    const restored = () => { events.current.push({ kind: "NETWORK_RESTORED", at: new Date().toISOString() }); back(); };
    window.addEventListener("online", restored);
    window.addEventListener("offline", offline);
    document.addEventListener("visibilitychange", visibility);
    return () => {
      clearInterval(saver); clearInterval(ticker);
      window.removeEventListener("online", restored);
      window.removeEventListener("offline", offline);
      document.removeEventListener("visibilitychange", visibility);
    };
  }, [phase.kind, flush]);

  const left = paper ? remainingMs(paper.deadlineAt!, offset, now) : 0;
  useEffect(() => {
    if (phase.kind === "taking" && paper && left === 0) void submit();
  }, [left, phase.kind, paper, submit]);

  if (phase.kind === "loading") return <p className="muted">{t("common.loading")}</p>;
  if (phase.kind === "error") return <section className="card"><ErrorText error={phase.error} /><button className="secondary" onClick={onExit}>{t("library.back")}</button></section>;
  if (phase.kind === "done") {
    return (
      <section className="card" role="status">
        <h2>{localized(paper?.title, i18n.language)}</h2>
        <p>{t(`online.attemptStatus.${phase.status}`)}</p>
        {paper?.score != null && <p className="grade">{t("online.score", { score: paper.score, max: paper.maxScore })}</p>}
        <button onClick={onExit}>{t("library.back")}</button>
      </section>
    );
  }
  const questions = (paper!.sections ?? []).flatMap((s) => (s.questions ?? []).map((q) => ({ q, section: s })));
  const current = questions[index]!;
  const entries = journal?.entries ?? {};
  const unsent = journal ? pending(journal).length : 0;
  const set = (response: Response) => update(record(journalRef.current!, current.q.examQuestionId!, response));
  const lowTime = left < 5 * 60_000;
  return (
    <div className="player">
      <header className="card player-bar">
        <strong>{localized(paper!.title, i18n.language)}</strong>
        <span className={lowTime ? "badge warn" : "badge"} role="timer" aria-label={t("online.timeLeft")}>{clock(left)}</span>
        <span className={online && unsent === 0 ? "muted" : "badge warn"} role="status">
          {!online ? t("online.offline", { count: unsent }) : unsent > 0 ? t("online.saving") : t("online.saved")}
        </span>
      </header>
      <nav className="card question-nav" aria-label={t("online.questions")}>
        {questions.map(({ q }, i) => (
          <button key={q.examQuestionId} className={`small ${i === index ? "" : "secondary"} ${answered(entries[q.examQuestionId!]?.response) ? "answered" : ""}`}
            aria-current={i === index ? "step" : undefined} onClick={() => setIndex(i)}>
            {q.number}
          </button>
        ))}
      </nav>
      <article className="card">
        {(index === 0 || questions[index - 1]!.section !== current.section) && <h3>{localized(current.section.title, i18n.language)}</h3>}
        <p className="muted">{t("online.questionOf", { n: current.q.number, total: questions.length })} · {t("online.marks", { marks: current.q.marks })}</p>
        <RichDocView doc={current.q.stem as RichDoc} />
        <QuestionInput q={current.q} value={entries[current.q.examQuestionId!]?.response} onChange={set} lang={i18n.language} />
      </article>
      <div className="actions">
        <button className="secondary" disabled={index === 0} onClick={() => setIndex(index - 1)}>{t("online.previous")}</button>
        {index < questions.length - 1
          ? <button onClick={() => setIndex(index + 1)}>{t("online.next")}</button>
          : <button onClick={() => setConfirm(true)}>{t("online.finish")}</button>}
      </div>
      {confirm && (
        <section className="card" role="alertdialog" aria-label={t("online.finish")}>
          <p>{t("online.confirmSubmit", { answered: questions.filter(({ q }) => answered(entries[q.examQuestionId!]?.response)).length, total: questions.length })}</p>
          <div className="actions">
            <button onClick={() => void submit()}>{t("online.submit")}</button>
            <button className="secondary" onClick={() => setConfirm(false)}>{t("common.cancel")}</button>
          </div>
        </section>
      )}
      <ErrorText error={saveError} />
    </div>
  );
}

/** One question's answer control; each type writes the response shape the server grades. */
export function QuestionInput({ q, value, onChange, lang }: { q: PaperQuestion; value: Response | undefined; onChange: (r: Response) => void; lang: string }) {
  const { t } = useTranslation();
  const name = `q-${q.examQuestionId}`;
  const options = q.options ?? [];
  switch (q.type) {
    case "SINGLE_CHOICE":
    case "MULTIPLE_CHOICE": {
      const keys = ((value?.keys as string[] | undefined) ?? []);
      const multi = q.type === "MULTIPLE_CHOICE";
      return (
        <fieldset className="choices">
          {options.map((o, i) => (
            <label key={o.key} className="choice">
              <input type={multi ? "checkbox" : "radio"} name={name} checked={keys.includes(o.key!)}
                onChange={(e) => onChange({ keys: multi ? (e.target.checked ? [...keys, o.key!] : keys.filter((k) => k !== o.key)) : [o.key!] })} />
              <span className="letter">{optionLetter(i, lang)}</span>
              <RichDocView doc={o.body as RichDoc} />
            </label>
          ))}
        </fieldset>
      );
    }
    case "TRUE_FALSE":
      return (
        <fieldset className="choices">
          {[true, false].map((v) => (
            <label key={String(v)} className="choice">
              <input type="radio" name={name} checked={value?.value === v} onChange={() => onChange({ value: v })} />
              {t(v ? "online.true" : "online.false")}
            </label>
          ))}
        </fieldset>
      );
    case "FILL_BLANK": {
      const blanks = (value?.blanks as string[] | undefined) ?? [];
      return (
        <div className="row">
          {Array.from({ length: q.blanks ?? 1 }, (_, i) => (
            <label key={i} className="field">
              <span>{t("online.blank", { n: i + 1 })}</span>
              <input dir="auto" value={blanks[i] ?? ""} onChange={(e) => { const next = [...blanks]; next[i] = e.target.value; onChange({ blanks: next }); }} />
            </label>
          ))}
        </div>
      );
    }
    case "MATCHING": {
      const pairs = (value?.pairs as Record<string, number> | undefined) ?? {};
      return (
        <table className="matching">
          <tbody>
            {options.map((o) => (
              <tr key={o.key}>
                <td><RichDocView doc={o.body as RichDoc} /></td>
                <td>
                  <select aria-label={t("online.matchFor", { n: Number(o.key) + 1 })} value={pairs[o.key!] ?? ""}
                    onChange={(e) => onChange({ pairs: { ...pairs, [o.key!]: e.target.value === "" ? undefined : Number(e.target.value) } })}>
                    <option value="">—</option>
                    {(q.matchingRight ?? []).map((r, i) => <option key={i} value={i}>{optionLetter(i, lang)}. {r}</option>)}
                  </select>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      );
    }
    case "ORDERING": {
      const order = (value?.order as number[] | undefined) ?? options.map((_, i) => i);
      const move = (from: number, to: number) => { const next = [...order]; const [x] = next.splice(from, 1); next.splice(to, 0, x!); onChange({ order: next }); };
      return (
        <ol className="ordering">
          {order.map((printed, pos) => (
            <li key={printed}>
              <RichDocView doc={options[printed]?.body as RichDoc} />
              <button className="small secondary" aria-label={t("online.moveUp")} disabled={pos === 0} onClick={() => move(pos, pos - 1)}>↑</button>
              <button className="small secondary" aria-label={t("online.moveDown")} disabled={pos === order.length - 1} onClick={() => move(pos, pos + 1)}>↓</button>
            </li>
          ))}
        </ol>
      );
    }
    case "NUMERIC":
      return (
        <label className="field">
          <span>{t("online.number")}</span>
          <input inputMode="decimal" dir="ltr" defaultValue={value?.number != null ? String(value.number) : ""}
            onChange={(e) => { const n = parseMark(e.target.value.replace(/^-/, "")); onChange(n == null ? {} : { number: e.target.value.trim().startsWith("-") ? -n : n }); }} />
        </label>
      );
    default:
      return (
        <label className="field">
          <span>{t("online.answer")}</span>
          {q.type === "SHORT_ANSWER"
            ? <input dir="auto" value={(value?.text as string | undefined) ?? ""} onChange={(e) => onChange({ text: e.target.value })} />
            : <textarea dir="auto" rows={8} value={(value?.text as string | undefined) ?? ""} onChange={(e) => onChange({ text: e.target.value })} />}
        </label>
      );
  }
}
