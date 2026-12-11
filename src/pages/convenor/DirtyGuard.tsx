import { createContext, useCallback, useContext, useEffect, useRef, useState, type ReactNode } from 'react'
import { Link, useNavigate, type LinkProps } from 'react-router-dom'
import { ConfirmDialog } from '../../components/ui/Modal'
import { DismissGuardContext, type DismissGuard } from '../../components/ui/dismissGuard'
import { API_SAVED_EVENT, isSaving } from '../../lib/api'
import { DirtyTracker, type TrackableControl } from '../../lib/dirtyTracker'

type DirtyGuardValue = {
  /**
   * onFocusCapture / onPointerDownCapture / onKeyDownCapture on the page: remembers a field's
   * value before the person edits it (generic, works without touching each form).
   */
  beginEdit: (event: { target: EventTarget | null }) => void
  /** onChangeCapture / onInputCapture on the page: re-compares that field with its baseline. */
  markDirty: (event: { target: EventTarget | null }) => void
  /** Everything on the page is the new baseline (after a save, or after discarding). */
  clearDirty: () => void
  /**
   * Checked before leaving the current tab/page. Not dirty: returns true and the caller goes
   * ahead. Dirty: returns false (the caller must cancel its navigation) and asks "Discard
   * changes?" in the app's own dialog; if the person confirms, `proceed` is run to finish the
   * navigation the caller just cancelled.
   */
  confirmLeave: (proceed?: () => void) => boolean
}

const DirtyGuardContext = createContext<DirtyGuardValue | null>(null)

function asControl(target: EventTarget | null): TrackableControl | null {
  const el = target as Partial<TrackableControl> | null
  return el && typeof el.tagName === 'string' && typeof el.getAttribute === 'function' ? (el as TrackableControl) : null
}

/**
 * One tracker shared by the whole convenor/manager portal (not per tab), so it catches both
 * switching tabs within a page and jumping to a different sidebar page - whichever the user
 * was mid-edit on.
 *
 * "Dirty" means a field still on the page differs from its value before the person touched
 * it (see lib/dirtyTracker.ts) - never "some event fired". Editing a field and changing it
 * back, searching, filtering, or uploading a picture is not an unsaved change.
 *
 * Every baseline resets when a save request succeeds (API_SAVED_EVENT), so a page saved with
 * a plain button rather than a <form> submit (e.g. Key dates) doesn't ask to discard changes
 * that were already saved. A failed save keeps the changes marked.
 */
export function DirtyGuardProvider({ children }: { children: ReactNode }) {
  const trackerRef = useRef(new DirtyTracker())
  const [pending, setPending] = useState<{ proceed?: () => void; whileSaving: boolean; inDialog?: boolean } | null>(null)

  const beginEdit = useCallback((event: { target: EventTarget | null }) => {
    const el = asControl(event.target)
    if (el) trackerRef.current.begin(el)
  }, [])
  const markDirty = useCallback((event: { target: EventTarget | null }) => {
    const el = asControl(event.target)
    if (el) trackerRef.current.update(el)
  }, [])
  const clearDirty = useCallback(() => {
    trackerRef.current.reset()
  }, [])

  useEffect(() => {
    function onSaved() {
      clearDirty()
      // The person left while this save was still running: it has succeeded, so nothing is lost
      // and the question no longer applies.
      if (pending?.whileSaving) {
        setPending(null)
        pending.proceed?.()
      }
    }
    window.addEventListener(API_SAVED_EVENT, onSaved)
    return () => window.removeEventListener(API_SAVED_EVENT, onSaved)
  }, [clearDirty, pending])

  // Closing the tab, reloading or typing another address: the browser's own "Leave site?" question, only while
  // something on the page really differs from what was loaded (same rule as the in-app dialog).
  useEffect(() => {
    function onBeforeUnload(event: BeforeUnloadEvent) {
      if (!trackerRef.current.isDirty()) return
      event.preventDefault()
      event.returnValue = ''
    }
    window.addEventListener('beforeunload', onBeforeUnload)
    return () => window.removeEventListener('beforeunload', onBeforeUnload)
  }, [])

  const confirmLeave = useCallback((proceed?: () => void) => {
    if (!trackerRef.current.isDirty()) return true
    setPending({ proceed, whileSaving: isSaving() })
    return false
  }, [])

  // A dialog dismissed with Escape, a backdrop click or its × while a field inside it was edited: the same question.
  // (Its own Cancel button is a deliberate choice and closes without asking.)
  const confirmDismiss = useCallback<DismissGuard>((root, proceed) => {
    if (!trackerRef.current.isDirtyWithin(root)) return true
    setPending({ proceed, whileSaving: false, inDialog: true })
    return false
  }, [])

  return (
    <DirtyGuardContext.Provider value={{ beginEdit, markDirty, clearDirty, confirmLeave }}>
     <DismissGuardContext.Provider value={confirmDismiss}>
      {children}
      <ConfirmDialog
        open={pending !== null}
        title="Discard changes?"
        message={pending?.inDialog
          ? "You have changes in this dialog that haven't been saved. Close it and lose them?"
          : "You have changes on this page that haven't been saved. Leave and lose them?"}
        confirmLabel="Discard changes"
        cancelLabel="Keep editing"
        onConfirm={() => {
          // Leaving the page: nothing on it counts any more. Closing a dialog: only its own fields go (they leave the
          // page with it), so an unsaved edit on the page behind it is still protected.
          if (!pending?.inDialog) trackerRef.current.reset()
          const next = pending?.proceed
          setPending(null)
          next?.()
        }}
        onCancel={() => setPending(null)}
      />
     </DismissGuardContext.Provider>
    </DirtyGuardContext.Provider>
  )
}

export function useDirtyGuard(): DirtyGuardValue {
  const ctx = useContext(DirtyGuardContext)
  if (!ctx) throw new Error('useDirtyGuard() must be used inside <DirtyGuardProvider>.')
  return ctx
}

/** A router Link that asks "Discard changes?" first when the page has unsaved changes (account pages' "Back"). */
export function GuardedLink({ onClick, to, ...rest }: LinkProps) {
  const { confirmLeave } = useDirtyGuard()
  const navigate = useNavigate()
  return (
    <Link
      {...rest}
      to={to}
      onClick={(event) => {
        onClick?.(event)
        if (event.defaultPrevented) return
        if (!confirmLeave(() => navigate(to))) event.preventDefault()
      }}
    />
  )
}
