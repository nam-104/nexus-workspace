<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useTaskMutations } from '@/modules/projects/composables/useTasks'
import { nameProblem } from '@/modules/projects/fieldRules'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import type { Project, Sprint, Task } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// Creates tasks by their title alone, several in a row: the box empties for the next one and what was made is listed below.
// They go into `sprint`, or into the backlog. The page mounts the dialog anew each time it opens.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ project: Project; sprint: Sprint | null }>()

const { t } = useI18n()
const { create, refreshAll } = useTaskMutations()

const PROBLEMS: Record<string, string> = { nameRequired: 'tasks.titleRequired', nameTooLong: 'tasks.titleTooLong', nameInvalid: 'tasks.titleInvalid' }
const form = ref<HTMLFormElement | null>(null)
const title = ref('')
const error = ref<string | undefined>()
const formError = ref<string | null>(null)
const made = ref<Task[]>([])
const said = computed(() => (made.value[0] === undefined ? '' : t('tasks.created', { code: made.value[0].code })))
const where = computed(() => (props.sprint === null ? t('tasks.createInBacklog') : t('tasks.createInSprint', { sprint: props.sprint.name })))

async function submit(): Promise<void> {
  if (create.isPending.value) return
  formError.value = null
  const value = title.value.trim()
  const problem = nameProblem(value)
  error.value = problem === null ? undefined : t(PROBLEMS[problem] ?? 'tasks.titleInvalid')
  if (problem !== null) return
  try {
    const task = await create.mutateAsync({ project_id: props.project.id, title: value, ...(props.sprint === null ? {} : { sprint_id: props.sprint.id }) })
    made.value = [task, ...made.value]
    title.value = ''
    form.value?.querySelector('input')?.focus()
  } catch (reason) {
    if (!isApiError(reason)) throw reason
    const message = projectErrorMessage(reason, t)
    if (message !== null) {
      // Refused for the state the project or the sprint is in now: the page behind has to catch up.
      formError.value = message
      void refreshAll()
    } else if (reason.status === 422 && reason.fields.title?.[0] !== undefined) error.value = reason.fields.title[0]
    else if (reason.status === 404 || reason.status === 409 || reason.status === 422) formError.value = t('projects.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('tasks.create')" :description="where" :close-label="t('common.close')">
    <form ref="form" class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="title" :label="t('tasks.fieldTitle')" :placeholder="t('tasks.titlePlaceholder')" :error="error" required autocomplete="off" />
      <p class="sr-only" role="status">{{ said }}</p>
      <div v-if="made.length > 0" class="flex flex-col gap-1.5">
        <h3 class="text-sm font-medium text-content">{{ t('tasks.justCreated') }}</h3>
        <ul class="flex max-h-48 flex-col divide-y divide-line overflow-y-auto rounded-md border border-line">
          <li v-for="task in made" :key="task.id" class="flex gap-3 px-3 py-2 text-sm">
            <span class="shrink-0 text-content-muted">{{ task.code }}</span>
            <span class="min-w-0 break-words text-content">{{ task.title }}</span>
          </li>
        </ul>
      </div>
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ made.length > 0 ? t('projects.done') : t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="create.isPending.value">{{ t('tasks.createSubmit') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
