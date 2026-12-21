import { describe, expect, it } from 'vitest'
import { unprintableNote } from './shared'

describe('unprintableNote', () => {
  it('says nothing when every certificate could be issued', () => {
    expect(unprintableNote({ issued: 3, skipped: 1 })).toBe('')
    expect(unprintableNote({ issued: 3, skipped: 1, unprintable: [] })).toBe('')
  })

  it('names the people left out and the characters, and says how to fix it', () => {
    const note = unprintableNote({ issued: 2, skipped: 0, unprintable: [{ user_id: 'u1', name: 'আনন্দ সেন', characters: 'আ ন' }] })
    expect(note).toContain('Not issued')
    expect(note).toContain('আনন্দ সেন (আ ন)')
    expect(note).toContain('Latin, Greek, Cyrillic or Devanagari')
  })

  it('lists at most five names', () => {
    const many = Array.from({ length: 7 }, (_, i) => ({ user_id: `u${i}`, name: `Name ${i}`, characters: '李' }))
    const note = unprintableNote({ issued: 0, skipped: 0, unprintable: many })
    expect(note).toContain('Name 4')
    expect(note).not.toContain('Name 5')
    expect(note).toContain('and 2 more')
  })
})
