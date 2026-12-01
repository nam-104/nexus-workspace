<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { useToast } from '@/composables/useToast'
import { usePositionMutations } from '@/modules/organization/composables/usePositions'
import { ORGANIZATION_CODE_PATTERN, organizationErrorMessage } from '@/modules/organization/organizationErrors'
import type { Position } from '@/modules/organization/types'
import { isApiError } from '@/services/http'

// Creates a position or, with `position`, changes it. Only the fields that changed are sent, and the level always goes as a
// number (the endpoint refuses the string "5"), which is why the box holds text and the form turns it into a whole number.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ position?: Position | null }>()
const emit = defineEmits<{ saved: [name: string] }>()

const { t } = useI18n()
const toast = useToast()
const client = useQueryClient()
const { create, update } = usePositionMutations()

const DEFAULT_LEVEL = '1'
const editing = computed(() => props.position != null)
const pending = computed(() => create.isPending.value || update.isPending.value)

const form = reactive({ name: '', code: '', level: DEFAULT_LEVEL })
const errors = reactive<{ name?: string; code?: string; level?: string }>({})
const formError = ref<string | null>(null)

// `immediate`: the page mounts the dialog for an existing position already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    form.name = props.position?.name ?? ''
    form.code = props.position?.code ?? ''
    form.level = props.position === null || props.position === undefined ? DEFAULT_LEVEL : String(props.position.level)
    errors.name = undefined
    errors.code = undefined
    errors.level = undefined
    formError.value = null
  },
  { immediate: true },
)

// A whole number from 1 to 99 written with digits only; anything else is null.
function parsedLevel(): number | null {
  const text = form.level.trim()
  if (!/^[0-9]{1,2}$/.test(text)) return null
  const value = Number(text)
  return value >= 1 && value <= 99 ? value : null
}

const changed = computed(() => !editing.value || form.name.trim() !== props.position?.name || form.code !== props.position?.code || parsedLevel() !== props.position?.level)

function validate(): boolean {
  const name = form.name.trim()
  errors.name = name === '' ? t('organization.nameRequired') : name.length > 255 ? t('organization.nameTooLong') : undefined
  errors.code = ORGANIZATION_CODE_PATTERN.test(form.code) ? undefined : t('organization.codeInvalid')
  errors.level = parsedLevel() === null ? t('organization.levelInvalid') : undefined
  return errors.name === undefined && errors.code === undefined && errors.level === undefined
}

// Someone deleted it while the dialog was open: not an error, the list only has to catch up.
async function gone(name: string): Promise<void> {
  open.value = false
  toast.info(t('organization.positionGone', { name }))
  await client.invalidateQueries({ queryKey: ['positions'] })
}

async function submit(): Promise<void> {
  formError.value = null
  if (pending.value || !changed.value || !validate()) return
  const name = form.name.trim()
  const level = parsedLevel() as number
  try {
    if (props.position != null) {
      const changes: { name?: string; code?: string; level?: number } = {}
      if (name !== props.position.name) changes.name = name
      if (form.code !== props.position.code) changes.code = form.code
      if (level !== props.position.level) changes.level = level
      await update.mutateAsync({ id: props.position.id, changes })
    } else {
      await create.mutateAsync({ name, code: form.code, level })
    }
    open.value = false
    emit('saved', name)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404 && props.position != null) return gone(props.position.name)
    const message = organizationErrorMessage(error, t)
    if (error.code === 'position_code_taken') errors.code = message ?? undefined
    else if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.name = error.fields.name?.[0]
      errors.code = error.fields.code?.[0]
      errors.level = error.fields.level?.[0]
      // A refusal no field took (a code this screen does not know) still gets said, in the dialog.
      if (errors.name === undefined && errors.code === undefined && errors.level === undefined) formError.value = t('organization.errorGeneric')
    } else if (error.status === 404 || error.status === 409) formError.value = t('organization.errorGeneric')
    // 401, 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="editing ? t('organization.editPosition') : t('organization.createPosition')" :description="editing ? undefined : t('organization.createPositionDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('organization.fieldPositionName')" :error="errors.name" required autocomplete="off" />
      <BaseInput
        :model-value="form.code"
        :label="t('organization.fieldPositionCode')"
        :hint="t('organization.codeHint')"
        :error="errors.code"
        required
        autocomplete="off"
        @update:model-value="form.code = $event.toUpperCase()"
      />
      <BaseInput v-model="form.level" :label="t('organization.fieldLevel')" :hint="t('organization.levelHint')" :error="errors.level" required inputmode="numeric" autocomplete="off" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="pending" :disabled="!changed">{{ editing ? t('organization.save') : t('organization.createPosition') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
