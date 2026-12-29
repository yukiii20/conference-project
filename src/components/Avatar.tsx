import { useState } from 'react'
import { publicImageUrl } from '../lib/storage'
import { SafeImage } from './SafeImage'

export function getInitials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean)
  if (parts.length === 0) return '?'
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase()
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
}

/**
 * The 96 px copy the server writes beside an uploaded profile photo (backend-php/app/Storage/AvatarThumbnail.php):
 * avatars/<user>/<uuid>.<ext> -> avatars/<user>/<uuid>-96.<ext>. Null for any other picture (speaker photos, logos).
 */
export function avatarThumbnailPath(photoPath: string | null | undefined): string | null {
  const m = /^(avatars\/[0-9a-f-]{36}\/[0-9a-f-]{36})\.(jpg|png|webp)$/.exec(photoPath ?? '')
  return m ? `${m[1]}-96.${m[2]}` : null
}

/**
 * A small round profile picture with the person's initials as the fallback. Shows the thumbnail; a photo uploaded
 * before thumbnails existed (no -96 copy yet) falls back to the full photo, and a missing file to the initials.
 * Photo keys are new on every upload, so a replaced photo is a new URL and is never served stale from the cache.
 */
export function Avatar({
  photoPath,
  name,
  size = 'h-8 w-8',
}: {
  photoPath: string | null | undefined
  name: string
  size?: string
}) {
  const thumb = avatarThumbnailPath(photoPath)
  const [thumbFailed, setThumbFailed] = useState<string | null>(null)
  const url = publicImageUrl(thumb && thumbFailed !== thumb ? thumb : (photoPath ?? null))
  const initials = (
    <span
      aria-hidden="true"
      className={`${size} flex shrink-0 items-center justify-center rounded-full bg-surface-muted text-xs font-medium text-brand-ink`}
    >
      {getInitials(name)}
    </span>
  )
  // A photo that is missing from storage falls back to the initials, never a broken image.
  return (
    <SafeImage
      key={url ?? 'none'}
      src={url}
      alt=""
      className={`${size} shrink-0 rounded-full object-cover`}
      fallback={initials}
      onError={() => {
        if (thumb && thumbFailed !== thumb) setThumbFailed(thumb)
      }}
    />
  )
}
