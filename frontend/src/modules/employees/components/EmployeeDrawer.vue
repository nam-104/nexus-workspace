<script setup lang="ts">
import { computed } from 'vue'
import { Pencil } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDrawer from '@/components/ui/BaseDrawer.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { usePermission } from '@/composables/usePermission'
import { useEmployee } from '@/modules/employees/composables/useEmployees'
import type { Employee, EmployeeDetail } from '@/modules/employees/types'
import { statusVariant } from '@/types/status'
import { formatDate } from '@/utils/formatDate'

// A quick look at one employee from the list. The row already holds everything that is not confidential, so the server is asked
// again only for a person who may see a confidential field (and each such read is audited there): everyone else sees the row.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ employee: Employee; departmentName: string | null; positionName: string | null }>()
const emit = defineEmits<{ edit: [id: string] }>()

const { t } = useI18n()
const permission = usePermission()

const mayReadMore = computed(() => permission.canAny(['employee.salary.view', 'employee.contract.view', 'employee.personal_data.view']))
const detail = useEmployee(
  () => props.employee.id,
  () => open.value && mayReadMore.value,
)
const shown = computed<EmployeeDetail>(() => detail.data.value ?? props.employee)
const loading = computed(() => mayReadMore.value && detail.isFetching.value && detail.data.value === undefined)
const failed = computed(() => mayReadMore.value && detail.isError.value)
const canEdit = computed(() => permission.can('employee.update'))

const dash = '—'
const orDash = (value: string | null | undefined): string => (value === null || value === undefined || value === '' ? dash : value)
const dateOrDash = (value: string | null | undefined): string => (value === null || value === undefined || value === '' ? dash : formatDate(value))
const AMOUNT = new Intl.NumberFormat('vi-VN')

// A confidential field is absent for a person who may not see it, and null when nothing is recorded: only the first hides the row.
const hasSalary = computed(() => shown.value.salary !== undefined)
const hasContract = computed(() => shown.value.contract !== undefined)
const hasPersonal = computed(() => shown.value.national_id !== undefined || shown.value.date_of_birth !== undefined || shown.value.address !== undefined || shown.value.bank_account !== undefined)
</script>

<template>
  <BaseDrawer v-model:open="open" :title="employee.full_name" :description="employee.employee_code" :close-label="t('common.close')">
    <div v-if="loading" class="flex flex-col gap-3" aria-busy="true">
      <BaseSkeleton shape="block" height="1.5rem" width="100%" />
      <BaseSkeleton shape="block" height="1.5rem" width="80%" />
      <BaseSkeleton shape="block" height="1.5rem" width="60%" />
    </div>
    <template v-else>
      <p v-if="failed" class="mb-4 rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ t('employees.loadOneFailed') }}</p>

      <section class="flex flex-col gap-3">
        <h3 class="text-base font-semibold">{{ t('employees.groupGeneral') }}</h3>
        <dl class="grid grid-cols-[minmax(7rem,9rem)_1fr] gap-x-3 gap-y-2 text-base">
          <dt class="text-content-muted">{{ t('employees.colStatus') }}</dt>
          <dd><BaseStatus :variant="statusVariant(shown.status)" :label="t(`status.${shown.status}`)" /></dd>
          <dt class="text-content-muted">{{ t('employees.fieldEmail') }}</dt>
          <dd class="break-all">{{ orDash(shown.email) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldPhone') }}</dt>
          <dd>{{ orDash(shown.phone) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldDepartment') }}</dt>
          <dd>{{ orDash(departmentName) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldPosition') }}</dt>
          <dd>{{ orDash(positionName) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldJoined') }}</dt>
          <dd>{{ dateOrDash(shown.joined_date) }}</dd>
        </dl>
      </section>

      <section v-if="hasSalary" class="mt-5 flex flex-col gap-3">
        <h3 class="text-base font-semibold">{{ t('employees.groupSalary') }}</h3>
        <dl class="grid grid-cols-[minmax(7rem,9rem)_1fr] gap-x-3 gap-y-2 text-base">
          <dt class="text-content-muted">{{ t('employees.fieldSalaryAmount') }}</dt>
          <dd>{{ shown.salary ? `${AMOUNT.format(shown.salary.amount)} ${shown.salary.currency}` : dash }}</dd>
        </dl>
      </section>

      <section v-if="hasContract" class="mt-5 flex flex-col gap-3">
        <h3 class="text-base font-semibold">{{ t('employees.groupContract') }}</h3>
        <dl class="grid grid-cols-[minmax(7rem,9rem)_1fr] gap-x-3 gap-y-2 text-base">
          <dt class="text-content-muted">{{ t('employees.fieldContractType') }}</dt>
          <dd>{{ orDash(shown.contract?.type) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldContractStart') }}</dt>
          <dd>{{ dateOrDash(shown.contract?.start_date) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldContractEnd') }}</dt>
          <dd>{{ dateOrDash(shown.contract?.end_date) }}</dd>
        </dl>
      </section>

      <section v-if="hasPersonal" class="mt-5 flex flex-col gap-3">
        <h3 class="text-base font-semibold">{{ t('employees.groupPersonal') }}</h3>
        <dl class="grid grid-cols-[minmax(7rem,9rem)_1fr] gap-x-3 gap-y-2 text-base">
          <dt class="text-content-muted">{{ t('employees.fieldNationalId') }}</dt>
          <dd>{{ orDash(shown.national_id) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldBirth') }}</dt>
          <dd>{{ dateOrDash(shown.date_of_birth) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldAddress') }}</dt>
          <dd class="break-words">{{ orDash(shown.address) }}</dd>
          <dt class="text-content-muted">{{ t('employees.fieldBankAccount') }}</dt>
          <dd>{{ orDash(shown.bank_account) }}</dd>
        </dl>
      </section>

      <div v-if="canEdit" class="mt-6 flex justify-end">
        <BaseButton variant="secondary" @click="emit('edit', employee.id)">
          <Pencil class="size-4" aria-hidden="true" />
          {{ t('employees.edit') }}
        </BaseButton>
      </div>
    </template>
  </BaseDrawer>
</template>
