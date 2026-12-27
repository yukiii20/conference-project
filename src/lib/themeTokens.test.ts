import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

/**
 * Guards the dark theme in src/index.css: every colour token has a dark value, the light "island" repeats the light
 * values exactly, and the pairs the app actually puts together keep WCAG contrast in both themes.
 */
// Line endings normalised: a Windows checkout with core.autocrlf=true has CRLF, and the block markers below use \n.
const css = readFileSync(new URL('../index.css', import.meta.url), 'utf8').replace(/\r\n/g, '\n').replace(/\/\*[\s\S]*?\*\//g, '')

function block(startMarker: string): string {
  const start = css.indexOf(startMarker)
  if (start < 0) throw new Error(`missing ${startMarker}`)
  const open = css.indexOf('{', start)
  let depth = 0
  for (let i = open; i < css.length; i += 1) {
    if (css[i] === '{') depth += 1
    if (css[i] === '}' && --depth === 0) return css.slice(open + 1, i)
  }
  throw new Error(`unclosed ${startMarker}`)
}

function vars(body: string): Record<string, string> {
  const out: Record<string, string> = {}
  for (const m of body.matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)) out[m[1]] = m[2].trim().toLowerCase()
  return out
}

const theme = vars(block('@theme'))
const chartLight = vars(block(':root {\n  --chart-surface'))
const dark = vars(block(":root[data-theme='dark'] {"))
const island = vars(block(":root[data-theme='dark'] [data-theme='light'] {"))
const light = { ...theme, ...chartLight }

const colourTokens = Object.keys(theme).filter((k) => k.startsWith('--color-'))

function rgb(hex: string): [number, number, number] {
  const m = /^#([0-9a-f]{6})$/.exec(hex)
  if (!m) throw new Error(`not #rrggbb: ${hex}`)
  const n = parseInt(m[1], 16)
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255]
}
function lum(hex: string): number {
  const [r, g, b] = rgb(hex).map((c) => {
    const v = c / 255
    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
  })
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}
function contrast(a: string, b: string): number {
  const [x, y] = [lum(a) + 0.05, lum(b) + 0.05]
  return Math.max(x, y) / Math.min(x, y)
}

describe('dark theme tokens', () => {
  it('gives every colour token a dark value', () => {
    const missing = colourTokens.filter((k) => !(k in dark))
    expect(missing).toEqual([])
  })

  it('gives every chart variable a dark value', () => {
    expect(Object.keys(chartLight).filter((k) => !(k in dark))).toEqual([])
  })

  it('repeats the light values exactly in the light island', () => {
    const diff = colourTokens.filter((k) => island[k] !== theme[k]).map((k) => `${k}: island ${island[k]} / light ${theme[k]}`)
    expect(diff).toEqual([])
  })

  it('never uses pure black as a dark surface', () => {
    for (const k of ['--color-page-bg', '--color-background', '--color-surface', '--color-surface-muted', '--color-footer']) {
      expect(dark[k]).not.toBe('#000000')
      expect(lum(dark[k])).toBeGreaterThan(0.004)
    }
  })

  // [text, background, minimum] — 4.5:1 for text, 3:1 for form outlines and large/non-text marks.
  const PAIRS: [string, string, number][] = [
    ['--color-text', '--color-page-bg', 4.5],
    ['--color-text', '--color-surface', 4.5],
    ['--color-text', '--color-surface-muted', 4.5],
    ['--color-ink', '--color-background', 4.5],
    ['--color-text-muted', '--color-page-bg', 4.5],
    ['--color-text-muted', '--color-surface', 4.5],
    ['--color-text-muted', '--color-surface-muted', 4.5],
    ['--color-brand-ink', '--color-surface', 4.5],
    ['--color-brand-ink', '--color-page-bg', 4.5],
    ['--color-button-ink', '--color-surface', 4.5],
    ['--color-button-ink', '--color-indigo-soft', 4.5],
    ['--color-danger-ink', '--color-surface', 4.5],
    ['--color-success-ink', '--color-surface', 4.5],
    ['--color-indigo-ink', '--color-surface', 4.5],
    ['--color-gold-ink', '--color-surface', 4.5],
    ['--color-gold-ink-on-soft', '--color-gold-soft', 4.5],
    ['--color-on-brand', '--color-brand', 4.5],
    ['--color-on-brand', '--color-brand-hover', 4.5],
    ['--color-border-strong', '--color-surface', 3],
    ['--color-focus', '--color-surface', 3],
    ['--color-focus', '--color-page-bg', 3],
    ['--color-tone-neutral-fg', '--color-tone-neutral-bg', 4.5],
    ['--color-tone-info-fg', '--color-tone-info-bg', 4.5],
    ['--color-tone-warning-fg', '--color-tone-warning-bg', 4.5],
    ['--color-tone-success-fg', '--color-tone-success-bg', 4.5],
    ['--color-tone-danger-fg', '--color-tone-danger-bg', 4.5],
    ['--color-tone-neutral-banner-fg', '--color-tone-neutral-banner', 4.5],
    ['--color-tone-info-banner-fg', '--color-tone-info-banner', 4.5],
    ['--color-tone-warning-banner-fg', '--color-tone-warning-banner', 4.5],
    ['--color-tone-success-banner-fg', '--color-tone-success-banner', 4.5],
    ['--color-tone-danger-banner-fg', '--color-tone-danger-banner', 4.5],
    ['--chart-ink-primary', '--chart-surface', 4.5],
    ['--chart-ink-secondary', '--chart-surface', 4.5],
    ['--chart-ink-muted', '--chart-surface', 4.5],
    ['--chart-seq-500', '--chart-surface', 3],
    ['--chart-cat-1', '--chart-surface', 3],
  ]

  it.each(PAIRS)('dark: %s on %s', (fg, bg, min) => {
    expect(contrast(dark[fg], dark[bg])).toBeGreaterThanOrEqual(min)
  })

  // White text on the fills that carry it (primary/danger buttons, success chips) must still read in dark mode.
  it.each(['--color-button', '--color-button-hover', '--color-danger', '--color-success', '--color-indigo', '--color-gold-deep'])(
    'dark: white text on %s',
    (bg) => {
      expect(contrast('#ffffff', dark[bg])).toBeGreaterThanOrEqual(4.5)
    },
  )

  it.each(PAIRS.filter(([fg]) => !fg.startsWith('--chart-cat') && !fg.startsWith('--color-focus')))('light (unchanged design): %s on %s', (fg, bg, min) => {
    // The light palette predates dark mode and is kept as it is. Known light-only shortfalls, not tightened here:
    // indigo text (decorative headings) and the border-strong field outline (2.4:1; fields also have a label and fill).
    const known = new Set(['--color-indigo-ink', '--color-border-strong'])
    if (known.has(fg)) return
    expect(contrast(light[fg], light[bg])).toBeGreaterThanOrEqual(min)
  })
})
