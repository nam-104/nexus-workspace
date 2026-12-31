<script setup lang="ts">
import { computed, ref } from 'vue'
import { Plus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import { useTableQuery } from '@/composables/useTableQuery'
import TaskCreateDialog from '@/modules/projects/components/TaskCreateDialog.vue'
import { useSprintOptions } from '@/modules/projects/composables/useProjectParts'
import type { Project } from '@/modules/projects/types'

// The way to create tasks from the list and the board. They go into the sprint the address filters by, unless it is
// completed; until the sprints are known nobody can tell, so the button waits.
const props = defineProps<{ project: Project }>()

const { t } = useI18n()
const { filters } = useTableQuery({ filterable: ['sprint_id'] })
const { sprints, query } = useSprintOptions(() => props.project.id)
const sprint = computed(() => sprints.value.find(({ id, status }) => id === filters.value.sprint_id && status !== 'COMPLETED') ?? null)

const creating = ref(false)
</script>

<template>
  <BaseButton :disabled="query.isLoading.value" @click="creating = true">
    <Plus class="size-4" aria-hidden="true" />
    {{ t('tasks.create') }}
  </BaseButton>
  <TaskCreateDialog v-if="creating" v-model:open="creating" :project="project" :sprint="sprint" />
</template>
