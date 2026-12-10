import { describe, expect, it, vi } from "vitest";
import { decodeFrames, encodeFrame, StompClient } from "./stomp";
import { FakeSocket } from "../test-utils";

describe("STOMP frames", () => {
  it("round-trips frames with escaped headers and Arabic bodies", () => {
    const text = encodeFrame({ command: "SEND", headers: { destination: "/app/chat.send", note: "a:b\nc" }, body: '{"body":"مرحبا"}' });
    expect(text.endsWith("\u0000")).toBe(true);
    const { frames, rest } = decodeFrames(text);
    expect(rest).toBe("");
    expect(frames[0]).toEqual({ command: "SEND", headers: { destination: "/app/chat.send", note: "a:b\nc" }, body: '{"body":"مرحبا"}' });
  });

  it("does not escape CONNECT headers, skips heartbeats and keeps partial frames for later", () => {
    expect(encodeFrame({ command: "CONNECT", headers: { host: "a:1" }, body: "" })).toContain("host:a:1");
    const two = "\n\nMESSAGE\nsubscription:sub-0\n\nأ\u0000\nMESSAGE\nsubscription:sub-1\n\nب";
    const first = decodeFrames(two);
    expect(first.frames.map((f) => f.body)).toEqual(["أ"]);
    const second = decodeFrames(first.rest + "\u0000");
    expect(second.frames[0]?.headers.subscription).toBe("sub-1");
  });

  it("reads bodies by content-length in UTF-8 bytes, even with a NUL inside", () => {
    const body = "سلام\u0000x";
    const bytes = new TextEncoder().encode(body).length;
    const { frames } = decodeFrames(`MESSAGE\ncontent-length:${bytes}\n\n${body}\u0000`);
    expect(frames[0]?.body).toBe(body);
  });
});

describe("STOMP client", () => {
  it("connects with the token, subscribes, delivers messages and flushes frames sent while offline", async () => {
    const handler = vi.fn();
    const statuses: string[] = [];
    const client = new StompClient({
      url: "ws://x/ws", token: async () => "tok", onStatus: (s) => statuses.push(s), heartbeatMs: 0,
      createSocket: (u) => new FakeSocket(u) as unknown as WebSocket,
    });
    client.subscribe("/user/queue/chat", handler);
    client.send("/app/chat.typing", { conversationId: "c1" }); // queued: not connected yet
    client.start();
    await vi.waitFor(() => expect(FakeSocket.last?.url).toBe("ws://x/ws"));
    const socket = FakeSocket.last!;
    socket.accept();
    expect(socket.sent[0]).toContain("Authorization:Bearer tok");
    expect(socket.subscriptionFor("/user/queue/chat")).toBe("sub-0");
    expect(socket.sent.some((f) => f.startsWith("SEND") && f.includes("/app/chat.typing"))).toBe(true);
    socket.deliver("/user/queue/chat", { type: "typing", conversationId: "c1" });
    expect(handler).toHaveBeenCalledWith({ type: "typing", conversationId: "c1" }, expect.anything());
    expect(statuses).toEqual(["connecting", "connected"]);
    client.stop();
    expect(socket.sent.at(-1)).toContain("DISCONNECT");
  });

  it("opens one socket when it is stopped and started again before the token arrived", async () => {
    const sockets: FakeSocket[] = [];
    const client = new StompClient({
      url: "ws://x/ws", token: () => new Promise((r) => setTimeout(() => r("tok"), 5)), heartbeatMs: 0,
      createSocket: (u) => {
        const s = new FakeSocket(u);
        sockets.push(s);
        return s as unknown as WebSocket;
      },
    });
    client.start();
    client.stop();
    client.start();
    await new Promise((r) => setTimeout(r, 30));
    expect(sockets).toHaveLength(1);
    sockets[0]!.accept();
    expect(client.isConnected).toBe(true);
    client.stop();
  });
});
