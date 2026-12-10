import { api, fetchBlob, unwrap } from "../api/client";

/** A local address of a stored file the user may read (its bytes are fetched with the user's token). */
export async function fileUrl(fileId: string): Promise<string> {
  const info = unwrap(await api.GET("/api/v1/files/{id}", { params: { path: { id: fileId } } })) as { downloadUrl?: string | null };
  if (!info.downloadUrl) throw new Error("the file has no address yet");
  return URL.createObjectURL((await fetchBlob(info.downloadUrl)).blob);
}
