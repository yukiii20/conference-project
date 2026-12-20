import { safeHref } from './markdown'

/** The element methods this needs (an HTMLElement, or a stand-in in unit tests). */
type LinkLike = { getAttribute(name: string): string | null; setAttribute(name: string, value: string): void; removeAttribute(name: string): void }

/**
 * docx-preview copies every hyperlink target of an uploaded Word document into `href` as it is, outside React, so a
 * `javascript:` link in an author's file ran in the viewer's session (a convenor or reviewer) when clicked. Only
 * http(s), mailto and in-document (#) links are kept; external ones open in a new tab without an opener
 * (code review audit, CR-21).
 */
export function neutraliseDocumentLinks(root: { querySelectorAll(selector: 'a'): ArrayLike<LinkLike> }): void {
  for (const a of Array.from(root.querySelectorAll('a'))) {
    const raw = a.getAttribute('href') ?? ''
    if (raw.startsWith('#')) continue
    const href = safeHref(raw)
    if (href === null) {
      a.removeAttribute('href')
      continue
    }
    a.setAttribute('href', href)
    a.setAttribute('target', '_blank')
    a.setAttribute('rel', 'noopener noreferrer')
  }
}
