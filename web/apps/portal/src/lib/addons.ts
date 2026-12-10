import { useQuery } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, type Schemas } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import type { Money } from "./money";

export type BusRoute = Schemas["BusRoute"];
export type LibraryItem = Schemas["LibraryItem"];
export type LibraryLoan = Schemas["LibraryLoan"];
export type Product = Schemas["Product"];
export type PosSale = Schemas["PosSale"];
export type LeaveRequest = Schemas["LeaveRequest"];
export type CanteenWallet = Schemas["CanteenWallet"];
export type SchoolEvent = Schemas["SchoolEvent"];
export type Certificate = Schemas["Certificate"];
export type CertificateTemplate = Schemas["CertificateTemplate"];
export type FormDefinition = Schemas["FormDefinition"];
export type FormField = FormDefinition["fields"][number];
export type LiveClass = Schemas["LiveClass"];
export type Student = Schemas["Student"];

export const PRODUCT_CATEGORIES = ["BOOK", "UNIFORM", "STATIONERY", "FOOD", "OTHER"] as const;
export const LEAVE_KINDS = ["ANNUAL", "SICK", "UNPAID", "MATERNITY", "OTHER"] as const;
export const FIELD_TYPES = ["TEXT", "TEXTAREA", "NUMBER", "DATE", "SINGLE", "MULTI", "RATING", "LIKERT", "FILE"] as const;

export const egp = (amountMinor: number): Money => ({ amountMinor, currency: "EGP" });

/**
 * The children a family member may act for: a guardian's own children, or the student themself.
 * Staff get an empty list: they search for a student instead.
 */
export function useOwnChildren() {
  const { me } = useAuth();
  const scope = me?.activeContext?.scopeType;
  const query = useQuery({
    queryKey: ["own-children"],
    enabled: scope === "CHILDREN",
    queryFn: async () => (unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 50 } } })) as { items?: Student[] }).items ?? [],
  });
  const self = scope === "SELF" && me?.activeContext?.scopeId ? [{ id: me.activeContext.scopeId, name: { ar: me.user.displayName ?? "" } }] : [];
  return {
    family: scope === "CHILDREN" || scope === "SELF",
    query: scope === "CHILDREN" ? query : { isPending: false, error: null, refetch: () => undefined },
    children: scope === "CHILDREN" ? (query.data ?? []).map((s) => ({ id: s.id!, name: s.fullName })) : self,
  };
}

/** One line of a basket. */
export type BasketLine = { product: Product; quantity: number };

export const basketTotal = (lines: BasketLine[]) => lines.reduce((sum, l) => sum + l.product.price.amountMinor * l.quantity, 0);

/** Adds [by] pieces of a product to the basket; a line that reaches zero leaves it. */
export function changeLine(lines: BasketLine[], product: Product, by: number): BasketLine[] {
  const found = lines.find((l) => l.product.id === product.id);
  const next = found ? lines.map((l) => (l === found ? { ...l, quantity: l.quantity + by } : l)) : [...lines, { product, quantity: by }];
  return next.filter((l) => l.quantity > 0);
}

/** The names between {{ }} of a certificate text that the issuer must fill in (the server fills the rest). */
export function placeholders(body: string): string[] {
  const known = new Set(["name", "date", "institution"]);
  return [...new Set([...body.matchAll(/\{\{\s*([A-Za-z][A-Za-z0-9_]*)\s*\}\}/g)].map((m) => m[1]!))].filter((n) => !known.has(n));
}

/** Saves a stored file the user may read. */
export async function downloadFile(fileId: string) {
  const info = unwrap(await api.GET("/api/v1/files/{id}", { params: { path: { id: fileId } } })) as { downloadUrl?: string | null; fileName?: string };
  if (!info.downloadUrl) throw new Error("the file has no address yet");
  const { blob, fileName } = await fetchBlob(info.downloadUrl);
  saveBlob(blob, fileName ?? info.fileName ?? "file");
}
