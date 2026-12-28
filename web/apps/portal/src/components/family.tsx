import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import { localized } from "../i18n";

type Child = Schemas["StudentSummary"];

/** Who a page is about when a learner opens it: a student sees themself, a parent one of their children at a time. */
export function useFamily() {
  const { me } = useAuth();
  const role = me?.activeContext?.roleKey ?? "";
  const self = role === "student" || role === "external-learner";
  const parent = role === "parent";
  const [picked, setPicked] = useState("");
  const list = useQuery({
    queryKey: ["my-children"],
    enabled: parent,
    queryFn: async () => (unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 50 } } })) as { items?: Child[] }).items ?? [],
  });
  const children = list.data ?? [];
  const child = children.find((c) => c.id === picked) ?? children[0] ?? null;
  return { family: self || parent, self, parent, children, child, pick: setPicked, loading: list.isFetching };
}

/** The children as tabs; nothing with one child. */
export function ChildTabs({ family }: { family: ReturnType<typeof useFamily> }) {
  const { t, i18n } = useTranslation();
  if (family.children.length < 2) return null;
  return (
    <div className="tabs" role="group" aria-label={t("levels.child")}>
      {family.children.map((c) => (
        <button type="button" key={c.id} aria-pressed={c.id === family.child?.id} className={c.id === family.child?.id ? "tab active" : "tab"} onClick={() => family.pick(c.id!)}>
          {localized(c.fullName!, i18n.language)}
        </button>
      ))}
    </div>
  );
}
