import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../api/client";

export type Sitting = Schemas["ExamSitting"];
export type AttemptPaper = Schemas["AttemptPaper"];
export type PaperQuestion = NonNullable<NonNullable<AttemptPaper["sections"]>[number]["questions"]>[number];
export type AnswerSave = Schemas["AnswerSave"];
export type AttemptRow = Schemas["AttemptStatusRow"];
export type EssayItem = Schemas["EssayGradingItem"];
export type GradedAssessment = Schemas["Assessment"];
export type MarkSheet = Schemas["MarkSheet"];
export type MarkRow = NonNullable<MarkSheet["rows"]>[number];
export type MarkWrite = Schemas["MarkWrite"];
export type MarkAmendment = Schemas["MarkAmendment"];
export type BatchEvent = Schemas["GradeBatchEvent"];
export type GradingScheme = Schemas["GradingScheme"];
export type SchemeCategory = Schemas["SchemeCategory"];
export type ComputedResult = Schemas["ComputedResult"];
export type ReportCard = Schemas["ReportCard"];
export type Appeal = Schemas["Appeal"];
export type AppealStatus = Schemas["AppealStatus"];
export type GradingSettings = Schemas["GradingSettings"];
export type GradingPeriod = Schemas["GradingPeriod"];
export type Response = Record<string, unknown>;

export const CATEGORY_KEYS = ["CLASSWORK", "HOMEWORK", "QUIZ", "MONTHLY", "MIDTERM", "FINAL", "BEHAVIOR", "ATTENDANCE", "PROJECT", "CUSTOM"] as const;
export const SPECIALS = ["ABS", "EXC", "CHEAT"] as const;

export function useGradingPeriods(yearId: string | undefined) {
  return useQuery({
    queryKey: ["grading-periods", yearId],
    enabled: !!yearId,
    queryFn: async () => unwrap(await api.GET("/api/v1/academic-years/{id}/grading-periods", { params: { path: { id: yearId! } } })) as GradingPeriod[],
  });
}

/** Parses a mark typed with Arabic-Indic or Latin digits and an Arabic or Latin decimal point; null when blank or invalid. */
export function parseMark(text: string): number | null {
  const latin = text.trim().replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/[٫,]/g, ".");
  if (!latin || !/^\d+(\.\d+)?$/.test(latin)) return null;
  return Number(latin);
}

// ───────────────────────── the exam player's answer journal ─────────────────────────

/**
 * What the player keeps per attempt in local storage, so an answer survives a closed tab, a reload or a lost
 * connection: the next sequence number, the latest entry per question, and the highest sequence the server
 * acknowledged per question. An entry is "pending" until acknowledged at or above its sequence.
 */
export type Journal = {
  attemptId: string;
  seq: number;
  entries: Record<string, { seq: number; response: Response; savedAt: string }>;
  acked: Record<string, number>;
};

const key = (attemptId: string) => `taallam.journal.${attemptId}`;

export function loadJournal(attemptId: string, storage: Storage = localStorage): Journal {
  try {
    const raw = storage.getItem(key(attemptId));
    if (raw) {
      const j = JSON.parse(raw) as Journal;
      if (j.attemptId === attemptId) return j;
    }
  } catch {
    // A damaged entry is replaced; the server still has every acknowledged answer.
  }
  return { attemptId, seq: 0, entries: {}, acked: {} };
}

export function saveJournal(j: Journal, storage: Storage = localStorage) {
  storage.setItem(key(j.attemptId), JSON.stringify(j));
}

export function clearJournal(attemptId: string, storage: Storage = localStorage) {
  storage.removeItem(key(attemptId));
}

/** Records an answer with the next sequence number (returns a new journal). */
export function record(j: Journal, examQuestionId: string, response: Response, now = new Date()): Journal {
  const seq = j.seq + 1;
  return { ...j, seq, entries: { ...j.entries, [examQuestionId]: { seq, response, savedAt: now.toISOString() } } };
}

/** Entries the server has not acknowledged yet, oldest first, as the save request expects them. */
export function pending(j: Journal): AnswerSave[] {
  return Object.entries(j.entries)
    .filter(([id, e]) => (j.acked[id] ?? 0) < e.seq)
    .sort((a, b) => a[1].seq - b[1].seq)
    .map(([examQuestionId, e]) => ({ examQuestionId, clientSeq: e.seq, clientSavedAt: e.savedAt, response: e.response }));
}

/** Merges the server's acknowledgements (the highest sequence it holds per question). */
export function acknowledge(j: Journal, acked: Record<string, number>): Journal {
  const next = { ...j.acked };
  for (const [id, s] of Object.entries(acked)) next[id] = Math.max(next[id] ?? 0, s);
  return { ...j, acked: next };
}

/**
 * Starts the journal from a paper the server sent (resume on another tab or after a reload): answers the server has
 * are taken unless the local journal holds a newer one; the sequence continues above everything seen.
 */
export function seedFromPaper(j: Journal, paper: AttemptPaper): Journal {
  let out = j;
  for (const q of (paper.sections ?? []).flatMap((s) => s.questions ?? [])) {
    const id = q.examQuestionId!;
    const server = q.savedSeq ?? 0;
    if (server > 0) {
      out = acknowledge(out, { [id]: server });
      const local = out.entries[id];
      if (!local || local.seq < server) {
        out = { ...out, entries: { ...out.entries, [id]: { seq: server, response: (q.savedResponse ?? {}) as Response, savedAt: new Date().toISOString() } } };
      }
    }
    out = { ...out, seq: Math.max(out.seq, server) };
  }
  return out;
}

/** Whether a response counts as answered (for the question navigator). */
export function answered(r: Response | undefined): boolean {
  if (!r) return false;
  return Object.values(r).some((v) =>
    Array.isArray(v) ? v.some((x) => x !== "" && x != null) : typeof v === "object" && v !== null ? Object.keys(v).length > 0 : v !== "" && v != null,
  );
}

/** Milliseconds left, using the offset between the server's clock and this device's (never trusting the device). */
export function remainingMs(deadlineAt: string, serverOffsetMs: number, now = Date.now()): number {
  return Math.max(0, new Date(deadlineAt).getTime() - (now + serverOffsetMs));
}

export function clock(ms: number): string {
  const s = Math.ceil(ms / 1000);
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  return `${h > 0 ? `${h}:` : ""}${String(m).padStart(h > 0 ? 2 : 1, "0")}:${String(sec).padStart(2, "0")}`;
}

/** A stable id for this browser, sent as X-Device-Id so the server can keep one active session per attempt. */
export function deviceId(storage: Storage = localStorage): string {
  let id = storage.getItem("taallam.device");
  if (!id) {
    id = `web-${typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : Math.random().toString(16).slice(2)}`;
    storage.setItem("taallam.device", id);
  }
  return id;
}
