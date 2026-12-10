/**
 * A small STOMP 1.2 client over the browser WebSocket (ADR-0008/0019). It connects with the access token, subscribes
 * to the user's own queues, sends JSON frames, keeps heartbeats, and reconnects with backoff (asking for a fresh token
 * each time). The frame codec is separate and pure so it can be tested.
 */

export type Frame = { command: string; headers: Record<string, string>; body: string };

const NUL = "\u0000";

function escapeHeader(v: string): string {
  return v.replace(/\\/g, "\\\\").replace(/\r/g, "\\r").replace(/\n/g, "\\n").replace(/:/g, "\\c");
}

function unescapeHeader(v: string): string {
  return v.replace(/\\(.)/g, (_, c: string) => (c === "n" ? "\n" : c === "r" ? "\r" : c === "c" ? ":" : c));
}

/** Serializes a frame; CONNECT headers are not escaped (STOMP 1.2 §Value Encoding). */
export function encodeFrame(f: Frame): string {
  const esc = f.command === "CONNECT" ? (v: string) => v : escapeHeader;
  const lines = [f.command, ...Object.entries(f.headers).map(([k, v]) => `${esc(k)}:${esc(v)}`)];
  return `${lines.join("\n")}\n\n${f.body}${NUL}`;
}

/**
 * Splits received data into frames. Heartbeats (bare newlines) are skipped; a body runs to the NUL or, when given,
 * for content-length bytes. Returns the frames and any trailing incomplete text to prepend to the next chunk.
 */
export function decodeFrames(data: string): { frames: Frame[]; rest: string } {
  const frames: Frame[] = [];
  let i = 0;
  const encoder = new TextEncoder();
  const decoder = new TextDecoder();
  while (i < data.length) {
    while (i < data.length && (data[i] === "\n" || data[i] === "\r")) i++;
    if (i >= data.length) break;
    const headEnd = data.indexOf("\n\n", i);
    if (headEnd < 0) return { frames, rest: data.slice(i) };
    const head = data.slice(i, headEnd).replace(/\r/g, "").split("\n");
    const command = head[0] ?? "";
    const headers: Record<string, string> = {};
    for (const line of head.slice(1)) {
      const at = line.indexOf(":");
      if (at < 0) continue;
      const k = unescapeHeader(line.slice(0, at));
      if (!(k in headers)) headers[k] = unescapeHeader(line.slice(at + 1)); // the first occurrence wins
    }
    const bodyStart = headEnd + 2;
    let body: string;
    let next: number;
    const length = headers["content-length"] !== undefined ? Number(headers["content-length"]) : NaN;
    if (Number.isFinite(length)) {
      // content-length counts UTF-8 bytes, not UTF-16 units.
      const bytes = encoder.encode(data.slice(bodyStart));
      if (bytes.length < length + 1) return { frames, rest: data.slice(i) };
      body = decoder.decode(bytes.slice(0, length));
      next = bodyStart + body.length + 1;
    } else {
      const end = data.indexOf(NUL, bodyStart);
      if (end < 0) return { frames, rest: data.slice(i) };
      body = data.slice(bodyStart, end);
      next = end + 1;
    }
    frames.push({ command, headers, body });
    i = next;
  }
  return { frames, rest: "" };
}

export type StompStatus = "connecting" | "connected" | "offline";

export type StompOptions = {
  url: string;
  /** Returns a current access token (refreshing it when needed), or null when signed out. */
  token: () => Promise<string | null>;
  lang?: string;
  onStatus?: (s: StompStatus) => void;
  /** Called after each (re)connect, so the app can fill gaps with REST (`afterSeq`). */
  onConnected?: () => void;
  /** For tests. */
  createSocket?: (url: string) => WebSocket;
  heartbeatMs?: number;
};

type Handler = (body: unknown, headers: Record<string, string>) => void;

export class StompClient {
  private socket: WebSocket | null = null;
  private buffer = "";
  private subs = new Map<string, { destination: string; handler: Handler }>();
  private nextSub = 0;
  private queue: string[] = [];
  private connected = false;
  private stopped = false;
  private attempt = 0;
  private beat: ReturnType<typeof setInterval> | null = null;
  private retry: ReturnType<typeof setTimeout> | null = null;
  private lastSeen = 0;
  /** Counts starts and stops, so an attempt still waiting for its token when the client is stopped never connects. */
  private run = 0;

  constructor(private readonly opts: StompOptions) {}

  start() {
    this.stopped = false;
    void this.open(++this.run);
  }

  stop() {
    this.stopped = true;
    this.run++;
    if (this.retry) clearTimeout(this.retry);
    this.teardown();
    if (this.socket && this.socket.readyState === WebSocket.OPEN) {
      try {
        this.socket.send(encodeFrame({ command: "DISCONNECT", headers: {}, body: "" }));
      } catch {
        /* closing anyway */
      }
    }
    this.socket?.close();
    this.socket = null;
    this.opts.onStatus?.("offline");
  }

