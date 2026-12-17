import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { positionsApi } from '@/modules/organization/services/positionsApi'

// What the position screens read and change, kept by Vue Query under ['positions', ...] (forgotten with the workspace, see setupHttp).
const POSITIONS = 'positions'

// `enabled` false does not ask at all (for a person who may not view positions, so no 403 is provoked).
export function usePositionList(params: MaybeRefOrGetter<Record<string, string | number>>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [POSITIONS, 'list', toValue(params)]),
    queryFn: () => positionsApi.list(toValue(params)),
    enabled: () => toValue(enabled),
    // The previous page stays on screen (dimmed) while the next one loads.
    placeholderData: keepPreviousData,
  })
}

export function usePositionMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [POSITIONS] })

  return {
    create: useMutation({ mutationFn: (input: { name: string; code: string; level: number }) => positionsApi.create(input.name, input.code, input.level), onSuccess: refresh }),
    update: useMutation({
      mutationFn: (input: { id: string; changes: { name?: string; code?: string; level?: number } }) => positionsApi.update(input.id, input.changes),
      onSuccess: refresh,
    }),
    remove: useMutation({ mutationFn: (id: string) => positionsApi.remove(id), onSuccess: refresh }),
  }
}
