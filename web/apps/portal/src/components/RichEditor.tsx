import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { EditorContent, useEditor, useEditorState } from "@tiptap/react";
import { Node, mergeAttributes, type Editor } from "@tiptap/core";
import StarterKit from "@tiptap/starter-kit";
import { latexHtml, type RichDoc } from "../lib/richdoc";
import { uploadFile } from "../api/client";

/** An equation node; the LaTeX lives in attrs.latex and is drawn by KaTeX (the server checks the same shape). */
function mathNode(name: "mathInline" | "mathBlock", display: boolean) {
  return Node.create({
    name,
    group: display ? "block" : "inline",
    inline: !display,
    atom: true,
    selectable: true,
    addAttributes() {
      return { latex: { default: "" } };
    },
    parseHTML() {
      return [{ tag: `${display ? "div" : "span"}[data-math="${name}"]`, getAttrs: (el) => ({ latex: (el as HTMLElement).getAttribute("data-latex") ?? "" }) }];
    },
    renderHTML({ HTMLAttributes, node }) {
      return [display ? "div" : "span", mergeAttributes(HTMLAttributes, { "data-math": name, "data-latex": node.attrs.latex as string })];
    },
    addNodeView() {
      return ({ node }) => {
        const dom = document.createElement(display ? "div" : "span");
        dom.className = display ? "math-block" : "math-inline";
        dom.dir = "ltr";
        dom.setAttribute("data-latex", node.attrs.latex as string);
        dom.innerHTML = latexHtml(node.attrs.latex as string, display);
        return { dom };
      };
    },
  });
}

/** An uploaded image referenced by file id; [resolve] gives a displayable URL (signed link or local preview). */
function imageNode(resolve: (fileId: string) => string | undefined) {
  return Node.create({
    name: "image",
    group: "block",
    atom: true,
    draggable: true,
    addAttributes() {
      return { fileId: { default: null }, alt: { default: "" } };
    },
    parseHTML() {
      return [{ tag: "img[data-file-id]", getAttrs: (el) => ({ fileId: (el as HTMLElement).getAttribute("data-file-id"), alt: (el as HTMLElement).getAttribute("alt") ?? "" }) }];
    },
    renderHTML({ HTMLAttributes, node }) {
      return ["img", mergeAttributes(HTMLAttributes, { "data-file-id": node.attrs.fileId as string, alt: node.attrs.alt as string })];
    },
    addNodeView() {
      return ({ node }) => {
        const dom = document.createElement("img");
        dom.className = "doc-image";
        dom.alt = (node.attrs.alt as string) ?? "";
        const src = resolve(node.attrs.fileId as string);
        if (src) dom.src = src;
        return { dom };
      };
    },
  });
}

type Props = {
  value: RichDoc;
  onChange: (doc: RichDoc) => void;
  /** Known file id → URL (attachments of a saved item); new uploads get local previews. */
  imageUrls?: Map<string, string>;
  label: string;
};

/** Rich-text editor (R6.1): headings, lists, links, KaTeX equations and images. Emits TipTap JSON. */
export function RichEditor({ value, onChange, imageUrls, label }: Props) {
  const { t } = useTranslation();
  const previews = useRef(new Map<string, string>());
  const resolve = (fileId: string) => previews.current.get(fileId) ?? imageUrls?.get(fileId);
  const onChangeRef = useRef(onChange);
  onChangeRef.current = onChange;

  const editor = useEditor({
    extensions: [
      StarterKit.configure({ link: { openOnClick: false, autolink: true, protocols: ["http", "https", "mailto"] } }),
      mathNode("mathInline", false),
      mathNode("mathBlock", true),
      imageNode(resolve),
    ],
    content: value,
    editorProps: { attributes: { "aria-label": label, role: "textbox", "aria-multiline": "true", class: "rich-editor-area" } },
    onUpdate: ({ editor: e }) => onChangeRef.current(e.getJSON() as RichDoc),
  });

  // Replace the content when a different document is loaded (not on every keystroke echo).
  const loaded = useRef(value);
  useEffect(() => {
    if (editor && value !== loaded.current && JSON.stringify(value) !== JSON.stringify(editor.getJSON())) {
      editor.commands.setContent(value);
    }
    loaded.current = value;
  }, [editor, value]);

  if (!editor) return null;
  return (
    <div className="rich-editor">
      <Toolbar editor={editor} onImage={async (file) => {
        const id = await uploadFile(file, "CONTENT");
        previews.current.set(id, URL.createObjectURL(file));
        editor.chain().focus().insertContent({ type: "image", attrs: { fileId: id, alt: file.name } }).run();
      }} />
      <EditorContent editor={editor} />
      <p className="muted small">{t("library.editorHint")}</p>
    </div>
  );
}

