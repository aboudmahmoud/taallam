/*
 * Builds the product's design file from the screens in ui.html: colour variables, text styles, a few components, and
 * every captured screen as ordinary layers. Running it again replaces what it made before and nothing else.
 */
const PAGES = ["1 · نظام التصميم", "2 · موقع الويب", "3 · الموبايل وسطح المكتب"];
const COLORS = [
  ["لون المؤسسة", "brand", "#243b8c", "#243b8c"], ["أصفر القلم", "pencil", "#f5b82e", "#f5b82e"], ["خلفية الصفحة", "bg", "#f4f6fb", "#0e1222"],
  ["سطح البطاقة", "surface", "#ffffff", "#171c31"], ["سطح غائر", "sunken", "#e9edf7", "#0b0f1d"], ["النص", "text", "#171c33", "#e7eaf5"],
  ["نص ثانوي", "muted", "#566080", "#a0a9c6"], ["الحدود", "border", "#d6def0", "#2a3252"], ["خطر", "danger", "#c0283c", "#ff8d97"],
  ["تنبيه", "warn", "#8a5200", "#f0b866"], ["معلومة", "info", "#0b6b85", "#7fd0e4"],
];
const LEVELS = [["ممتاز", "#2f4fc4", "#ffffff"], ["جيد جدًا", "#4b79e6", "#ffffff"], ["جيد", "#7f88a3", "#ffffff"], ["مقبول", "#f5b82e", "#171c33"], ["ضعيف", "#d5304a", "#ffffff"]];
const TAG = "taallam";

const rgb = (hex) => ({ r: parseInt(hex.slice(1, 3), 16) / 255, g: parseInt(hex.slice(3, 5), 16) / 255, b: parseInt(hex.slice(5, 7), 16) / 255 });
const vars = {}; // hex → variable
const fonts = {}; // "H400" → FontName
let made = [];

function paint(c, isText) {
  if (!c) return [];
  let p = { type: "SOLID", color: rgb(c[0]), opacity: c[1] };
  const v = vars[c[0]];
  // White on a coloured fill is not the card's surface: it stays white in dark mode.
  if (v && c[1] === 1 && !(isText && c[0] === "#ffffff")) p = figma.variables.setBoundVariableForPaint(p, "color", v);
  return [p];
}

async function chooseFonts() {
  const have = {};
  for (const f of await figma.listAvailableFontsAsync()) (have[f.fontName.family] = have[f.fontName.family] || []).push(f.fontName.style);
  const pick = (list) => list.find((f) => have[f]) || "Inter";
  const family = { H: pick(["Alexandria", "Noto Sans Arabic"]), B: pick(["IBM Plex Sans Arabic", "Noto Sans Arabic", "Readex Pro"]), M: pick(["IBM Plex Mono", "Roboto Mono"]) };
  const names = { 400: ["Regular"], 500: ["Medium", "Regular"], 600: ["SemiBold", "Semi Bold", "Bold"], 700: ["Bold"] };
  for (const k of Object.keys(family)) for (const w of Object.keys(names)) {
    const style = names[w].find((s) => (have[family[k]] || []).includes(s)) || "Regular";
    fonts[k + w] = { family: family[k], style };
    await figma.loadFontAsync(fonts[k + w]);
  }
  return family;
}

async function makeVariables() {
  const name = "ألوان تعلّم";
  const old = (await figma.variables.getLocalVariableCollectionsAsync()).find((c) => c.name === name);
  if (old) old.remove();
  const set = figma.variables.createVariableCollection(name);
  const light = set.modes[0].modeId;
  set.renameMode(light, "فاتح");
  let dark = null;
  try { dark = set.addMode("داكن"); } catch (e) { /* the free plan allows one mode; the dark values stay on the colour sheet */ }
  for (const [label, key, l, d] of COLORS) {
    const v = figma.variables.createVariable(key, set, "COLOR");
    v.scopes = key === "text" || key === "muted" ? ["TEXT_FILL", "SHAPE_FILL"] : ["ALL_FILLS", "STROKE_COLOR"];
    v.description = label;
    v.setVariableCodeSyntax("WEB", `var(--${key})`);
    v.setValueForMode(light, rgb(l));
    if (dark) v.setValueForMode(dark, rgb(d));
    vars[l] = v;
  }
  LEVELS.forEach(([label, c], i) => {
    const v = figma.variables.createVariable(`level/${i + 1}`, set, "COLOR");
    v.scopes = ["ALL_FILLS", "STROKE_COLOR"];
    v.description = label;
    v.setValueForMode(light, rgb(c));
    if (dark) v.setValueForMode(dark, rgb(c));
    if (!vars[c]) vars[c] = v;
  });
  return !!dark;
}

