import { useState } from 'react'
import { Link } from 'react-router-dom'
import { CircleHelp, FileText, Keyboard, Mail, Shield } from 'lucide-react'
import { SITE } from '../content/site'
import { DropdownMenu } from './ui/Menu'
import { Modal } from './ui/Modal'
import { Button } from './ui/Button'

const SHORTCUTS: Array<{ keys: string[]; label: string }> = [
  { keys: ['Ctrl', 'K'], label: 'Search pages and sections (⌘ K on Mac)' },
  { keys: ['/'], label: 'Search pages and sections' },
  { keys: ['['], label: 'Collapse or expand the sidebar' },
  { keys: ['Esc'], label: 'Close a dialog, menu or panel' },
  { keys: ['↑', '↓'], label: 'Move through menus and search results' },
]

/** Top-bar help: keyboard shortcuts, contact, legal pages. Every entry does something real. */
export function HelpMenu() {
  const [shortcutsOpen, setShortcutsOpen] = useState(false)
  return (
    <>
      <DropdownMenu
        label="Help"
        width="w-64"
        items={[
          { label: 'Keyboard shortcuts', icon: <Keyboard />, onSelect: () => setShortcutsOpen(true) },
          { label: 'Contact support', icon: <Mail />, href: SITE.contactGmailHref, hint: 'Email' },
          { type: 'separator' },
          { label: 'Privacy policy', icon: <Shield />, to: '/privacy' },
          { label: 'Terms of use', icon: <FileText />, to: '/terms' },
        ]}
        trigger={({ open, ...props }) => (
          <button
            {...props}
            aria-label="Help"
            className={`flex h-10 w-10 items-center justify-center rounded-lg text-text-muted transition-colors hover:bg-surface-muted hover:text-text ${
              open ? 'bg-surface-muted text-text' : ''
            }`}
          >
            <CircleHelp size={19} aria-hidden="true" />
          </button>
        )}
      />
      <Modal
        open={shortcutsOpen}
        onClose={() => setShortcutsOpen(false)}
        title="Keyboard shortcuts"
        description="Available anywhere in the signed-in workspace, except while typing in a field."
        footer={
          <Button variant="secondary" onClick={() => setShortcutsOpen(false)}>
            Close
          </Button>
        }
      >
        <dl className="mt-4 divide-y divide-border-soft">
          {SHORTCUTS.map((s) => (
            <div key={s.label} className="flex items-center justify-between gap-4 py-2.5 text-sm">
              <dt className="text-text">{s.label}</dt>
              <dd className="flex shrink-0 gap-1">
                {s.keys.map((k) => (
                  <kbd key={k} className="min-w-7 rounded border border-border bg-page-bg px-1.5 py-0.5 text-center font-sans text-xs text-text">
                    {k}
                  </kbd>
                ))}
              </dd>
            </div>
          ))}
        </dl>
      </Modal>
    </>
  )
}

/**
 * The same help destinations as plain links, for the phone navigation drawer: below 640 px the top bar has no room
 * for the Help button. (Keyboard shortcuts are left out there; a tablet or computer keeps the top-bar menu.)
 */
export function HelpLinks({ onNavigate }: { onNavigate?: () => void }) {
  const link = 'flex min-h-11 items-center gap-2.5 rounded-lg px-3 text-sm text-white/70 hover:bg-white/5 hover:text-white'
  return (
    <div role="group" aria-label="Help" className="space-y-0.5">
      <a href={SITE.contactGmailHref} className={link} target="_blank" rel="noopener noreferrer" onClick={onNavigate}>
        <Mail size={17} aria-hidden="true" /> Contact support
      </a>
      <Link to="/privacy" className={link} onClick={onNavigate}>
        <Shield size={17} aria-hidden="true" /> Privacy policy
      </Link>
      <Link to="/terms" className={link} onClick={onNavigate}>
        <FileText size={17} aria-hidden="true" /> Terms of use
      </Link>
    </div>
  )
}
