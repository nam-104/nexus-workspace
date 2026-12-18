<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { CircleCheck, Plus, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSwitch from '@/components/ui/BaseSwitch.vue'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import { useRoleList } from '@/modules/authorization/composables/useRoles'
import { permissionLabelKey } from '@/modules/authorization/permissionText'
import { missingPermissions } from '@/modules/authorization/roleErrors'
import { useInvitationMutations } from '@/modules/members/composables/useInvitations'
import { invitationErrorMessage } from '@/modules/members/invitationErrors'
import { memberErrorMessage } from '@/modules/members/memberErrors'
import type { InvitationBody } from '@/modules/members/types'
import { isApiError } from '@/services/http'

// Invites several people at once: a row each (address and name), up to MAX_ROWS. The API takes one address per call, so the rows go
// one after the other and each says how it went; the ones that were sent stay shown as sent and are not sent again, the others can
// be corrected and sent with one more click. What the same invitation may also do depends on the person: roles (role.assign, and
// role.view to list them) and linking the employee who has the same address (member.update and employee.view).
const open = defineModel<boolean>('open', { required: true })

const MAX_ROWS = 20
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
// The API refuses control characters in a name.
const hasControl = (text: string): boolean => [...text].some((char) => char.charCodeAt(0) < 32 || char.charCodeAt(0) === 127)

interface Row {
  key: number
  email: string
  fullName: string
  state: 'idle' | 'sent' | 'failed' | 'skipped'
  error: string | null
}

const { t, te } = useI18n()
const toast = useToast()
const permission = usePermission()
const { invite } = useInvitationMutations()

const canPickRoles = computed(() => permission.can('role.assign') && permission.can('role.view'))
const canLink = computed(() => permission.can('member.update') && permission.can('employee.view'))
const roles = useRoleList({ per_page: 100, sort: 'name' }, () => open.value && canPickRoles.value)
const offered = computed(() => (roles.data.value?.data ?? []).filter((role) => role.code !== 'owner'))

let nextKey = 0
const newRow = (): Row => ({ key: nextKey++, email: '', fullName: '', state: 'idle', error: null })
const rows = ref<Row[]>([newRow()])
const chosen = ref<Set<string>>(new Set())
const linkByEmail = ref(false)
const formError = ref<string | null>(null)
const exceeds = ref<string[]>([])
const sending = ref(false)

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    rows.value = [newRow()]
    chosen.value = new Set()
    linkByEmail.value = false
    formError.value = null
    exceeds.value = []
  },
  { immediate: true },
)

const pending = computed(() => rows.value.filter((row) => row.state !== 'sent'))
const sentCount = computed(() => rows.value.filter((row) => row.state === 'sent').length)
const canAdd = computed(() => rows.value.length < MAX_ROWS && !sending.value)

function addRow(): void {
  if (canAdd.value) rows.value = [...rows.value, newRow()]
}

function removeRow(key: number): void {
  rows.value = rows.value.filter((row) => row.key !== key)
}

function toggle(id: string, on: boolean): void {
  const next = new Set(chosen.value)
  if (on) next.add(id)
  else next.delete(id)
  chosen.value = next
}

const label = (code: string) => (te(`permissionLabels.${permissionLabelKey(code)}`) ? t(`permissionLabels.${permissionLabelKey(code)}`) : code)

// Looks at every row that is still to be sent; true when all of them are fit to go.
function validate(): boolean {
  const seen = new Set<string>()
  let ok = true
  for (const row of pending.value) {
    const email = row.email.trim().toLowerCase()
    row.error = null
    if (email === '' || !EMAIL.test(email)) row.error = t('invitations.emailInvalid')
    else if (seen.has(email)) row.error = t('invitations.emailDuplicate')
    else if (row.fullName.trim() === '') row.error = t('invitations.nameRequired')
    else if (hasControl(row.fullName)) row.error = t('invitations.nameInvalid')
    seen.add(email)
    if (row.error !== null) {
      row.state = 'failed'
      ok = false
    }
  }
  return ok
}

function bodyOf(row: Row): InvitationBody {
  const body: InvitationBody = { email: row.email.trim().toLowerCase(), full_name: row.fullName.trim() }
  if (canPickRoles.value && chosen.value.size > 0) body.role_ids = [...chosen.value]
  if (canLink.value && linkByEmail.value) body.link_employee_by_email = true
  return body
}

