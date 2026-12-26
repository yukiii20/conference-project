import { useEffect, useId, useRef, useState } from 'react'
import { FileText, Upload, X } from 'lucide-react'
import { Button } from './Button'

export function formatFileSize(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

/**
 * A clearly visible file chooser for forms that send the file when the form is submitted (payment receipt, audience
 * materials). Replaces the browser's own control ("Choose File · No file chosen", which some browsers render as bare
 * text): a real button, the accepted types and size limit, the chosen file's name and size, a picture preview for
 * images, and Remove / Choose another file. The native input stays in the page (visually hidden, labelled, reachable
 * through the label and the button) so validation, tests and assistive technology keep working.
 *
 * It only picks a file: checking type and size and uploading stay with the form, as do the server's own checks.
 */
export function FilePicker({
  id: idProp,
  label,
  hint,
  accept,
  file,
  onChange,
  disabled = false,
  error,
  buttonText = 'Choose file',
  inputRef: externalRef,
}: {
  id?: string
  /** Visible label, e.g. "Receipt". */
  label: string
  /** Accepted types and size limit in words, e.g. "JPG, PNG or PDF, up to 5 MB." */
  hint: string
  accept: string
  file: File | null
  onChange: (file: File | null) => void
  disabled?: boolean
  error?: string | null
  buttonText?: string
  /** Lets a form clear the native input after a successful upload. */
  inputRef?: React.RefObject<HTMLInputElement | null>
}) {
  const autoId = useId()
  const id = idProp ?? `file-${autoId}`
  const hintId = `${id}-hint`
  const errorId = `${id}-error`
  const ownRef = useRef<HTMLInputElement | null>(null)
  const ref = externalRef ?? ownRef
  const [preview, setPreview] = useState<string | null>(null)

  useEffect(() => {
    if (!file || !file.type.startsWith('image/') || typeof URL.createObjectURL !== 'function') {
      setPreview(null)
      return
    }
    const url = URL.createObjectURL(file)
    setPreview(url)
    return () => URL.revokeObjectURL(url)
  }, [file])

  // The form may drop the file (after a successful upload): keep the native input in step so the same file can be
  // picked again.
  useEffect(() => {
    if (!file && ref.current) ref.current.value = ''
  }, [file, ref])

  return (
    <div data-file-picker>
      <label htmlFor={id} className="block text-sm font-medium text-text">
        {label}
      </label>
      <p id={hintId} className="mt-0.5 text-xs text-text-muted">
        {hint}
      </p>
      <input
        ref={ref}
        id={id}
        type="file"
        accept={accept}
        disabled={disabled}
        aria-describedby={error ? `${hintId} ${errorId}` : hintId}
        aria-invalid={error ? true : undefined}
        onChange={(e) => onChange(e.target.files?.[0] ?? null)}
        className="sr-only"
        tabIndex={-1}
        data-no-dirty
      />
      {file ? (
        <div className="mt-2 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-2.5">
          {preview ? (
            <img src={preview} alt="" className="h-12 w-12 shrink-0 rounded-md border border-border-soft bg-white object-cover" />
          ) : (
            <span aria-hidden="true" className="flex h-12 w-12 shrink-0 items-center justify-center rounded-md bg-surface-muted text-text-muted">
              <FileText size={22} />
            </span>
          )}
          <div className="min-w-0 flex-1">
            <p className="truncate text-sm font-medium text-text" title={file.name} data-testid="file-picker-name">
              {file.name}
            </p>
            <p className="text-xs text-text-muted">{formatFileSize(file.size)}</p>
          </div>
          <div className="flex w-full gap-2 sm:w-auto">
            <Button type="button" variant="secondary" size="sm" className="flex-1 sm:flex-none" disabled={disabled} onClick={() => ref.current?.click()}>
              Choose another
            </Button>
            <Button
              type="button"
              variant="ghost"
              size="sm"
              disabled={disabled}
              onClick={() => onChange(null)}
              aria-label={`Remove ${file.name}`}
              iconLeft={<X size={16} aria-hidden="true" />}
            >
              Remove
            </Button>
          </div>
        </div>
      ) : (
        <Button
          type="button"
          variant="secondary"
          className="mt-2 w-full sm:w-auto"
          disabled={disabled}
          onClick={() => ref.current?.click()}
          aria-describedby={hintId}
          iconLeft={<Upload size={16} aria-hidden="true" />}
        >
          {buttonText}
        </Button>
      )}
      {error ? (
        <p id={errorId} className="mt-1 text-sm text-danger-ink" role="alert">
          {error}
        </p>
      ) : null}
    </div>
  )
}
