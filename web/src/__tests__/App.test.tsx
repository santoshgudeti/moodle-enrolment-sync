import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import * as api from "../services/enrolmentApi";
import type { ApplyResponse, PreviewResponse } from "../types/import";

function makePreview(overrides: Partial<PreviewResponse> = {}): PreviewResponse {
  return {
    preview_token: "a".repeat(32),
    file_hash: "b".repeat(64),
    expires_at: "2026-12-14T12:00:00Z",
    applied: false,
    summary: {
      total_rows: 17,
      created: 13,
      updated: 0,
      unchanged: 0,
      skipped: 2,
      conflicts: 2,
    },
    pagination: {
      page: 1,
      per_page: 50,
      total_filtered: 17,
      total_pages: 2,
    },
    rows: [
      {
        line: 1,
        action: "create",
        reason: "ok",
        email: "user1@example.com",
        first_name: "Linh",
        last_name: "Nakamura",
        course_code: "PHY210",
        role: "student",
        status: "active",
      },
    ],
    ...overrides,
  };
}

describe("Enrolment Sync App", () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it("completes upload, preview, server filter, confirmation, and apply workflow", async () => {
    const initialPreview = makePreview();
    const filteredPreview = makePreview({
      pagination: { page: 1, per_page: 50, total_filtered: 2, total_pages: 1 },
      rows: [
        {
          line: 15,
          action: "conflict",
          reason: "role_conflict_in_file",
          email: "user15@example.com",
          first_name: "John",
          last_name: "Doe",
          course_code: "ENG120",
          role: "assistant",
          status: "suspended",
        },
      ],
    });
    const applyRes: ApplyResponse = {
      preview_token: initialPreview.preview_token,
      file_hash: initialPreview.file_hash,
      summary: initialPreview.summary,
      rejects_available: true,
      rejects_url: `/api/imports/${initialPreview.preview_token}/rejects.csv`,
    };

    const uploadSpy = vi.spyOn(api, "uploadAndPreview").mockResolvedValue(initialPreview);
    const fetchSpy = vi.spyOn(api, "fetchPreviewPage").mockResolvedValue(filteredPreview);
    const applySpy = vi.spyOn(api, "applyImport").mockResolvedValue(applyRes);

    render(<App />);

    const file = new File(["email\na@b.com\n"], "enrolments.csv", { type: "text/csv" });
    const input = screen.getByLabelText("Enrolment CSV file");
    fireEvent.change(input, { target: { files: [file] } });
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));

    await waitFor(() => expect(uploadSpy).toHaveBeenCalledTimes(1));
    // Full-import summary counts are rendered (17 total, 13 create)
    expect(screen.getByText("17")).toBeInTheDocument();
    expect(screen.getByText("13")).toBeInTheDocument();

    // Filter by conflict -> calls GET /api/imports/{token}/preview with page=1
    fireEvent.change(screen.getByLabelText("Action"), { target: { value: "conflict" } });
    await waitFor(() =>
      expect(fetchSpy).toHaveBeenCalledWith(initialPreview.preview_token, {
        action: "conflict",
        reason: "",
        search: "",
        page: 1,
        per_page: 50,
      }),
    );
    expect(screen.getByText("user15@example.com")).toBeInTheDocument();
    expect(screen.getAllByText("role_conflict_in_file").length).toBeGreaterThanOrEqual(2);

    // Click Apply Import -> opens confirmation without applying yet
    fireEvent.click(screen.getByRole("button", { name: "Apply Import" }));
    expect(screen.getByText("Confirm Enrolment Import")).toBeInTheDocument();
    expect(applySpy).not.toHaveBeenCalled();

    // Cancel returns to preview without calling apply
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(screen.queryByText("Confirm Enrolment Import")).not.toBeInTheDocument();
    expect(applySpy).not.toHaveBeenCalled();

    // Confirm & Apply submits exact file_hash
    fireEvent.click(screen.getByRole("button", { name: "Apply Import" }));
    fireEvent.click(screen.getByRole("button", { name: "Confirm & Apply Import" }));

    await waitFor(() =>
      expect(applySpy).toHaveBeenCalledWith(initialPreview.preview_token, initialPreview.file_hash),
    );
    expect(screen.getByText("Import Applied Successfully")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Download rejects.csv" })).toBeInTheDocument();
  });

  it("prevents duplicate apply submissions while request is in flight", async () => {
    const preview = makePreview();
    vi.spyOn(api, "uploadAndPreview").mockResolvedValue(preview);

    let resolveApply!: (val: ApplyResponse) => void;
    const applyPromise = new Promise<ApplyResponse>((resolve) => {
      resolveApply = resolve;
    });
    const applySpy = vi.spyOn(api, "applyImport").mockReturnValue(applyPromise);

    render(<App />);
    const file = new File(["email\na@b.com\n"], "enrolments.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText("Enrolment CSV file"), { target: { files: [file] } });
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));

    await waitFor(() => expect(screen.getByRole("button", { name: "Apply Import" })).toBeInTheDocument());
    fireEvent.click(screen.getByRole("button", { name: "Apply Import" }));

    const confirmBtn = screen.getByRole("button", { name: "Confirm & Apply Import" });
    fireEvent.click(confirmBtn);
    fireEvent.click(confirmBtn);

    expect(applySpy).toHaveBeenCalledTimes(1);

    resolveApply({
      preview_token: preview.preview_token,
      file_hash: preview.file_hash,
      summary: preview.summary,
      rejects_available: false,
      rejects_url: null,
    });
    await waitFor(() => expect(screen.getByText("Import Applied Successfully")).toBeInTheDocument());
  });

  it("handles 400 upload error and 410 expired token on filter", async () => {
    const uploadSpy = vi
      .spyOn(api, "uploadAndPreview")
      .mockRejectedValueOnce(new api.ApiRequestError("CSV is missing required header column(s): email", "invalid_csv", 400));

    render(<App />);
    const file = new File(["bad\n1\n"], "bad.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText("Enrolment CSV file"), { target: { files: [file] } });
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));

    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("HTTP 400"));
    expect(screen.getByRole("alert")).toHaveTextContent("CSV is missing required header column(s): email");

    // Now simulate valid preview followed by 410 expired token on filter
    uploadSpy.mockResolvedValueOnce(makePreview());
    vi.spyOn(api, "fetchPreviewPage").mockRejectedValueOnce(
      new api.ApiRequestError("Preview token has expired.", "preview_expired", 410),
    );

    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));
    await waitFor(() => expect(screen.getByLabelText("Action")).toBeInTheDocument());

    fireEvent.change(screen.getByLabelText("Action"), { target: { value: "skip" } });
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("HTTP 410"));
    expect(screen.getByRole("button", { name: "Upload New CSV" })).toBeInTheDocument();
  });

  it("validates empty file without calling upload API", () => {
    const uploadSpy = vi.spyOn(api, "uploadAndPreview");
    render(<App />);

    const emptyFile = new File([], "empty.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText("Enrolment CSV file"), { target: { files: [emptyFile] } });

    expect(screen.getByRole("alert")).toHaveTextContent("The selected CSV file is empty.");
    expect(screen.getByRole("button", { name: "Preview Import" })).toBeDisabled();
    expect(uploadSpy).not.toHaveBeenCalled();
  });

  it("supports search input and Next / Previous server pagination", async () => {
    const page1 = makePreview({
      pagination: { page: 1, per_page: 50, total_filtered: 75, total_pages: 2 },
    });
    const page2 = makePreview({
      pagination: { page: 2, per_page: 50, total_filtered: 75, total_pages: 2 },
    });
    const searchRes = makePreview({
      pagination: { page: 1, per_page: 50, total_filtered: 1, total_pages: 1 },
    });

    vi.spyOn(api, "uploadAndPreview").mockResolvedValueOnce(page1);
    const fetchSpy = vi
      .spyOn(api, "fetchPreviewPage")
      .mockResolvedValueOnce(page2)
      .mockResolvedValueOnce(page1)
      .mockResolvedValueOnce(searchRes);

    render(<App />);
    const file = new File(["email\na@b.com\n"], "enrolments.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText("Enrolment CSV file"), { target: { files: [file] } });
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));

    await waitFor(() => expect(screen.getByRole("button", { name: "Next" })).toBeEnabled());

    // Next -> page 2
    fireEvent.click(screen.getByRole("button", { name: "Next" }));
    await waitFor(() =>
      expect(fetchSpy).toHaveBeenNthCalledWith(1, page1.preview_token, {
        action: "",
        reason: "",
        search: "",
        page: 2,
        per_page: 50,
      }),
    );

    // Previous -> page 1
    await waitFor(() => expect(screen.getByRole("button", { name: "Previous" })).toBeEnabled());
    fireEvent.click(screen.getByRole("button", { name: "Previous" }));
    await waitFor(() =>
      expect(fetchSpy).toHaveBeenNthCalledWith(2, page1.preview_token, {
        action: "",
        reason: "",
        search: "",
        page: 1,
        per_page: 50,
      }),
    );

    // Search -> resets page to 1 with trimmed search term
    fireEvent.change(screen.getByLabelText("Search (email, name, course, line)"), {
      target: { value: "  CS101  " },
    });
    fireEvent.click(screen.getByRole("button", { name: "Search" }));
    await waitFor(() =>
      expect(fetchSpy).toHaveBeenNthCalledWith(3, page1.preview_token, {
        action: "",
        reason: "",
        search: "CS101",
        page: 1,
        per_page: 50,
      }),
    );
  });

  it("handles 409 conflict, 503 server error, network failure, and rejects download failure", async () => {
    const preview = makePreview();
    const uploadSpy = vi
      .spyOn(api, "uploadAndPreview")
      .mockRejectedValueOnce(new api.ApiRequestError("Unable to reach API.", "network_error", 0))
      .mockRejectedValueOnce(new api.ApiRequestError("A database error occurred.", "database_error", 503))
      .mockResolvedValueOnce(preview);

    const applySpy = vi
      .spyOn(api, "applyImport")
      .mockRejectedValueOnce(new api.ApiRequestError("Staged CSV file was modified after preview.", "file_tampered", 409))
      .mockResolvedValueOnce({
        preview_token: preview.preview_token,
        file_hash: preview.file_hash,
        summary: preview.summary,
        rejects_available: true,
        rejects_url: `/api/imports/${preview.preview_token}/rejects.csv`,
      });

    const downloadSpy = vi
      .spyOn(api, "downloadRejectsCsv")
      .mockRejectedValueOnce(new api.ApiRequestError("Preview token has expired.", "preview_expired", 410));

    render(<App />);
    const file = new File(["email\na@b.com\n"], "enrolments.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText("Enrolment CSV file"), { target: { files: [file] } });

    // Network error (statusCode 0)
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("Network"));

    // 503 database error
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("HTTP 503"));

    // Succeed upload -> attempt apply -> 409 conflict
    fireEvent.click(screen.getByRole("button", { name: "Preview Import" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Apply Import" })).toBeInTheDocument());
    fireEvent.click(screen.getByRole("button", { name: "Apply Import" }));
    fireEvent.click(screen.getByRole("button", { name: "Confirm & Apply Import" }));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("HTTP 409"));

    // Retry apply -> succeeds -> Download rejects.csv fails with 410
    fireEvent.click(screen.getByRole("button", { name: "Confirm & Apply Import" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Download rejects.csv" })).toBeInTheDocument());
    expect(applySpy).toHaveBeenCalledTimes(2);
    expect(uploadSpy).toHaveBeenCalledTimes(3);

    fireEvent.click(screen.getByRole("button", { name: "Download rejects.csv" }));
    await waitFor(() => expect(downloadSpy).toHaveBeenCalledWith(preview.preview_token));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("HTTP 410"));
  });
});
