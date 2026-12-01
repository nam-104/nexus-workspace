import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'

// What the department screens read and change, kept by Vue Query under ['departments', ...] (forgotten with the workspace,
// see setupHttp).
const DEPARTMENTS = 'departments'

export function useDepartmentTree() {
  return useQuery({ queryKey: [DEPARTMENTS, 'tree'], queryFn: () => departmentsApi.tree() })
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
