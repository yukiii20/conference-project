import { describe, expect, it } from 'vitest'
import { DARK_SURFACE, DEFAULT_CONFERENCE_COLOR, getAccessibleTextColor, isValidHexColor, lighten, readableOnDark, resolveConferenceBrand, themedInk } from './color'

describe('isValidHexColor', () => {
  it('accepts only #rrggbb', () => {
    expect(isValidHexColor('#1a2B3c')).toBe(true)
    expect(isValidHexColor('#fff')).toBe(false)
    expect(isValidHexColor('1a2b3c')).toBe(false)
    expect(isValidHexColor('red')).toBe(false)
    expect(isValidHexColor('#1a2b3c; background:url(x)')).toBe(false)
  })
})

describe('resolveConferenceBrand', () => {
  it('uses a valid conference colour', () => {
    const brand = resolveConferenceBrand('#0B6E4F')
    expect(brand.isCustom).toBe(true)
    expect(brand.color).toBe('#0b6e4f')
    expect(brand.hover).not.toBe(brand.color)
    expect(brand.active).not.toBe(brand.hover)
  })

  it('falls back to the platform default for missing or invalid colours', () => {
    for (const value of [null, undefined, '', '   ', 'blue', '#12', 'url(javascript:alert(1))', '#zzzzzz']) {
      const brand = resolveConferenceBrand(value)
      expect(brand.isCustom).toBe(false)
      expect(brand.color).toBe(DEFAULT_CONFERENCE_COLOR.toLowerCase())
    }
  })

  it('trims whitespace around a valid colour', () => {
    expect(resolveConferenceBrand('  #123456 ').color).toBe('#123456')
  })

  it('picks readable button text: white on dark colours, dark on light colours', () => {
    expect(resolveConferenceBrand('#101c32').onColor).toBe('#ffffff')
    expect(resolveConferenceBrand('#ffe066').onColor).toBe('#172033')
    expect(resolveConferenceBrand('#ffffff').onColor).toBe('#172033')
    expect(getAccessibleTextColor('#000000')).toBe('#ffffff')
  })

  it('darkens light colours for link text so it stays readable on white', () => {
    const light = resolveConferenceBrand('#ffe066')
    expect(light.text).not.toBe(light.color)
    expect(getAccessibleTextColor(light.text)).toBe('#ffffff')
    const dark = resolveConferenceBrand('#101c32')
    expect(dark.text).toBe('#101c32')
  })
})

describe('dark theme conference colours', () => {
  const surface = DARK_SURFACE
  const ratio = (a: string, b: string) => {
    const l = (h: string) => {
      const n = parseInt(h.slice(1), 16)
      const c = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((v) => {
        const s = v / 255
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4
      })
      return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] + 0.05
    }
    return Math.max(l(a), l(b)) / Math.min(l(a), l(b))
  }

  it.each(['#2747a0', '#101c32', '#7a0019', '#0f766e', '#ffcc00'])('readableOnDark(%s) reads on the dark surface', (hex) => {
    expect(ratio(readableOnDark(hex), surface)).toBeGreaterThanOrEqual(4.5)
  })

  it('leaves an already light colour as it is', () => {
    expect(readableOnDark('#ffcc00')).toBe('#ffcc00')
  })

  it('themedInk keeps the light colour first and is plain CSS', () => {
    expect(themedInk('#2747a0')).toMatch(/^light-dark\(#2747a0, #[0-9a-f]{6}\)$/)
  })

  it('resolveConferenceBrand adds dark variants and keeps the light ones unchanged', () => {
    const b = resolveConferenceBrand('#2747A0')
    expect(b.text).toBe('#2747a0')
    expect(b.tint).toBe(lighten('#2747a0', 0.9))
    expect(ratio(b.textDark, surface)).toBeGreaterThanOrEqual(4.5)
    expect(ratio('#e6e9f0', b.tintDark)).toBeGreaterThanOrEqual(4.5)
  })
})
