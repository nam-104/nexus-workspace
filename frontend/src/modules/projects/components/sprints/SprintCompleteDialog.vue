<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import { useBurndown, useSprintMutations } from '@/modules/projects/composables/useSprints'
import { sprintErrorMessage } from '@/modules/projects/projectErrors'
import type { Sprint } from '@/modules/projects/types'
import { isApiError, type ApiError } from '@/services/http'

// Completes the running sprint. Where its unfinished tasks go is asked and never chosen beforehand: it may move many at
// once. The count is the burndown's, which knows also the tasks the person does not see. The page mounts it anew each time.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ sprint: Sprint }>()
const emit = defineEmits<{ completed: []; refused: [error: ApiError] }>()

const BACKLOG = 'backlog'

const { t } = useI18n()
const { sprints, names } = useSprintOptions(() => props.sprint.project_id)
const { complete, refresh } = useSprintMutations(() => props.sprint.project_id)
const burndown = useBurndown(() => props.sprint.project_id, () => props.sprint.id)

// Null when it could not be counted: then the question is asked all the same.
const left = computed(() => (burndown.isError.value ? null : (burndown.data.value?.remaining ?? null)))
const counting = computed(() => burndown.isFetching.value && !complete.isPending.value)
const asks = computed(() => left.value !== 0)

const target = ref('')
const error = ref<string | undefined>()
const options = computed(() => [
  { value: BACKLOG, label: t('tasks.backlog') },
  ...sprints.value
    .filter(({ status }) => status === 'PLANNED')
    .sort((a, b) => a.start_date.localeCompare(b.start_date))
    .map(({ id, name }) => ({ value: id, label: name })),
])

function choose(value: string): void {
  target.value = value
  error.value = undefined
}

async function submit(): Promise<void> {
  if (complete.isPending.value || counting.value) return
  if (asks.value && target.value === '') {
    error.value = t('sprints.targetRequired')
    return
  }
  try {
    await complete.mutateAsync({ id: props.sprint.id, targetId: !asks.value || target.value === BACKLOG ? null : target.value })
    open.value = false
    emit('completed')
  } catch (failure) {
    if (!isApiError(failure)) throw failure
    if (failure.code === 'sprint_target_invalid') {
      target.value = ''
      error.value = sprintErrorMessage(failure, names.value, t) ?? undefined
      void refresh()
    } else if (failure.status === 404 || failure.status === 409 || failure.status === 422) {
      open.value = false
      emit('refused', failure)
    }
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('sprints.completeTitle', { name: sprint.name })" :description="t('sprints.completeDescription')" :close-label="t('common.close')">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div v-if="counting" role="status" aria-busy="true" :aria-label="t('sprints.counting')"><BaseSkeleton shape="block" height="5rem" /></div>
      <template v-else>
        <p class="text-base text-content">{{ left === null ? t('sprints.leftUnknown') : left === 0 ? t('sprints.leftNone') : t('sprints.leftCount', { count: left }) }}</p>
        <BaseSelect v-if="asks" :model-value="target" :label="t('sprints.fieldTarget')" :options="options" :placeholder="t('sprints.targetPlaceholder')" :error="error" required @update:model-value="choose" />
      </template>
      <div class="flex justify-end gap-2">
        <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton type="submit" :loading="complete.isPending.value" :disabled="counting">{{ t('sprints.complete') }}</BaseButton>
      </div>
    </form>
  </BaseDialog>
</template>
