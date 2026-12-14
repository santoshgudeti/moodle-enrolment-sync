import type {
  ApiErrorBody,
  ApplyResponse,
  PreviewQueryParams,
  PreviewResponse,
} from "../types/import";

export const SYNC_CLIENT_REV = "6279b67c";

export class ApiRequestError extends Error {
  public readonly code: string;
  public readonly statusCode: number;

  public constructor(message: string, code = "network_error", statusCode = 0) {
    super(message);
    this.name = "ApiRequestError";
    this.code = code;
    this.statusCode = statusCode;
  }
}

const BASE_URL = (import.meta.env.VITE_API_BASE_URL || "").replace(/\/$/, "");

function buildQueryString(params: PreviewQueryParams): string {
  const qs = new URLSearchParams();
  if (params.action) {
    qs.set("action", params.action);
  }
  if (params.reason) {
    qs.set("reason", params.reason);
  }
  if (params.search && params.search.trim() !== "") {
    qs.set("search", params.search.trim());
  }
  if (params.page !== undefined) {
    qs.set("page", String(params.page));
  }
  if (params.per_page !== undefined) {
    qs.set("per_page", String(params.per_page));
  }
  const encoded = qs.toString();
  return encoded === "" ? "" : `?${encoded}`;
}

async function parseErrorResponse(response: Response): Promise<never> {
  let body: ApiErrorBody = {};
  try {
    body = (await response.json()) as ApiErrorBody;
  } catch {
    body = {};
  }

  throw new ApiRequestError(
    body.message || `Request failed with HTTP status ${response.status}.`,
    body.error || "request_failed",
    response.status,
  );
}

async function safeFetch(url: string, init?: RequestInit): Promise<Response> {
  try {
    return await fetch(url, init);
  } catch (err: unknown) {
    const detail = err instanceof Error ? err.message : "Network request failed";
    throw new ApiRequestError(
      `Unable to reach the Enrolment Sync API (${detail}).`,
      "network_error",
      0,
    );
  }
}

export async function uploadAndPreview(
  file: File,
  params: PreviewQueryParams = { page: 1, per_page: 50 },
): Promise<PreviewResponse> {
  const formData = new FormData();
  formData.append("file", file);

  const url = `${BASE_URL}/api/imports/preview${buildQueryString(params)}`;
  const response = await safeFetch(url, {
    method: "POST",
    body: formData,
  });

  if (!response.ok) {
    await parseErrorResponse(response);
  }

  return (await response.json()) as PreviewResponse;
}

export async function fetchPreviewPage(
  token: string,
  params: PreviewQueryParams,
): Promise<PreviewResponse> {
  const url = `${BASE_URL}/api/imports/${encodeURIComponent(token)}/preview${buildQueryString(params)}`;
  const response = await safeFetch(url, {
    method: "GET",
  });

  if (!response.ok) {
    await parseErrorResponse(response);
  }

  return (await response.json()) as PreviewResponse;
}

export async function applyImport(
  token: string,
  fileHash: string,
): Promise<ApplyResponse> {
  const url = `${BASE_URL}/api/imports/${encodeURIComponent(token)}/apply`;
  const response = await safeFetch(url, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
    },
    body: JSON.stringify({ file_hash: fileHash }),
  });

  if (!response.ok) {
    await parseErrorResponse(response);
  }

  return (await response.json()) as ApplyResponse;
}

export async function downloadRejectsCsv(token: string): Promise<void> {
  const url = `${BASE_URL}/api/imports/${encodeURIComponent(token)}/rejects.csv`;
  const response = await safeFetch(url, {
    method: "GET",
  });

  if (!response.ok) {
    await parseErrorResponse(response);
  }

  const blob = await response.blob();
  const objectUrl = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = objectUrl;
  anchor.download = "rejects.csv";
  document.body.appendChild(anchor);
  anchor.click();
  document.body.removeChild(anchor);
  URL.revokeObjectURL(objectUrl);
}
