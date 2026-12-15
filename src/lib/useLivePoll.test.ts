import { describe, expect, it } from 'vitest'
import { ApiError } from './api'
import { isPermanent, nextDelay } from './useLivePoll'

describe('live polling back-off', () => {
  it('uses the base interval while requests succeed', () => {
    expect(nextDelay(5_000, 0, 60_000)).toBe(5_000)
  })
  it('doubles per consecutive failure and is capped', () => {
    expect(nextDelay(5_000, 1, 60_000)).toBe(10_000)
    expect(nextDelay(5_000, 2, 60_000)).toBe(20_000)
    expect(nextDelay(5_000, 3, 60_000)).toBe(40_000)
    expect(nextDelay(5_000, 4, 60_000)).toBe(60_000)
    expect(nextDelay(5_000, 50, 60_000)).toBe(60_000)
  })
  it('never polls faster than the base interval', () => {
    expect(nextDelay(5_000, -1, 60_000)).toBe(5_000)
  })
  it('stops on errors a retry cannot fix, keeps going on network and server errors', () => {
    expect(isPermanent(new ApiError(401, 'x'))).toBe(true)
    expect(isPermanent(new ApiError(403, 'x'))).toBe(true)
    expect(isPermanent(new ApiError(404, 'x'))).toBe(true)
    expect(isPermanent(new ApiError(0, 'offline'))).toBe(false)
    expect(isPermanent(new ApiError(429, 'slow down'))).toBe(false)
    expect(isPermanent(new ApiError(503, 'busy'))).toBe(false)
  })
})
