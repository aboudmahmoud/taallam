import { api, fetchBlob, saveBlob, unwrap, type Schemas } from "../api/client";
import type { RichDoc, RichNode } from "./richdoc";

export type Question = Schemas["Question"];
export type QuestionWrite = Schemas["QuestionWrite"];
export type QuestionType = Schemas["QuestionType"];
export type QuestionOption = Schemas["QuestionOption"];
export type Exam = Schemas["Exam"];
export type ExamWrite = Schemas["ExamWrite"];
export type ExamSection = Schemas["ExamSection"];
export type ExamQuestion = Schemas["ExamQuestion"];
export type ExamVariant = Schemas["ExamVariant"];
export type ExamStructure = Schemas["ExamStructure"];
export type BlueprintRule = Schemas["BlueprintRule"];
export type PrintRequest = Schemas["ExamPrintRequest"];
export type SeatingPlan = Schemas["SeatingPlan"];
export type WordImportReport = Schemas["WordImportReport"];

export const QUESTION_TYPES: QuestionType[] = [
  "SINGLE_CHOICE", "MULTIPLE_CHOICE", "TRUE_FALSE", "FILL_BLANK", "MATCHING", "ORDERING", "NUMERIC", "SHORT_ANSWER", "ESSAY",
];

export const isChoice = (t: QuestionType) => t === "SINGLE_CHOICE" || t === "MULTIPLE_CHOICE";

/** Option letters as printed: Arabic أ ب ج … for Arabic exams, A B C … otherwise (same as the server's papers). */
export function optionLetter(i: number, lang: string): string {
  const ar = ["أ", "ب", "ج", "د", "هـ", "و", "ز", "ح"];
  return lang === "ar" ? (ar[i] ?? String(i + 1)) : String.fromCharCode(65 + i);
}

/**
 * One line of text as a paragraph, with `$…$` as an inline equation; the inverse of [inlineText]. Options and short
 * answers are written this way, like the Excel and Word imports.
 */
export function paragraphOf(line: string): RichNode {
  const parts: RichNode[] = [];
  const re = /\$([^$]{1,4000})\$/g;
  let at = 0;
  for (let m = re.exec(line); m; m = re.exec(line)) {
    if (m.index > at) parts.push({ type: "text", text: line.slice(at, m.index) });
    parts.push({ type: "mathInline", attrs: { latex: m[1]!.trim() } });
    at = m.index + m[0].length;
  }
  if (at < line.length) parts.push({ type: "text", text: line.slice(at) });
  return { type: "paragraph", content: parts };
}

export function docOf(text: string): RichDoc {
  const lines = text.split("\n").map((l) => l.trim()).filter(Boolean);
  return { type: "doc", content: (lines.length ? lines : [""]).map(paragraphOf) };
}

/** Text of a document with equations as `$latex$`, one line per paragraph. */
export function inlineText(doc: RichNode | null | undefined): string {
  if (!doc) return "";
  const walk = (n: RichNode): string => {
    if (n.type === "text") return n.text ?? "";
    if (n.type === "mathInline" || n.type === "mathBlock") return `$${String(n.attrs?.latex ?? "")}$`;
    const inner = (n.content ?? []).map(walk);
    return n.type === "doc" ? inner.join("\n") : inner.join("");
  };
  return walk(doc);
}

/** A tolerance-aware short label for a key entry, as on the printed answer key. */
export function keyLabel(entry: ExamVariant["answerKey"][number], lang: string, tf: (v: boolean) => string): string {
  if (entry.correct?.length) return entry.correct.map((i) => optionLetter(i, lang)).join("، ");
  if (entry.sequence?.length) {
    return entry.type === "MATCHING"
      ? entry.sequence.map((s, i) => `${i + 1}←${optionLetter(s, lang)}`).join(" ")
      : entry.sequence.map((s) => optionLetter(s, lang)).join(" ← ");
  }
  const a = entry.answer as Record<string, unknown> | null | undefined;
  if (!a) return "—";
  if (typeof a.value === "boolean") return tf(a.value);
  if (a.value !== undefined) return `${String(a.value)}${a.tolerance ? ` ± ${String(a.tolerance)}` : ""}${a.unit ? ` ${String(a.unit)}` : ""}`;
  if (Array.isArray(a.blanks)) return (a.blanks as string[][]).map((b) => b.join(" / ")).join(" | ");
  if (Array.isArray(a.accepted)) return (a.accepted as string[]).join(" / ");
  return "—";
}

export const etag = (version: number | undefined) => ({ "If-Match": `"${version ?? 0}"` });

/** Downloads the file a finished job produced (a printed exam, a sheet), under the server's file name. */
export async function downloadJobResult(fileId: string): Promise<void> {
  const info = unwrap(await api.GET("/api/v1/files/{id}", { params: { path: { id: fileId } } })) as { downloadUrl?: string | null; fileName?: string };
  if (!info.downloadUrl) throw new Error("no-download-url");
  const url = new URL(info.downloadUrl, window.location.origin);
  const { blob, fileName } = await fetchBlob(url.pathname + url.search);
  saveBlob(blob, fileName ?? info.fileName ?? "exam.pdf");
}
