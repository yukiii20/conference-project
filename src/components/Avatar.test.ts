import { describe, expect, it } from 'vitest'
import { avatarThumbnailPath, getInitials } from './Avatar'

const u = '11111111-1111-4111-8111-111111111111'
const k = '22222222-2222-4222-8222-222222222222'

describe('avatarThumbnailPath (mirrors backend-php AvatarThumbnail::key)', () => {
  it('names the 96 px copy of an uploaded profile photo', () => {
    expect(avatarThumbnailPath(`avatars/${u}/${k}.jpg`)).toBe(`avatars/${u}/${k}-96.jpg`)
    expect(avatarThumbnailPath(`avatars/${u}/${k}.png`)).toBe(`avatars/${u}/${k}-96.png`)
  })
  it('gives other pictures no thumbnail', () => {
    expect(avatarThumbnailPath(`avatars/${u}/${k}-96.jpg`)).toBeNull()
    expect(avatarThumbnailPath('speakers/x/photo.jpg')).toBeNull()
    expect(avatarThumbnailPath(null)).toBeNull()
    expect(avatarThumbnailPath(undefined)).toBeNull()
  })
  it('falls back to initials', () => {
    expect(getInitials('Asha Kumari Rai')).toBe('AR')
    expect(getInitials('')).toBe('?')
  })
})
