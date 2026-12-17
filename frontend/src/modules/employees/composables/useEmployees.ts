import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'

// What the employee screens read, kept by Vue Query under ['employees', ...] (forgotten with the workspace, see setupHttp).
const EMPLOYEES = 'employees'

export function useEmployeeList(params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [EMPLOYEES, 'list', toValue(params)]),
    queryFn: () => employeesApi.list(toValue(params)),
    // The previous page stays on screen (dimmed) while the next one loads.
    placeholderData: keepPreviousData,
  })
}
