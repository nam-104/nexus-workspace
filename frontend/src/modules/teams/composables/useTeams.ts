import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import { teamsApi } from '@/modules/teams/services/teamsApi'

// What the team screens read and change, kept by Vue Query under ['teams', ...] (forgotten with the workspace, see setupHttp).
const TEAMS = 'teams'

export function useTeamList(params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [TEAMS, 'list', toValue(params)]),
    queryFn: () => teamsApi.list(toValue(params)),
    // The previous page stays on screen (dimmed) while the next one loads.
    placeholderData: keepPreviousData,
  })
}

export function useTeamMembers(teamId: MaybeRefOrGetter<string | null>, params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [TEAMS, 'members', toValue(teamId), toValue(params)]),
    queryFn: () => teamsApi.members(toValue(teamId) as string, toValue(params)),
    enabled: () => toValue(teamId) !== null,
    placeholderData: keepPreviousData,
  })
}

// The members come as employee ids, and no endpoint answers "names of these ids", so the names are looked for in the employee
// list, a page of 100 at a time, until every id wanted is found or MAX_PAGES pages are read. An id not found (the person may not
// see that employee, or the workspace is larger than the pages read) has no name here and the screen says so.
const NAME_PAGE_SIZE = 100
const MAX_NAME_PAGES = 5

export function useEmployeeNames(ids: MaybeRefOrGetter<string[]>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [TEAMS, 'employee-names', [...toValue(ids)].sort()]),
    queryFn: async () => {
      const wanted = new Set(toValue(ids))
      const names = new Map<string, string>()
      for (let page = 1; page <= MAX_NAME_PAGES && names.size < wanted.size; page++) {
        const answer = await employeesApi.list({ page, per_page: NAME_PAGE_SIZE, sort: 'full_name' })
        for (const employee of answer.data) if (wanted.has(employee.id)) names.set(employee.id, employee.full_name)
        if (page * NAME_PAGE_SIZE >= answer.meta.total) break
      }
      return names
    },
    enabled: () => toValue(enabled) && toValue(ids).length > 0,
    staleTime: 60_000,
  })
}

export function useTeamMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [TEAMS] })

  return {
    create: useMutation({ mutationFn: (input: { name: string; departmentId: string }) => teamsApi.create(input.name, input.departmentId), onSuccess: refresh }),
    rename: useMutation({ mutationFn: (input: { id: string; name: string }) => teamsApi.rename(input.id, input.name), onSuccess: refresh }),
    remove: useMutation({ mutationFn: (id: string) => teamsApi.remove(id), onSuccess: refresh }),
    addMember: useMutation({ mutationFn: (input: { id: string; employeeId: string }) => teamsApi.addMember(input.id, input.employeeId), onSuccess: refresh }),
    removeMember: useMutation({ mutationFn: (input: { id: string; employeeId: string }) => teamsApi.removeMember(input.id, input.employeeId), onSuccess: refresh }),
  }
}
