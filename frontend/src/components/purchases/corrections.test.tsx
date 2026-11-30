import { describe, it, expect } from 'vitest'
import { renderHook } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useInvalidateAfterCorrection } from './corrections'

describe('useInvalidateAfterCorrection', () => {
  it('invalidates purchase, stock, product and derived views, and drops availability checks', async () => {
    const qc = new QueryClient()
    const keys = [
      ['purchases', { includeDeleted: false }], ['purchase', 3], ['purchase-adjustments', 3], ['stock'], ['stock-low'],
      ['products'], ['dashboard'], ['charts-purchases', 'a', 'b'], ['suggested-movements'], ['clients'],
    ]
    for (const k of keys) qc.setQueryData(k, 1)
    qc.setQueryData(['purchase-availability', 3, 55, 6], 1)

    const { result } = renderHook(() => useInvalidateAfterCorrection(), {
      wrapper: ({ children }) => <QueryClientProvider client={qc}>{children}</QueryClientProvider>,
    })
    await result.current()

    expect(qc.getQueryState(['purchase-availability', 3, 55, 6])).toBeUndefined()
    for (const k of keys.slice(0, -1)) expect(qc.getQueryState(k)?.isInvalidated).toBe(true)
    expect(qc.getQueryState(['clients'])?.isInvalidated).toBe(false)
  })
})
