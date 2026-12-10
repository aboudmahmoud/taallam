import { useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "./client";

export type Job = Schemas["Job"];
const FINISHED = new Set(["SUCCEEDED", "FAILED", "CANCELLED"]);

export function isFinished(job: Job | undefined): boolean {
  return !!job && FINISHED.has(job.status ?? "");
}

/** Polls a background job every second until it finishes. */
export function useJob(jobId: string | null) {
  return useQuery({
    queryKey: ["job", jobId],
    enabled: !!jobId,
    queryFn: async () => unwrap(await api.GET("/api/v1/jobs/{id}", { params: { path: { id: jobId! } } })) as Job,
    refetchInterval: (q) => (isFinished(q.state.data) ? false : 1000),
  });
}
