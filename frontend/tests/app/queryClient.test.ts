import { onlineManager } from '@tanstack/vue-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createQueryClient } from '@/app/queryClient'
import { ApiError } from '@/services/http'

afterEach(() => onlineManager.setOnline(true))

describe('createQueryClient', () => {
  it('sends a request even while offline, so a list shows an error instead of waiting for ever', async () => {
    onlineManager.setOnline(false)
    const client = createQueryClient()
    const queryFn = vi.fn().mockRejectedValue(new Error('network'))
    await client.fetchQuery({ queryKey: ['a'], queryFn, retry: false }).catch(() => {})
    expect(queryFn).toHaveBeenCalledOnce()
    expect(client.getQueryState(['a'])?.fetchStatus).toBe('idle')
    expect(client.getQueryState(['a'])?.status).toBe('error')
  })

  it('does the same for a mutation', async () => {
    onlineManager.setOnline(false)
    const client = createQueryClient()
    const mutationFn = vi.fn().mockResolvedValue('done')
    const result = await client.getMutationCache().build(client, { mutationFn }).execute(undefined)
    expect(result).toBe('done')
  })

  it('does not retry what the server refused for the person, and retries server trouble twice', () => {
    const retry = createQueryClient().getDefaultOptions().queries?.retry as (count: number, error: unknown) => boolean
    const refused = new ApiError({ status: 403, code: 'forbidden', message: 'm', fields: {}, details: {}, retryAfter: null })
    const broken = new ApiError({ status: 500, code: 'server_error', message: 'm', fields: {}, details: {}, retryAfter: null })
    expect(retry(0, refused)).toBe(false)
    expect(retry(0, broken)).toBe(true)
    expect(retry(1, broken)).toBe(true)
    expect(retry(2, broken)).toBe(false)
  })

  it('does not read again on window focus', () => {
    expect(createQueryClient().getDefaultOptions().queries?.refetchOnWindowFocus).toBe(false)
  })
})
