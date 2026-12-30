<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { usePermission } from '@/composables/usePermission'
import { usePlaceMemberMutations } from '@/modules/projects/composables/usePlaceMembers'
import { PLACE_KINDS, type MemberPlace } from '@/modules/projects/memberPlaces'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import type { MemberRole, PlaceMember } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// The role of one person in a project workspace or a project. Whether an owner may step down is for the server to say (the workspace keeps
// one active owner, and that person may be on another page of the list): its refusal is explained here.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ place: MemberPlace; member: PlaceMember; name: string; self: boolean }>()
const emit = defineEmits<{ saved: [role: MemberRole]; gone: [] }>()

const { t } = useI18n()
const kind = computed(() => PLACE_KINDS[props.place.kind])
const say = (key: string, named: Record<string, unknown> = {}): string => t(`${kind.value.words}.${key}`, named)
const permission = usePermission()
const { changeRole } = usePlaceMemberMutations(() => props.place)

const role = ref<MemberRole>(props.member.role)
const formError = ref<string | null>(null)
const options = computed(() => kind.value.roles.map((value) => ({ value, label: say(`role.${value}`) })))
// Whoever manages every such place of the tenant keeps doing so without the role.
const steppingDown = computed(() => permission.scopeOf(kind.value.manage) !== 'TENANT' && props.self && props.member.role === kind.value.lead && role.value !== kind.value.lead)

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
    await changeRole.mutateAsync({ userId: props.member.user_id, role: chosen })
    open.value = false
    emit('saved', chosen)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      open.value = false
      emit('gone')
      return
    }
    const message = projectErrorMessage(error, t)
    if (message !== null) formError.value = message
    else if (error.status === 409 || error.status === 422) formError.value = say('errorGeneric')
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" size="sm" :title="say('roleTitle', { name })" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseSelect v-model="role" :label="say('colRole')" :options="options" :hint="say(`roleHint.${role}`)" />
      <p v-if="steppingDown" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">{{ say('stepDownWarning') }}</p>
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="changeRole.isPending.value" :disabled="role === member.role">{{ say('save') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