function text(d, parent, ox, oy) {
  const t = figma.createText();
  t.fontName = fonts[d.f + d.w8] || fonts.B400;
  t.fontSize = d.size;
  t.characters = d.s;
  t.fills = paint(d.c || ["#171c33", 1], true);
  if (d.u) t.textDecoration = "UNDERLINE";
  t.textAlignHorizontal = { R: "RIGHT", L: "LEFT", C: "CENTER" }[d.a];
  parent.appendChild(t);
  if (d.n > 1) {
    if (d.l) t.lineHeight = { unit: "PIXELS", value: d.l };
    t.resize(Math.max(1, d.w + 2), Math.max(1, d.h));
    t.textAutoResize = "HEIGHT";
    // Another font's wider letters must not add lines the page did not have.
    const room = d.n * (d.l || d.size * 1.65) * 1.1;
    for (let s = d.size - 0.5; t.height > room && s >= d.size * 0.76; s -= 0.5) t.fontSize = s;
    t.x = d.x - 1 - ox;
  } else {
    t.textAutoResize = "WIDTH_AND_HEIGHT";
    // Another font's letters can be wider than the space the page gave them.
    if (t.width > d.w * 1.04 + 1) t.fontSize = Math.max(d.size * 0.84, (d.size * d.w) / t.width);
    t.x = (d.a === "R" ? d.x + d.w - t.width : d.a === "C" ? d.x + (d.w - t.width) / 2 : d.x) - ox;
  }
  t.y = d.y - t.height / 2 - oy;
  if (d.o < 1) t.opacity = d.o;
  return t;
}

