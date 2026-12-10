import { describe, expect, it } from "vitest";
import { permissionMatches } from "./AuthProvider";

describe("permissionMatches", () => {
  it.each([
    ["*", "finance:invoice:create", true],
    ["finance:*", "finance:invoice:create", true],
    ["finance:invoice:*", "finance:invoice:create", true],
    ["finance:invoice:create", "finance:invoice:create", true],
    ["finance:invoice:view", "finance:invoice:create", false],
    ["grading:*", "finance:invoice:create", false],
    ["finance:invoice", "finance:invoice:create", false],
    ["academic:*:view", "academic:year:view", true],
    ["academic:*:view", "academic:year:create", false],
    ["finance:*", "finance", false],
  ])("%s grants %s → %s", (granted, required, expected) => {
    expect(permissionMatches(granted, required)).toBe(expected);
  });
});
