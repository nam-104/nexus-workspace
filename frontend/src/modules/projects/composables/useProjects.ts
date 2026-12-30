import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'

// What the screens read of projects, kept by Vue Query under ['projects', ...] (forgotten with the tenant, see setupHttp).
export function useProjectList(params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => ['projects', 'list', toValue(params)]),
    queryFn: () => projectsApi.list(toValue(params)),
    placeholderData: keepPreviousData,
  })
}
