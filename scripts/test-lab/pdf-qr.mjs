// Decodes every QR code embedded as an image in a PDF (the certificate's "scan to verify" code), using the same
// ZXing reader as the scanner. No rasteriser needed: the image XObjects are inflated, PNG-unfiltered and decoded.
//   node scripts/test-lab/pdf-qr.mjs <file.pdf>      -> prints one decoded text per line
import { createRequire } from 'node:module'
import { readFileSync } from 'node:fs'
import { inflateSync } from 'node:zlib'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const requireServer = createRequire(path.join(root, 'server/package.json'))
const requireRoot = createRequire(path.join(root, 'package.json'))
const { PDFDocument, PDFName, PDFRawStream, PDFArray, PDFNumber } = requireServer('pdf-lib')
const zx = requireRoot('@zxing/library')

function unfilter(data, width, height, bpp) {
  const stride = width * bpp, out = Buffer.alloc(stride * height)
  for (let y = 0, i = 0; y < height; y++) {
    const f = data[i++], row = y * stride
    for (let x = 0; x < stride; x++, i++) {
      const a = x >= bpp ? out[row + x - bpp] : 0, b = y ? out[row - stride + x] : 0, c = x >= bpp && y ? out[row - stride + x - bpp] : 0
      let v = data[i]
      if (f === 1) v += a; else if (f === 2) v += b; else if (f === 3) v += (a + b) >> 1
      else if (f === 4) { const p = a + b - c, pa = Math.abs(p - a), pb = Math.abs(p - b), pc = Math.abs(p - c); v += pa <= pb && pa <= pc ? a : pb <= pc ? b : c }
      out[row + x] = v & 255
    }
  }
  return out
}

function decode(rgba, w, h) {
  const gray = new Uint8ClampedArray(w * h)
  for (let i = 0, j = 0; i < rgba.length; i += 4, j++) gray[j] = (306 * rgba[i] + 601 * rgba[i + 1] + 117 * rgba[i + 2] + 0x200) >> 10
  // A quiet zone helps the reader: pad 4 white modules' worth around the code.
  const pad = Math.max(8, Math.round(w / 8)), W = w + 2 * pad, H = h + 2 * pad, big = new Uint8ClampedArray(W * H).fill(255)
  for (let y = 0; y < h; y++) big.set(gray.subarray(y * w, y * w + w), (y + pad) * W + pad)
  // Pure-barcode mode as a second attempt: ZXing-JS's finder search misses some pixel-perfect codes that ZBar and
  // php-qrcode read (2026-12-21; same fallback as src/lib/qrDecode.ts).
  for (const hint of [zx.DecodeHintType.TRY_HARDER, zx.DecodeHintType.PURE_BARCODE]) {
    try { return new zx.QRCodeReader().decode(new zx.BinaryBitmap(new zx.HybridBinarizer(new zx.RGBLuminanceSource(big, W, H))), new Map([[hint, true]])).getText() } catch { /* next mode */ }
  }
  return null
}

export async function qrTextsInPdf(bytes) {
  const doc = await PDFDocument.load(bytes, { updateMetadata: false })
  const found = []
  for (const [, obj] of doc.context.enumerateIndirectObjects()) {
    if (!(obj instanceof PDFRawStream) || obj.dict.get(PDFName.of('Subtype'))?.toString() !== '/Image') continue
    const d = obj.dict, w = d.get(PDFName.of('Width')).asNumber(), h = d.get(PDFName.of('Height')).asNumber()
    const filter = d.get(PDFName.of('Filter'))?.toString()
    if (filter && filter !== '/FlateDecode') continue
    let data = filter ? inflateSync(Buffer.from(obj.contents)) : Buffer.from(obj.contents)
    const cs = d.get(PDFName.of('ColorSpace'))
    let colors = 1, palette = null
    if (cs instanceof PDFArray && cs.get(0).toString() === '/Indexed') {
      const lookup = doc.context.lookup(cs.get(3)); palette = lookup?.contents ? Buffer.from(lookup.contents) : Buffer.from(lookup.asBytes?.() ?? [])
    } else if (cs?.toString() === '/DeviceRGB') colors = 3
    const parms = d.get(PDFName.of('DecodeParms'))
    if (parms && parms.get?.(PDFName.of('Predictor')) instanceof PDFNumber && parms.get(PDFName.of('Predictor')).asNumber() >= 10) {
      const c = parms.get(PDFName.of('Colors'))?.asNumber() ?? colors
      data = unfilter(data, w, h, c)
    }
    const bpc = d.get(PDFName.of('BitsPerComponent'))?.asNumber() ?? 8
    if (bpc !== 8) continue
    const rgba = new Uint8ClampedArray(w * h * 4)
    for (let p = 0; p < w * h; p++) {
      let r, g, b
      if (palette) { const k = data[p] * 3; r = palette[k]; g = palette[k + 1]; b = palette[k + 2] }
      else if (colors === 3) { r = data[p * 3]; g = data[p * 3 + 1]; b = data[p * 3 + 2] }
      else { r = g = b = data[p] }
      rgba.set([r, g, b, 255], p * 4)
    }
    const text = decode(rgba, w, h)
    if (text) found.push(text)
  }
  return found
}

if (process.argv[1] && fileURLToPath(import.meta.url) === path.resolve(process.argv[1])) {
  for (const t of await qrTextsInPdf(readFileSync(process.argv[2]))) console.log(t)
}
