import type { DataScope, MyPermissions, User, Workspace } from '@/types/auth'

export const user = (overrides: Partial<User> = {}): User => ({ id: 'u1', email: 'an@example.com', full_name: 'An', avatar_url: null, status: 'ACTIVE', ...overrides })

export const workspace = (id: string, overrides: Partial<Workspace> = {}): Workspace => ({
  id,
  name: `Workspace ${id}`,
  slug: id,
  status: 'ACTIVE',
  membership_status: 'ACTIVE',
  is_owner: false,
  ...overrides,
})

export const permissions = (map: Record<string, DataScope> = {}, isOwner = false): MyPermissions => ({ permissions: map, is_owner: isOwner })

// A promise that is settled from outside, to hold an answer back while the test changes the world around it.
export function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}
