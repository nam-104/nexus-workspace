<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import BurndownChart from '@/modules/projects/components/sprints/BurndownChart.vue'
import { useBurndown } from '@/modules/projects/composables/useSprints'
import type { Sprint } from '@/modules/projects/types'

// The burndown of a sprint that has started: what is left now, and the chart once a day of the sprint has a number.
const props = defineProps<{ sprint: Sprint }>()

const { t } = useI18n()
const query = useBurndown(() => props.sprint.project_id, () => props.sprint.id)
const burndown = computed(() => query.data.value)
const hasDays = computed(() => burndown.value?.days.some(({ remaining }) => remaining !== null) ?? false)
// Also a sprint whose tasks were all taken out has a past worth a chart.
const hasTasks = computed(() => (burndown.value?.total ?? 0) > 0 || (burndown.value?.days.some(({ total }) => (total ?? 0) > 0) ?? false))
</script>

<template>
  <div v-if="burndown" class="flex flex-col gap-3">
    <p v-if="!hasTasks" class="text-base text-content-muted">{{ t('sprints.burndown.noTasks') }}</p>
    <template v-else>
      <p class="text-base font-medium text-content">{{ t(sprint.status === 'COMPLETED' ? 'sprints.burndown.leftAtEnd' : 'sprints.burndown.left', { remaining: burndown.remaining ?? 0, total: burndown.total ?? 0 }) }}</p>
      <BurndownChart v-if="hasDays" :name="sprint.name" :days="burndown.days" />
      <p v-else class="text-base text-content-muted">{{ t('sprints.burndown.noDays') }}</p>
    </template>
  </div>
  <p v-else-if="query.isError.value" class="flex flex-wrap items-center gap-2 text-sm text-danger-ink" role="alert">
    {{ t('sprints.burndown.loadFailed') }}
    <BaseButton variant="secondary" size="sm" @click="query.refetch()">{{ t('table.retry') }}</BaseButton>
  </p>
  <div v-else role="status" aria-busy="true" :aria-label="t('table.loading')"><BaseSkeleton shape="block" height="16rem" /></div>
</template>
