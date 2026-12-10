import { useMemo, useRef, useState, type KeyboardEvent } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, ApiError, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useClasses, useSubjects, useYears } from "../../lib/academic";
import { buildSlots, conflictsOf, gridOf, type Conflict, type Entry, type PeriodTemplate, type Timetable } from "../../lib/schedule";
import { BranchPicker, ErrorText, NameFields, QueryState, today, useBranch } from "../../components/ui";

type Staff = Schemas["Staff"];
type Room = Schemas["Room"];
/** The lesson being placed: picked in the palette, dropped (or placed with Enter) on a cell. */
type Card = { subjectId: string; teacherId: string; roomId: string };
type Outcome = { conflicts: Conflict[]; placed: boolean } | null;

/**
 * Timetable builder (R8.1): a grid of days × periods for one class. Lessons are placed by dragging the lesson card (or a
 * lesson already in the grid, to move it) onto a cell, or from the keyboard: arrows move between cells, Enter places the
 * card, Delete removes the lesson. Every placement is checked first, so clashes show before anything is saved.
 */
export function TimetablePage() {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const { can } = useAuth();
  const qc = useQueryClient();
  const { branches, branchId, setBranchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const classes = useClasses(year?.id);
  const subjects = useSubjects();
  const editable = can("scheduling:timetable:update");

  const templates = useQuery({
    queryKey: ["period-templates", branchId],
    enabled: !!branchId,
    queryFn: async () => unwrap(await api.GET("/api/v1/period-templates", { params: { query: { branchId: branchId! } } })) as PeriodTemplate[],
  });
  const timetables = useQuery({
    queryKey: ["timetables", branchId, year?.id],
    enabled: !!branchId && !!year,
    queryFn: async () =>
      unwrap(await api.GET("/api/v1/timetables", { params: { query: { branchId: branchId!, academicYearId: year!.id! } } })) as Timetable[],
  });
  const staff = useQuery({
    queryKey: ["staff-all", branchId],
    enabled: !!branchId && can("people:staff:view"),
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, limit: 200 } } })) as { items?: Staff[] }).items ?? [],
  });
  const rooms = useQuery({
    queryKey: ["rooms", branchId],
    enabled: !!branchId && can("academic:room:view"),
    queryFn: async () => unwrap(await api.GET("/api/v1/rooms", { params: { query: { branchId: branchId! } } })) as Room[],
  });

  const [timetableId, setTimetableId] = useState<string | null>(null);
  const timetable = timetables.data?.find((x) => x.id === timetableId) ?? timetables.data?.find((x) => x.status !== "ARCHIVED");
  const template = templates.data?.find((x) => x.id === timetable?.periodTemplateId);
  const [classId, setClassId] = useState("");
  const classSectionId = classId || classes.data?.[0]?.id || "";

  const entries = useQuery({
    queryKey: ["timetable-entries", timetable?.id],
    enabled: !!timetable?.id,
    queryFn: async () => unwrap(await api.GET("/api/v1/timetables/{id}/entries", { params: { path: { id: timetable!.id! } } })) as Entry[],
  });

  const [card, setCard] = useState<Card>({ subjectId: "", teacherId: "", roomId: "" });
  const [outcome, setOutcome] = useState<Outcome>(null);
  const cardReady = !!card.subjectId && !!card.teacherId;

  const name = useMemo(() => {
    const subject = new Map(subjects.data?.map((s) => [s.id, s]) ?? []);
    const teacher = new Map(staff.data?.map((s) => [s.id, s]) ?? []);
    const room = new Map(rooms.data?.map((r) => [r.id, r]) ?? []);
    return {
      subject: (id?: string) => (id && subject.get(id) ? localized(subject.get(id)!.name, lng) : "—"),
      teacher: (id?: string) => (id && teacher.get(id) ? localized(teacher.get(id)!.fullName, lng) : "—"),
      room: (id?: string) => (id && room.get(id) ? room.get(id)!.code : ""),
    };
  }, [subjects.data, staff.data, rooms.data, lng]);

  const invalidate = () => void qc.invalidateQueries({ queryKey: ["timetable-entries", timetable?.id] });

  /** Checks the lesson, then saves it; errors stop it, warnings are shown but do not. Moving removes the old lesson after. */
  const place = useMutation({
    mutationFn: async ({ slotId, lesson, moving }: { slotId: string; lesson: Card; moving?: string }) => {
      const id = timetable!.id!;
      const entry: Entry = { periodSlotId: slotId, classSectionId, subjectId: lesson.subjectId, teacherId: lesson.teacherId, roomId: lesson.roomId || undefined };
      const found = (unwrap(await api.POST("/api/v1/timetables/{id}/conflicts", { params: { path: { id } }, body: [entry] })) as Conflict[])
        .filter((c) => c.existingEntryId !== moving);
      if (found.some((c) => c.severity === "ERROR")) return { conflicts: found, placed: false };
      if (moving) unwrap(await api.DELETE("/api/v1/timetables/{id}/entries/{entryId}", { params: { path: { id, entryId: moving } } }));
      try {
        unwrap(await api.POST("/api/v1/timetables/{id}/entries", { params: { path: { id } }, body: entry }));
      } catch (e) {
        if (e instanceof ApiError && e.code === "schedule-conflict") return { conflicts: conflictsOf(e.problem), placed: false };
        throw e;
      }
      return { conflicts: found, placed: true };
    },
    onSuccess: (r) => setOutcome(r),
    onSettled: invalidate,
  });
  const remove = useMutation({
    mutationFn: async (entryId: string) =>
      unwrap(await api.DELETE("/api/v1/timetables/{id}/entries/{entryId}", { params: { path: { id: timetable!.id!, entryId } } })),
    onSuccess: () => setOutcome(null),
    onSettled: invalidate,
  });
  const publish = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/timetables/{id}/publish", { params: { path: { id: timetable!.id! } } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["timetables"] }),
  });

  const { days, periods, slotAt } = gridOf(template);
  const entryAt = (slotId: string | undefined) => entries.data?.find((e) => e.periodSlotId === slotId && e.classSectionId === classSectionId);
  const [focus, setFocus] = useState<[number, number]>([0, 0]);
  const cells = useRef(new Map<string, HTMLTableCellElement>());

  const onCellKey = (e: KeyboardEvent, row: number, col: number, slotId: string | undefined, existing: Entry | undefined) => {
    const move = (r: number, c: number) => {
      e.preventDefault();
      const next: [number, number] = [Math.max(0, Math.min(periods.length - 1, r)), Math.max(0, Math.min(days.length - 1, c))];
      setFocus(next);
      cells.current.get(`${next[0]}:${next[1]}`)?.focus();
    };
    const rtl = document.documentElement.dir === "rtl" || lng === "ar";
    if (e.key === "ArrowDown") move(row + 1, col);
    else if (e.key === "ArrowUp") move(row - 1, col);
    else if (e.key === "ArrowRight") move(row, rtl ? col - 1 : col + 1);
    else if (e.key === "ArrowLeft") move(row, rtl ? col + 1 : col - 1);
    else if ((e.key === "Enter" || e.key === " ") && slotId && editable && cardReady) {
      e.preventDefault();
      place.mutate({ slotId, lesson: card });
    } else if ((e.key === "Delete" || e.key === "Backspace") && existing?.id && editable) {
      e.preventDefault();
      remove.mutate(existing.id);
    }
  };

  const conflictText = (c: Conflict) => {
    const who = c.kind === "TEACHER" || c.kind === "TEACHER_MAX_DAILY" ? name.teacher(c.resourceId) : c.kind === "ROOM" || c.kind === "ROOM_CAPACITY" ? name.room(c.resourceId) : "";
    return `${t(`timetable.conflict.${c.kind}`)}${who ? ` — ${who}` : ""}`;
  };

  return (
    <>
      <div className="page-head">
        <h1>{t("timetable.title")}</h1>
        <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
      </div>
      {!year && <p className="muted">{t("assignments.noYear")}</p>}

      {year && can("scheduling:timetable:create") && (
        <NewTimetable branchId={branchId!} yearId={year.id!} templates={templates.data ?? []} onCreated={setTimetableId} />
      )}

      {year && (
        <QueryState query={timetables}>
          {!timetable ? (
            <p className="muted">{t("timetable.none")}</p>
          ) : (
            <section className="card">
              <div className="row end">
                <label className="field">
                  <span>{t("timetable.timetable")}</span>
                  <select value={timetable.id} onChange={(e) => setTimetableId(e.target.value)}>
                    {timetables.data!.map((x) => (
                      <option key={x.id} value={x.id}>{`${x.effectiveFrom} · ${t(`timetable.status.${x.status}`)}`}</option>
                    ))}
                  </select>
                </label>
                <label className="field">
                  <span>{t("timetable.class")}</span>
                  <select value={classSectionId} onChange={(e) => setClassId(e.target.value)}>
                    {classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, lng)}</option>)}
                  </select>
                </label>
                {timetable.status === "DRAFT" && can("scheduling:timetable:publish") && (
                  <button onClick={() => publish.mutate()} disabled={publish.isPending}>{t("timetable.publish")}</button>
                )}
              </div>
              <ErrorText error={publish.error} />
              {publish.error instanceof ApiError && <ConflictList conflicts={conflictsOf(publish.error.problem)} text={conflictText} />}

              {editable && (
                <div className="row end lesson-palette" aria-label={t("timetable.card")}>
                  <label className="field">
                    <span>{t("assignments.subject")}</span>
                    <select value={card.subjectId} onChange={(e) => setCard({ ...card, subjectId: e.target.value })}>
                      <option value="">—</option>
                      {subjects.data?.map((s) => <option key={s.id} value={s.id}>{localized(s.name, lng)}</option>)}
                    </select>
                  </label>
                  <label className="field">
                    <span>{t("assignments.teacher")}</span>
                    <select value={card.teacherId} onChange={(e) => setCard({ ...card, teacherId: e.target.value })}>
                      <option value="">—</option>
                      {staff.data?.map((s) => <option key={s.id} value={s.id}>{localized(s.fullName, lng)}</option>)}
                    </select>
                  </label>
                  <label className="field">
                    <span>{t("timetable.room")}</span>
                    <select value={card.roomId} onChange={(e) => setCard({ ...card, roomId: e.target.value })}>
                      <option value="">—</option>
                      {rooms.data?.map((r) => <option key={r.id} value={r.id}>{`${r.code} · ${localized(r.name, lng)}`}</option>)}
                    </select>
                  </label>
                  <div
                    className={`lesson-card${cardReady ? "" : " disabled"}`}
                    draggable={cardReady}
                    onDragStart={(e) => e.dataTransfer.setData("application/x-taallam-lesson", JSON.stringify({ lesson: card }))}
                    aria-disabled={!cardReady}
                  >
                    {cardReady ? `${name.subject(card.subjectId)} · ${name.teacher(card.teacherId)}` : t("timetable.cardHint")}
                  </div>
                </div>
              )}
              <p className="muted small">{t("timetable.keyboardHint")}</p>

              <QueryState query={entries}>
                <table className="timetable-grid" role="grid" aria-label={t("timetable.title")}>
                  <thead>
                    <tr>
                      <th scope="col">{t("timetable.period")}</th>
                      {days.map((d) => <th scope="col" key={d}>{t(`days.${d}`)}</th>)}
                    </tr>
                  </thead>
                  <tbody>
                    {periods.map((p, row) => (
                      <tr key={p}>
                        <th scope="row">{p === 0 ? t("timetable.break") : p}</th>
                        {days.map((d, col) => {
                          const slot = slotAt(d, p);
                          const existing = entryAt(slot?.id);
                          const label = slot
                            ? `${t(`days.${d}`)} ${p} ${slot.startsAt}–${slot.endsAt}: ${existing ? `${name.subject(existing.subjectId)}, ${name.teacher(existing.teacherId)}` : t("timetable.empty")}`
                            : t("timetable.noSlot");
                          return (
                            <td
                              key={d}
                              role="gridcell"
                              aria-label={label}
                              tabIndex={focus[0] === row && focus[1] === col ? 0 : -1}
                              ref={(el) => void (el ? cells.current.set(`${row}:${col}`, el) : cells.current.delete(`${row}:${col}`))}
                              className={!slot || slot.isBreak ? "off" : existing ? "filled" : undefined}
                              onFocus={() => setFocus([row, col])}
                              onKeyDown={(e) => onCellKey(e, row, col, slot && !slot.isBreak ? slot.id : undefined, existing)}
                              onDragOver={(e) => slot && !slot.isBreak && editable && e.preventDefault()}
                              onDrop={(e) => {
                                e.preventDefault();
                                const raw = e.dataTransfer.getData("application/x-taallam-lesson");
                                if (!raw || !slot?.id) return;
                                const { lesson, from } = JSON.parse(raw) as { lesson: Card; from?: string };
                                if (from !== existing?.id) place.mutate({ slotId: slot.id, lesson, moving: from });
                              }}
                            >
                              {slot && !slot.isBreak && <span className="muted small">{slot.startsAt}</span>}
                              {existing && (
                                <div
                                  className="lesson"
                                  draggable={editable}
                                  onDragStart={(e) =>
                                    e.dataTransfer.setData(
                                      "application/x-taallam-lesson",
                                      JSON.stringify({ lesson: { subjectId: existing.subjectId, teacherId: existing.teacherId, roomId: existing.roomId ?? "" }, from: existing.id }),
                                    )
                                  }
                                >
                                  <strong>{name.subject(existing.subjectId)}</strong>
                                  <span>{name.teacher(existing.teacherId)}</span>
                                  {existing.roomId && <span className="muted">{name.room(existing.roomId)}</span>}
                                </div>
                              )}
                            </td>
                          );
                        })}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </QueryState>
              <ErrorText error={place.error ?? remove.error} />
              {outcome && (
                <div role="status">
                  {outcome.placed && <p className="ok">{t("timetable.placed")}</p>}
                  <ConflictList conflicts={outcome.conflicts} text={conflictText} />
                </div>
              )}
            </section>
          )}
        </QueryState>
      )}
    </>
  );
}

