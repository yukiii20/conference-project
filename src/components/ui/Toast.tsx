import { createContext, useCallback, useContext, useMemo, useState } from 'react'
import type { ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { AlertCircleIcon, CheckIcon, InfoIcon, XIcon } from './icons'
import { toneBannerClasses } from '../../lib/status'

type ToastVariant = 'success' | 'error' | 'info'

interface Toast {
  id: number
  message: string
  variant: ToastVariant
}

interface ToastContextValue {
  showToast: (message: string, variant?: ToastVariant) => void
}

const ToastContext = createContext<ToastContextValue | null>(null)

// Same tones as StatusChip/Alert — a success toast must be the same green as a success alert.
const VARIANT_CLASSES: Record<ToastVariant, string> = {
  success: `border ${toneBannerClasses('success')}`,
  error: `border ${toneBannerClasses('danger')}`,
  info: `border ${toneBannerClasses('info')}`,
}

const VARIANT_ICON: Record<ToastVariant, typeof InfoIcon> = {
  success: CheckIcon,
  error: AlertCircleIcon,
  info: InfoIcon,
}

let toastIdCounter = 0

export function ToastProvider({ children }: { children: ReactNode }) {
  const [toasts, setToasts] = useState<Toast[]>([])

  const dismiss = useCallback((id: number) => {
    setToasts((prev) => prev.filter((t) => t.id !== id))
  }, [])

  const showToast = useCallback(
    (message: string, variant: ToastVariant = 'info') => {
      toastIdCounter += 1
      const id = toastIdCounter
      setToasts((prev) => [...prev, { id, message, variant }])
      window.setTimeout(() => dismiss(id), 5000)
    },
    [dismiss],
  )

  const value = useMemo(() => ({ showToast }), [showToast])

  return (
    <ToastContext.Provider value={value}>
      {children}
      {createPortal(
        <div // Above a phone bottom navigation bar when one is shown (--app-bottom-inset, index.css).
        className="pointer-events-none fixed inset-x-0 bottom-[var(--app-bottom-inset,0px)] z-[80] flex flex-col items-center gap-2 p-4 sm:items-end">
          {toasts.map((t) => {
            const Icon = VARIANT_ICON[t.variant]
            return (
              <div
                key={t.id}
                role="status"
                className={`pointer-events-auto flex w-full max-w-sm animate-slide-up items-start gap-2.5 rounded-xl px-4 py-3 text-sm shadow-pop ${VARIANT_CLASSES[t.variant]}`}
              >
                <Icon className="mt-0.5 h-4 w-4 flex-shrink-0" />
                <span className="flex-1">{t.message}</span>
                <button
                  type="button"
                  aria-label="Dismiss"
                  onClick={() => dismiss(t.id)}
                  className="-m-2 flex min-h-8 min-w-8 flex-shrink-0 items-center justify-center p-2 opacity-70 hover:opacity-100 pointer-coarse:min-h-11 pointer-coarse:min-w-11 pointer-coarse:-my-3"
                >
                  <XIcon className="h-4 w-4" />
                </button>
              </div>
            )
          })}
        </div>,
        document.body,
      )}
    </ToastContext.Provider>
  )
}

export function useToast(): ToastContextValue {
  const ctx = useContext(ToastContext)
  if (!ctx) throw new Error('useToast must be used within a ToastProvider')
  return ctx
}
