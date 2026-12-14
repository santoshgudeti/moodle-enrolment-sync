import type { PaginationMeta, PreviewRowItem } from "../types/import";

interface PreviewTableProps {
  rows: PreviewRowItem[];
  pagination: PaginationMeta;
  isLoading: boolean;
  onPageChange: (page: number) => void;
}

export function PreviewTable({
  rows,
  pagination,
  isLoading,
  onPageChange,
}: PreviewTableProps) {
  return (
    <div>
      <div className="table-wrap">
        <table className="preview-table">
          <thead>
            <tr>
              <th>Line</th>
              <th>Action</th>
              <th>Reason</th>
              <th>Email</th>
              <th>Name</th>
              <th>Course</th>
              <th>Role</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            {rows.length === 0 ? (
              <tr>
                <td colSpan={8} style={{ textAlign: "center", color: "var(--muted)", padding: "1.5rem" }}>
                  No preview rows match the current filter.
                </td>
              </tr>
            ) : (
              rows.map((row) => (
                <tr key={row.line}>
                  <td>{row.line}</td>
                  <td>
                    <span className={`badge badge-${row.action}`}>{row.action}</span>
                  </td>
                  <td>
                    <span className="reason-code">{row.reason}</span>
                  </td>
                  <td>{row.email || "—"}</td>
                  <td>
                    {row.first_name || row.last_name
                      ? `${row.first_name} ${row.last_name}`.trim()
                      : "—"}
                  </td>
                  <td>{row.course_code || "—"}</td>
                  <td>{row.role || "—"}</td>
                  <td>{row.status || "—"}</td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      <div className="pagination-bar">
        <span>
          Showing {rows.length} of {pagination.total_filtered.toLocaleString()} matching rows (Page{" "}
          {pagination.page} of {pagination.total_pages})
        </span>
        <div style={{ display: "flex", gap: "0.5rem" }}>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={isLoading || pagination.page <= 1}
            onClick={() => onPageChange(pagination.page - 1)}
          >
            Previous
          </button>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={isLoading || pagination.page >= pagination.total_pages}
            onClick={() => onPageChange(pagination.page + 1)}
          >
            Next
          </button>
        </div>
      </div>
    </div>
  );
}
