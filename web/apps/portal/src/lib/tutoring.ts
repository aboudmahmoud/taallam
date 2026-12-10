import { api, unwrap, type Schemas } from "../api/client";
import { instantOf } from "./time";
import { addDays } from "./schedule";

export type Offering = Schemas["TutoringOffering"];
export type TutoringSession = Schemas["TutoringSession"];
export type Booking = Schemas["Booking"];
export type LearnerProfile = Schemas["LearnerProfile"];
export type Settlement = Schemas["TeacherSettlement"];

/** Whole years between a birth date and today (both yyyy-MM-dd). */
export function ageOn(birthDate: string, today: string): number {
  const years = Number(today.slice(0, 4)) - Number(birthDate.slice(0, 4));
  return today.slice(5) < birthDate.slice(5) ? years - 1 : years;
}

/** Whole minutes left on a seat hold; 0 when it ran out. */
export function holdMinutesLeft(b: Booking, now: number): number {
  return b.holdExpiresAt ? Math.max(0, Math.ceil((new Date(b.holdExpiresAt).getTime() - now) / 60_000)) : 0;
}

/** Whether the learner can still give the booking up (the server has the last word). */
export function cancellable(b: Booking, now: number): boolean {
  return ["HELD", "CONFIRMED", "WAITLISTED"].includes(b.status ?? "") && !!b.sessionStartsAt && new Date(b.sessionStartsAt).getTime() > now;
}

/** Weekly sessions from a first one, as the API takes them. The wall-clock time stays the same across a clock change. */
export function weekly(startLocal: string, minutes: number, weeks: number, onlineUrl?: string): TutoringSession[] {
  return Array.from({ length: weeks }, (_, i) => {
    const startsAt = instantOf(`${addDays(startLocal.slice(0, 10), 7 * i)}T${startLocal.slice(11)}`);
    return { startsAt, endsAt: new Date(Date.parse(startsAt) + minutes * 60_000).toISOString(), ...(onlineUrl ? { onlineUrl } : {}) };
  });
}

/** Starts an online payment for one invoice and returns the gateway's page, or the reference code to pay with. */
export async function startPayment(invoiceId: string, idempotencyKey: string): Promise<{ redirectUrl?: string; referenceCode?: string }> {
  const gateways = unwrap(await api.GET("/api/v1/payment-gateways"));
  const gateway = gateways.find((g) => g.methods.includes("CARD")) ?? gateways[0];
  if (!gateway) throw new Error("no payment gateway is enabled");
  return unwrap(
    await api.POST("/api/v1/payments/online", {
      params: { header: { "Idempotency-Key": idempotencyKey } },
      body: { invoiceIds: [invoiceId], gateway: gateway.key, method: gateway.methods.includes("CARD") ? "CARD" : gateway.methods[0], returnUrl: `${window.location.origin}/tutoring` },
    }),
  );
}
