<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'
import { useProjectMutations } from '@/modules/projects/composables/useProjects'
import { codeProblem, descriptionProblem, nameProblem } from '@/modules/projects/fieldRules'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import type { ProjectChanges } from '@/modules/projects/services/projectsApi'
import type { Project, ProjectWorkspace } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// Creates a project in one of `workspaces` (those the person may create in) or, with `project`, changes its name and
// description: the code and the workspace are for good. Only what was changed is sent.
const open = defineModel<boolean>('open', { required: true })
const props = withDefaults(defineProps<{ project?: Project | null; workspaces?: readonly ProjectWorkspace[] }>(), { project: null, workspaces: () => [] })
const emit = defineEmits<{ saved: [project: Project]; gone: [] }>()

const { t } = useI18n()
const { create, update, refresh } = useProjectMutations()

const editing = computed(() => props.project !== null)
const pending = computed(() => create.isPending.value || update.isPending.value)

const form = reactive({ workspace: '', code: '', name: '', description: '' })
const errors = reactive<{ workspace?: string; code?: string; name?: string; description?: string }>({})
const formError = ref<string | null>(null)

// `immediate`: a page may mount the dialog already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    form.workspace = props.workspaces.length === 1 ? (props.workspaces[0]?.id ?? '') : ''
    form.code = ''
    form.name = props.project?.name ?? ''
    form.description = props.project?.description ?? ''
    Object.assign(errors, { workspace: undefined, code: undefined, name: undefined, description: undefined })
    formError.value = null
  },
  { immediate: true },
)

const workspaceOptions = computed(() => props.workspaces.map((workspace) => ({ value: workspace.id, label: workspace.name })))
const description = computed(() => {
  if (editing.value) return undefined
  return props.workspaces.length === 1 ? t('projects.createIn', { workspace: props.workspaces[0]?.name }) : t('projects.createDescription')
})

const input = computed(() => ({ code: form.code.trim(), name: form.name.trim(), description: form.description.trim() === '' ? null : form.description.trim() }))
const changes = computed<ProjectChanges>(() => {
  const result: ProjectChanges = {}
  if (input.value.name !== props.project?.name) result.name = input.value.name
  if (input.value.description !== props.project?.description) result.description = input.value.description
  return result
})
const changed = computed(() => !editing.value || Object.keys(changes.value).length > 0)

const words = (problem: string | null): string | undefined => (problem === null ? undefined : t(`projects.${problem}`))

function validate(): boolean {
  errors.workspace = !editing.value && form.workspace === '' ? t('projects.workspaceRequired') : undefined
  errors.code = editing.value ? undefined : words(codeProblem(input.value.code))
  errors.name = words(nameProblem(input.value.name))
  errors.description = words(descriptionProblem(input.value.description))
  return Object.values(errors).every((error) => error === undefined)
}

async function submit(): Promise<void> {
  formError.value = null
  if (pending.value || !changed.value || !validate()) return
  try {
    const saved = props.project !== null ? await update.mutateAsync({ id: props.project.id, changes: changes.value }) : await create.mutateAsync({ workspace_id: form.workspace, ...input.value })
    open.value = false
    emit('saved', saved)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404 && editing.value) {
      open.value = false
      emit('gone')
      return
    }
    const message = projectErrorMessage(error, t)
    if (error.code === 'project_code_taken') errors.code = message ?? undefined
    else if (error.code === 'workspace_not_found') {
      if (props.workspaces.length > 1) errors.workspace = message ?? undefined
      else formError.value = message
      void refresh()
    } else if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.workspace = error.fields.workspace_id?.[0]
      errors.code = error.fields.code?.[0]
      errors.name = error.fields.name?.[0]
      errors.description = error.fields.description?.[0]
      // A refusal no box took still gets said, in the dialog.
      if (Object.values(errors).every((item) => item === undefined)) formError.value = t('projects.errorGeneric')
    } else if (error.status === 404 || error.status === 409) formError.value = t('projects.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="editing ? t('projects.editTitle') : t('projects.createTitle')" :description="description" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseSelect
        v-if="!editing && workspaces.length > 1"
        v-model="form.workspace"
        :label="t('projects.fieldWorkspace')"
        :options="workspaceOptions"
        :placeholder="t('projects.workspacePlaceholder')"
        :error="errors.workspace"
        required
      />
      <BaseInput v-model="form.name" :label="t('projects.fieldName')" :placeholder="t('projects.namePlaceholder')" :error="errors.name" required autocomplete="off" />
      <BaseInput
        v-if="!editing"
        :model-value="form.code"
        :label="t('projects.fieldCode')"
        :placeholder="t('projects.codePlaceholder')"
        :hint="t('projects.codeHint')"
        :error="errors.code"
        required
        autocomplete="off"
        @update:model-value="form.code = $event.toUpperCase()"
      />
      <BaseTextarea v-model="form.description" :label="t('projects.fieldDescription')" :error="errors.description" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="pending" :disabled="!changed">{{ editing ? t('projects.save') : t('projects.create') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
