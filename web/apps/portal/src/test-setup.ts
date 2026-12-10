import { afterEach } from "vitest";
import { cleanup } from "@testing-library/react";
import { tokens } from "./api/client";
import { setChatSocketFactory } from "./lib/chatSocket";
import { FakeSocket } from "./test-utils";

// No real WebSocket in tests: the chat connection gets a socket that stays closed unless a test opens it.
setChatSocketFactory((url) => new FakeSocket(url) as unknown as WebSocket);

afterEach(() => {
  cleanup();
  tokens.clear();
  sessionStorage.clear();
  localStorage.clear();
});
