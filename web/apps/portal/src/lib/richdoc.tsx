import katex from "katex";
import "katex/dist/katex.min.css";
import type { ReactNode } from "react";

/** TipTap/ProseMirror JSON as stored by the server (R6.1). Only known node types are rendered; nothing is parsed as HTML. */
export type RichNode = {
  type: string;
  text?: string;
  attrs?: Record<string, unknown>;
  marks?: { type: string; attrs?: Record<string, unknown> }[];
  content?: RichNode[];
};
export type RichDoc = RichNode & { type: "doc" };

export const emptyDoc = (): RichDoc => ({ type: "doc", content: [{ type: "paragraph" }] });

/** KaTeX HTML for a formula; invalid LaTeX shows as an error span instead of throwing. `trust` stays off, so \href etc. are refused. */
export function latexHtml(latex: string, display: boolean): string {
  return katex.renderToString(latex, { throwOnError: false, displayMode: display, output: "htmlAndMathml", strict: "ignore" });
}

export function Formula({ latex, display = false }: { latex: string; display?: boolean }) {
  return display ? (
    <div className="math-block" dir="ltr" dangerouslySetInnerHTML={{ __html: latexHtml(latex, true) }} />
  ) : (
    <span className="math-inline" dir="ltr" dangerouslySetInnerHTML={{ __html: latexHtml(latex, false) }} />
  );
}

const SAFE_LINK = /^(https?:|mailto:)/i;

function withMarks(text: ReactNode, marks: RichNode["marks"], key: string): ReactNode {
  return (marks ?? []).reduce<ReactNode>((inner, m, i) => {
    const k = `${key}-m${i}`;
    switch (m.type) {
      case "bold": return <strong key={k}>{inner}</strong>;
      case "italic": return <em key={k}>{inner}</em>;
      case "underline": return <u key={k}>{inner}</u>;
      case "strike": return <s key={k}>{inner}</s>;
      case "code": return <code key={k}>{inner}</code>;
      case "subscript": return <sub key={k}>{inner}</sub>;
      case "superscript": return <sup key={k}>{inner}</sup>;
      case "highlight": return <mark key={k}>{inner}</mark>;
      case "link": {
        const href = String(m.attrs?.href ?? "");
        return SAFE_LINK.test(href) ? <a key={k} href={href} target="_blank" rel="noopener noreferrer nofollow">{inner}</a> : inner;
      }
      default: return inner;
    }
  }, text);
}

function renderNode(node: RichNode, key: string, urls: (fileId: string) => string | undefined): ReactNode {
  const kids = () => (node.content ?? []).map((c, i) => renderNode(c, `${key}-${i}`, urls));
  switch (node.type) {
    case "doc": return <>{kids()}</>;
    case "paragraph": return <p key={key}>{kids()}</p>;
    case "text": return <span key={key}>{withMarks(node.text ?? "", node.marks, key)}</span>;
    case "heading": {
      const level = Math.min(Math.max(Number(node.attrs?.level ?? 2), 1), 4);
      const Tag = (`h${level + 1}` as "h2" | "h3" | "h4" | "h5");
      return <Tag key={key}>{kids()}</Tag>;
    }
    case "bulletList": return <ul key={key}>{kids()}</ul>;
    case "orderedList": return <ol key={key}>{kids()}</ol>;
    case "listItem": return <li key={key}>{kids()}</li>;
    case "blockquote": return <blockquote key={key}>{kids()}</blockquote>;
    case "codeBlock": return <pre key={key} dir="ltr"><code>{kids()}</code></pre>;
    case "hardBreak": return <br key={key} />;
    case "horizontalRule": return <hr key={key} />;
    case "mathInline": return <Formula key={key} latex={String(node.attrs?.latex ?? "")} />;
    case "mathBlock": return <Formula key={key} latex={String(node.attrs?.latex ?? "")} display />;
    case "image": {
      const src = urls(String(node.attrs?.fileId ?? ""));
      const alt = String(node.attrs?.alt ?? "");
      return src ? <img key={key} className="doc-image" src={src} alt={alt} /> : <span key={key} className="muted">[{alt || "image"}]</span>;
    }
    case "table": return <table key={key} className="doc-table"><tbody>{kids()}</tbody></table>;
    case "tableRow": return <tr key={key}>{kids()}</tr>;
    case "tableHeader": return <th key={key}>{kids()}</th>;
    case "tableCell": return <td key={key}>{kids()}</td>;
    default: return null;
  }
}

/** Read-only rendering of a rich document; [urls] resolves image file ids to (signed or local) links. */
export function RichDocView({ doc, urls = () => undefined }: { doc: RichNode | null | undefined; urls?: (fileId: string) => string | undefined }) {
  if (!doc) return null;
  return <div className="rich-doc">{renderNode(doc, "n", urls)}</div>;
}

/** Plain text of a document (previews, empty checks). */
export function plainText(doc: RichNode | null | undefined): string {
  if (!doc) return "";
  return (doc.text ?? "") + (doc.content ?? []).map(plainText).join(doc.type === "paragraph" ? "" : " ");
}

export function isEmptyDoc(doc: RichNode | null | undefined): boolean {
  if (!doc) return true;
  const has = (n: RichNode): boolean => n.type === "mathInline" || n.type === "mathBlock" || n.type === "image" || !!n.text?.trim() || (n.content ?? []).some(has);
  return !has(doc);
}
