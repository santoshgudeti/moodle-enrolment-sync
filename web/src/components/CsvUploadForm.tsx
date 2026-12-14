import { useRef, useState, type ChangeEvent, type DragEvent, type FormEvent } from "react";

interface CsvUploadFormProps {
  isUploading: boolean;
  onUpload: (file: File) => void;
}

export function CsvUploadForm({ isUploading, onUpload }: CsvUploadFormProps) {
  const inputRef = useRef<HTMLInputElement | null>(null);
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [isDragging, setIsDragging] = useState(false);
  const [localError, setLocalError] = useState<string | null>(null);

  function selectFile(file: File | null): void {
    setLocalError(null);
    if (!file) {
      setSelectedFile(null);
      return;
    }
    if (file.size === 0) {
      setSelectedFile(null);
      setLocalError("The selected CSV file is empty.");
      return;
    }
    setSelectedFile(file);
  }

  function handleFileChange(event: ChangeEvent<HTMLInputElement>): void {
    const file = event.target.files?.[0] ?? null;
    selectFile(file);
  }

  function handleDrop(event: DragEvent<HTMLDivElement>): void {
    event.preventDefault();
    setIsDragging(false);
    const file = event.dataTransfer.files?.[0] ?? null;
    selectFile(file);
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>): void {
    event.preventDefault();
    if (!selectedFile) {
      setLocalError("Please choose a CSV file before generating a preview.");
      return;
    }
    onUpload(selectedFile);
  }

  return (
    <section className="card" aria-labelledby="upload-heading">
      <h2 id="upload-heading" style={{ marginTop: 0, fontSize: "1.1rem" }}>
        Upload Enrolments CSV
      </h2>
      <form onSubmit={handleSubmit}>
        <div
          className={`upload-zone ${isDragging ? "upload-zone-active" : ""}`}
          onDragOver={(e) => {
            e.preventDefault();
            setIsDragging(true);
          }}
          onDragLeave={() => setIsDragging(false)}
          onDrop={handleDrop}
        >
          <p style={{ margin: 0, fontWeight: 600 }}>
            {selectedFile
              ? `Selected: ${selectedFile.name} (${(selectedFile.size / 1024).toFixed(1)} KB)`
              : "Drag and drop a CSV file here, or select one from your computer"}
          </p>
          <p style={{ margin: "0.35rem 0 0", color: "var(--muted)", fontSize: "0.85rem" }}>
            Expected columns: email, first_name, last_name, course_code, role, starts_at, ends_at,
            status, source_updated_at
          </p>

          <input
            ref={inputRef}
            type="file"
            accept=".csv,text/csv"
            aria-label="Enrolment CSV file"
            onChange={handleFileChange}
            style={{ display: "none" }}
          />

          <div className="upload-actions">
            <button
              type="button"
              className="btn btn-secondary"
              disabled={isUploading}
              onClick={() => inputRef.current?.click()}
            >
              Choose CSV File
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={isUploading || !selectedFile}
            >
              {isUploading ? "Analyzing CSV..." : "Preview Import"}
            </button>
          </div>
        </div>

        {localError && (
          <p role="alert" style={{ color: "#991b1b", margin: "0.65rem 0 0", fontSize: "0.88rem" }}>
            {localError}
          </p>
        )}
      </form>
    </section>
  );
}
