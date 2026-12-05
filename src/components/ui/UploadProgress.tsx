import type { UploadProgress as Progress } from '../../lib/api'

function size(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

/**
 * Progress of a file that is being sent. Shows real numbers when the browser reports the size (it does for every
 * normal upload); otherwise an indeterminate bar. The last step, after every byte arrived, is the server checking and
 * storing the file: that is shown as such rather than as a frozen 100%.
 */
export function UploadProgress({ fileName, progress }: { fileName: string; progress: Progress | null }) {
  const known = progress !== null && progress.total > 0
  const percent = known ? Math.min(100, Math.round((progress.loaded / progress.total) * 100)) : null
  const checking = percent === 100
  const label = checking ? 'Checking the file…' : known ? `${percent}% · ${size(progress.loaded)} of ${size(progress.total)}` : 'Uploading…'
  return (
    <div className="mt-2 max-w-sm" aria-live="polite">
      <div className="flex items-baseline justify-between gap-3 text-xs text-text-muted">
        <span className="min-w-0 truncate" title={fileName}>{fileName}</span>
        <span className="shrink-0 tabular-nums">{label}</span>
      </div>
      <div
        role="progressbar"
        aria-label={`Uploading ${fileName}`}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={percent !== null && !checking ? percent : undefined}
        className="mt-1 h-1.5 overflow-hidden rounded-full bg-surface-muted"
      >
        {percent !== null && !checking ? (
          <div className="h-full rounded-full bg-button transition-[width] duration-200" style={{ width: `${percent}%` }} />
        ) : (
          <div className="h-full w-1/3 animate-pulse rounded-full bg-button/70" />
        )}
      </div>
    </div>
  )
}
