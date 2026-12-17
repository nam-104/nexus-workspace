<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { Save, UserRoundX } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import { useEmployee, useEmployeeMutations } from '@/modules/employees/composables/useEmployees'
import { employeeErrorMessage, refusedFields } from '@/modules/employees/employeeErrors'
import { changesBody, createBody, emptyForm, formFromEmployee, validateForm, type EmployeeFormValues, type FormErrors, type WritableGroups } from '@/modules/employees/employeeForm'
import { useDepartmentTree } from '@/modules/organization/composables/useDepartments'
import { usePositionList } from '@/modules/organization/composables/usePositions'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import { isApiError } from '@/services/http'

// Creates an employee (/employees/new) or changes one (/employees/:id/edit). The boxes of a confidential group are there only
// for a person who holds its `.update` permission, and a change sends only the boxes that differ from what was loaded, so a
// group the person may not write is never named in a request. Leaving with unsaved boxes asks first.
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const permission = usePermission()
const toast = useToast()
const { create, update } = useEmployeeMutations()

const id = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const editing = computed(() => id.value !== null)

const groups = computed<WritableGroups>(() => ({
  salary: permission.can('employee.salary.update'),
  contract: permission.can('employee.contract.update'),
  personal_data: permission.can('employee.personal_data.update'),
}))
// A person may write a group they cannot read (the endpoint allows it): its boxes start empty and say so.
const blind = computed(() => ({
  salary: groups.value.salary && !permission.can('employee.salary.view'),
  contract: groups.value.contract && !permission.can('employee.contract.view'),
  personal_data: groups.value.personal_data && !permission.can('employee.personal_data.view'),
}))

const detail = useEmployee(id)
const canSeeDepartments = computed(() => permission.can('department.view'))
const canSeePositions = computed(() => permission.can('position.view'))
const departments = useDepartmentTree(canSeeDepartments)
// A position list has no "all" call: the largest page the API gives is enough for a workspace's job titles.
const positions = usePositionList({ page: 1, per_page: 100, sort: 'name' }, canSeePositions)

const NONE = '__none__'
const INDENT = '  '
const departmentOptions = computed<SelectOption[]>(() => [
  { value: NONE, label: t('employees.noDepartment') },
  ...flattenDepartments(departments.data.value ?? []).map(({ node, depth }) => ({ value: node.id, label: `${INDENT.repeat(depth)}${node.name} (${node.code})` })),
])
const positionOptions = computed<SelectOption[]>(() => [{ value: NONE, label: t('employees.noPosition') }, ...(positions.data.value?.data ?? []).map((position) => ({ value: position.id, label: position.name }))])

const values = reactive<EmployeeFormValues>(emptyForm())
const initial = ref<EmployeeFormValues>(emptyForm())
const errors = reactive<FormErrors>({})
const formError = ref<string | null>(null)
const saved = ref(false)

function load(next: EmployeeFormValues): void {
  Object.assign(values, next)
  initial.value = { ...next }
}

// An employee to change starts from what the server sent, once; a refresh of the cache never overwrites what is being typed.
const loaded = ref(false)
watch(
  () => detail.data.value,
  (employee) => {
    if (employee === undefined || loaded.value) return
    loaded.value = true
    load(formFromEmployee(employee))
  },
  { immediate: true },
)

const today = () => new Date().toISOString().slice(0, 10)
const pending = computed(() => create.isPending.value || update.isPending.value)
const body = computed(() => (editing.value ? changesBody(initial.value, values, groups.value) : createBody(values, groups.value)))
const dirty = computed(() => (editing.value ? Object.keys(body.value).length > 0 : JSON.stringify(values) !== JSON.stringify(emptyForm())))
// Saving a change that changes nothing is pointless; a new employee is saved from the first box on (the required ones are checked).
const canSave = computed(() => !pending.value && (editing.value ? dirty.value : true))

const notFound = computed(() => editing.value && isApiError(detail.error.value) && detail.error.value.status === 404)
const loadFailed = computed(() => editing.value && detail.isError.value && !notFound.value)
const ready = computed(() => !editing.value || (detail.isSuccess.value && loaded.value))

const text = (key: string | undefined): string | undefined => (key === undefined ? undefined : t(key))

// Server field names are the form's own, except the nested ones.
const FIELD_OF: Record<string, keyof EmployeeFormValues> = {
  'salary.amount': 'salary_amount',
  'salary.currency': 'salary_currency',
  salary: 'salary_amount',
  'contract.type': 'contract_type',
  'contract.start_date': 'contract_start_date',
  'contract.end_date': 'contract_end_date',
  contract: 'contract_type',
}
const known = (name: string): keyof EmployeeFormValues | null => (name in values ? (name as keyof EmployeeFormValues) : (FIELD_OF[name] ?? null))