async function submit(): Promise<void> {
  if (sending.value || pending.value.length === 0) return
  formError.value = null
  exceeds.value = []
  if (!validate()) return
  sending.value = true
  try {
    const todo = pending.value
    for (const [index, row] of todo.entries()) {
      try {
        await invite.mutateAsync(bodyOf(row))
        row.state = 'sent'
        row.error = null
      } catch (error) {
        if (!isApiError(error)) throw error
        if (error.status === 429) {
          // The sending is limited per minute: what is left waits, and is sent with the next click.
          for (const rest of todo.slice(index)) rest.state = 'skipped'
          formError.value = t('invitations.errorThrottled')
          return
        }
        exceeds.value = missingPermissions(error)
        const fields = error.fields
        const reason = fields.email?.[0] ?? fields.full_name?.[0] ?? null
        const general = memberErrorMessage(error, t) ?? invitationErrorMessage(error, t)
        // A refusal of the roles or of the workspace is the same for every row: it is said once and the rest are not tried.
        if (error.code === 'role_exceeds_your_permissions' || error.code === 'role_owner_only' || error.code === 'owner_role_not_assignable' || error.code === 'invitation_limit_reached') {
          for (const rest of todo.slice(index)) rest.state = 'skipped'
          formError.value = general
          return
        }
        row.state = 'failed'
        row.error = reason ?? general ?? t('invitations.errorSave')
        // Server trouble and a lost network were announced by the shared hooks; the next rows would meet the same.
        if (error.status >= 500 || error.status === 0) {
          for (const rest of todo.slice(index + 1)) rest.state = 'skipped'
          return
        }
      }
    }
  } finally {
    sending.value = false
  }
  if (pending.value.length === 0) {
    open.value = false
    toast.success(t('invitations.sent', { count: sentCount.value }))
  }
}

const submitLabel = computed(() => t('invitations.send', { count: pending.value.length }))
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('invitations.inviteTitle')" :description="t('invitations.inviteHint', { max: MAX_ROWS })" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div v-if="formError || exceeds.length > 0" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">
        <p v-if="formError">{{ formError }}</p>
        <ul v-if="exceeds.length > 0" class="mt-1 list-disc pl-5">
          <li v-for="code in exceeds" :key="code">{{ label(code) }}</li>
        </ul>
      </div>
      <p v-if="sentCount > 0 && pending.length > 0" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="status">
        {{ t('invitations.partial', { sent: sentCount, left: pending.length }) }}
      </p>

      <ul class="m-0 flex max-h-80 list-none flex-col gap-3 overflow-y-auto p-0">
        <li v-for="(row, index) in rows" :key="row.key" class="flex flex-col gap-2 rounded-lg border border-line p-3">
          <div v-if="row.state === 'sent'" class="flex items-center gap-2 text-sm text-success-ink">
            <CircleCheck class="size-4 shrink-0" aria-hidden="true" />
            <span class="break-all">{{ t('invitations.rowSent', { email: row.email.trim().toLowerCase() }) }}</span>
          </div>
          <template v-else>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
              <BaseInput v-model="row.email" type="email" :label="t('invitations.emailOf', { n: index + 1 })" autocomplete="off" :disabled="sending" required />
              <BaseInput v-model="row.fullName" :label="t('invitations.nameOf', { n: index + 1 })" autocomplete="off" :disabled="sending" required />
            </div>
            <div class="flex items-start justify-between gap-2">
              <p v-if="row.error" class="text-sm text-danger-ink" role="alert">{{ row.error }}</p>
              <p v-else-if="row.state === 'skipped'" class="text-sm text-content-muted">{{ t('invitations.rowSkipped') }}</p>
              <span v-else />
              <BaseIconButton v-if="rows.length > 1" :icon="Trash2" size="sm" :disabled="sending" :aria-label="t('invitations.removeRow', { n: index + 1 })" @click="removeRow(row.key)" />
            </div>
          </template>
        </li>
      </ul>

      <BaseButton variant="secondary" class="self-start" :disabled="!canAdd" @click="addRow">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('invitations.addRow') }}
      </BaseButton>
      <p v-if="rows.length >= MAX_ROWS" class="text-sm text-content-muted">{{ t('invitations.maxRows', { max: MAX_ROWS }) }}</p>

      <fieldset v-if="canPickRoles" class="m-0 flex min-w-0 flex-col gap-3 border-0 p-0">
        <legend class="mb-2 text-sm text-content-muted">{{ t('invitations.rolesHint') }}</legend>
        <p v-if="roles.isError.value" class="text-sm text-danger-ink" role="alert">
          {{ t('members.rolesLoadFailed') }}
          <button type="button" class="underline" @click="roles.refetch()">{{ t('table.retry') }}</button>
        </p>
        <BaseSwitch
          v-for="role in offered"
          :key="role.id"
          :label="role.name"
          :model-value="chosen.has(role.id)"
          :disabled="sending || (role.code === 'admin' && !permission.isOwner)"
          :hint="role.code === 'admin' && !permission.isOwner ? t('members.adminOwnerOnly') : undefined"
          @update:model-value="toggle(role.id, $event)"
        />
      </fieldset>

      <BaseSwitch v-if="canLink" v-model="linkByEmail" :label="t('invitations.linkByEmail')" :hint="t('invitations.linkByEmailHint')" :disabled="sending" />

      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="sending" :disabled="pending.length === 0">{{ submitLabel }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
