interface ErrorBannerProps {
  message: string;
  code?: string;
  statusCode?: number;
  onDismiss: () => void;
  onResetUpload?: () => void;
}

export function ErrorBanner({
  message,
  code,
  statusCode,
  onDismiss,
  onResetUpload,
}: ErrorBannerProps) {
  const showReset = statusCode === 410 || code === "preview_expired";

  return (
    <div role="alert" className="error-banner">
      <div className="error-meta">
        {statusCode !== undefined && statusCode > 0 && (
          <span className="error-badge">HTTP {statusCode}</span>
        )}
        {statusCode === 0 && <span className="error-badge">Network</span>}
        <span>{message}</span>
      </div>
      <div style={{ display: "flex", gap: "0.5rem" }}>
        {showReset && onResetUpload && (
          <button type="button" className="btn btn-primary" onClick={onResetUpload}>
            Upload New CSV
          </button>
        )}
        <button type="button" className="btn btn-secondary" onClick={onDismiss}>
          Dismiss
        </button>
      </div>
    </div>
  );
}