  /** Subscribes now and after every reconnect; returns an unsubscribe function. */
  subscribe(destination: string, handler: Handler): () => void {
    const id = `sub-${this.nextSub++}`;
    this.subs.set(id, { destination, handler });
    if (this.connected) this.raw({ command: "SUBSCRIBE", headers: { id, destination }, body: "" });
    return () => {
      this.subs.delete(id);
      if (this.connected) this.raw({ command: "UNSUBSCRIBE", headers: { id }, body: "" });
    };
  }

  /** Sends a JSON body; frames sent while offline wait for the next connection. */
  send(destination: string, body: unknown) {
    const text = encodeFrame({ command: "SEND", headers: { destination, "content-type": "application/json" }, body: JSON.stringify(body) });
    if (this.connected && this.socket) this.socket.send(text);
    else this.queue.push(text);
  }

  get isConnected() {
    return this.connected;
  }

  private raw(f: Frame) {
    this.socket?.send(encodeFrame(f));
  }

  private async open(run: number) {
    if (this.stopped || run !== this.run) return;
    this.opts.onStatus?.("connecting");
    const token = await this.opts.token();
    if (run !== this.run) return;
    if (!token || this.stopped) {
      this.opts.onStatus?.("offline");
      return;
    }
    const socket = (this.opts.createSocket ?? ((u) => new WebSocket(u)))(this.opts.url);
    this.socket = socket;
    this.buffer = "";
    const hb = this.opts.heartbeatMs ?? 10_000;
    socket.onopen = () => {
      socket.send(encodeFrame({
        command: "CONNECT",
        headers: { "accept-version": "1.2", host: location.host, "heart-beat": `${hb},${hb}`, Authorization: `Bearer ${token}`, "Accept-Language": this.opts.lang ?? "ar" },
        body: "",
      }));
    };
    // A socket that was replaced may still deliver what it had; only the current one counts.
    socket.onmessage = (e) => {
      if (this.socket === socket) this.receive(typeof e.data === "string" ? e.data : "");
    };
    socket.onclose = () => {
      if (this.socket === socket) this.lost();
    };
    socket.onerror = () => socket.close();
  }

  private receive(data: string) {
    this.lastSeen = Date.now();
    const { frames, rest } = decodeFrames(this.buffer + data);
    this.buffer = rest;
    for (const f of frames) {
      if (f.command === "CONNECTED") {
        this.connected = true;
        this.attempt = 0;
        this.subs.forEach((s, id) => this.raw({ command: "SUBSCRIBE", headers: { id, destination: s.destination }, body: "" }));
        this.queue.splice(0).forEach((q) => this.socket?.send(q));
        this.startHeartbeat(f.headers["heart-beat"]);
        this.opts.onStatus?.("connected");
        this.opts.onConnected?.();
      } else if (f.command === "MESSAGE") {
        const sub = this.subs.get(f.headers.subscription ?? "");
        if (!sub) continue;
        let body: unknown = f.body;
        try {
          body = f.body ? JSON.parse(f.body) : null;
        } catch {
          /* not JSON: hand over the text */
        }
        sub.handler(body, f.headers);
      } else if (f.command === "ERROR") {
        // The server closes the session after an ERROR (expired token, forbidden destination): reconnect fresh.
        this.socket?.close();
      }
    }
  }

  private startHeartbeat(serverBeat: string | undefined) {
    const hb = this.opts.heartbeatMs ?? 10_000;
    const [sx, sy] = (serverBeat ?? "0,0").split(",").map(Number);
    const send = Math.max(hb, sy ?? 0);
    const expect = Math.max(hb, sx ?? 0);
    if (this.beat) clearInterval(this.beat);
    if (!send && !expect) return;
    this.beat = setInterval(() => {
      if (this.socket?.readyState === WebSocket.OPEN) this.socket.send("\n");
      if (expect && Date.now() - this.lastSeen > expect * 3) this.socket?.close(); // the server went silent
    }, Math.min(send || expect, expect || send));
  }

  private teardown() {
    this.connected = false;
    if (this.beat) clearInterval(this.beat);
    this.beat = null;
  }

  private lost() {
    this.teardown();
    this.socket = null;
    if (this.stopped) return;
    this.opts.onStatus?.("offline");
    const delay = Math.min(30_000, 1000 * 2 ** this.attempt++) * (0.75 + Math.random() * 0.5);
    this.retry = setTimeout(() => void this.open(this.run), delay);
  }
}

/** The STOMP endpoint next to the page (the dev server proxies /ws to the API). */
export function stompUrl(): string {
  const proto = location.protocol === "https:" ? "wss" : "ws";
  return `${proto}://${location.host}/ws`;
}