function clearErrors(): void {
  for (const key of Object.keys(errors)) delete errors[key as keyof FormErrors]
  formError.value = null
}

const GROUP_LABEL = { salary: 'employees.groupSalary', contract: 'employees.groupContract', national_id: 'employees.groupPersonal', date_of_birth: 'employees.groupPersonal', address: 'employees.groupPersonal', bank_account: 'employees.groupPersonal' } as const

function showFailure(error: unknown): void {
  if (!isApiError(error)) throw error
  const refused = refusedFields(error)
  if (refused.length > 0) {
    const names = [...new Set(refused.map((field) => t(GROUP_LABEL[field as keyof typeof GROUP_LABEL] ?? 'employees.groupPersonal')))]
    formError.value = t('employees.errorFieldsRefused', { fields: names.join(', ') })
    return
  }
  const message = employeeErrorMessage(error, t)
  if (error.code === 'employee_code_taken') errors.employee_code = message ?? undefined
  else if (error.code === 'employee_email_taken') errors.email = message ?? undefined
  else if (error.code === 'national_id_taken') errors.national_id = message ?? undefined
  else if (error.code === 'department_not_found') errors.department_id = message ?? undefined
  else if (error.code === 'position_not_found') errors.position_id = message ?? undefined
  else if (message !== null) formError.value = message
  else if (error.status === 422) {
    let placed = false
    for (const [name, messages] of Object.entries(error.fields)) {
      const field = known(name)
      if (field !== null && messages[0] !== undefined) {
        errors[field] = messages[0]
        placed = true
      }
    }
    // A refusal no box took (a field this screen does not know) still gets said, above the form.
    if (!placed) formError.value = t('employees.errorGeneric')
  } else if (error.status === 409) formError.value = t('employees.errorGeneric')
  // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
}

async function submit(): Promise<void> {
  clearErrors()
  if (!canSave.value) return
  const found = validateForm(values, groups.value, today())
  for (const [field, key] of Object.entries(found)) errors[field as keyof FormErrors] = text(key)
  if (Object.keys(found).length > 0) return
  try {
    if (id.value === null) await create.mutateAsync(body.value)
    else await update.mutateAsync({ id: id.value, changes: body.value })
    saved.value = true
    toast.success(t(editing.value ? 'employees.updated' : 'employees.created', { name: values.full_name.trim() }))
    await router.push({ name: 'employees' })
  } catch (error) {
    if (isApiError(error) && error.status === 404 && editing.value) {
      // Somebody deleted the employee while the form was open: nothing is wrong with the form, the list has to catch up.
      saved.value = true
      toast.info(t('employees.gone', { name: values.full_name.trim() }))
      await router.push({ name: 'employees' })
      return
    }
    showFailure(error)
  }
}

async function cancel(): Promise<void> {
  await router.push({ name: 'employees' })
}

// A change that is not saved is not lost by a click on another link, a back button or a closed tab.
onBeforeRouteLeave(async () => {
  if (saved.value || !dirty.value) return true
  return confirm({ title: t('employees.unsavedTitle'), message: t('employees.unsavedMessage'), confirmLabel: t('employees.unsavedConfirm'), cancelLabel: t('employees.unsavedStay'), danger: true })
})

function warnBeforeUnload(event: BeforeUnloadEvent): void {
  if (dirty.value && !saved.value) event.preventDefault()
}

onMounted(() => window.addEventListener('beforeunload', warnBeforeUnload))
onBeforeUnmount(() => window.removeEventListener('beforeunload', warnBeforeUnload))

const setSelect = (field: 'department_id' | 'position_id', value: string): void => {
  values[field] = value === NONE ? '' : value
}

const title = computed(() => (editing.value ? t('employees.editTitle', { name: initial.value.full_name || '' }).trim() : t('employees.createTitle')))
const breadcrumb = computed(() => [{ label: t('menu.hr') }, { label: t('employees.title'), to: '/employees' }, { label: editing.value ? t('employees.editCrumb') : t('employees.createCrumb') }])
</script>

