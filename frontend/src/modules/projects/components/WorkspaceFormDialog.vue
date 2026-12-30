<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'
import { useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { workspaceErrorMessage } from '@/modules/projects/projectWorkspaceErrors'
import type { WorkspaceInput } from '@/modules/projects/services/projectWorkspacesApi'
import type { ProjectWorkspace } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// Creates a project workspace or, with `workspace`, changes it: only what was changed is sent, so two people editing
// different fields do not undo each other.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ workspace?: ProjectWorkspace | null }>()
const emit = defineEmits<{ saved: [workspace: ProjectWorkspace]; gone: [] }>()

const { t } = useI18n()
const { create, update } = useWorkspaceMutations()

const MAX_NAME = 255
const MAX_DESCRIPTION = 5000
const CODE = /^[A-Z0-9][A-Z0-9_-]{0,49}$/

const editing = computed(() => props.workspace != null)
const pending = computed(() => create.isPending.value || update.isPending.value)

const form = reactive({ code: '', name: '', description: '' })
const errors = reactive<{ code?: string; name?: string; description?: string }>({})
const formError = ref<string | null>(null)

// `immediate`: the page mounts the dialog for an existing workspace already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    form.code = props.workspace?.code ?? ''
    form.name = props.workspace?.name ?? ''
    form.description = props.workspace?.description ?? ''
    Object.assign(errors, { code: undefined, name: undefined, description: undefined })
    formError.value = null
  },
  { immediate: true },
)

const input = computed<WorkspaceInput>(() => ({ code: form.code.trim(), name: form.name.trim(), description: form.description.trim() === '' ? null : form.description.trim() }))
const changes = computed<Partial<WorkspaceInput>>(() => {
  const current = props.workspace
  if (current == null) return input.value
  const result: Partial<WorkspaceInput> = {}
  if (input.value.code !== current.code) result.code = input.value.code
  if (input.value.name !== current.name) result.name = input.value.name
  if (input.value.description !== current.description) result.description = input.value.description
  return result
})
const changed = computed(() => !editing.value || Object.keys(changes.value).length > 0)

const hasControlCharacter = (text: string): boolean => [...text].some((char) => char.charCodeAt(0) < 32 || char.charCodeAt(0) === 127)

function validate(): boolean {
  const { code, name, description } = input.value
  errors.code = code === '' ? t('projectWorkspaces.codeRequired') : CODE.test(code) ? undefined : t('projectWorkspaces.codeInvalid')
  errors.name = name === '' ? t('projectWorkspaces.nameRequired') : name.length > MAX_NAME ? t('projectWorkspaces.nameTooLong') : hasControlCharacter(name) ? t('projectWorkspaces.nameInvalid') : undefined
  errors.description = (description?.length ?? 0) > MAX_DESCRIPTION ? t('projectWorkspaces.descriptionTooLong') : undefined
  return errors.code === undefined && errors.name === undefined && errors.description === undefined
}

async function submit(): Promise<void> {
  formError.value = null
  if (pending.value || !changed.value || !validate()) return
  try {
    const saved = props.workspace != null ? await update.mutateAsync({ id: props.workspace.id, changes: changes.value }) : await create.mutateAsync(input.value)
    open.value = false
    emit('saved', saved)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404 && props.workspace != null) {
      open.value = false
      emit('gone')
      return
    }
    const message = workspaceErrorMessage(error, t)
    if (error.code === 'workspace_code_taken') errors.code = message ?? undefined
    else if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.code = error.fields.code?.[0]
      errors.name = error.fields.name?.[0]
      errors.description = error.fields.description?.[0]
      // A refusal no box took still gets said, in the dialog.
      if (errors.code === undefined && errors.name === undefined && errors.description === undefined) formError.value = t('projectWorkspaces.errorGeneric')
    } else if (error.status === 404 || error.status === 409) formError.value = t('projectWorkspaces.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="editing ? t('projectWorkspaces.editTitle') : t('projectWorkspaces.createTitle')" :description="editing ? undefined : t('projectWorkspaces.createDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('projectWorkspaces.fieldName')" :placeholder="t('projectWorkspaces.namePlaceholder')" :error="errors.name" required autocomplete="off" />
      <BaseInput
        :model-value="form.code"
        :label="t('projectWorkspaces.fieldCode')"
        :placeholder="t('projectWorkspaces.codePlaceholder')"
        :hint="t('projectWorkspaces.codeHint')"
        :error="errors.code"
        required
        autocomplete="off"
        @update:model-value="form.code = $event.toUpperCase()"
      />
      <BaseTextarea v-model="form.description" :label="t('projectWorkspaces.fieldDescription')" :error="errors.description" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="pending" :disabled="!changed">{{ editing ? t('projectWorkspaces.save') : t('projectWorkspaces.create') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
