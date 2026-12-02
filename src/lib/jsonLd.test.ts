import { describe, expect, it } from 'vitest'
import { serializeJsonLd } from './jsonLd'

describe('serializeJsonLd', () => {
  it('cannot close the surrounding script element', () => {
    const out = serializeJsonLd({ name: '</script><img src=x onerror=alert(1)>' })
    expect(out).not.toMatch(/[<>]/)
    expect(out.toLowerCase()).not.toContain('</script')
  })

  it('stays valid JSON with the same value', () => {
    const value = { name: 'A & B <Conf>   2027', n: 1 }
    expect(JSON.parse(serializeJsonLd(value))).toEqual(value)
  })
})