function ConflictList({ conflicts, text }: { conflicts: Conflict[]; text: (c: Conflict) => string }) {
  const { t } = useTranslation();
  if (!conflicts.length) return null;
  return (
    <ul className="conflicts" aria-label={t("timetable.conflicts")}>
      {conflicts.map((c, i) => (
        <li key={i} className={c.severity === "ERROR" ? "error" : "warning"}>{text(c)}</li>
      ))}
    </ul>
  );
}

const WEEK = [7, 1, 2, 3, 4, 5, 6];

/** Creates the bell schedule (if needed) and a draft timetable starting on a date. */
function NewTimetable({ branchId, yearId, templates, onCreated }: { branchId: string; yearId: string; templates: PeriodTemplate[]; onCreated: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [templateId, setTemplateId] = useState("");
  const [effectiveFrom, setEffectiveFrom] = useState(today());
  const [bell, setBell] = useState({ name: { ar: "", en: undefined as string | undefined }, days: [7, 1, 2, 3, 4], periods: 7, start: "08:00", minutes: 45, gap: 5 });

  const createTemplate = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/period-templates", {
          body: { branchId, name: bell.name, slots: buildSlots(bell.days, bell.periods, bell.start, bell.minutes, bell.gap) },
        }),
      ) as PeriodTemplate,
    onSuccess: (tpl) => {
      setTemplateId(tpl.id!);
      void qc.invalidateQueries({ queryKey: ["period-templates"] });
    },
  });
  const create = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/timetables", { body: { branchId, academicYearId: yearId, periodTemplateId: templateId || templates[0]!.id!, effectiveFrom } })) as Timetable,
    onSuccess: (tt) => {
      onCreated(tt.id!);
      void qc.invalidateQueries({ queryKey: ["timetables"] });
    },
  });

  return (
    <details className="card">
      <summary>{t("timetable.new")}</summary>
      {templates.length > 0 && (
        <form
          className="row end"
          onSubmit={(e) => {
            e.preventDefault();
            create.mutate();
          }}
        >
          <label className="field">
            <span>{t("timetable.template")}</span>
            <select value={templateId || templates[0]!.id} onChange={(e) => setTemplateId(e.target.value)}>
              {templates.map((x) => <option key={x.id} value={x.id}>{localized(x.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("timetable.effectiveFrom")}</span>
            <input type="date" required value={effectiveFrom} onChange={(e) => setEffectiveFrom(e.target.value)} />
          </label>
          <button type="submit" disabled={create.isPending}>{t("timetable.create")}</button>
        </form>
      )}
      <ErrorText error={create.error} />
      <form
        className="stack"
        onSubmit={(e) => {
          e.preventDefault();
          createTemplate.mutate();
        }}
      >
        <h3>{t("timetable.newTemplate")}</h3>
        <NameFields value={bell.name} onChange={(name) => setBell({ ...bell, name: { ar: name.ar, en: name.en } })} />
        <fieldset className="row">
          <legend>{t("timetable.days")}</legend>
          {WEEK.map((d) => (
            <label key={d} className="check">
              <input
                type="checkbox"
                checked={bell.days.includes(d)}
                onChange={(e) => setBell({ ...bell, days: e.target.checked ? [...bell.days, d] : bell.days.filter((x) => x !== d) })}
              />
              {t(`days.${d}`)}
            </label>
          ))}
        </fieldset>
        <div className="row">
          <label className="field">
            <span>{t("timetable.periods")}</span>
            <input type="number" min={1} max={12} value={bell.periods} onChange={(e) => setBell({ ...bell, periods: Number(e.target.value) })} />
          </label>
          <label className="field">
            <span>{t("timetable.firstStart")}</span>
            <input type="time" value={bell.start} onChange={(e) => setBell({ ...bell, start: e.target.value })} />
          </label>
          <label className="field">
            <span>{t("timetable.minutes")}</span>
            <input type="number" min={10} max={180} value={bell.minutes} onChange={(e) => setBell({ ...bell, minutes: Number(e.target.value) })} />
          </label>
          <label className="field">
            <span>{t("timetable.gap")}</span>
            <input type="number" min={0} max={60} value={bell.gap} onChange={(e) => setBell({ ...bell, gap: Number(e.target.value) })} />
          </label>
        </div>
        <button type="submit" disabled={createTemplate.isPending || bell.days.length === 0}>{t("timetable.saveTemplate")}</button>
        <ErrorText error={createTemplate.error} />
      </form>
    </details>
  );
}
