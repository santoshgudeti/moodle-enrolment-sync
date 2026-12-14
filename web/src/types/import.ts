export type ImportAction = "create" | "update" | "unchanged" | "skip" | "conflict";

export type ImportReason =
  | "ok"
  | "invalid_email"
  | "missing_field"
  | "bad_date"
  | "ends_before_start"
  | "role_conflict_in_file"
  | "stale_source"
  | "duplicate_in_file";

export interface ImportSummary {
  total_rows: number;
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
  conflicts: number;
}

export interface PreviewRowItem {
  line: number;
  action: ImportAction;
  reason: ImportReason;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  status: string;
}

export interface PaginationMeta {
  page: number;
  per_page: number;
  total_filtered: number;
  total_pages: number;
}

export interface PreviewResponse {
  preview_token: string;
  file_hash: string;
  expires_at: string;
  applied: boolean;
  summary: ImportSummary;
  pagination: PaginationMeta;
  rows: PreviewRowItem[];
}

export interface ApplyResponse {
  preview_token: string;
  file_hash: string;
  summary: ImportSummary;
  rejects_available: boolean;
  rejects_url: string | null;
}

export interface PreviewQueryParams {
  action?: ImportAction | "";
  reason?: ImportReason | "";
  search?: string;
  page?: number;
  per_page?: number;
}

export interface ApiErrorBody {
  error?: string;
  message?: string;
}
