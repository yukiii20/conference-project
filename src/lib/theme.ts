import { useSyncExternalStore } from 'react'

/**
 * Light / dark / system theme. The choice is a display preference only: it lives in this browser's localStorage
 * (never sent to the API) and is applied as `data-theme="light|dark"` on <html>, which switches the CSS tokens in
 * src/index.css. The inline script in index.html applies the same rules before the first paint (no light flash), so
 * keep THEME_STORAGE_KEY, the values and THEME_COLOR in step with it.
 */
export type ThemePreference = 'light' | 'dark' | 'system'
export type ResolvedTheme = 'light' | 'dark'

export const THEME_STORAGE_KEY = 'cms-theme'
export const THEME_PREFERENCES: readonly ThemePreference[] = ['light', 'dark', 'system']
/** Browser toolbar colour (Android Chrome, Samsung Internet, Safari) = the page background of each theme. */
export const THEME_COLOR: Record<ResolvedTheme, string> = { light: '#f7f5f0', dark: '#0f1828' }

const DARK_QUERY = '(prefers-color-scheme: dark)'

function isPreference(value: unknown): value is ThemePreference {
  return value === 'light' || value === 'dark' || value === 'system'
}

export function readStoredPreference(): ThemePreference {
  try {
    const stored = localStorage.getItem(THEME_STORAGE_KEY)
    return isPreference(stored) ? stored : 'system'
  } catch {
    return 'system' // storage blocked (privacy settings): follow the device
  }
}

function systemTheme(): ResolvedTheme {
  return typeof window !== 'undefined' && window.matchMedia?.(DARK_QUERY).matches ? 'dark' : 'light'
}

export function resolveTheme(preference: ThemePreference): ResolvedTheme {
  return preference === 'system' ? systemTheme() : preference
}

/** Puts a resolved theme on the document: data-theme, the color-scheme meta tag and the toolbar colour. */
export function applyTheme(theme: ResolvedTheme, doc: Document = document): void {
  const root = doc.documentElement
  if (root.getAttribute('data-theme') !== theme) root.setAttribute('data-theme', theme)
  doc.querySelector('meta[name="color-scheme"]')?.setAttribute('content', `only ${theme}`)
  doc.querySelector('meta[name="theme-color"]')?.setAttribute('content', THEME_COLOR[theme])
}

type Snapshot = { preference: ThemePreference; resolved: ResolvedTheme }

let snapshot: Snapshot | null = null
const listeners = new Set<() => void>()

function current(): Snapshot {
  if (!snapshot) {
    const preference = readStoredPreference()
    snapshot = { preference, resolved: resolveTheme(preference) }
  }
  return snapshot
}

function update(preference: ThemePreference) {
  const next = { preference, resolved: resolveTheme(preference) }
  if (snapshot && snapshot.preference === next.preference && snapshot.resolved === next.resolved) return
  snapshot = next
  applyTheme(next.resolved)
  listeners.forEach((l) => l())
}

/** Saves the choice and applies it at once (no reload). */
export function setThemePreference(preference: ThemePreference): void {
  try {
    if (preference === 'system') localStorage.removeItem(THEME_STORAGE_KEY)
    else localStorage.setItem(THEME_STORAGE_KEY, preference)
  } catch {
    // not persisted, but still applied for this page
  }
  update(preference)
}

let watching = false
/** Follows the device setting while "System" is chosen, and choices made in another tab. Started once. */
function watch() {
  if (watching || typeof window === 'undefined') return
  watching = true
  window.matchMedia?.(DARK_QUERY).addEventListener?.('change', () => {
    if (current().preference === 'system') update('system')
  })
  window.addEventListener('storage', (e) => {
    if (e.key === THEME_STORAGE_KEY || e.key === null) update(readStoredPreference())
  })
}

function subscribe(listener: () => void) {
  watch()
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

const serverSnapshot: Snapshot = { preference: 'system', resolved: 'light' }

export function useTheme(): Snapshot & { setPreference: (p: ThemePreference) => void } {
  const s = useSyncExternalStore(subscribe, current, () => serverSnapshot)
  return { ...s, setPreference: setThemePreference }
}

/** Called once at start-up: makes sure the document matches the stored choice (the inline script normally did it). */
export function initTheme(): void {
  applyTheme(current().resolved)
  watch()
}

/** Test hook: forget the cached snapshot. */
export function resetThemeForTests(): void {
  snapshot = null
}
