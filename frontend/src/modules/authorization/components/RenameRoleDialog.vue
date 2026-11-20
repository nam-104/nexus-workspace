<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useRoleMutations } from '@/modules/authorization/composables/useRoles'
import { roleErrorMessage } from '@/modules/authorization/roleErrors'
import type { Role } from '@/modules/authorization/types'
import { isApiError } from '@/services/http'

// Changes the name of a role; its code never changes.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ role: Role }>()
const emit = defineEmits<{ renamed: [role: Role] }>()

const { t } = useI18n()
const { rename } = useRoleMutations()

const form = reactive({ name: '' })
const nameError = ref<string | undefined>()
const formError = ref<string | null>(null)

watch(open, (isOpen) => {
  if (!isOpen) return
  form.name = props.role.name
  nameError.value = undefined
  formError.value = null
})

async function submit(): Promise<void> {
  formError.value = null
  const name = form.name.trim()
  nameError.value = name === '' ? t('roles.nameRequired') : name.length > 100 ? t('roles.nameTooLong') : undefined
  if (rename.isPending.value || nameError.value !== undefined) return
  try {
    const role = await rename.mutateAsync({ id: props.role.id, name })
    open.value = false
    emit('renamed', role)
  } catch (error) {
    if (!isApiError(error)) throw error
    const message = roleErrorMessage(error, t)
    if (message !== null) formError.value = message
    else if (error.status === 422) nameError.value = error.fields.name?.[0]
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('roles.renameTitle')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('roles.fieldName')" :error="nameError" required autocomplete="off" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="rename.isPending.value">{{ t('roles.rename') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