function Toolbar({ editor, onImage }: { editor: Editor; onImage: (f: File) => Promise<void> }) {
  const { t } = useTranslation();
  const state = useEditorState({
    editor,
    selector: ({ editor: e }) => ({
      bold: e.isActive("bold"), italic: e.isActive("italic"), underline: e.isActive("underline"),
      h2: e.isActive("heading", { level: 2 }), bullet: e.isActive("bulletList"), ordered: e.isActive("orderedList"), link: e.isActive("link"),
    }),
  });
  const [math, setMath] = useState<{ latex: string; display: boolean } | null>(null);
  const [link, setLink] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState(false);
  const file = useRef<HTMLInputElement>(null);
  const applyLink = () => {
    if (link && /^(https?:\/\/|mailto:)/i.test(link)) editor.chain().focus().extendMarkRange("link").setLink({ href: link }).run();
    setLink(null);
  };
  const insertMath = () => {
    if (math?.latex.trim()) editor.chain().focus().insertContent({ type: math.display ? "mathBlock" : "mathInline", attrs: { latex: math.latex.trim() } }).run();
    setMath(null);
  };
  const btn =(key: string, active: boolean, run: () => void) => (
    <button type="button" className={active ? "tool active" : "tool"} aria-pressed={active} onClick={run}>{t(`library.tool.${key}`)}</button>
  );
  return (
    <div className="toolbar" role="toolbar" aria-label={t("library.toolbar")}>
      {btn("bold", state.bold, () => editor.chain().focus().toggleBold().run())}
      {btn("italic", state.italic, () => editor.chain().focus().toggleItalic().run())}
      {btn("underline", state.underline, () => editor.chain().focus().toggleUnderline().run())}
      {btn("heading", state.h2, () => editor.chain().focus().toggleHeading({ level: 2 }).run())}
      {btn("bullets", state.bullet, () => editor.chain().focus().toggleBulletList().run())}
      {btn("numbers", state.ordered, () => editor.chain().focus().toggleOrderedList().run())}
      {btn("link", state.link, () => (state.link ? editor.chain().focus().unsetLink().run() : setLink("https://")))}
      {btn("equation", false, () => setMath({ latex: "", display: false }))}
      <button type="button" className="tool" disabled={uploading} onClick={() => file.current?.click()}>{t("library.tool.image")}</button>
      <input ref={file} type="file" accept="image/png,image/jpeg,image/webp,image/gif" hidden aria-label={t("library.tool.image")}
        onChange={async (e) => {
          const f = e.target.files?.[0];
          e.target.value = "";
          if (!f) return;
          setUploading(true); setError(false);
          try { await onImage(f); } catch { setError(true); } finally { setUploading(false); }
        }} />
      {error && <span className="error" role="alert">{t("library.uploadFailed")}</span>}
      {link !== null && (
        // Not a <form>: the editor sits inside the page's own form, and forms cannot nest.
        <div className="inline-form" role="group" aria-label={t("library.tool.link")}>
          <input dir="ltr" aria-label={t("library.linkUrl")} value={link} onChange={(e) => setLink(e.target.value)} autoFocus
            onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); applyLink(); } else if (e.key === "Escape") setLink(null); }} />
          <button type="button" onClick={applyLink}>{t("common.apply")}</button>
          <button type="button" className="secondary" onClick={() => setLink(null)}>{t("common.cancel")}</button>
        </div>
      )}
      {math && (
        <div className="inline-form" role="group" aria-label={t("library.tool.equation")}>
          <input dir="ltr" aria-label={t("library.latex")} placeholder="a^2+b^2=c^2" value={math.latex} onChange={(e) => setMath({ ...math, latex: e.target.value })} autoFocus
            onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); insertMath(); } else if (e.key === "Escape") setMath(null); }} />
          <label className="check"><input type="checkbox" checked={math.display} onChange={(e) => setMath({ ...math, display: e.target.checked })} />{t("library.displayMath")}</label>
          <span className="math-preview" dir="ltr" aria-hidden="true" dangerouslySetInnerHTML={{ __html: math.latex ? latexHtml(math.latex, math.display) : "" }} />
          <button type="button" onClick={insertMath}>{t("library.insert")}</button>
          <button type="button" className="secondary" onClick={() => setMath(null)}>{t("common.cancel")}</button>
        </div>
      )}
    </div>
  );
}
