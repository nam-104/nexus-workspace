<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import BaseSwitch from '@/components/ui/BaseSwitch.vue'
import { useToast } from '@/composables/useToast'
import { usePermission } from '@/composables/usePermission'
import { useRoleList } from '@/modules/authorization/composables/useRoles'
import { permissionLabelKey } from '@/modules/authorization/permissionText'
import { missingPermissions } from '@/modules/authorization/roleErrors'
import { useReplaceMemberRoles } from '@/modules/members/composables/useMembers'
import { memberErrorMessage } from '@/modules/members/memberErrors'
import type { Member } from '@/modules/members/types'
import { isApiError } from '@/services/http'

// The roles one member holds, chosen with a switch each; nothing is sent until "save", and then every chosen role goes at once
// (the endpoint replaces the whole set). The owner role is never offered, and only the owner may give or take the admin role:
// that is shown here, the endpoint decides again.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ member: Member }>()

const { t, te } = useI18n()
const toast = useToast()
const permission = usePermission()
const replace = useReplaceMemberRoles()

// Every role of the workspace in one page (a workspace holds at most 100).
const roles = useRoleList({ per_page: 100, sort: 'name' })
const offered = computed(() => (roles.data.value?.data ?? []).filter((role) => role.code !== 'owner'))

const chosen = ref<Set<string>>(new Set())
const formError = ref<string | null>(null)
const exceeds = ref<string[]>([])

// The page mounts the dialog already open for the member it was asked about, hence `immediate`.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    chosen.value = new Set(props.member.roles.map((role) => role.id))
    formError.value = null
    exceeds.value = []
  },
  { immediate: true },
)

const changed = computed(() => {
  const before = new Set(props.member.roles.map((role) => role.id))
  return before.size !== chosen.value.size || [...chosen.value].some((id) => !before.has(id))
})

function toggle(id: string, on: boolean): void {
  const next = new Set(chosen.value)
  if (on) next.add(id)
  else next.delete(id)
  chosen.value = next
}

const label = (code: string) => (te(`permissionLabels.${permissionLabelKey(code)}`) ? t(`permissionLabels.${permissionLabelKey(code)}`) : code)

async function submit(): Promise<void> {
  if (replace.isPending.value || !changed.value) return
  formError.value = null
  exceeds.value = []
  try {
    await replace.mutateAsync({ userId: props.member.id, roleIds: [...chosen.value] })
    open.value = false
    toast.success(t('members.rolesSaved', { name: props.member.full_name }))
  } catch (error) {
    if (!isApiError(error)) throw error
    exceeds.value = missingPermissions(error)
    formError.value = memberErrorMessage(error, t) ?? (error.status === 422 ? t('members.errorSave') : null)
    // The choice stays: the person can change it, or ask someone with more permissions.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('members.rolesTitle', { name: member.full_name })" :description="member.email" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div v-if="formError || exceeds.length > 0" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">
        <p v-if="formError">{{ formError }}</p>
        <ul v-if="exceeds.length > 0" class="mt-1 list-disc pl-5">
          <li v-for="code in exceeds" :key="code">{{ label(code) }}</li>
        </ul>
      </div>

      <div v-if="roles.isPending.value" class="flex flex-col gap-3" role="status" :aria-label="t('members.rolesLoading')">
        <BaseSkeleton v-for="n in 3" :key="n" class="h-6 w-full" />
      </div>
      <div v-else-if="roles.isError.value" class="flex flex-col items-start gap-2" role="alert">
        <p class="text-sm text-danger-ink">{{ t('members.rolesLoadFailed') }}</p>
        <BaseButton variant="secondary" @click="roles.refetch()">{{ t('table.retry') }}</BaseButton>
      </div>
      <fieldset v-else class="m-0 flex min-w-0 flex-col gap-3 border-0 p-0">
        <legend class="mb-2 text-sm text-content-muted">{{ t('members.rolesHint') }}</legend>
        <BaseSwitch
          v-for="role in offered"
          :key="role.id"
          :label="role.name"
          :model-value="chosen.has(role.id)"
          :disabled="role.code === 'admin' && !permission.isOwner"
          :hint="role.code === 'admin' && !permission.isOwner ? t('members.adminOwnerOnly') : undefined"
          @update:model-value="toggle(role.id, $event)"
        />
        <p v-if="offered.length === 0" class="text-sm text-content-muted">{{ t('members.rolesNone') }}</p>
      </fieldset>

      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="replace.isPending.value" :disabled="!changed || roles.isPending.value || roles.isError.value">{{ t('members.save') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
