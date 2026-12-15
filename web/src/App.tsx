import React, { useState } from 'react';

interface SyncSummary {
  dry_run?: boolean;
  total_rows?: number;
  create?: number;
  update?: number;
  unchanged?: number;
  skip?: number;
  conflict?: number;
}

interface RejectItem {
  row_number?: number;
  reason?: string;
  raw_data?: unknown;
}

interface SyncResponse {
  summary?: SyncSummary;
  rejects?: RejectItem[];
  error?: string;
}

export default function App() {
  const [file, setFile] = useState<File | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<SyncResponse | null>(null);

  async function handleRun(action: 'preview' | 'import') {
    if (!file) {
      setError('Please select a CSV file first.');
      return;
    }

    setLoading(true);
    setError(null);

    try {
      const formData = new FormData();
      formData.append('csv_file', file);

      const response = await fetch(`/api/sync.php?action=${action}`, {
        method: 'POST',
        body: formData,
      });

      const data: SyncResponse = await response.json();
      if (!response.ok || data.error) {
        setError(data.error || `Request failed with status ${response.status}`);
      } else {
        setResult(data);
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Unexpected network error.');
    } finally {
      setLoading(false);
    }
  }

  function handleDownloadRejects() {
    const rejects = result?.rejects ?? [];
    const header = 'row_number,reason,raw_data\n';
    const rows = rejects.map((item) => {
      const rowNum = String(item.row_number ?? '');
      const reason = `"${String(item.reason ?? '').replace(/"/g, '""')}"`;
      const rawText =
        typeof item.raw_data === 'string'
          ? item.raw_data
          : JSON.stringify(item.raw_data ?? '');
      const rawEscaped = `"${rawText.replace(/"/g, '""')}"`;
      return `${rowNum},${reason},${rawEscaped}`;
    });

    const blob = new Blob([header + rows.join('\n')], {
      type: 'text/csv;charset=utf-8;',
    });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'rejects.csv';
    link.click();
    URL.revokeObjectURL(url);
  }

  const summary = result?.summary;
  const rejects = result?.rejects ?? [];

  return (
    <main style={{ maxWidth: 820, margin: '2rem auto', fontFamily: 'sans-serif', padding: '0 1rem' }}>
      <h1>Moodle Enrolment Sync</h1>
      <p>Upload an enrolment CSV to preview changes (dry-run) or apply to PostgreSQL.</p>

      <div style={{ display: 'flex', gap: '0.75rem', alignItems: 'center', flexWrap: 'wrap' }}>
        <input
          type="file"
          accept=".csv,text/csv"
          onChange={(e) => setFile(e.target.files?.[0] ?? null)}
        />
        <button type="button" disabled={loading} onClick={() => handleRun('preview')}>
          {loading ? 'Processing...' : 'Dry-Run Preview'}
        </button>
        <button type="button" disabled={loading} onClick={() => handleRun('import')}>
          {loading ? 'Processing...' : 'Apply Import'}
        </button>
      </div>

      {error && (
        <p style={{ color: '#b91c1c', marginTop: '1rem' }}>
          <strong>Error:</strong> {error}
        </p>
      )}

      {summary && (
        <section style={{ marginTop: '1.5rem' }}>
          <h2>Summary ({summary.dry_run ? 'Dry-Run' : 'Applied'})</h2>
          <ul>
            <li>Total Rows: {summary.total_rows ?? 0}</li>
            <li>Create: {summary.create ?? 0}</li>
            <li>Update: {summary.update ?? 0}</li>
            <li>Unchanged: {summary.unchanged ?? 0}</li>
            <li>Skip: {summary.skip ?? 0}</li>
            <li>Conflict: {summary.conflict ?? 0}</li>
          </ul>
        </section>
      )}

      {rejects.length > 0 && (
        <section style={{ marginTop: '1.5rem' }}>
          <h3>Rejects ({rejects.length})</h3>
          <button type="button" onClick={handleDownloadRejects}>
            Download rejects.csv
          </button>
          <pre style={{ background: '#f4f4f5', padding: '1rem', overflowX: 'auto', marginTop: '0.75rem' }}>
            {JSON.stringify(rejects, null, 2)}
          </pre>
        </section>
      )}
    </main>
  );
}