<template>
  <PageHeader :title="title" :description="editing ? t('employees.editSubtitle') : t('employees.createSubtitle')" :breadcrumb="breadcrumb" />

  <EmptyState v-if="notFound" :icon="UserRoundX" :title="t('employees.notFoundTitle')" :description="t('employees.notFoundDescription')">
    <template #action>
      <BaseButton variant="secondary" @click="cancel">{{ t('employees.backToList') }}</BaseButton>
    </template>
  </EmptyState>

  <div v-else-if="loadFailed" class="flex flex-col items-start gap-3" role="alert">
    <p class="text-base text-danger-ink">{{ t('employees.loadOneFailed') }}</p>
    <BaseButton variant="secondary" @click="detail.refetch()">{{ t('employees.retry') }}</BaseButton>
  </div>

  <div v-else-if="!ready" class="flex max-w-3xl flex-col gap-4" aria-busy="true">
    <BaseSkeleton shape="block" height="2.25rem" width="100%" />
    <BaseSkeleton shape="block" height="2.25rem" width="100%" />
    <BaseSkeleton shape="block" height="2.25rem" width="66%" />
  </div>

  <form v-else class="flex max-w-3xl flex-col gap-6 pb-24" novalidate @submit.prevent="submit">
    <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>

    <fieldset class="grid grid-cols-1 gap-4 sm:grid-cols-2">
      <legend class="mb-3 text-lg font-semibold">{{ t('employees.groupGeneral') }}</legend>
      <BaseInput v-model="values.employee_code" :label="t('employees.fieldCode')" :hint="t('employees.codeHint')" :error="errors.employee_code" required autocomplete="off" />
      <BaseInput v-model="values.full_name" :label="t('employees.fieldName')" :error="errors.full_name" required autocomplete="off" />
      <BaseInput v-model="values.email" type="email" :label="t('employees.fieldEmail')" :error="errors.email" required autocomplete="off" />
      <BaseInput v-model="values.phone" type="tel" :label="t('employees.fieldPhone')" :error="errors.phone" autocomplete="off" />
      <BaseInput v-model="values.joined_date" type="date" :label="t('employees.fieldJoined')" :error="errors.joined_date" />
      <BaseSelect v-if="canSeeDepartments" :label="t('employees.fieldDepartment')" :options="departmentOptions" :model-value="values.department_id || NONE" :error="errors.department_id" @update:model-value="setSelect('department_id', $event)" />
      <BaseSelect v-if="canSeePositions" :label="t('employees.fieldPosition')" :options="positionOptions" :model-value="values.position_id || NONE" :error="errors.position_id" @update:model-value="setSelect('position_id', $event)" />
    </fieldset>

    <fieldset v-if="groups.salary" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
      <legend class="mb-1 text-lg font-semibold">{{ t('employees.groupSalary') }}</legend>
      <p v-if="blind.salary" class="text-sm text-content-muted sm:col-span-2">{{ t('employees.blindHint') }}</p>
      <BaseInput v-model="values.salary_amount" :label="t('employees.fieldSalaryAmount')" :hint="t('employees.salaryAmountHint')" :error="errors.salary_amount" inputmode="numeric" autocomplete="off" />
      <BaseInput v-model="values.salary_currency" :label="t('employees.fieldSalaryCurrency')" :hint="t('employees.salaryCurrencyHint')" :error="errors.salary_currency" autocomplete="off" />
    </fieldset>

    <fieldset v-if="groups.contract" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
      <legend class="mb-1 text-lg font-semibold">{{ t('employees.groupContract') }}</legend>
      <p v-if="blind.contract" class="text-sm text-content-muted sm:col-span-2">{{ t('employees.blindHint') }}</p>
      <BaseInput v-model="values.contract_type" :label="t('employees.fieldContractType')" :hint="t('employees.contractTypeHint')" :error="errors.contract_type" class="sm:col-span-2" autocomplete="off" />
      <BaseInput v-model="values.contract_start_date" type="date" :label="t('employees.fieldContractStart')" :error="errors.contract_start_date" />
      <BaseInput v-model="values.contract_end_date" type="date" :label="t('employees.fieldContractEnd')" :error="errors.contract_end_date" />
    </fieldset>

    <fieldset v-if="groups.personal_data" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
      <legend class="mb-1 text-lg font-semibold">{{ t('employees.groupPersonal') }}</legend>
      <p v-if="blind.personal_data" class="text-sm text-content-muted sm:col-span-2">{{ t('employees.blindHint') }}</p>
      <BaseInput v-model="values.national_id" :label="t('employees.fieldNationalId')" :hint="t('employees.nationalIdHint')" :error="errors.national_id" inputmode="numeric" autocomplete="off" />
      <BaseInput v-model="values.date_of_birth" type="date" :label="t('employees.fieldBirth')" :error="errors.date_of_birth" />
      <BaseInput v-model="values.address" :label="t('employees.fieldAddress')" :error="errors.address" class="sm:col-span-2" autocomplete="off" />
      <BaseInput v-model="values.bank_account" :label="t('employees.fieldBankAccount')" :error="errors.bank_account" autocomplete="off" />
    </fieldset>

    <div class="sticky bottom-0 -mx-1 flex items-center justify-end gap-2 border-t border-line bg-surface px-1 py-3">
      <BaseButton variant="secondary" @click="cancel">{{ t('common.cancel') }}</BaseButton>
      <BaseButton type="submit" :loading="pending" :disabled="!canSave">
        <Save class="size-4" aria-hidden="true" />
        {{ editing ? t('employees.save') : t('employees.create') }}
      </BaseButton>
    </div>
  </form>
</template>
