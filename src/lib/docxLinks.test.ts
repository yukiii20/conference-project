import { describe, expect, it } from 'vitest'
import { neutraliseDocumentLinks } from './docxLinks'

function link(href: string | null) {
  const attrs = new Map<string, string>(href === null ? [] : [['href', href]])
  return {
    attrs,
    getAttribute: (n: string) => attrs.get(n) ?? null,
    setAttribute: (n: string, v: string) => void attrs.set(n, v),
    removeAttribute: (n: string) => void attrs.delete(n),
  }
}

describe('neutraliseDocumentLinks (CR-21)', () => {
  it('removes script and other unsafe targets, keeps web, mail and in-document links', () => {
    const links = [
      link('javascript:alert(1)'), link(' JavaScript:alert(1)'), link('data:text/html,<script>1</script>'), link('vbscript:x'),
      link('https://example.org/paper'), link('mailto:author@example.org'), link('#section-2'), link(null),
    ]
    neutraliseDocumentLinks({ querySelectorAll: () => links })
    expect(links.slice(0, 4).map((l) => l.attrs.has('href'))).toEqual([false, false, false, false])
    expect(links[4]!.attrs.get('href')).toBe('https://example.org/paper')
    expect(links[4]!.attrs.get('rel')).toBe('noopener noreferrer')
    expect(links[4]!.attrs.get('target')).toBe('_blank')
    expect(links[5]!.attrs.get('href')).toBe('mailto:author@example.org')
    expect(links[6]!.attrs.get('href')).toBe('#section-2')
    expect(links[6]!.attrs.has('target')).toBe(false)
  })
})
