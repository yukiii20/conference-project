const LINE_SEPARATOR = String.fromCharCode(0x2028)
const PARAGRAPH_SEPARATOR = String.fromCharCode(0x2029)

/**
 * Serialises structured data for an inline <script type="application/ld+json">. JSON.stringify
 * alone would let a value containing "</script>" (e.g. a conference name) close the element and
 * inject markup, so <, >, & and the JS line separators are emitted as \u escapes. The result is
 * still valid JSON that parses back to the same value.
 */
export function serializeJsonLd(value: unknown): string {
  return JSON.stringify(value)
    .replaceAll('<', '\\u003c')
    .replaceAll('>', '\\u003e')
    .replaceAll('&', '\\u0026')
    .replaceAll(LINE_SEPARATOR, '\\u2028')
    .replaceAll(PARAGRAPH_SEPARATOR, '\\u2029')
}
