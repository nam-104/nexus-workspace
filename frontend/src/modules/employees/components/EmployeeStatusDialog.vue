<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { useToast } from '@/composables/useToast'
import { useEmployeeMutations } from '@/modules/employees/composables/useEmployees'
import { employeeErrorMessage } from '@/modules/employees/employeeErrors'
import { EMPLOYEE_STATUSES, type Employee, type EmployeeStatus } from '@/modules/employees/types'
import { isApiError } from '@/services/http'

// Changes the status of one employee. Ending the employment (TERMINATED) is not only a label: the server suspends the member of
// the workspace linked to the employee and revokes the integration tokens that member made, so the dialog says so before it is
// sent, and the other way round when a person comes back. The reason is kept in the audit log.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ employee: Employee }>()
const emit = defineEmits<{ saved: [name: string, status: EmployeeStatus] }>()

const { t } = useI18n()
const toast = useToast()
const client = useQueryClient()
const { changeStatus } = useEmployeeMutations()

const MAX_REASON = 500
const status = ref<EmployeeStatus>(props.employee.status)
const reason = ref('')
const reasonError = ref<string | null>(null)
const formError = ref<string | null>(null)

// `immediate`: the page mounts the dialog for one employee already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    status.value = props.employee.status
    reason.value = ''
    reasonError.value = null
    formError.value = null
  },
  { immediate: true },
)

const options = computed<SelectOption[]>(() => EMPLOYEE_STATUSES.map((value) => ({ value, label: t(`status.${value}`) })))
const changed = computed(() => status.value !== props.employee.status)
const leaving = computed(() => status.value === 'TERMINATED' && props.employee.status !== 'TERMINATED')
const returning = computed(() => props.employee.status === 'TERMINATED' && status.value !== 'TERMINATED')

function onStatus(value: string): void {
  status.value = value as EmployeeStatus
}

async function submit(): Promise<void> {
  formError.value = null
  reasonError.value = null
  if (changeStatus.isPending.value || !changed.value) return
  const text = reason.value.trim()
  if (text.length > MAX_REASON) {
    reasonError.value = t('employees.errorReasonTooLong')
    return
  }
  try {
    await changeStatus.mutateAsync({ id: props.employee.id, status: status.value, reason: text === '' ? null : text })
    open.value = false
    emit('saved', props.employee.full_name, status.value)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Somebody deleted the employee while the dialog was open: not an error, the list only has to catch up.
      open.value = false
      toast.info(t('employees.gone', { name: props.employee.full_name }))
      await client.invalidateQueries({ queryKey: ['employees'] })
      return
    }
    const message = employeeErrorMessage(error, t)
    if (message !== null) formError.value = message
    else if (error.status === 422) formError.value = error.fields.reason?.[0] ?? t('employees.errorGeneric')
    else if (error.status === 409) formError.value = t('employees.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('employees.statusTitle', { name: employee.full_name })" :description="t('employees.statusDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseSelect :label="t('employees.fieldStatus')" :options="options" :model-value="status" @update:model-value="onStatus" />
      <p v-if="leaving" class="flex items-start gap-2 rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="note">
        <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <span>{{ t('employees.leavingWarning') }}</span>
      </p>
      <p v-if="returning" class="rounded-md border border-info bg-info-soft px-3 py-2 text-sm text-info-ink" role="note">{{ t('employees.returningNote') }}</p>
      <BaseInput v-model="reason" :label="t('employees.fieldReason')" :hint="t('employees.reasonHint')" :error="reasonError ?? undefined" autocomplete="off" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :variant="leaving ? 'danger' : 'primary'" :loading="changeStatus.isPending.value" :disabled="!changed">{{ t('employees.statusSave') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
