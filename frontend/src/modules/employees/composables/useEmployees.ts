import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import type { EmployeeBody, EmployeeStatus } from '@/modules/employees/types'

// What the employee screens read and change, kept by Vue Query under ['employees', ...] (forgotten with the workspace, see setupHttp).
const EMPLOYEES = 'employees'

export function useEmployeeList(params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [EMPLOYEES, 'list', toValue(params)]),
    queryFn: () => employeesApi.list(toValue(params)),
    // The previous page stays on screen (dimmed) while the next one loads.
    placeholderData: keepPreviousData,
  })
}

// One employee with the confidential fields the person may see. The server audits every such read, and the answer holds salary
// or a national id, so it is not kept once the screen that asked is gone (`gcTime: 0`) and is never asked again by itself.
// `enabled` false does not ask at all (a screen that needs only the row of the list).
export function useEmployee(id: MaybeRefOrGetter<string | null>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [EMPLOYEES, 'detail', toValue(id)]),
    queryFn: () => employeesApi.get(toValue(id) as string),
    enabled: () => toValue(enabled) && toValue(id) !== null,
    gcTime: 0,
    staleTime: Infinity,
  })
}

export function useEmployeeMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [EMPLOYEES] })

  return {
    create: useMutation({ mutationFn: (body: EmployeeBody) => employeesApi.create(body), onSuccess: refresh }),
    update: useMutation({ mutationFn: (input: { id: string; changes: EmployeeBody }) => employeesApi.update(input.id, input.changes), onSuccess: refresh }),
    changeStatus: useMutation({
      mutationFn: (input: { id: string; status: EmployeeStatus; reason: string | null }) => employeesApi.changeStatus(input.id, input.status, input.reason),
      onSuccess: refresh,
    }),
    remove: useMutation({ mutationFn: (id: string) => employeesApi.remove(id), onSuccess: refresh }),
  }
}
