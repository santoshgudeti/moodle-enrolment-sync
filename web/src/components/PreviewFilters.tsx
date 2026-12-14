import type { ImportAction, ImportReason } from "../types/import";

interface PreviewFiltersProps {
  action: ImportAction | "";
  reason: ImportReason | "";
  searchInput: string;
  perPage: number;
  isLoading: boolean;
  onActionChange: (value: ImportAction | "") => void;
  onReasonChange: (value: ImportReason | "") => void;
  onSearchInputChange: (value: string) => void;
  onSearchSubmit: () => void;
  onPerPageChange: (value: number) => void;
  onClearFilters: () => void;
}

const ACTIONS: ReadonlyArray<ImportAction> = [
  "create",
  "update",
  "unchanged",
  "skip",
  "conflict",
];

const REASONS: ReadonlyArray<ImportReason> = [
  "ok",
  "invalid_email",
  "missing_field",
  "bad_date",
  "ends_before_start",
  "role_conflict_in_file",
  "stale_source",
  "duplicate_in_file",
];

export function PreviewFilters({
  action,
  reason,
  searchInput,
  perPage,
  isLoading,
  onActionChange,
  onReasonChange,
  onSearchInputChange,
  onSearchSubmit,
  onPerPageChange,
  onClearFilters,
}: PreviewFiltersProps) {
  return (
    <div className="filters-bar">
      <div className="filter-group">
        <label htmlFor="filter-action" className="filter-label">
          Action
        </label>
        <select
          id="filter-action"
          className="filter-select"
          value={action}
          disabled={isLoading}
          onChange={(e) => onActionChange(e.target.value as ImportAction | "")}
        >
          <option value="">All actions</option>
          {ACTIONS.map((a) => (
            <option key={a} value={a}>
              {a}
            </option>
          ))}
        </select>
      </div>

      <div className="filter-group">
        <label htmlFor="filter-reason" className="filter-label">
          Reason
        </label>
        <select
          id="filter-reason"
          className="filter-select"
          value={reason}
          disabled={isLoading}
          onChange={(e) => onReasonChange(e.target.value as ImportReason | "")}
        >
          <option value="">All reasons</option>
          {REASONS.map((r) => (
            <option key={r} value={r}>
              {r}
            </option>
          ))}
        </select>
      </div>

      <div className="filter-group filter-group-search">
        <label htmlFor="filter-search" className="filter-label">
          Search (email, name, course, line)
        </label>
        <div style={{ display: "flex", gap: "0.4rem" }}>
          <input
            id="filter-search"
            type="text"
            className="filter-input"
            style={{ flex: 1 }}
            placeholder="e.g. CS101 or user15"
            value={searchInput}
            onChange={(e) => onSearchInputChange(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                e.preventDefault();
                onSearchSubmit();
              }
            }}
          />
          <button
            type="button"
            className="btn btn-secondary"
            disabled={isLoading}
            onClick={onSearchSubmit}
          >
            Search
          </button>
        </div>
      </div>

      <div className="filter-group" style={{ minWidth: "100px" }}>
        <label htmlFor="filter-per-page" className="filter-label">
          Rows / page
        </label>
        <select
          id="filter-per-page"
          className="filter-select"
          value={perPage}
          disabled={isLoading}
          onChange={(e) => onPerPageChange(Number(e.target.value))}
        >
          <option value={25}>25</option>
          <option value={50}>50</option>
          <option value={100}>100</option>
        </select>
      </div>

      <button
        type="button"
        className="btn btn-secondary"
        disabled={isLoading}
        onClick={onClearFilters}
      >
        Clear Filters
      </button>
    </div>
  );
}
