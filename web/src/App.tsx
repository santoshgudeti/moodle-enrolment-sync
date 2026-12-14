import { useCallback, useState } from "react";
import { ApplyConfirmationPanel } from "./components/ApplyConfirmationPanel";
import { CsvUploadForm } from "./components/CsvUploadForm";
import { ErrorBanner } from "./components/ErrorBanner";
import { Header, type WorkflowStep } from "./components/Header";
import { ImportResultPanel } from "./components/ImportResultPanel";
import { PreviewFilters } from "./components/PreviewFilters";
import { PreviewTable } from "./components/PreviewTable";
import { SummaryCards } from "./components/SummaryCards";
import {
  ApiRequestError,
  applyImport,
  downloadRejectsCsv,
  fetchPreviewPage,
  uploadAndPreview,
} from "./services/enrolmentApi";
import type {
  ApplyResponse,
  ImportAction,
  ImportReason,
  PreviewQueryParams,
  PreviewResponse,
} from "./types/import";

interface ErrorState {
  message: string;
  code?: string;
  statusCode?: number;
}

export function App() {
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [applyResult, setApplyResult] = useState<ApplyResponse | null>(null);
  const [showConfirm, setShowConfirm] = useState(false);

  const [actionFilter, setActionFilter] = useState<ImportAction | "">("");
  const [reasonFilter, setReasonFilter] = useState<ImportReason | "">("");
  const [searchInput, setSearchInput] = useState("");
  const [appliedSearch, setAppliedSearch] = useState("");
  const [perPage, setPerPage] = useState(50);

  const [isUploading, setIsUploading] = useState(false);
  const [isFiltering, setIsFiltering] = useState(false);
  const [isApplying, setIsApplying] = useState(false);
  const [isDownloadingRejects, setIsDownloadingRejects] = useState(false);
  const [error, setError] = useState<ErrorState | null>(null);

  const currentStep: WorkflowStep = applyResult
    ? "result"
    : showConfirm
      ? "confirm"
      : preview
        ? "preview"
        : "upload";

  const handleApiError = useCallback((err: unknown): void => {
    if (err instanceof ApiRequestError) {
      setError({
        message: err.message,
        code: err.code,
        statusCode: err.statusCode,
      });
      return;
    }
    setError({
      message: err instanceof Error ? err.message : "An unexpected error occurred.",
    });
  }, []);

  const resetWorkflow = useCallback((): void => {
    setPreview(null);
    setApplyResult(null);
    setShowConfirm(false);
    setActionFilter("");
    setReasonFilter("");
    setSearchInput("");
    setAppliedSearch("");
    setPerPage(50);
    setError(null);
  }, []);

  const handleUpload = useCallback(
    async (file: File): Promise<void> => {
      setError(null);
      setIsUploading(true);
      setApplyResult(null);
      setShowConfirm(false);
      setActionFilter("");
      setReasonFilter("");
      setSearchInput("");
      setAppliedSearch("");

      try {
        const data = await uploadAndPreview(file, { page: 1, per_page: perPage });
        setPreview(data);
      } catch (err: unknown) {
        handleApiError(err);
      } finally {
        setIsUploading(false);
      }
    },
    [handleApiError, perPage],
  );

  const loadFilteredPage = useCallback(
    async (overrides: Partial<PreviewQueryParams>): Promise<void> => {
      if (!preview) {
        return;
      }
      setError(null);
      setIsFiltering(true);

      const query: PreviewQueryParams = {
        action: overrides.action !== undefined ? overrides.action : actionFilter,
        reason: overrides.reason !== undefined ? overrides.reason : reasonFilter,
        search: overrides.search !== undefined ? overrides.search : appliedSearch,
        page: overrides.page !== undefined ? overrides.page : 1,
        per_page: overrides.per_page !== undefined ? overrides.per_page : perPage,
      };

      try {
        const data = await fetchPreviewPage(preview.preview_token, query);
        setPreview(data);
      } catch (err: unknown) {
        handleApiError(err);
      } finally {
        setIsFiltering(false);
      }
    },
    [actionFilter, appliedSearch, handleApiError, perPage, preview, reasonFilter],
  );

  const handleActionChange = useCallback(
    (nextAction: ImportAction | ""): void => {
      setActionFilter(nextAction);
      void loadFilteredPage({ action: nextAction, page: 1 });
    },
    [loadFilteredPage],
  );

  const handleReasonChange = useCallback(
    (nextReason: ImportReason | ""): void => {
      setReasonFilter(nextReason);
      void loadFilteredPage({ reason: nextReason, page: 1 });
    },
    [loadFilteredPage],
  );

  const handleSearchSubmit = useCallback((): void => {
    const trimmed = searchInput.trim();
    setAppliedSearch(trimmed);
    void loadFilteredPage({ search: trimmed, page: 1 });
  }, [loadFilteredPage, searchInput]);

  const handlePerPageChange = useCallback(
    (nextPerPage: number): void => {
      setPerPage(nextPerPage);
      void loadFilteredPage({ per_page: nextPerPage, page: 1 });
    },
    [loadFilteredPage],
  );

  const handleClearFilters = useCallback((): void => {
    setActionFilter("");
    setReasonFilter("");
    setSearchInput("");
    setAppliedSearch("");
    void loadFilteredPage({ action: "", reason: "", search: "", page: 1 });
  }, [loadFilteredPage]);

  const handlePageChange = useCallback(
    (nextPage: number): void => {
      void loadFilteredPage({ page: nextPage });
    },
    [loadFilteredPage],
  );

  const handleConfirmApply = useCallback(async (): Promise<void> => {
    if (!preview || isApplying) {
      return;
    }
    setError(null);
    setIsApplying(true);

    try {
      const result = await applyImport(preview.preview_token, preview.file_hash);
      setApplyResult(result);
      setShowConfirm(false);
      setPreview((prev) => (prev ? { ...prev, applied: true } : prev));
    } catch (err: unknown) {
      handleApiError(err);
    } finally {
      setIsApplying(false);
    }
  }, [handleApiError, isApplying, preview]);

  const handleDownloadRejects = useCallback(async (): Promise<void> => {
    if (!applyResult || isDownloadingRejects) {
      return;
    }
    setError(null);
    setIsDownloadingRejects(true);

    try {
      await downloadRejectsCsv(applyResult.preview_token);
    } catch (err: unknown) {
      handleApiError(err);
    } finally {
      setIsDownloadingRejects(false);
    }
  }, [applyResult, handleApiError, isDownloadingRejects]);

  return (
    <div className="app-shell">
      <Header currentStep={currentStep} />

      {error && (
        <ErrorBanner
          message={error.message}
          code={error.code}
          statusCode={error.statusCode}
          onDismiss={() => setError(null)}
          onResetUpload={resetWorkflow}
        />
      )}

      {!preview && <CsvUploadForm isUploading={isUploading} onUpload={handleUpload} />}

      {applyResult && (
        <ImportResultPanel
          result={applyResult}
          isDownloadingRejects={isDownloadingRejects}
          onDownloadRejects={handleDownloadRejects}
          onReset={resetWorkflow}
        />
      )}

      {preview && (
        <>
          <SummaryCards
            summary={preview.summary}
            activeAction={actionFilter}
            onSelectAction={handleActionChange}
          />

          {showConfirm && !applyResult && (
            <ApplyConfirmationPanel
              summary={preview.summary}
              fileHash={preview.file_hash}
              isApplying={isApplying}
              onConfirm={handleConfirmApply}
              onCancel={() => setShowConfirm(false)}
            />
          )}

          <section className="card" aria-labelledby="preview-table-heading">
            <div className="preview-actions-bar">
              <div>
                <h2 id="preview-table-heading" style={{ margin: 0, fontSize: "1.1rem" }}>
                  Diff Preview
                </h2>
                <span className="mono-hash">
                  Expires: {preview.expires_at} · File SHA-256: {preview.file_hash.slice(0, 16)}…
                </span>
              </div>
              <div style={{ display: "flex", gap: "0.6rem", flexWrap: "wrap" }}>
                {!applyResult && !showConfirm && (
                  <button
                    type="button"
                    className="btn btn-primary"
                    disabled={isApplying || preview.applied}
                    onClick={() => setShowConfirm(true)}
                  >
                    Apply Import
                  </button>
                )}
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={isApplying}
                  onClick={resetWorkflow}
                >
                  Upload Another CSV
                </button>
              </div>
            </div>

            <PreviewFilters
              action={actionFilter}
              reason={reasonFilter}
              searchInput={searchInput}
              perPage={perPage}
              isLoading={isFiltering}
              onActionChange={handleActionChange}
              onReasonChange={handleReasonChange}
              onSearchInputChange={setSearchInput}
              onSearchSubmit={handleSearchSubmit}
              onPerPageChange={handlePerPageChange}
              onClearFilters={handleClearFilters}
            />

            <PreviewTable
              rows={preview.rows}
              pagination={preview.pagination}
              isLoading={isFiltering}
              onPageChange={handlePageChange}
            />
          </section>
        </>
      )}
    </div>
  );
}
