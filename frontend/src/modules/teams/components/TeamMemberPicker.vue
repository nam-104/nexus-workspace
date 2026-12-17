<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { UserPlus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useToast } from '@/composables/useToast'
import { useEmployeeList } from '@/modules/employees/composables/useEmployees'
import type { Employee } from '@/modules/employees/types'
import { useTeamMutations } from '@/modules/teams/composables/useTeams'
import { teamErrorMessage } from '@/modules/teams/teamErrors'
import type { Team } from '@/modules/teams/types'
import { isApiError } from '@/services/http'

// Finds employees by name, code or email and puts them in a team. The people already in the team (those of the page of members
// on screen, and those just added) are marked and cannot be picked again; the ones beyond that page are refused by the server
// (409 `team_member_exists`) and said so. It is shown only to a person who may view employees and manage members.
const props = defineProps<{ team: Team; memberIds: ReadonlySet<string> }>()
const emit = defineEmits<{ added: [name: string]; gone: [] }>()

const { t } = useI18n()
const toast = useToast()
const { addMember } = useTeamMutations()

const PAGE_SIZE = 20
const FILTER_DELAY = 300
const text = ref('')
const query = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => (query.value = value.trim()), FILTER_DELAY)
})
onBeforeUnmount(() => clearTimeout(timer))

const params = computed(() => {
  const base: Record<string, string | number> = { page: 1, per_page: PAGE_SIZE, sort: 'full_name' }
  if (query.value !== '') base['filter[q]'] = query.value
  return base
})
const list = useEmployeeList(params)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)

const added = ref(new Set<string>())
const busy = ref<string | null>(null)
const formError = ref<string | null>(null)
const isIn = (id: string): boolean => props.memberIds.has(id) || added.value.has(id)

async function pick(employee: Employee): Promise<void> {
  if (busy.value !== null || isIn(employee.id)) return
  formError.value = null
  busy.value = employee.id
  try {
    await addMember.mutateAsync({ id: props.team.id, employeeId: employee.id })
    added.value = new Set([...added.value, employee.id])
    emit('added', employee.full_name)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.code === 'team_member_exists') {
      // Already there (on a page of members not on screen): nothing is wrong, mark it.
      added.value = new Set([...added.value, employee.id])
      toast.info(t('teams.alreadyMember', { name: employee.full_name }))
    } else if (error.status === 404) emit('gone')
    else {
      const message = teamErrorMessage(error, t)
      if (message !== null) formError.value = message
      else if (error.status === 409 || error.status === 422) formError.value = t('teams.errorGeneric')
    }
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <section class="flex flex-col gap-3 rounded-lg border border-line p-3" :aria-label="t('teams.addMemberTitle')">
    <BaseInput v-model="text" type="search" :label="t('teams.searchEmployee')" :placeholder="t('teams.searchEmployeePlaceholder')" autocomplete="off" />
    <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
    <p v-if="list.isError.value" class="text-sm text-danger-ink" role="alert">
      {{ t('teams.employeesLoadFailed') }}
      <button type="button" class="underline" @click="list.refetch()">{{ t('teams.retry') }}</button>
    </p>
    <p v-else-if="!list.isFetching.value && rows.length === 0" class="text-sm text-content-muted">{{ t('teams.noEmployeeFound') }}</p>
    <ul v-else class="flex max-h-64 flex-col divide-y divide-line overflow-y-auto" :aria-busy="list.isFetching.value">
      <li v-for="employee in rows" :key="employee.id" class="flex items-center justify-between gap-3 py-2">
        <div class="min-w-0">
          <div class="break-words font-medium">{{ employee.full_name }}</div>
          <div class="text-sm text-content-muted">{{ employee.employee_code }}</div>
        </div>
        <BaseButton variant="secondary" size="sm" :disabled="isIn(employee.id)" :loading="busy === employee.id" :aria-label="isIn(employee.id) ? t('teams.alreadyInOf', { name: employee.full_name }) : t('teams.addEmployeeOf', { name: employee.full_name })" @click="pick(employee)">
          <UserPlus v-if="!isIn(employee.id)" class="size-4" aria-hidden="true" />
          {{ isIn(employee.id) ? t('teams.alreadyIn') : t('teams.add') }}
        </BaseButton>
      </li>
    </ul>
    <p v-if="total > PAGE_SIZE" class="text-sm text-content-muted">{{ t('teams.refineSearch', { count: PAGE_SIZE }) }}</p>
  </section>
</template>
