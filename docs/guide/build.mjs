// Takes the guide's screenshots from a running stage server and prints guide.html as a PDF.
//   node docs/guide/build.mjs            pictures and PDF
//   node docs/guide/build.mjs --pdf      the PDF only
// Needs Node 22+, Chrome (CHROME_PATH to name another one) and, for pictures, the portal (PORTAL_URL, default :5173).
import { spawn } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const chrome = process.env.CHROME_PATH ?? (process.platform === "win32" ? "C:/Program Files/Google/Chrome/Application/chrome.exe" : "google-chrome");
const portal = process.env.PORTAL_URL ?? "http://localhost:5173";
const only = process.argv.find((a) => a.startsWith("--only="))?.slice(7).split(",");

/** file: institution on the sign-in screen, role ("" = its owner), path, buttons to press there by their text, and what to scroll to. */
const SHOTS = {
  login: { path: "/" },
  home: { at: "مدرسة النور", path: "/" },
  "levels-subjects": { at: "مدرسة النور", path: "/levels", select: "G7-A|السابع|الأول الإعدادي" },
  "levels-table": { at: "مدرسة النور", path: "/levels", select: "G7-A|السابع|الأول الإعدادي", scroll: ".level-legend" },
  "levels-attendance": { at: "مدرسة النور", path: "/levels", press: ["الطالب في الحضور", "شهري"], select: "G7-A|السابع|الأول الإعدادي" },
  "levels-teachers": { at: "مدرسة النور", path: "/levels", press: ["المدرسون", "شهري"] },
  attendance: { at: "مدرسة النور", role: "معلّم", path: "/attendance" },
  grades: { at: "مدرسة النور", role: "معلّم", path: "/grades" },
  finance: { at: "مدرسة النور", role: "محاسب", path: "/finance", press: ["التقارير"] },
  "tutor-home": { at: "محمود حلمي", path: "/" },
  "tutor-levels": { at: "محمود حلمي", path: "/levels" },
  university: { at: "جامعة", path: "/university" },
  nursery: { at: "حضانة", role: "معلّم", path: "/nursery" },
  "parent-levels": { at: "مدرسة النور", role: "ولي أمر", path: "/levels" },
};

const profile = mkdtempSync(join(tmpdir(), "guide-"));
const browser = spawn(chrome, ["--headless=new", "--remote-debugging-port=0", `--user-data-dir=${profile}`, "--allow-file-access-from-files", "--lang=ar", "about:blank"], { stdio: ["ignore", "ignore", "pipe"] });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

async function open() {
  const browserUrl = await new Promise((resolve) => browser.stderr.on("data", (d) => { const m = /ws:\/\/\S+/.exec(String(d)); if (m) resolve(m[0]); }));
  const origin = `http://${new URL(browserUrl).host}`;
  const target = await (await fetch(`${origin}/json/new?about:blank`, { method: "PUT" })).json();
  const socket = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((r) => socket.addEventListener("open", r));
  let id = 0;
  const waiting = new Map();
  socket.addEventListener("message", (e) => {
    const m = JSON.parse(e.data);
    if (!waiting.has(m.id)) return;
    const { resolve, reject } = waiting.get(m.id);
    waiting.delete(m.id);
    if (m.error) reject(new Error(m.error.message)); else resolve(m.result);
  });
  const send = (method, params = {}) => new Promise((resolve, reject) => { waiting.set(++id, { resolve, reject }); socket.send(JSON.stringify({ id, method, params })); });
  const run = async (expression) => (await send("Runtime.evaluate", { expression, awaitPromise: true, returnByValue: true })).result.value;
  return { send, run };
}

/** Until nothing on the page says it is loading and the text stands still. */
async function settle(run) {
  let before = "";
  for (let i = 0, still = 0; i < 40; i++) {
    await wait(400);
    const text = await run("document.body.innerText");
    still = text && text === before && !text.includes("جارٍ التحميل") ? still + 1 : 0;
    if (still === 2) return;
    before = text;
  }
}
const press = (run, text, scope = "button") => run(`(() => { const b = [...document.querySelectorAll(${JSON.stringify(scope)})].find((x) => x.innerText.includes(${JSON.stringify(text)})); b?.click(); return !!b; })()`);

async function pictures({ send, run }) {
  await send("Emulation.setDeviceMetricsOverride", { width: 1320, height: 800, deviceScaleFactor: 1.5, mobile: false });
  await send("Emulation.setEmulatedMedia", { features: [{ name: "prefers-color-scheme", value: "light" }] });
  let signedIn = null;
  for (const [name, s] of Object.entries(SHOTS)) {
    if (only && !only.includes(name)) continue;
    const who = `${s.at ?? ""}/${s.role ?? ""}`;
    if (who !== signedIn) {
      await send("Page.navigate", { url: portal });
      await wait(500);
      await run("sessionStorage.clear(); localStorage.setItem('i18nextLng', 'ar'); location.href = '/'");
      await settle(run);
      if (s.at) {
        if (!(await press(run, s.at, ".choice-grid button"))) throw new Error(`${name}: no institution "${s.at}" on the sign-in screen`);
        await wait(200);
        if (!(await press(run, s.role ?? "دخول", s.role ? ".people button" : ".enter"))) throw new Error(`${name}: no role "${s.role}"`);
        await settle(run);
      }
      signedIn = who;
    }
    if (s.path !== "/" || s.at) await send("Page.navigate", { url: portal + s.path });
    await settle(run);
    for (const text of s.press ?? []) { await press(run, text); await settle(run); }
    if (s.select) {
      await run(`(() => { const e = document.querySelector("select"); const o = [...(e?.options ?? [])].find((x) => new RegExp(${JSON.stringify(s.select)}).test(x.text)); if (!o) return; Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, "value").set.call(e, o.value); e.dispatchEvent(new Event("change", { bubbles: true })); })()`);
      await settle(run);
    }
    if (s.scroll) { await run(`document.querySelector(${JSON.stringify(s.scroll)})?.scrollIntoView(); scrollBy(0, -90)`); await wait(300); }
    const shot = await send("Page.captureScreenshot", { format: "jpeg", quality: 82 });
    writeFileSync(join(here, "images", `${name}.jpg`), Buffer.from(shot.data, "base64"));
    console.log(name);
  }
}

try {
  const page = await open();
  await page.send("Page.enable");
  if (!process.argv.includes("--pdf")) await pictures(page);
  await page.send("Emulation.clearDeviceMetricsOverride");
  await page.send("Page.navigate", { url: pathToFileURL(join(here, "guide.html")).href });
  await wait(1500);
  await page.run("document.fonts.ready.then(() => 1)");
  const pdf = await page.send("Page.printToPDF", { printBackground: true, preferCSSPageSize: true, generateDocumentOutline: true, generateTaggedPDF: true });
  writeFileSync(join(here, "..", "taallam-guide.pdf"), Buffer.from(pdf.data, "base64"));
  console.log("docs/taallam-guide.pdf", readFileSync(join(here, "..", "taallam-guide.pdf")).length);
} finally {
  browser.kill();
  await wait(500);
  try { rmSync(profile, { recursive: true, force: true }); } catch { /* Chrome lets go of its folder a moment later */ }
}
