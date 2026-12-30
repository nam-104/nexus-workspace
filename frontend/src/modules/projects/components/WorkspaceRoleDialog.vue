<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { usePermission } from '@/composables/usePermission'
import { useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { workspaceErrorMessage } from '@/modules/projects/projectWorkspaceErrors'
import { WORKSPACE_ROLES, type ProjectWorkspaceMember, type WorkspaceRole } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// The role of one person in a project workspace. Whether an owner may step down is for the server to say (the workspace keeps
// one active owner, and that person may be on another page of the list): its refusal is explained here.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ member: ProjectWorkspaceMember; name: string; self: boolean }>()
const emit = defineEmits<{ saved: [role: WorkspaceRole]; gone: [] }>()

const { t } = useI18n()
const permission = usePermission()
const { changeRole } = useWorkspaceMutations()

const role = ref<WorkspaceRole>(props.member.role)
const formError = ref<string | null>(null)
const options = computed(() => WORKSPACE_ROLES.map((value) => ({ value, label: t(`projectWorkspaces.role.${value}`) })))
// Whoever manages every workspace of the tenant keeps doing so without the role.
const steppingDown = computed(() => permission.scopeOf('project_workspace.manage_members') !== 'TENANT' && props.self && props.member.role === 'OWNER' && role.value !== 'OWNER')

watch(open, (isOpen) => {
  if (!isOpen) return
  role.value = props.member.role
  formError.value = null
})
watch(role, () => (formError.value = null))

async function submit(): Promise<void> {
  if (changeRole.isPending.value || role.value === props.member.role) return
  formError.value = null
  const chosen = role.value
  try {
    await changeRole.mutateAsync({ id: props.member.workspace_id, userId: props.member.user_id, role: chosen })
    open.value = false
    emit('saved', chosen)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      open.value = false
      emit('gone')
      return
    }
    const message = workspaceErrorMessage(error, t)
    if (message !== null) formError.value = message
    else if (error.status === 409 || error.status === 422) formError.value = t('projectWorkspaces.errorGeneric')
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" size="sm" :title="t('projectWorkspaces.roleTitle', { name })" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseSelect v-model="role" :label="t('projectWorkspaces.colRole')" :options="options" :hint="t(`projectWorkspaces.roleHint.${role}`)" />
      <p v-if="steppingDown" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">{{ t('projectWorkspaces.stepDownWarning') }}</p>
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="changeRole.isPending.value" :disabled="role === member.role">{{ t('projectWorkspaces.save') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
