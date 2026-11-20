<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useRoleMutations } from '@/modules/authorization/composables/useRoles'
import { proposeCode, ROLE_CODE_PATTERN, roleErrorMessage } from '@/modules/authorization/roleErrors'
import type { Role } from '@/modules/authorization/types'
import { isApiError } from '@/services/http'

// Creates a role with a name and a fixed code. The role starts with no permissions: they are chosen on its own page.
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ created: [role: Role] }>()

const { t } = useI18n()
const { create } = useRoleMutations()

const form = reactive({ name: '', code: '' })
// Once the person types in the code field it is theirs: the name stops proposing one.
const codeTouched = ref(false)
const errors = reactive<{ name?: string; code?: string }>({})
const formError = ref<string | null>(null)

watch(open, (isOpen) => {
  if (!isOpen) return
  form.name = ''
  form.code = ''
  codeTouched.value = false
  errors.name = undefined
  errors.code = undefined
  formError.value = null
})

function onName(value: string): void {
  form.name = value
  if (!codeTouched.value) form.code = proposeCode(value)
}

function onCode(value: string): void {
  codeTouched.value = true
  form.code = value
}

function validate(): boolean {
  const name = form.name.trim()
  errors.name = name === '' ? t('roles.nameRequired') : name.length > 100 ? t('roles.nameTooLong') : undefined
  errors.code = ROLE_CODE_PATTERN.test(form.code) ? undefined : t('roles.codeInvalid')
  return errors.name === undefined && errors.code === undefined
}

async function submit(): Promise<void> {
  formError.value = null
  if (create.isPending.value || !validate()) return
  try {
    const role = await create.mutateAsync({ name: form.name.trim(), code: form.code })
    open.value = false
    emit('created', role)
  } catch (error) {
    if (!isApiError(error)) throw error
    const message = roleErrorMessage(error, t)
    if (error.code === 'role_code_taken') errors.code = message ?? undefined
    else if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.name = error.fields.name?.[0]
      errors.code = error.fields.code?.[0]
    }
    // Server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('roles.create')" :description="t('roles.createDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput :model-value="form.name" :label="t('roles.fieldName')" :error="errors.name" required autocomplete="off" @update:model-value="onName" />
      <BaseInput :model-value="form.code" :label="t('roles.fieldCode')" :hint="t('roles.codeHint')" :error="errors.code" required autocomplete="off" @update:model-value="onCode" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="create.isPending.value">{{ t('roles.create') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
