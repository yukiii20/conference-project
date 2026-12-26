export const DEFAULT_CONFERENCE_COLOR = '#2747A0'

function hexToRgb(hex: string): [number, number, number] | null {
  const match = /^#([0-9A-Fa-f]{6})$/.exec(hex)
  if (!match) return null
  const int = parseInt(match[1], 16)
  return [(int >> 16) & 255, (int >> 8) & 255, int & 255]
}

function clampChannel(v: number): number {
  return Math.max(0, Math.min(255, Math.round(v)))
}

function rgbToHex([r, g, b]: [number, number, number]): string {
  return `#${[r, g, b].map((v) => clampChannel(v).toString(16).padStart(2, '0')).join('')}`
}

/** Mix a hex color toward black by `amount` (0-1), e.g. for a darker overlay/band shade. */
export function darken(hex: string, amount: number): string {
  const rgb = hexToRgb(hex)
  if (!rgb) return hex
  const [r, g, b] = rgb
  return rgbToHex([r * (1 - amount), g * (1 - amount), b * (1 - amount)])
}

/** Mix a hex color toward white by `amount` (0-1), e.g. for a lighter tint. */
export function lighten(hex: string, amount: number): string {
  const rgb = hexToRgb(hex)
  if (!rgb) return hex
  const [r, g, b] = rgb
  return rgbToHex([r + (255 - r) * amount, g + (255 - g) * amount, b + (255 - b) * amount])
}

function channelLuminance(c: number): number {
  const v = c / 255
  return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)
}

function relativeLuminance([r, g, b]: [number, number, number]): number {
  return 0.2126 * channelLuminance(r) + 0.7152 * channelLuminance(g) + 0.0722 * channelLuminance(b)
}

function contrastRatio(hexA: string, hexB: string): number {
  const rgbA = hexToRgb(hexA)
  const rgbB = hexToRgb(hexB)
  if (!rgbA || !rgbB) return 1
  const lA = relativeLuminance(rgbA) + 0.05
  const lB = relativeLuminance(rgbB) + 0.05
  return lA > lB ? lA / lB : lB / lA
}

/** WCAG: white text only if it reaches 4.5:1 against the background, otherwise dark text. */
export function getAccessibleTextColor(backgroundHex: string): '#ffffff' | '#172033' {
  return contrastRatio(backgroundHex, '#ffffff') >= 4.5 ? '#ffffff' : '#172033'
}

export function isValidHexColor(value: string): boolean {
  return /^#[0-9A-Fa-f]{6}$/.test(value)
}

/** `#rrggbb` -> `rgba(r, g, b, alpha)`, e.g. for a translucent overlay over a banner image. */
export function hexToRgba(hex: string, alpha: number): string {
  const rgb = hexToRgb(hex)
  if (!rgb) return hex
  return `rgba(${rgb[0]}, ${rgb[1]}, ${rgb[2]}, ${alpha})`
}

/** Dark theme card surface (--color-surface in src/index.css, dark set). */
export const DARK_SURFACE = '#162236'

/** Mix `hex` toward `target` by `amount` (0-1). */
function mix(hex: string, target: string, amount: number): string {
  const a = hexToRgb(hex)
  const b = hexToRgb(target)
  if (!a || !b) return hex
  return rgbToHex([a[0] + (b[0] - a[0]) * amount, a[1] + (b[1] - a[1]) * amount, a[2] + (b[2] - a[2]) * amount])
}

/** `hex`, lightened just enough to read as text on the dark theme's surfaces (4.5:1 on DARK_SURFACE). */
export function readableOnDark(hex: string): string {
  if (!hexToRgb(hex)) return hex
  let text = hex.toLowerCase()
  for (let step = 1; step <= 10 && contrastRatio(text, DARK_SURFACE) < 4.5; step += 1) {
    text = lighten(hex, step * 0.1)
  }
  return text
}

/**
 * A conference colour used as text, following the theme: the colour itself on light pages, a lighter shade of it on
 * dark ones. CSS light-dark() picks by the element's color-scheme (set by the theme, and light inside
 * data-theme="light" islands); browsers without it ignore the value and use the surrounding text colour.
 */
export function themedInk(hex: string): string {
  return lightDark(hex, readableOnDark(hex))
}

/** CSS light-dark() of two colours (see themedInk). Only for text and tints, never for fills behind text. */
export function lightDark(light: string, dark: string): string {
  return `light-dark(${light}, ${dark})`
}

export type ConferenceBrand = {
  /** Validated #rrggbb colour (the conference's own, or the platform default). */
  color: string
  hover: string
  active: string
  /** Readable text colour on top of `color` (white or dark, by WCAG contrast). */
  onColor: '#ffffff' | '#172033'
  /** `color`, darkened just enough to read as link/outline text on a white surface (4.5:1). */
  text: string
  /** Very light tint of `color`, for hover/selected backgrounds. */
  tint: string
  /** `color`, lightened to read as text on the dark theme's surfaces. */
  textDark: string
  /** Deep tint of `color` for hover/selected backgrounds in the dark theme. */
  tintDark: string
  /** False when the conference has no (valid) colour and the platform default is used. */
  isCustom: boolean
}

/**
 * Turns a conference's stored primary_color into the colours a branded page uses.
 * Anything that is not a strict #rrggbb hex (null, empty, a CSS name, a url(...),
 * a 3-digit short form) falls back to the platform default, so an unexpected
 * value can never reach a style attribute.
 */
export function resolveConferenceBrand(primaryColor: string | null | undefined): ConferenceBrand {
  const trimmed = typeof primaryColor === 'string' ? primaryColor.trim() : ''
  const isCustom = isValidHexColor(trimmed)
  const color = (isCustom ? trimmed : DEFAULT_CONFERENCE_COLOR).toLowerCase()
  let text = color
  for (let step = 1; step <= 10 && contrastRatio(text, '#ffffff') < 4.5; step += 1) {
    text = darken(color, step * 0.1)
  }
  return {
    color,
    hover: darken(color, 0.12),
    active: darken(color, 0.24),
    onColor: getAccessibleTextColor(color),
    text,
    tint: lighten(color, 0.9),
    textDark: readableOnDark(color),
    tintDark: mix(DARK_SURFACE, color, 0.22),
    isCustom,
  }
}