function gradient(css) {
  const stops = [...css.matchAll(/#([0-9a-f]{6})@([\d.]+)(?:\s+([\d.]+)%)?/g)].slice(0, 6);
  if (stops.length < 2) return stops.length ? [{ type: "SOLID", color: rgb("#" + stops[0][1]), opacity: +stops[0][2] }] : [];
  const deg = +((/(-?[\d.]+)deg/.exec(css) || [0, /to right/.test(css) ? 90 : /to left/.test(css) ? 270 : 180])[1]);
  const a = (deg * Math.PI) / 180, n = Math.abs(Math.sin(a)) + Math.abs(Math.cos(a)), x = Math.sin(a) / n, y = -Math.cos(a) / n;
  return [{
    type: "GRADIENT_LINEAR",
    gradientTransform: [[x, y, 0.5 - (x + y) / 2], [-y, x, 0.5 - (x - y) / 2]],
    gradientStops: stops.map((s, i) => ({ position: Math.min(1, s[3] === undefined ? i / (stops.length - 1) : +s[3] / 100), color: Object.assign(rgb("#" + s[1]), { a: +s[2] }) })),
  }];
}

/** The ruled lines and the yellow margin line of the hero and the sign-in panel. */
function pageRules(f) {
  for (let y = 27.2; y < f.height; y += 28.2) {
    const l = figma.createRectangle();
    l.name = "سطر"; l.resize(f.width, 1); l.y = y; l.fills = [{ type: "SOLID", color: rgb("#ffffff"), opacity: 0.11 }];
    f.appendChild(l);
  }
  const m = figma.createRectangle();
  m.name = "خط الهامش"; m.resize(3, f.height); m.x = f.width - 17.4; m.fills = paint(["#f5b82e", 1]);
  f.appendChild(m);
}

function build(list, parent, ox, oy) {
  for (const d of list) {
    if (d.k === "t") { text(d, parent, ox, oy); continue; }
    if (d.k === "v") {
      let v;
      try { v = figma.createNodeFromSvg(d.svg); } catch (e) { continue; }
      v.name = d.w > 60 ? "رسم بياني" : "أيقونة";
      v.fills = [];
      parent.appendChild(v);
      v.x = d.x - ox; v.y = d.y - oy;
      if (d.o < 1) v.opacity = d.o;
      continue;
    }
    const f = figma.createFrame();
    f.name = d.name || "إطار";
    f.resize(Math.max(0.1, d.w), Math.max(0.1, d.h));
    parent.appendChild(f);
    f.x = d.x - ox; f.y = d.y - oy;
    if (d.k === "i") { f.fills = paint(["#e9edf7", 1]); f.cornerRadius = d.r || 0; continue; }
    f.fills = paint(d.bg).concat(d.grad ? gradient(d.grad) : []);
    if (d.bc && d.b) {
      f.strokes = paint(d.bc);
      f.strokeAlign = "INSIDE";
      [f.strokeTopWeight, f.strokeRightWeight, f.strokeBottomWeight, f.strokeLeftWeight] = d.b;
      if (d.dash) f.dashPattern = [4, 4];
    }
    [f.topLeftRadius, f.topRightRadius, f.bottomRightRadius, f.bottomLeftRadius] = d.r;
    if (d.sh && !/inset/.test(d.sh)) f.effects = [{ type: "DROP_SHADOW", color: { r: 0.05, g: 0.08, b: 0.2, a: 0.12 }, offset: { x: 0, y: 8 }, radius: 24, spread: -12, visible: true, blendMode: "NORMAL" }];
    f.clipsContent = !!d.clip || !!d.rules;
    if (d.o < 1) f.opacity = d.o;
    if (d.rules) pageRules(f);
    build(d.c, f, d.x, d.y);
  }
}

// ── Pages, sections and the places of screens
const place = {}; // page → next free y
const groups = {}; // section title → its state
const pageOf = {};

async function openPages() {
  const free = figma.root.children.filter((p) => !PAGES.includes(p.name) && p.children.length === 0);
  for (const name of PAGES) {
    let p = figma.root.children.find((q) => q.name === name) || free.shift();
    if (!p) { try { p = figma.createPage(); } catch (e) { p = figma.root.children[figma.root.children.length - 1]; } }
    await p.loadAsync();
    p.name = name;
    p.children.filter((n) => n.getPluginData(TAG) || (["2:2", "2:103", "2:322"].includes(n.id) && Math.round(n.width) === 1440)).forEach((n) => n.remove());
    pageOf[name] = p;
    place[name] = 0;
  }
}

function sectionFor(title, page) {
  if (groups[title]) return groups[title];
  const s = figma.createSection();
  s.name = title;
  s.setPluginData(TAG, "1");
  s.fills = [{ type: "SOLID", color: rgb("#dfe5f3") }];
  pageOf[page].appendChild(s);
  s.x = 0; s.y = place[page];
  groups[title] = { s, page, x: 80, y: 120, row: 0, n: 0, w: 0 };
  made.push(s);
  return groups[title];
}

function addScreen(d) {
  const g = sectionFor(d.section, d.page);
  const per = d.W < 600 ? 10 : 8;
  if (g.n && g.n % per === 0) { g.x = 80; g.y += g.row + 160; g.row = 0; }
  const f = figma.createFrame();
  f.name = d.label;
  f.resize(d.W, d.H);
  f.clipsContent = true;
  f.fills = paint([d.bg, 1]);
  g.s.appendChild(f);
  f.x = g.x; f.y = g.y;
  if (d.image) {
    f.fills = [{ type: "IMAGE", scaleMode: "FILL", imageHash: figma.createImage(d.image).hash }];
    f.cornerRadius = 28;
  } else build(d.c, f, 0, 0);
  g.n++; g.x += d.W + 100; g.row = Math.max(g.row, d.H); g.w = Math.max(g.w, g.x);
  g.s.resizeWithoutConstraints(g.w - 20, g.y + g.row + 100);
  place[g.page] = g.s.y + g.y + g.row + 100 + 240;
}

// ── The design system page
const T = (parent, s, x, y, f, w8, size, c, w) => text({ s, x, y: y + size * 0.8, w: w || 2000, h: size * 1.6, n: 1, a: "R", f, w8, size, c: [c || "#171c33", 1], o: 1 }, parent, 0, 0);

function autoFrame(node, dir, gap, padX, padY) {
  node.layoutMode = dir; node.itemSpacing = gap;
  node.paddingLeft = node.paddingRight = padX; node.paddingTop = node.paddingBottom = padY;
  node.primaryAxisSizingMode = node.counterAxisSizingMode = "AUTO";
  node.counterAxisAlignItems = "CENTER";
}

function label(s, f, w8, size, c) {
  const t = figma.createText();
  t.fontName = fonts[f + w8]; t.fontSize = size; t.characters = s; t.fills = paint([c, 1], true);
  return t;
}

async function designSystem(family) {
  const page = pageOf[PAGES[0]];
  const W = 1600;
  const sheet = (name, y, h) => {
    const f = figma.createFrame();
    f.name = name; f.resize(W, h); f.y = y; f.cornerRadius = 24; f.fills = paint(["#ffffff", 1]); f.setPluginData(TAG, "1");
    page.appendChild(f); made.push(f);
    return f;
  };
  const cover = sheet("الغلاف", 0, 420);
  cover.fills = gradient("linear-gradient(135deg, #17275f@1 0%, #2c49ab@1 100%)"); cover.clipsContent = true; pageRules(cover);
  T(cover, "تعلّم", 60, 120, "H", 600, 72, "#ffffff", W - 140);
  T(cover, "نظام التصميم وكل شاشات الويب والموبايل وسطح المكتب", 60, 240, "B", 400, 26, "#ffffff", W - 140);

  const col = sheet("الألوان", 480, 620);
  T(col, "الألوان", 60, 50, "H", 600, 34, null, W - 120);
  T(col, "ألوان كراسة: حبر أزرق على ورق فاتح، وأصفر القلم للفت النظر، وأحمر الهامش للتحذير.", 60, 104, "B", 400, 18, "#566080", W - 120);
  COLORS.forEach(([name, key, l, d], i) => {
    const x = W - 60 - 240 - (i % 6) * 250, y = 170 + Math.floor(i / 6) * 220;
    const a = figma.createRectangle(), b = figma.createRectangle();
    a.name = `${key} فاتح`; b.name = `${key} داكن`;
    a.resize(120, 90); b.resize(120, 90); a.x = x + 120; b.x = x; a.y = b.y = y;
    a.fills = paint([l, 1]); b.fills = [{ type: "SOLID", color: rgb(d) }];
    a.topRightRadius = a.bottomRightRadius = b.topLeftRadius = b.bottomLeftRadius = 14;
    a.strokes = b.strokes = paint(["#d6def0", 1]);
    col.appendChild(a); col.appendChild(b);
    T(col, name, x, y + 104, "B", 600, 17, null, 240);
    T(col, `${l.toUpperCase()} · ${d.toUpperCase()}`, x, y + 134, "B", 400, 14, "#566080", 240);
  });

  const scale = [["عنوان الصفحة", "H", 600, 26], ["عنوان القسم", "H", 600, 18], ["عنوان فرعي", "H", 600, 16], ["نص أساسي", "B", 400, 16], ["نص مميز", "B", 500, 16], ["نص قوي", "B", 600, 16], ["نص صغير", "B", 400, 14]];
  const type = sheet("الخطوط", 1160, 720);
  T(type, "الخطوط", 60, 50, "H", 600, 34, null, W - 120);
  T(type, `العناوين: ${family.H} — النصوص: ${family.B}`, 60, 104, "B", 400, 18, "#566080", W - 120);
  const oldStyles = await figma.getLocalTextStylesAsync();
  for (let i = 0; i < scale.length; i++) {
    const [name, f, w8, size] = scale[i];
    const styleName = "تعلّم/" + name;
    const st = oldStyles.find((s) => s.name === styleName) || figma.createTextStyle();
    st.name = styleName; st.fontName = fonts[f + w8]; st.fontSize = size; st.lineHeight = { unit: "PERCENT", value: f === "H" ? 135 : 165 };
    const t = T(type, "العلم نور، والمتابعة نصف النجاح ٩٥٪", 60, 170 + i * 74, f, w8, size, null, W - 420);
    await t.setTextStyleIdAsync(st.id);
    t.x = W - 420 + 60 - t.width;
    T(type, `${name} · ${size}`, W - 340, 172 + i * 74, "B", 400, 15, "#566080", 280);
  }

  const comp = sheet("المكوّنات", 1940, 760);
  T(comp, "المكوّنات", 60, 50, "H", 600, 34, null, W - 120);
  const row = (title, y) => T(comp, title, 60, y, "B", 600, 18, "#566080", W - 120);
  row("الأزرار", 130);
  const buttons = [["أساسي", "#243b8c", "#ffffff", null], ["ثانوي", "#ffffff", "#171c33", "#d6def0"], ["هادئ", "#e9edf7", "#171c33", null], ["خطر", "#c0283c", "#ffffff", null]].map(([kind, bg, fg, line]) => {
    const c = figma.createComponent();
    c.name = `النوع=${kind}`;
    autoFrame(c, "HORIZONTAL", 8, 18, 10);
    c.cornerRadius = 10; c.fills = paint([bg, 1]); if (line) c.strokes = paint([line, 1]);
    c.appendChild(label(kind === "خطر" ? "حذف" : "حفظ", "B", 500, 16, fg));
    page.appendChild(c);
    return c;
  });
  const variants = (list, name, y, gap) => {
    const s = figma.combineAsVariants(list, comp);
    s.name = name; s.fills = [];
    s.layoutMode = "HORIZONTAL"; s.itemSpacing = gap; s.paddingLeft = s.paddingRight = s.paddingTop = s.paddingBottom = 16; s.primaryAxisSizingMode = s.counterAxisSizingMode = "AUTO";
    s.x = W - 60 - s.width; s.y = y;
  };
  variants(buttons, "زر", 165, 16);
  row("شارات المستوى", 285);
  variants(LEVELS.map(([name, bg, fg]) => {
    const c = figma.createComponent();
    c.name = `المستوى=${name}`;
    autoFrame(c, "HORIZONTAL", 6, 14, 5);
    c.cornerRadius = 20; c.fills = paint([bg, 1]);
    c.appendChild(label(name, "B", 600, 14, fg));
    page.appendChild(c);
    return c;
  }), "شارة المستوى", 320, 14);
  row("حقل إدخال وبطاقة", 430);
  const field = figma.createComponent();
  field.name = "حقل"; autoFrame(field, "VERTICAL", 6, 0, 0); field.counterAxisAlignItems = "MAX"; field.fills = [];
  field.appendChild(label("اسم الطالب", "B", 500, 15, "#171c33"));
  const box = figma.createFrame();
  box.name = "المربع"; box.resize(320, 44); box.cornerRadius = 10; box.fills = paint(["#ffffff", 1]); box.strokes = paint(["#d6def0", 1]);
  box.layoutMode = "HORIZONTAL"; box.primaryAxisSizingMode = box.counterAxisSizingMode = "FIXED"; box.primaryAxisAlignItems = "MAX"; box.counterAxisAlignItems = "CENTER"; box.paddingLeft = box.paddingRight = 13;
  box.appendChild(label("اكتب الاسم", "B", 400, 16, "#566080"));
  field.appendChild(box); comp.appendChild(field); field.x = W - 60 - 320; field.y = 475;
  const card = figma.createComponent();
  card.name = "بطاقة رقم"; autoFrame(card, "VERTICAL", 6, 24, 20); card.counterAxisAlignItems = "MAX"; card.cornerRadius = 16;
  card.fills = paint(["#ffffff", 1]); card.strokes = paint(["#d6def0", 1]);
  card.appendChild(label("متوسط الدرجات", "B", 400, 15, "#566080")); card.appendChild(label("87.5%", "H", 600, 30, "#243b8c"));
  comp.appendChild(card); card.x = W - 60 - 320 - 60 - card.width; card.y = 475;
}

let family, darkMode;
figma.showUI(__html__, { width: 420, height: 190 });
figma.ui.onmessage = async (m) => {
  try {
    if (m.type === "start") {
      family = await chooseFonts();
      await openPages();
      darkMode = await makeVariables();
      await designSystem(family);
    } else if (m.type === "screen") addScreen(m.screen);
    else if (m.type === "end") {
      figma.viewport.scrollAndZoomIntoView(pageOf[PAGES[0]].children.length && figma.currentPage === pageOf[PAGES[0]] ? pageOf[PAGES[0]].children : []);
      figma.ui.postMessage({ type: "done", family, darkMode });
      return;
    }
    figma.ui.postMessage({ type: "next" });
  } catch (e) {
    figma.ui.postMessage({ type: "error", text: `${m.type} ${m.screen ? m.screen.label : ""}: ${e && e.message ? e.message : e}` });
  }
};
