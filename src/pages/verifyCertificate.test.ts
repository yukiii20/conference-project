import { describe, expect, it } from 'vitest'
import { verificationIdFrom } from './VerifyCertificatePage'

describe('verification ID input', () => {
  const id = 'Ab3_dE-9fGhIjKlMnOpQrStUvWxYz012'
  it('accepts a bare ID', () => expect(verificationIdFrom(`  ${id} `)).toBe(id))
  it('accepts a pasted verification link', () => {
    expect(verificationIdFrom(`https://cms.example.org/verify/${id}`)).toBe(id)
    expect(verificationIdFrom(`http://localhost:5173/verify/${id}/`)).toBe(id)
    expect(verificationIdFrom(`https://cms.example.org/verify/${id}?utm=x`)).toBe(id)
  })
  it('rejects anything that cannot be an ID (no request is made)', () => {
    expect(verificationIdFrom('')).toBe('')
    expect(verificationIdFrom('short')).toBe('')
    expect(verificationIdFrom("x' OR '1'='1")).toBe('')
    expect(verificationIdFrom('<script>alert(1)</script>')).toBe('')
    expect(verificationIdFrom('a'.repeat(65))).toBe('')
  })
})
