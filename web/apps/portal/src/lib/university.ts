import type { Schemas } from "../api/client";

export type Course = Schemas["Course"];
export type Section = Schemas["CourseSection"];
export type Registration = Schemas["CourseRegistration"];
export type Standing = Schemas["AcademicStanding"];
type Rule = { course?: string; minGrade?: string | null; all?: Rule[]; any?: Rule[] };

/** "MATH101 (C) + (CS101 / CS102)": + means all of them, / means any of them. */
export function ruleText(rule: unknown, nested = false): string {
  const r = (rule ?? {}) as Rule;
  if (r.course) return r.minGrade ? `${r.course} (${r.minGrade})` : r.course;
  const list = r.all ?? r.any ?? [];
  const text = list.map((x) => ruleText(x, true)).join(r.all ? " + " : " / ");
  return nested && list.length > 1 ? `(${text})` : text;
}

/** Reads the same notation back into the contract's tree; null for an empty rule. Throws on text it cannot read. */
export function parseRule(text: string): Rule | null {
  const tokens = text.match(/\(([A-Za-z][+-]?)\)|[()+/]|[^()+/]+/g)?.map((x) => x.trim()).filter(Boolean) ?? [];
  if (tokens.length === 0) return null;
  let i = 0;
  const group = (): Rule => {
    const items = [atom()];
    let op: string | null = null;
    while (tokens[i] === "+" || tokens[i] === "/") {
      if (op && op !== tokens[i]) throw new Error("mixed");
      op = tokens[i++];
      items.push(atom());
    }
    return items.length === 1 ? items[0] : op === "+" ? { all: items } : { any: items };
  };
  const atom = (): Rule => {
    if (tokens[i] === "(") {
      i++;
      const g = group();
      if (tokens[i++] !== ")") throw new Error("unclosed");
      return g;
    }
    const code = tokens[i++];
    if (!code || /^[()+/]/.test(code)) throw new Error("course expected");
    const grade = /^\(([A-Za-z][+-]?)\)$/.exec(tokens[i] ?? "");
    if (grade) i++;
    return grade ? { course: code.toUpperCase(), minGrade: grade[1].toUpperCase() } : { course: code.toUpperCase() };
  };
  const rule = group();
  if (i !== tokens.length) throw new Error("unexpected text");
  return rule;
}

export const active = (r: Registration) => r.status === "REGISTERED" || r.status === "WAITLISTED";
export const credits = (list: Registration[]) => list.filter(active).reduce((n, r) => n + (r.creditHours ?? 0), 0);
