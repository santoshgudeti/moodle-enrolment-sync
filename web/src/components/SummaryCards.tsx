import type { ImportAction, ImportSummary } from "../types/import";

interface SummaryCardsProps {
  summary: ImportSummary;
  activeAction: ImportAction | "";
  onSelectAction: (action: ImportAction | "") => void;
}

export function SummaryCards({
  summary,
  activeAction,
  onSelectAction,
}: SummaryCardsProps) {
  const cards: ReadonlyArray<{
    label: string;
    value: number;
    action: ImportAction | "";
  }> = [
    { label: "Total Rows", value: summary.total_rows, action: "" },
    { label: "Create", value: summary.created, action: "create" },
    { label: "Update", value: summary.updated, action: "update" },
    { label: "Unchanged", value: summary.unchanged, action: "unchanged" },
    { label: "Skip", value: summary.skipped, action: "skip" },
    { label: "Conflict", value: summary.conflicts, action: "conflict" },
  ];

  return (
    <section aria-label="Full import summary">
      <div className="summary-grid">
        {cards.map((card) => {
          const isActive = activeAction === card.action && card.action !== "";
          return (
            <button
              key={card.label}
              type="button"
              className={`summary-card ${isActive ? "summary-card-active" : ""}`}
              onClick={() => onSelectAction(isActive ? "" : card.action)}
            >
              <span className="summary-label">{card.label}</span>
              <span className="summary-value">{card.value.toLocaleString()}</span>
            </button>
          );
        })}
      </div>
    </section>
  );
}
