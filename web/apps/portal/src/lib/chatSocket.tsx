import { createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { tokens } from "../api/client";
import type { ChatEvent, SendAck } from "./chat";
import { StompClient, stompUrl, type StompStatus } from "./stomp";

type Listener = { onEvent?: (e: ChatEvent) => void; onAck?: (a: SendAck) => void; onError?: (a: SendAck) => void; onReconnect?: () => void };

type ChatSocket = {
  status: StompStatus;
  /** Sends over STOMP; returns false when not connected (callers fall back to REST). */
  send: (destination: string, body: unknown) => boolean;
  listen: (l: Listener) => () => void;
};

const Ctx = createContext<ChatSocket | null>(null);

/** Tests replace the WebSocket. */
let socketFactory: ((url: string) => WebSocket) | undefined;
export function setChatSocketFactory(f: ((url: string) => WebSocket) | undefined) {
  socketFactory = f;
}

/** One STOMP connection for the signed-in user while the app is open (mounted when the role may chat). */
export function ChatSocketProvider({ children }: { children: ReactNode }) {
  const { i18n } = useTranslation();
  const [status, setStatus] = useState<StompStatus>("connecting");
  const listeners = useRef(new Set<Listener>());
  const client = useMemo(
    () =>
      new StompClient({
        url: stompUrl(),
        token: () => tokens.getAccessToken(),
        lang: i18n.language,
        onStatus: setStatus,
        onConnected: () => listeners.current.forEach((l) => l.onReconnect?.()),
        createSocket: socketFactory,
      }),
    // One client per mount; the language is read when it connects.
    [],
  );
  useEffect(() => {
    const offs = [
      client.subscribe("/user/queue/chat", (b) => listeners.current.forEach((l) => l.onEvent?.(b as ChatEvent))),
      client.subscribe("/user/queue/acks", (b) => listeners.current.forEach((l) => l.onAck?.(b as SendAck))),
      client.subscribe("/user/queue/errors", (b) => listeners.current.forEach((l) => l.onError?.(b as SendAck))),
    ];
    client.start();
    return () => {
      offs.forEach((o) => o());
      client.stop();
    };
  }, [client]);
  const value = useMemo<ChatSocket>(
    () => ({
      status,
      send: (destination, body) => {
        if (!client.isConnected) return false;
        client.send(destination, body);
        return true;
      },
      listen: (l) => {
        listeners.current.add(l);
        return () => listeners.current.delete(l);
      },
    }),
    [client, status],
  );
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

/** The chat connection, or an offline stand-in outside the provider (every send then goes over REST). */
export function useChatSocket(): ChatSocket {
  return useContext(Ctx) ?? OFFLINE;
}

const OFFLINE: ChatSocket = { status: "offline", send: () => false, listen: () => () => undefined };

/** Subscribes a component to chat events for its lifetime. */
export function useChatEvents(l: Listener) {
  const socket = useChatSocket();
  const ref = useRef(l);
  ref.current = l;
  useEffect(
    () =>
      socket.listen({
        onEvent: (e) => ref.current.onEvent?.(e),
        onAck: (a) => ref.current.onAck?.(a),
        onError: (a) => ref.current.onError?.(a),
        onReconnect: () => ref.current.onReconnect?.(),
      }),
    [socket],
  );
}
