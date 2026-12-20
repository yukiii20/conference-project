import { describe, expect, it } from 'vitest'
import { forgetSavedTickets } from './authContext'

describe('forgetSavedTickets (CR-22)', () => {
  it('removes every saved ticket and nothing else', () => {
    const data = new Map([['cms:ticket:conf-a', '{}'], ['cms:ticket:conf-b', '{}'], ['cms:sidebar-collapsed', '1']])
    const storage = {
      get length() { return data.size },
      key: (i: number) => [...data.keys()][i] ?? null,
      removeItem: (k: string) => void data.delete(k),
    }
    forgetSavedTickets(storage)
    expect([...data.keys()]).toEqual(['cms:sidebar-collapsed'])
  })
})
