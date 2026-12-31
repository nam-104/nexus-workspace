<script setup lang="ts">
import { computed } from 'vue'
import { RotateCcw } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { useAuth } from '@/composables/useAuth'
import { BACKLOG, type TaskFilters } from '@/modules/projects/composables/useTaskFilters'
import { TASK_PRIORITIES, TASK_STATUSES, type ProjectMember, type Sprint } from '@/modules/projects/types'

// The filters over the tasks of a project, the same for its list and its board.
// `sprints` and `people` are left out until they are known.
const props = defineProps<{ filters: TaskFilters; sprints?: readonly Sprint[]; people?: readonly ProjectMember[] }>()

const { t } = useI18n()
const auth = useAuth()
const ANY = 'any'
const chosen = computed(() => props.filters.filters.value)

// A link may name a sprint or a person that is not among the choices (gone since): the box says so rather than stay blank.
const dash = '—'
const withUnknown = (options: SelectOption[], value: string | undefined, known: boolean): SelectOption[] => (!known || value === undefined || options.some((option) => option.value === value) ? options : [...options, { value, label: t('tasks.unknownChoice') }])

const sprintOptions = computed(() => withUnknown([{ value: ANY, label: t('tasks.all') }, { value: BACKLOG, label: t('tasks.backlog') }, ...(props.sprints ?? []).map(({ id, name }) => ({ value: id, label: name }))], chosen.value.sprint_id, props.sprints !== undefined))
const statusOptions = computed(() => [{ value: ANY, label: t('tasks.all') }, ...TASK_STATUSES.map((value) => ({ value, label: t(`status.${value}`) }))])
const priorityOptions = computed(() => [{ value: ANY, label: t('tasks.all') }, ...TASK_PRIORITIES.map((value) => ({ value, label: t(`tasks.priority.${value}`) }))])
const nameOf = ({ user_id, full_name }: ProjectMember): string => `${full_name ?? t('projects.unknownPerson')}${user_id === auth.user?.id ? ` ${t('projects.you')}` : ''}`
const peopleOptions = computed(() => withUnknown([{ value: ANY, label: t('tasks.all') }, ...(props.people ?? []).map((person) => ({ value: person.user_id, label: nameOf(person) }))], chosen.value.assignee_id, props.people !== undefined))

const set = (name: string, value: string) => props.filters.query.setFilter(name, value === ANY ? null : value)
</script>

<template>
  <div class="grid grid-cols-2 items-end gap-3 sm:flex sm:flex-wrap">
    <div class="col-span-2 sm:w-56">
      <BaseInput :model-value="filters.text.value" type="search" maxlength="100" :label="t('tasks.search')" :placeholder="t('tasks.searchPlaceholder')" autocomplete="off" @update:model-value="filters.setText" />
    </div>
    <BaseSelect class="min-w-0 sm:w-36" :label="t('tasks.colSprint')" :options="sprintOptions" :placeholder="dash" :model-value="chosen.sprint_id ?? ANY" @update:model-value="set('sprint_id', $event)" />
    <BaseSelect class="min-w-0 sm:w-36" :label="t('tasks.colStatus')" :options="statusOptions" :model-value="chosen.status ?? ANY" @update:model-value="set('status', $event)" />
    <BaseSelect class="min-w-0 sm:w-36" :label="t('tasks.colAssignee')" :options="peopleOptions" :placeholder="dash" :model-value="chosen.assignee_id ?? ANY" @update:model-value="set('assignee_id', $event)" />
    <BaseSelect class="min-w-0 sm:w-36" :label="t('tasks.colPriority')" :options="priorityOptions" :model-value="chosen.priority ?? ANY" @update:model-value="set('priority', $event)" />
    <BaseButton v-if="filters.filtered.value" class="justify-self-start" variant="ghost" @click="filters.reset()">
      <RotateCcw class="size-4" aria-hidden="true" />
      {{ t('projects.resetFilters') }}
    </BaseButton>
  </div>
</template>
