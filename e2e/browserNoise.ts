/**
 * Console messages a browser engine prints about valid markup it does not support. They are not application errors,
 * so the "no console errors" checks ignore them — and only them.
 *
 * - WebKit (Safari) does not know the viewport key `interactive-widget=resizes-content` (index.html), which Android
 *   Chrome uses to shrink the layout above the on-screen keyboard. Safari ignores it and logs this line as an error.
 */
const BROWSER_NOISE = [/^Viewport argument key "interactive-widget" not recognized and ignored\.$/]

export function isBrowserNoise(text: string): boolean {
  return BROWSER_NOISE.some((re) => re.test(text))
}
