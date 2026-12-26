import { readFileSync } from 'node:fs'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { applyTheme, readStoredPreference, resetThemeForTests, resolveTheme, setThemePreference, THEME_COLOR, THEME_STORAGE_KEY } from './theme'

// Minimal stand-ins for the browser objects theme.ts touches (the unit tests run in Node, without a DOM library).
class FakeElement {
  attrs = new Map<string, string>()
  getAttribute(n: string) {
    return this.attrs.get(n) ?? null
  }
  setAttribute(n: string, v: string) {
    this.attrs.set(n, v)
  }
}

function fakeDocument() {
  const root = new FakeElement()
  const scheme = new FakeElement()
  const toolbar = new FakeElement()
  scheme.setAttribute('content', 'only light')
  toolbar.setAttribute('content', THEME_COLOR.light)
  return {
    documentElement: root,
    querySelector: (sel: string) => (sel.includes('color-scheme') ? scheme : sel.includes('theme-color') ? toolbar : null),
    root,
    scheme,
    toolbar,
  }
}

let store: Map<string, string>
let osDark = false
let doc: ReturnType<typeof fakeDocument>

beforeEach(() => {
  store = new Map()
  osDark = false
  doc = fakeDocument()
  Object.assign(globalThis, {
    localStorage: {
      getItem: (k: string) => store.get(k) ?? null,
      setItem: (k: string, v: string) => void store.set(k, v),
      removeItem: (k: string) => void store.delete(k),
    },
    window: { matchMedia: () => ({ matches: osDark, addEventListener() {} }), addEventListener() {} },
    document: doc,
  })
  resetThemeForTests()
})

afterEach(() => {
  for (const k of ['localStorage', 'window', 'document']) delete (globalThis as Record<string, unknown>)[k]
})

describe('theme preference', () => {
  it('defaults to following the device', () => {
    expect(readStoredPreference()).toBe('system')
    expect(resolveTheme('system')).toBe('light')
    osDark = true
    expect(resolveTheme('system')).toBe('dark')
  })

  it('an explicit choice wins over the device setting', () => {
    osDark = true
    expect(resolveTheme('light')).toBe('light')
    osDark = false
    expect(resolveTheme('dark')).toBe('dark')
  })

  it('ignores unknown stored values', () => {
    store.set(THEME_STORAGE_KEY, 'sepia')
    expect(readStoredPreference()).toBe('system')
  })

  it('survives blocked storage', () => {
    Object.assign(globalThis, {
      localStorage: {
        getItem: () => {
          throw new Error('blocked')
        },
        setItem: () => {
          throw new Error('blocked')
        },
        removeItem: () => {
          throw new Error('blocked')
        },
      },
    })
    expect(readStoredPreference()).toBe('system')
    expect(() => setThemePreference('dark')).not.toThrow()
    expect(doc.root.getAttribute('data-theme')).toBe('dark')
  })

  it('saves the choice and applies it at once; "System default" removes the saved key', () => {
    setThemePreference('dark')
    expect(store.get(THEME_STORAGE_KEY)).toBe('dark')
    expect(doc.root.getAttribute('data-theme')).toBe('dark')
    expect(doc.scheme.getAttribute('content')).toBe('only dark')
    expect(doc.toolbar.getAttribute('content')).toBe(THEME_COLOR.dark)

    setThemePreference('light')
    expect(store.get(THEME_STORAGE_KEY)).toBe('light')
    expect(doc.root.getAttribute('data-theme')).toBe('light')
    expect(doc.scheme.getAttribute('content')).toBe('only light')

    osDark = true
    setThemePreference('system')
    expect(store.has(THEME_STORAGE_KEY)).toBe(false)
    expect(doc.root.getAttribute('data-theme')).toBe('dark')
  })

  it('applyTheme sets data-theme, color-scheme and the toolbar colour', () => {
    applyTheme('dark', doc as unknown as Document)
    expect(doc.root.getAttribute('data-theme')).toBe('dark')
    expect(doc.scheme.getAttribute('content')).toBe('only dark')
    expect(doc.toolbar.getAttribute('content')).toBe('#0f1828')
  })
})

describe('pre-paint script in index.html', () => {
  const html = readFileSync(new URL('../../index.html', import.meta.url), 'utf8')
  const script = /<script>\s*([\s\S]*?)<\/script>/.exec(html)?.[1] ?? ''

  function run(stored: string | null, dark: boolean) {
    const d = fakeDocument()
    const win = { matchMedia: () => ({ matches: dark }) }
    const ls = { getItem: () => stored }
    new Function('document', 'window', 'localStorage', script)(d, win, ls)
    return d
  }

  it('uses the same key, values and toolbar colours as lib/theme.ts', () => {
    expect(script).toContain(`'${THEME_STORAGE_KEY}'`)
    expect(script).toContain(THEME_COLOR.dark)
    expect(script).toContain(THEME_COLOR.light)
  })

  it.each([
    [null, false, 'light'],
    [null, true, 'dark'],
    ['light', true, 'light'],
    ['dark', false, 'dark'],
    ['bogus', true, 'dark'],
  ] as const)('stored %s, device dark %s -> %s', (stored, dark, expected) => {
    const d = run(stored, dark)
    expect(d.root.getAttribute('data-theme')).toBe(expected)
    expect(d.scheme.getAttribute('content')).toBe(`only ${expected}`)
    expect(d.toolbar.getAttribute('content')).toBe(THEME_COLOR[expected])
  })

  it('runs before the stylesheet and the app bundle', () => {
    expect(html.indexOf('<script>')).toBeLessThan(html.indexOf('fonts.googleapis.com/css2'))
    expect(html.indexOf('<script>')).toBeLessThan(html.indexOf('src="/src/main.tsx"'))
  })
})
