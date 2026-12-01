<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { useToast } from '@/composables/useToast'
import { useDepartmentMutations } from '@/modules/organization/composables/useDepartments'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import { ORGANIZATION_CODE_PATTERN, organizationErrorMessage } from '@/modules/organization/organizationErrors'
import type { DepartmentNode } from '@/modules/organization/types'
import { isApiError } from '@/services/http'

// Creates a department (under `parentId`, or at the top when that is null) or, with `department`, changes its name and code.
// Where an existing department sits is changed by MoveDepartmentDialog. Only the fields that changed are sent.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{
  department?: DepartmentNode | null
  parentId?: string | null
  nodes: DepartmentNode[]
  // The person may make a department at the top: department.create reaches the whole workspace.
  canRoot: boolean
}>()
const emit = defineEmits<{ saved: [name: string] }>()

const { t } = useI18n()
const toast = useToast()
const client = useQueryClient()
const { create, update } = useDepartmentMutations()

// A select cannot hold an empty value, so "no parent" has a word of its own. Without the right to make a root there is no such
// choice: the parent starts empty and has to be picked.
const ROOT = '__root__'
const editing = computed(() => props.department != null)
const pending = computed(() => create.isPending.value || update.isPending.value)

const form = reactive({ name: '', code: '', parent: ROOT })
const errors = reactive<{ name?: string; code?: string; parent?: string }>({})
const formError = ref<string | null>(null)

// `immediate`: the page mounts the dialog for an existing department already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    form.name = props.department?.name ?? ''
    form.code = props.department?.code ?? ''
    form.parent = props.parentId ?? (props.canRoot ? ROOT : '')
    errors.name = undefined
    errors.code = undefined
    errors.parent = undefined
    formError.value = null
  },
  { immediate: true },
)

const parentOptions = computed<SelectOption[]>(() => [
  ...(props.canRoot ? [{ value: ROOT, label: t('organization.noParent') }] : []),
  ...flattenDepartments(props.nodes).map(({ node, depth }) => ({ value: node.id, label: `${' '.repeat(depth)}${node.name} (${node.code})` })),
])

const changed = computed(() => !editing.value || form.name.trim() !== props.department?.name || form.code !== props.department?.code)

function validate(): boolean {
  const name = form.name.trim()
  errors.name = name === '' ? t('organization.nameRequired') : name.length > 255 ? t('organization.nameTooLong') : undefined
  errors.code = ORGANIZATION_CODE_PATTERN.test(form.code) ? undefined : t('organization.codeInvalid')
  errors.parent = !editing.value && form.parent === '' ? t('organization.parentRequired') : undefined
  return errors.name === undefined && errors.code === undefined && errors.parent === undefined
}

// Someone deleted it while the dialog was open: not an error, the tree only has to catch up.
async function gone(name: string): Promise<void> {
  open.value = false
  toast.info(t('organization.departmentGone', { name }))
  await client.invalidateQueries({ queryKey: ['departments'] })
}

async function submit(): Promise<void> {
  formError.value = null
  if (pending.value || !changed.value || !validate()) return
  const name = form.name.trim()
  try {
    if (props.department != null) {
      const changes: { name?: string; code?: string } = {}
      if (name !== props.department.name) changes.name = name
      if (form.code !== props.department.code) changes.code = form.code
      await update.mutateAsync({ id: props.department.id, changes })
    } else {
      await create.mutateAsync({ name, code: form.code, parentId: form.parent === ROOT ? null : form.parent })
    }
    open.value = false
    emit('saved', name)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404 && props.department != null) return gone(props.department.name)
    const message = organizationErrorMessage(error, t)
    if (error.code === 'department_code_taken') errors.code = message ?? undefined
    else if (message !== null) formError.value = message
    else if (error.status === 422) {
      errors.name = error.fields.name?.[0]
      errors.code = error.fields.code?.[0]
      errors.parent = error.fields.parent_id?.[0]
      // A refusal no field took (a code this screen does not know) still gets said, in the dialog.
      if (errors.name === undefined && errors.code === undefined && errors.parent === undefined) formError.value = t('organization.errorGeneric')
    } else if (error.status === 404 || error.status === 409) formError.value = t('organization.errorGeneric')
    // 401, 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="editing ? t('organization.editDepartment') : t('organization.createDepartment')" :description="editing ? undefined : t('organization.createDepartmentDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseInput v-model="form.name" :label="t('organization.fieldName')" :error="errors.name" required autocomplete="off" />
      <BaseInput
        :model-value="form.code"
        :label="t('organization.fieldCode')"
        :hint="t('organization.codeHint')"
        :error="errors.code"
        required
        autocomplete="off"
        @update:model-value="form.code = $event.toUpperCase()"
      />
      <BaseSelect v-if="!editing" v-model="form.parent" :label="t('organization.fieldParent')" :options="parentOptions" :placeholder="t('organization.parentPlaceholder')" :error="errors.parent" required />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="pending" :disabled="!changed">{{ editing ? t('organization.save') : t('organization.createDepartment') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
