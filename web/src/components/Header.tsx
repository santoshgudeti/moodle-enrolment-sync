export type WorkflowStep = "upload" | "preview" | "confirm" | "result";

interface HeaderProps {
  currentStep: WorkflowStep;
}

const STEPS: ReadonlyArray<{ id: WorkflowStep; label: string }> = [
  { id: "upload", label: "1. Upload CSV" },
  { id: "preview", label: "2. Diff Preview" },
  { id: "confirm", label: "3. Confirm & Apply" },
  { id: "result", label: "4. Results" },
];

export function Header({ currentStep }: HeaderProps) {
  const currentIdx = STEPS.findIndex((s) => s.id === currentStep);

  return (
    <header className="app-header">
      <div>
        <h1 className="app-title">Enrolment Sync</h1>
        <p className="app-subtitle">
          Upload SIS enrolment exports, inspect diff classifications, and apply safely to PostgreSQL.
        </p>
      </div>
      <nav aria-label="Import workflow steps" className="steps-bar">
        {STEPS.map((step, idx) => {
          const isCurrent = idx === currentIdx;
          const isDone = idx < currentIdx;
          const cls = isCurrent
            ? "step-pill step-pill-active"
            : isDone
              ? "step-pill step-pill-done"
              : "step-pill";
          return (
            <span key={step.id} className={cls}>
              {step.label}
            </span>
          );
        })}
      </nav>
    </header>
  );
}
