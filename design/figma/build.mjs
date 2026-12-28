// Puts the captured screens into the plugin's ui.html: node design/figma/build.mjs <folder with layers/, desktop/ and phone/>
import fs from "node:fs";
import path from "node:path";

const from = process.argv[2];
const here = import.meta.dirname;
const WEB = "2 · موقع الويب", OTHER = "3 · الموبايل وسطح المكتب";
const read = (dir) => (fs.existsSync(path.join(from, dir)) ? fs.readdirSync(path.join(from, dir)).filter((f) => f.endsWith(".json")).map((f) => ({ file: f, ...JSON.parse(fs.readFileSync(path.join(from, dir, f), "utf8")) })) : []);
const order = (p) => (p === "home" || p === "login" ? "0" : p);

/** The captures' short keys, in the names the plugin reads. */
const fix = (list) => list.map((d) => {
  // A browser's own long name says nothing to a designer, and it is somebody's browser.
  if (d.k === "t") return { k: "t", s: /Mozilla\/\d/.test(d.s) ? "متصفح على ويندوز" : d.s, x: d.x, y: d.y, w: d.w, h: d.h, n: d.n, a: d.a, f: d.f, w8: d.wt ? (d.wt >= 650 ? 700 : d.wt >= 550 ? 600 : d.wt >= 450 ? 500 : 400) : d.fw, size: d.s2 ?? d.fs, l: d.l, u: d.u, c: d.fc, o: d.o ?? 1 };
  if (/Mozilla/.test(d.name ?? "")) d.name = "صف";
  if (d.c) d.c = fix(d.c);
  return d;
});
/** A side menu that stays on screen is one window tall; on a longer picture it goes down to the end. */
const stretch = (list, H) => list.forEach((d) => {
  if (d.k !== "f") return;
  if (d.y <= 1 && d.w < 320 && d.h >= 800 && d.h < H) d.h = H;
  stretch(d.c, H);
});
const screens = [];
for (const d of read("layers").sort((a, b) => a.group.localeCompare(b.group) || order(a.file.slice(a.group.length + 1, -5)).localeCompare(order(b.file.slice(b.group.length + 1, -5)), "en", { numeric: true })))
{
  stretch(d.c, d.H);
  screens.push({ section: d.group.replace(/^\d+-/, "").replace(/-/g, " "), page: d.W < 600 ? OTHER : WEB, label: d.label, W: d.W, H: d.H, bg: d.bg, c: fix(d.c) });
}
const phones = fs.existsSync(path.join(from, "phone")) ? fs.readdirSync(path.join(from, "phone")).filter((f) => f.endsWith(".jpg")).sort() : [];
for (const f of phones) screens.push({ section: "تطبيق أندرويد (صور من التطبيق)", page: OTHER, label: path.basename(f, ".jpg"), W: 412, H: 917, bg: "#f4f6fb", image: fs.readFileSync(path.join(from, "phone", f)).toString("base64") });
for (const d of read("desktop")) screens.push({ section: "برنامج سطح المكتب", page: OTHER, label: d.label, W: d.W, H: d.H, bg: d.bg, c: fix(d.c) });

const data = JSON.stringify(screens).replace(/</g, "\\u003c").replace(/\u2028|\u2029/g, " ");
fs.writeFileSync(path.join(here, "ui.html"), fs.readFileSync(path.join(here, "ui.template.html"), "utf8").replace("/*SCREENS*/[]", () => data));
console.log(screens.length, "screens,", (data.length / 1048576).toFixed(1), "MB");
