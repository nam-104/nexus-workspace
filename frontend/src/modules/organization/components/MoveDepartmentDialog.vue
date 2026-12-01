<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseSelect, { type SelectOption } from '@/components/ui/BaseSelect.vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useToast } from '@/composables/useToast'
import { useDepartmentMutations } from '@/modules/organization/composables/useDepartments'
import { flattenDepartments } from '@/modules/organization/departmentTree'
import { organizationErrorMessage } from '@/modules/organization/organizationErrors'
import type { DepartmentNode } from '@/modules/organization/types'
import { isApiError } from '@/services/http'

// Puts a department, with everything below it, under another one. The list offers every department but the department itself:
// a department below it is offered too, and the server's answer (department_cycle) is what explains why that cannot be.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ department: DepartmentNode; nodes: DepartmentNode[]; canRoot: boolean }>()
const emit = defineEmits<{ moved: [name: string] }>()

const { t } = useI18n()
const toast = useToast()
const client = useQueryClient()
const { move } = useDepartmentMutations()

const ROOT = '__root__'
const target = ref(ROOT)
const formError = ref<string | null>(null)

const current = computed(() => props.department.parent_id ?? ROOT)

// `immediate`: the page mounts the dialog already open, so there is no change of `open` to watch.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    target.value = current.value
    formError.value = null
  },
  { immediate: true },
)

const options = computed<SelectOption[]>(() => [
  ...(props.canRoot ? [{ value: ROOT, label: t('organization.noParent') }] : []),
  ...flattenDepartments(props.nodes)
    .filter(({ node }) => node.id !== props.department.id)
    .map(({ node, depth }) => ({ value: node.id, label: `${' '.repeat(depth)}${node.name} (${node.code})` })),
])

// The select shows nothing for a parent the person cannot see (a department below the top of their scope).
const changed = computed(() => target.value !== current.value)

async function submit(): Promise<void> {
  formError.value = null
  if (move.isPending.value || !changed.value) return
  try {
    await move.mutateAsync({ id: props.department.id, parentId: target.value === ROOT ? null : target.value })
    open.value = false
    emit('moved', props.department.name)
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Someone deleted it while the dialog was open: not an error, the tree only has to catch up.
      open.value = false
      toast.info(t('organization.departmentGone', { name: props.department.name }))
      await client.invalidateQueries({ queryKey: ['departments'] })
      return
    }
    const message = organizationErrorMessage(error, t)
    if (message !== null) formError.value = message
    else if (error.status === 422) formError.value = t('organization.errorMove')
    else if (error.status === 409) formError.value = t('organization.errorGeneric')
    // 401, 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('organization.moveTitle', { name: department.name })" :description="t('organization.moveDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <BaseSelect v-model="target" :label="t('organization.fieldNewParent')" :options="options" :hint="t('organization.moveHint')" />
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="move.isPending.value" :disabled="!changed">{{ t('organization.move') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
