import type { ImportSummary } from "../types/import";

interface ApplyConfirmationPanelProps {
  summary: ImportSummary;
  fileHash: string;
  isApplying: boolean;
  onConfirm: () => void;
  onCancel: () => void;
}

export function ApplyConfirmationPanel({
  summary,
  fileHash,
  isApplying,
  onConfirm,
  onCancel,
}: ApplyConfirmationPanelProps) {
  const applicableWrites = summary.created + summary.updated;
  const rejectedCount = summary.skipped + summary.conflicts;

  return (
    <section className="confirm-box" aria-labelledby="confirm-apply-heading">
      <h3 id="confirm-apply-heading" className="confirm-title">
        Confirm Enrolment Import
      </h3>
      <p style={{ margin: "0 0 0.5rem", fontSize: "0.9rem" }}>
        Review the changes below before writing to PostgreSQL.
        {applicableWrites === 0
          ? " No rows will be created or updated."
          : ` ${applicableWrites.toLocaleString()} valid row(s) will be applied.`}
      </p>

      <div className="confirm-breakdown">
        <span>
          <strong>Will write:</strong> {summary.created.toLocaleString()} create,{" "}
          {summary.updated.toLocaleString()} update
        </span>
        <span>
          <strong>Already in sync:</strong> {summary.unchanged.toLocaleString()} unchanged
        </span>
        <span>
          <strong>Will not be written (exported to rejects.csv):</strong>{" "}
          {summary.skipped.toLocaleString()} skip, {summary.conflicts.toLocaleString()} conflict (
          {rejectedCount.toLocaleString()} total)
        </span>
      </div>

      {summary.conflicts > 0 && applicableWrites > 0 && (
        <p style={{ margin: "0 0 0.75rem", color: "#92400e", fontSize: "0.86rem" }}>
          Note: {summary.conflicts.toLocaleString()} conflicted row(s) will be excluded from the database and
          saved to rejects.csv, while all {applicableWrites.toLocaleString()} valid row(s) will still be applied.
        </p>
      )}

      <p className="mono-hash" style={{ margin: "0 0 0.85rem" }}>
        Verified SHA-256: {fileHash}
      </p>

      <div style={{ display: "flex", gap: "0.65rem", flexWrap: "wrap" }}>
        <button
          type="button"
          className="btn btn-primary"
          disabled={isApplying}
          onClick={onConfirm}
        >
          {isApplying ? "Applying Import..." : "Confirm & Apply Import"}
        </button>
        <button
          type="button"
          className="btn btn-secondary"
          disabled={isApplying}
          onClick={onCancel}
        >
          Cancel
        </button>
      </div>
    </section>
  );
}
