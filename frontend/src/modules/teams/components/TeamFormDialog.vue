<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { useToast } from '@/composables/useToast'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import type { DepartmentNode } from '@/modules/organization/types'
import { useTeamMutations } from '@/modules/teams/composables/useTeams'
import { teamErrorMessage } from '@/modules/teams/teamErrors'
import type { Team } from '@/modules/teams/types'
import { isApiError } from '@/services/http'

// Creates a team (a name and the department it belongs to for good) or, with `team`, renames it: the department is not
// asked again, because a team never moves.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ team?: Team | null; nodes?: DepartmentNode[] }>()
const emit = defineEmits<{ saved: [name: string] }>()

const { t } = useI18n()
const toast = useToast()
const client = useQueryClient()
const { create, rename } = useTeamMutations()

const MAX_NAME = 255
const editing = computed(() => props.team != null)
const pending = computed(() => create.isPending.value || rename.isPending.value)

const form = reactive({ name: '', departmentId: '' })
const errors = reactive<{ name?: string; departmentId?: string }>({})
const formError = ref<string | null>(null)

// `immediate`: the page mounts the dialog for an existing team already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    form.name = props.team?.name ?? ''
    form.departmentId = ''
    errors.name = undefined
    errors.departmentId = undefined
    formError.value = null
  },
  { immediate: true },
)

const departmentOptions = computed<SelectOption[]>(() =>
  flattenDepartments(props.nodes ?? []).map(({ node, depth }) => ({ value: node.id, label: `${'  '.repeat(depth)}${node.name} (${node.code})` })),
)

const hasControlCharacter = (text: string): boolean => [...text].some((char) => char.charCodeAt(0) < 32 || char.charCodeAt(0) === 127)
const changed = computed(() => !editing.value || form.name.trim() !== props.team?.name)

function validate(): boolean {
  const name = form.name.trim()
  errors.name = name === '' ? t('teams.nameRequired') : name.length > MAX_NAME ? t('teams.nameTooLong') : hasControlCharacter(name) ? t('teams.nameInvalid') : undefined
  errors.departmentId = editing.value || form.departmentId !== '' ? undefined : t('teams.departmentRequired')
  return errors.name === undefined && errors.departmentId === undefined
}

// Someone deleted it while the dialog was open: not an error, the list only has to catch up.
async function gone(name: string): Promise<void> {
  open.value = false
  toast.info(t('teams.gone', { name }))
  await client.invalidateQueries({ queryKey: ['teams'] })
}

async function submit(): Promise<void> {
  formError.value = null
  if (pending.value || !changed.value || !validate()) return
  const name = form.name.trim()
  try {
    if (props.team != null) await rename.mutateAsync({ id: props.team.id, name })
    else await create.mutateAsync({ name, departmentId: form.departmentId })
    open.value = false
    emit('saved', name)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404 && props.team != null) return gone(props.team.name)
    const message = teamErrorMessage(error, t)
    if (error.code === 'team_name_taken') errors.name = message ?? undefined
    else if (error.code === 'team_department_not_found') errors.departmentId = message ?? undefined
    else if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.name = error.fields.name?.[0]
      errors.departmentId = error.fields.department_id?.[0]
      // A refusal no box took still gets said, in the dialog.
      if (errors.name === undefined && errors.departmentId === undefined) formError.value = t('teams.errorGeneric')
    } else if (error.status === 404 || error.status === 409) formError.value = t('teams.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="editing ? t('teams.renameTitle') : t('teams.createTitle')" :description="editing ? undefined : t('teams.createDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('teams.fieldName')" :error="errors.name" required autocomplete="off" />
      <BaseSelect
        v-if="!editing"
        v-model="form.departmentId"
        :label="t('teams.fieldDepartment')"
        :options="departmentOptions"
        :placeholder="t('teams.departmentPlaceholder')"
        :hint="t('teams.departmentHint')"
        :error="errors.departmentId"
        required
      />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="pending" :disabled="!changed">{{ editing ? t('teams.save') : t('teams.create') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
