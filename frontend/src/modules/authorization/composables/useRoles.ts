import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { rolesApi } from '@/modules/authorization/services/rolesApi'
import type { RoleGrantInput } from '@/modules/authorization/types'

// What the role screens read and change. Everything is kept by Vue Query under ['roles', ...]; the client forgets it all
// when the workspace changes (setupHttp), so one workspace never shows another's roles.
const ROLES = 'roles'

// `enabled` false does not ask at all (a person who may not list roles, so no 403 is provoked).
export function useRoleList(params: MaybeRefOrGetter<Record<string, string | number>>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [ROLES, 'list', toValue(params)]),
    queryFn: () => rolesApi.list(toValue(params)),
    // The previous page stays on screen (dimmed) while the next one loads.
    placeholderData: keepPreviousData,
    enabled: () => toValue(enabled),
  })
}

export function useRole(id: MaybeRefOrGetter<string>) {
  return useQuery({
    queryKey: computed(() => [ROLES, 'one', toValue(id)]),
    queryFn: () => rolesApi.get(toValue(id)),
    // A role that is not there (404) will not appear by asking again.
    retry: false,
  })
}

// The catalog changes only with a release of the backend: read it once per visit.
export function usePermissionCatalog() {
  return useQuery({ queryKey: ['permissions', 'catalog'], queryFn: () => rolesApi.catalog(), staleTime: 5 * 60 * 1000 })
}

export function useRoleMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [ROLES] })

  return {
    create: useMutation({ mutationFn: (input: { name: string; code: string }) => rolesApi.create(input.name, input.code), onSuccess: refresh }),
    rename: useMutation({ mutationFn: (input: { id: string; name: string }) => rolesApi.rename(input.id, input.name), onSuccess: refresh }),
    replacePermissions: useMutation({
      mutationFn: (input: { id: string; permissions: RoleGrantInput[] }) => rolesApi.replacePermissions(input.id, input.permissions),
      onSuccess: refresh,
    }),
    remove: useMutation({ mutationFn: (id: string) => rolesApi.remove(id), onSuccess: refresh }),
  }
}
