import type { ApplyResponse } from "../types/import";

interface ImportResultPanelProps {
  result: ApplyResponse;
  isDownloadingRejects: boolean;
  onDownloadRejects: () => void;
  onReset: () => void;
}

export function ImportResultPanel({
  result,
  isDownloadingRejects,
  onDownloadRejects,
  onReset,
}: ImportResultPanelProps) {
  const { summary } = result;

  return (
    <section className="card result-panel" aria-labelledby="import-result-heading">
      <h2 id="import-result-heading" style={{ marginTop: 0, fontSize: "1.15rem", color: "#166534" }}>
        Import Applied Successfully
      </h2>
      <p style={{ margin: "0 0 0.85rem", fontSize: "0.92rem" }}>
        Processed <strong>{summary.total_rows.toLocaleString()}</strong> rows:{" "}
        <strong>{summary.created.toLocaleString()}</strong> created,{" "}
        <strong>{summary.updated.toLocaleString()}</strong> updated,{" "}
        <strong>{summary.unchanged.toLocaleString()}</strong> unchanged,{" "}
        <strong>{summary.skipped.toLocaleString()}</strong> skipped,{" "}
        <strong>{summary.conflicts.toLocaleString()}</strong> conflicts.
      </p>

      <p className="mono-hash" style={{ margin: "0 0 1rem" }}>
        Preview Token: {result.preview_token} · SHA-256: {result.file_hash}
      </p>

      <div style={{ display: "flex", gap: "0.75rem", flexWrap: "wrap" }}>
        {result.rejects_available && (
          <button
            type="button"
            className="btn btn-primary"
            disabled={isDownloadingRejects}
            onClick={onDownloadRejects}
          >
            {isDownloadingRejects ? "Downloading rejects.csv..." : "Download rejects.csv"}
          </button>
        )}
        <button type="button" className="btn btn-secondary" onClick={onReset}>
          Start New Import
        </button>
      </div>
    </section>
  );
}
