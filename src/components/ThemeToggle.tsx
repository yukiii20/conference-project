import { Monitor, Moon, Sun } from 'lucide-react'
import { DropdownMenu, type MenuItem } from './ui/Menu'
import { useTheme, type ThemePreference } from '../lib/theme'

const LABELS: Record<ThemePreference, string> = { light: 'Light', dark: 'Dark', system: 'System default' }

/** The half-filled circle (◐): one glyph for "appearance", whichever theme is on. */
function HalfCircleIcon({ size = 18 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <circle cx="12" cy="12" r="8.25" fill="none" stroke="currentColor" strokeWidth="1.75" />
      <path d="M12 3.75a8.25 8.25 0 0 0 0 16.5z" fill="currentColor" />
    </svg>
  )
}

/**
 * Small ◐ button that opens Light / Dark / System default. The choice applies at once and is remembered in this
 * browser (src/lib/theme.ts). `onDark` is for placement on a navy band (portal sidebar, conference hero).
 */
export function ThemeToggle({ onDark = false, className = '' }: { onDark?: boolean; className?: string }) {
  const { preference, resolved, setPreference } = useTheme()
  const items: MenuItem[] = [
    { type: 'label', label: 'Appearance' },
    ...(['light', 'dark', 'system'] as const).map((p) => ({
      label: LABELS[p],
      icon: p === 'light' ? <Sun /> : p === 'dark' ? <Moon /> : <Monitor />,
      hint: p === 'system' ? (resolved === 'dark' ? 'Dark now' : 'Light now') : undefined,
      checked: preference === p,
      onSelect: () => setPreference(p),
    })),
  ]
  const name = `Theme: ${LABELS[preference]}${preference === 'system' ? ` (${resolved})` : ''}`
  return (
    <DropdownMenu
      label="Theme"
      width="w-52"
      items={items}
      trigger={({ open, ...props }) => (
        <button
          {...props}
          aria-label={name}
          title={name}
          data-theme-toggle
          className={`inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg transition-colors ${
            onDark
              ? `text-white/75 hover:bg-white/10 hover:text-white ${open ? 'bg-white/10 text-white' : ''}`
              : `text-text-muted hover:bg-surface-muted hover:text-text ${open ? 'bg-surface-muted text-text' : ''}`
          } ${className}`}
        >
          <HalfCircleIcon />
        </button>
      )}
    />
  )
}
