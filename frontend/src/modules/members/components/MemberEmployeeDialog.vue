<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link2, Unlink } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { confirm } from '@/composables/useConfirm'
import { useToast } from '@/composables/useToast'
import { useEmployeeList } from '@/modules/employees/composables/useEmployees'
import type { Employee } from '@/modules/employees/types'
import { useMemberMutations } from '@/modules/members/composables/useMembers'
import { memberErrorMessage } from '@/modules/members/memberErrors'
import type { Member } from '@/modules/members/types'
import { isApiError } from '@/services/http'

// The employee record a member is tied to. A member with no link finds an employee by name, code or e-mail and picks one; a member
// with a link can only have it removed (to change it, remove it first: the endpoint says the same). One to one, so an employee
// who already has a member, or has left, cannot be picked: the server refuses and the reason is said here.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ member: Member }>()

const { t } = useI18n()
const toast = useToast()
const { linkEmployee, unlinkEmployee } = useMemberMutations()

const PAGE_SIZE = 20
const FILTER_DELAY = 300
const text = ref('')
const query = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => (query.value = value.trim()), FILTER_DELAY)
})
onBeforeUnmount(() => clearTimeout(timer))

const linked = computed(() => props.member.employee_id !== null)
const name = computed(() => props.member.full_name || props.member.email)
const params = computed(() => {
  const base: Record<string, string | number> = { page: 1, per_page: PAGE_SIZE, sort: 'full_name' }
  if (query.value !== '') base['filter[q]'] = query.value
  return base
})
// Nothing is asked while the member is linked (the list is not shown then).
const list = useEmployeeList(params, () => open.value && !linked.value)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)

const busy = ref<string | null>(null)
const formError = ref<string | null>(null)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    text.value = ''
    query.value = ''
    formError.value = null
  },
  { immediate: true },
)

// 404 means the member left the workspace meanwhile; the mutation already made the list catch up.
function explain(error: unknown): void {
  if (!isApiError(error)) throw error
  if (error.status === 404) {
    toast.info(t('members.errorGone'))
    open.value = false
    return
  }
  formError.value = memberErrorMessage(error, t) ?? (error.status === 409 || error.status === 422 ? t('members.errorLinkSave') : null)
  // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
}

async function pick(employee: Employee): Promise<void> {
  if (busy.value !== null) return
  formError.value = null
  busy.value = employee.id
  try {
    await linkEmployee.mutateAsync({ userId: props.member.id, employeeId: employee.id })
    open.value = false
    toast.success(t('members.linked', { name: name.value, employee: employee.full_name }))
  } catch (error) {
    explain(error)
  } finally {
    busy.value = null
  }
}

async function unlink(): Promise<void> {
  if (unlinkEmployee.isPending.value) return
  formError.value = null
  const sure = await confirm({ title: t('members.unlinkTitle', { name: name.value }), message: t('members.unlinkMessage'), confirmLabel: t('members.unlinkConfirm'), danger: true })
  if (!sure) return
  try {
    await unlinkEmployee.mutateAsync(props.member.id)
    open.value = false
    toast.success(t('members.unlinked', { name: name.value }))
  } catch (error) {
    explain(error)
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('members.employeeTitle', { name })" :description="member.email" :close-label="t('common.close')">
    <div class="flex flex-col gap-4">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>

      <div v-if="linked" class="flex flex-col items-start gap-3">
        <p class="text-sm text-content-muted">{{ t('members.employeeLinked') }}</p>
        <BaseButton variant="secondary" :loading="unlinkEmployee.isPending.value" @click="unlink">
          <Unlink class="size-4" aria-hidden="true" />
          {{ t('members.unlink') }}
        </BaseButton>
      </div>

      <section v-else class="flex flex-col gap-3" :aria-label="t('members.employeePicker')">
        <p class="text-sm text-content-muted">{{ t('members.employeeHint') }}</p>
        <BaseInput v-model="text" type="search" :label="t('members.searchEmployee')" :placeholder="t('members.searchEmployeePlaceholder')" autocomplete="off" />
        <p v-if="list.isError.value" class="text-sm text-danger-ink" role="alert">
          {{ t('members.employeesLoadFailed') }}
          <button type="button" class="underline" @click="list.refetch()">{{ t('table.retry') }}</button>
        </p>
        <p v-else-if="!list.isFetching.value && rows.length === 0" class="text-sm text-content-muted">{{ t('members.noEmployeeFound') }}</p>
        <ul v-else class="flex max-h-64 flex-col divide-y divide-line overflow-y-auto" :aria-busy="list.isFetching.value">
          <li v-for="employee in rows" :key="employee.id" class="flex items-center justify-between gap-3 py-2">
            <div class="min-w-0">
              <div class="break-words font-medium">{{ employee.full_name }}</div>
              <div class="text-sm text-content-muted">{{ employee.employee_code }}</div>
            </div>
            <BaseButton
              variant="secondary"
              size="sm"
              :disabled="employee.status === 'TERMINATED'"
              :loading="busy === employee.id"
              :aria-label="employee.status === 'TERMINATED' ? t('members.employeeLeftOf', { name: employee.full_name }) : t('members.linkEmployeeOf', { name: employee.full_name })"
              @click="pick(employee)"
            >
              <Link2 v-if="employee.status !== 'TERMINATED'" class="size-4" aria-hidden="true" />
              {{ employee.status === 'TERMINATED' ? t('status.TERMINATED') : t('members.link') }}
            </BaseButton>
          </li>
        </ul>
        <p v-if="total > PAGE_SIZE" class="text-sm text-content-muted">{{ t('members.refineSearch', { count: PAGE_SIZE }) }}</p>
      </section>

      <div class="flex justify-end">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.close') }}</BaseButton>
      </div>
    </div>
  </BaseDialog>
</template>
