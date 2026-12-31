<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'
import { useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import { useSprintMutations } from '@/modules/projects/composables/useSprints'
import { dayProblem, goalProblem, sprintLengthProblem, sprintNameProblem } from '@/modules/projects/fieldRules'
import { sprintErrorMessage } from '@/modules/projects/projectErrors'
import type { SprintInput } from '@/modules/projects/services/projectsApi'
import { nextDays } from '@/modules/projects/sprintDays'
import type { Sprint } from '@/modules/projects/types'
import { isApiError, type ApiError } from '@/services/http'

// Creates a sprint or, with `sprint`, changes one that is not completed: only what was changed is sent, and the first day of
// a running one is settled. `refused` hands over what the form cannot mend. The page mounts it anew each time it opens.
const open = defineModel<boolean>('open', { required: true })
const props = withDefaults(defineProps<{ projectId: string; sprint?: Sprint | null }>(), { sprint: null })
const emit = defineEmits<{ saved: [sprint: Sprint]; refused: [error: ApiError] }>()

const { t } = useI18n()
const { sprints, names } = useSprintOptions(() => props.projectId)
const { create, update, refresh } = useSprintMutations(() => props.projectId)
const pending = computed(() => create.isPending.value || update.isPending.value)
const running = computed(() => props.sprint?.status === 'ACTIVE')

const free = nextDays(sprints.value)
const form = reactive({ name: props.sprint?.name ?? '', goal: props.sprint?.goal ?? '', start: props.sprint?.start_date ?? free.start, end: props.sprint?.end_date ?? free.end })
const errors = reactive<{ name?: string; goal?: string; start?: string; end?: string }>({})
const refusal = ref<unknown>(null)
// Worked out as it is shown: the sprint in the way may only get its name once the list has been read again.
const formError = computed(() => (refusal.value === null ? null : (sprintErrorMessage(refusal.value, names.value, t) ?? t('projects.errorGeneric'))))

const input = computed<SprintInput>(() => ({ name: form.name.trim(), goal: form.goal.trim() === '' ? null : form.goal.trim(), start_date: form.start, end_date: form.end }))
const changes = computed<Partial<SprintInput>>(() => {
  const { sprint } = props
  return sprint === null ? input.value : Object.fromEntries(Object.entries(input.value).filter(([field, value]) => value !== sprint[field as keyof SprintInput]))
})
const changed = computed(() => Object.keys(changes.value).length > 0)

const words = (problem: string | null): string | undefined => (problem === null ? undefined : t(`sprints.${problem}`))

function validate(): boolean {
  const { name, goal, start_date: start, end_date: end } = input.value
  errors.name = words(sprintNameProblem(name))
  errors.goal = words(goalProblem(goal))
  errors.start = words(dayProblem(start))
  errors.end = words(dayProblem(end) ?? (errors.start === undefined ? sprintLengthProblem(start, end) : null))
  return Object.values(errors).every((error) => error === undefined)
}

async function submit(): Promise<void> {
  refusal.value = null
  if (pending.value || !changed.value || !validate()) return
  try {
    const saved = props.sprint === null ? await create.mutateAsync(input.value) : await update.mutateAsync({ id: props.sprint.id, changes: changes.value })
    open.value = false
    emit('saved', saved)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.code === 'sprint_dates_overlap' || error.code === 'sprint_dates_invalid') {
      refusal.value = error
      void refresh()
    } else if (error.status === 404 || error.status === 409) {
      open.value = false
      emit('refused', error)
    } else if (error.status === 422) {
      errors.name = error.fields.name?.[0]
      errors.goal = error.fields.goal?.[0]
      errors.start = error.fields.start_date?.[0]
      errors.end = error.fields.end_date?.[0]
      // A refusal no box took still gets said, in the dialog.
      if (Object.values(errors).every((item) => item === undefined)) refusal.value = error
    }
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="sprint === null ? t('sprints.createTitle') : t('sprints.editTitle')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('sprints.fieldName')" :placeholder="t('sprints.namePlaceholder')" :error="errors.name" required autocomplete="off" />
      <div class="flex flex-col gap-1.5">
        <div class="grid gap-4 sm:grid-cols-2 sm:items-start">
          <BaseInput v-model="form.start" type="date" :label="t('sprints.fieldStart')" :error="errors.start" :disabled="running" :hint="running ? t('sprints.startLockedHint') : undefined" required />
          <BaseInput v-model="form.end" type="date" :label="t('sprints.fieldEnd')" :error="errors.end" required />
        </div>
        <p class="text-sm text-content-muted">{{ t('sprints.datesHint') }}</p>
      </div>
      <BaseTextarea v-model="form.goal" :label="t('sprints.fieldGoal')" :error="errors.goal" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="pending" :disabled="!changed">{{ sprint === null ? t('sprints.create') : t('projects.save') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
