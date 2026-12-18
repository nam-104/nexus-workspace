import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, toValue, type MaybeRefOrGetter } from 'vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import type { EmployeeBody, EmployeeStatus, ImportMode } from '@/modules/employees/types'

// What the employee screens read and change, kept by Vue Query under ['employees', ...] (forgotten with the workspace, see setupHttp).
const EMPLOYEES = 'employees'

// `enabled` false does not ask at all (a dialog that is closed, or one that shows something else).
export function useEmployeeList(params: MaybeRefOrGetter<Record<string, string | number>>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [EMPLOYEES, 'list', toValue(params)]),
    queryFn: () => employeesApi.list(toValue(params)),
    // The previous page stays on screen (dimmed) while the next one loads.
    placeholderData: keepPreviousData,
    enabled: () => toValue(enabled),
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

// How long to wait before asking again how an import is going (the queue works on it in the background), and how long to go on
// asking for one import: a job that has not ended by then is left alone (the server ends a stuck one by itself when the next
// import starts), so a screen is never left asking for ever.
export const IMPORT_POLL_MS = 1500
export const IMPORT_POLL_LIMIT_MS = 10 * 60 * 1000

// The import with this id, asked again every IMPORT_POLL_MS while it is PENDING or RUNNING and never again once it has ended or
// the limit has passed (`expired`). The asking also stops by itself when the screen that holds it goes away, because the query
// goes with it; it goes on while the dialog is closed, so the person is still told when a commit ends.
export function useImportJob(id: MaybeRefOrGetter<string | null>) {
  const expired = ref(false)
  const firstAsked = new Map<string, number>()
  const job = useQuery({
    queryKey: computed(() => [EMPLOYEES, 'import', toValue(id)]),
    queryFn: () => employeesApi.getImport(toValue(id) as string),
    enabled: () => toValue(id) !== null && !expired.value,
    refetchInterval: (query) => {
      const status = query.state.data?.status
      if (status === 'SUCCEEDED' || status === 'FAILED') return false
      const key = String(toValue(id))
      const since = firstAsked.get(key) ?? Date.now()
      firstAsked.set(key, since)
      if (Date.now() - since > IMPORT_POLL_LIMIT_MS) {
        expired.value = true
        return false
      }
      return IMPORT_POLL_MS
    },
    gcTime: 0,
  })
  return { job, expired }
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
    // A new import does not change any employee yet (it is a queue job), so the list is not refreshed here: the screen does it when a commit ends.
    startImport: useMutation({ mutationFn: (input: { file: File; mode: ImportMode }) => employeesApi.startImport(input.file, input.mode) }),
    exportCsv: useMutation({ mutationFn: (params: Record<string, string | number>) => employeesApi.exportCsv(params) }),
  }
}
