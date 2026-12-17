import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { toValue, type MaybeRefOrGetter } from 'vue'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'

// What the department screens read and change, kept by Vue Query under ['departments', ...] (forgotten with the workspace,
// see setupHttp).
const DEPARTMENTS = 'departments'

// `enabled` false does not ask at all (for a person who may not view departments, so no 403 is provoked).
export function useDepartmentTree(enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({ queryKey: [DEPARTMENTS, 'tree'], queryFn: () => departmentsApi.tree(), enabled: () => toValue(enabled) })
}

export function useDepartmentMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [DEPARTMENTS] })

  return {
    create: useMutation({
      mutationFn: (input: { name: string; code: string; parentId: string | null }) => departmentsApi.create(input.name, input.code, input.parentId),
      onSuccess: refresh,
    }),
    update: useMutation({ mutationFn: (input: { id: string; changes: { name?: string; code?: string } }) => departmentsApi.update(input.id, input.changes), onSuccess: refresh }),
    move: useMutation({ mutationFn: (input: { id: string; parentId: string | null }) => departmentsApi.move(input.id, input.parentId), onSuccess: refresh }),
    remove: useMutation({ mutationFn: (id: string) => departmentsApi.remove(id), onSuccess: refresh }),
  }
}
