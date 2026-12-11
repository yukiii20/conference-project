import { createContext, useContext } from 'react'

/**
 * Lets a dialog ask "Discard changes?" before it is dismissed (Escape, backdrop, ×) while a field inside it holds an
 * unsaved edit. Provided by DirtyGuardProvider (pages/convenor/DirtyGuard.tsx); outside it, dialogs close as before.
 * Returns true when the dialog may close now; false when the question is shown (then `proceed` closes it if the person
 * chooses "Discard changes").
 */
export type DismissGuard = (root: HTMLElement | null, proceed: () => void) => boolean

export const DismissGuardContext = createContext<DismissGuard | null>(null)

/** The dialog's own close action, wrapped by the guard when there is one. */
export function useGuardedDismiss(rootRef: { current: HTMLElement | null }, onClose: () => void): () => void {
  const guard = useContext(DismissGuardContext)
  return () => {
    if (!guard || guard(rootRef.current, onClose)) onClose()
  }
}
