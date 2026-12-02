import { describe, expect, it } from 'vitest'
import { MAX_PASSWORD_BYTES, PASSWORD_TOO_LONG_MESSAGE, passwordSchema } from './validation'

// SEC-06: same limit and message as backend-php AuthValidation::password()
// (backend-php/tests/Unit/PasswordLengthPolicyTest.php).
describe('passwordSchema maximum length', () => {
  const messages = (p: string) => {
    const r = passwordSchema.safeParse(p)
    return r.success ? [] : r.error.issues.map((i) => i.message)
  }

  it('uses the message shared with the server', () => {
    expect(MAX_PASSWORD_BYTES).toBe(72)
    expect(PASSWORD_TOO_LONG_MESSAGE).toBe('Password must be at most 72 bytes long.')
  })

  it('accepts exactly 72 bytes', () => {
    expect(messages('Aa1!'.repeat(18))).toEqual([])
  })

  it('refuses 73 bytes', () => {
    expect(messages('Aa1!'.repeat(18) + 'x')).toEqual([PASSWORD_TOO_LONG_MESSAGE])
  })

  it('counts UTF-8 bytes, as bcrypt does', () => {
    expect(messages('Aa1!' + '€'.repeat(25))).toEqual([PASSWORD_TOO_LONG_MESSAGE])
  })
})
