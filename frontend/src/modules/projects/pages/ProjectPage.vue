<script setup lang="ts">
import { computed, ref, type Component } from 'vue'
import { Archive, ArchiveRestore, ChevronDown, CircleCheck, CirclePause, CirclePlay, Ellipsis, Pencil, ShieldAlert, Trash2, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter, type LocationQueryRaw } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDropdown, { type DropdownItem } from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import BaseTabs from '@/components/ui/BaseTabs.vue'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import ProjectBoard from '@/modules/projects/components/board/ProjectBoard.vue'
import MembersPanel from '@/modules/projects/components/MembersPanel.vue'
import ProjectFormDialog from '@/modules/projects/components/ProjectFormDialog.vue'
import SprintsPanel from '@/modules/projects/components/sprints/SprintsPanel.vue'
import TaskCreateButton from '@/modules/projects/components/TaskCreateButton.vue'
import TaskList from '@/modules/projects/components/TaskList.vue'
import { useProjectActions } from '@/modules/projects/composables/useProjectActions'
import { useProject, useProjectMutations } from '@/modules/projects/composables/useProjects'
import { useWorkspaceOptions } from '@/modules/projects/composables/useProjectWorkspaces'
import type { MemberPlace } from '@/modules/projects/memberPlaces'
import { PROJECT_MOVES, type Project, type ProjectStatus } from '@/modules/projects/types'
import { isApiError } from '@/services/http'
import { statusVariant } from '@/types/status'
import { formatDate } from '@/utils/formatDate'

// One project: what it is and where it stands, then its tasks, sprints and people in tabs. What may be done is what the API
// says (abilities); an archived project is only looked at, restored or deleted. The open tab is in the URL (?tab=), and so
// are the filters of the tasks, which stay from tab to tab; the page and sort belong to one table and go with it.
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const permission = usePermission()
const toast = useToast()

const id = computed(() => String(route.params.id))
const query = useProject(id)
const { refresh, forget } = useProjectMutations()
const { names } = useWorkspaceOptions()

const project = computed(() => query.data.value ?? null)
const status = computed(() => (isApiError(query.error.value) ? query.error.value.status : null))
// A refusal answers for now, whatever was read before it: the person may just have been taken out of the project.
const notFound = computed(() => status.value === 404)
const forbidden = computed(() => status.value === 403)

const place = computed<MemberPlace>(() => ({ kind: 'project', id: id.value, name: project.value?.name ?? '', canManage: project.value?.abilities.manage_members ?? false }))

const FIRST = 'list'
const seesTasks = computed(() => permission.can('task.view'))
const tabs = computed(() => [
  ...(seesTasks.value ? [{ value: FIRST, label: t('projects.tabList') }, { value: 'board', label: t('projects.tabBoard') }] : []),
  { value: 'sprints', label: t('projects.tabSprints') },
  { value: 'members', label: t('projects.members') },
])
const tab = computed(() => tabs.value.find(({ value }) => value === route.query.tab)?.value ?? (seesTasks.value ? FIRST : 'members'))

function setTab(value: string): void {
  const query: LocationQueryRaw = Object.fromEntries(Object.entries(route.query).filter(([key]) => key.startsWith('filter[')))
  if (value !== FIRST) query.tab = value
  void router.push({ query })
}

const toList = () => router.replace({ name: 'projects' })
const { move, askArchive, bringBack, askRemove, busy } = useProjectActions(toList)

const ICONS: Partial<Record<ProjectStatus, Component>> = { ACTIVE: CirclePlay, ON_HOLD: CirclePause, COMPLETED: CircleCheck }
const moves = computed<DropdownItem[]>(() => {
  const current = project.value
  if (current === null || !current.abilities.update) return []
  // Going back to ACTIVE reads differently from each status: start, go on, open again.
  return PROJECT_MOVES[current.status].map((to) => ({ value: to, label: t(to === 'ACTIVE' ? `projects.moveFrom.${current.status}` : `projects.moveTo.${to}`), icon: ICONS[to] }))
})
const more = computed<DropdownItem[]>(() => [
  ...(project.value?.abilities.update ? [{ value: 'archive', label: t('projects.archive'), icon: Archive }] : []),
  ...(project.value?.abilities.delete ? [{ value: 'delete', label: t('projects.delete'), icon: Trash2, danger: true }] : []),
])

function choose(current: Project, action: string): void {
  if (action === 'archive') void askArchive(current)
  if (action === 'delete') void askRemove(current)
}

const editing = ref(false)

async function leave(): Promise<void> {
  const left = id.value
  await toList()
  forget(left)
  await refresh()
}

// Deleted by someone else while the page was open.
function gone(current: Project): void {
  toast.info(t('projects.gone', { name: current.name }))
  void leave()
}
</script>

<template>
  <EmptyState v-if="notFound || forbidden" :title="forbidden ? t('projects.forbiddenTitle') : t('projects.notFoundTitle')" :description="forbidden ? t('projects.forbiddenDescription') : t('projects.notFoundDescription')" :icon="forbidden ? ShieldAlert : undefined">
    <template #action>
      <RouterLink :to="{ name: 'projects' }" class="focus-ring rounded-sm font-medium text-primary hover:underline">{{ t('projects.back') }}</RouterLink>
    </template>
  </EmptyState>

  <template v-else-if="project !== null">
    <PageHeader :title="project.name" :breadcrumb="[{ label: t('menu.projectGroup') }, { label: t('menu.projects'), to: '/projects' }, { label: project.name }]">
      <template #actions>
        <BaseDropdown v-if="moves.length > 0" :items="moves" @select="move(project, $event as ProjectStatus)">
          <BaseButton variant="secondary" :loading="busy">
            {{ t('projects.changeStatus') }}
            <ChevronDown class="size-4" aria-hidden="true" />
          </BaseButton>
        </BaseDropdown>
        <BaseButton v-if="project.abilities.update" variant="secondary" @click="editing = true">
          <Pencil class="size-4" aria-hidden="true" />
          {{ t('projects.edit') }}
        </BaseButton>
        <BaseDropdown v-if="more.length > 0" :items="more" @select="choose(project, $event)">
          <BaseIconButton :icon="Ellipsis" :disabled="busy" :aria-label="t('projects.more')" />
        </BaseDropdown>
        <TaskCreateButton v-if="project.abilities.create_task && (tab === 'list' || tab === 'board')" :key="project.id" :project="project" :board="tab === 'board'" />
      </template>
    </PageHeader>

    <div v-if="project.status === 'ARCHIVED'" class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-md border border-line bg-surface-muted px-4 py-3">
      <p class="flex items-start gap-2 text-base text-content">
        <Archive class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        {{ project.status_before_archive ? t('projects.archivedNotice', { status: t(`status.${project.status_before_archive}`) }) : t('projects.archivedNoticePlain') }}
      </p>
      <BaseButton v-if="project.abilities.restore" variant="secondary" size="sm" :loading="busy" @click="bringBack(project)">
        <ArchiveRestore v-if="!busy" class="size-4" aria-hidden="true" />
        {{ t('projects.restore') }}
      </BaseButton>
    </div>

    <div class="mb-6 flex flex-col gap-3">
      <p v-if="project.description" class="max-w-prose break-words whitespace-pre-line text-base text-content">{{ project.description }}</p>
      <dl class="flex flex-wrap items-center gap-x-8 gap-y-2 text-sm">
        <div class="flex items-center gap-2">
          <dt class="text-content-muted">{{ t('projects.colStatus') }}</dt>
          <dd><BaseStatus :variant="statusVariant(project.status)" :label="t(`status.${project.status}`)" /></dd>
        </div>
        <div class="flex gap-2">
          <dt class="text-content-muted">{{ t('projects.fieldCode') }}</dt>
          <dd class="font-medium break-all text-content">{{ project.code }}</dd>
        </div>
        <div v-if="names.has(project.workspace_id)" class="flex gap-2">
          <dt class="shrink-0 text-content-muted">{{ t('projects.colWorkspace') }}</dt>
          <dd><RouterLink :to="{ name: 'project-workspace', params: { id: project.workspace_id } }" class="focus-ring rounded-sm font-medium break-words text-primary hover:underline">{{ names.get(project.workspace_id) }}</RouterLink></dd>
        </div>
        <div class="flex gap-2">
          <dt class="text-content-muted">{{ t('projects.colCreated') }}</dt>
          <dd class="font-medium text-content">{{ formatDate(project.created_at) }}</dd>
        </div>
      </dl>
    </div>

    <BaseTabs :items="tabs" :model-value="tab" :label="t('projects.tabs')" @update:model-value="setTab">
      <template #list><TaskList :key="project.id" :project="project" /></template>
      <template #board><ProjectBoard :key="project.id" :project="project" /></template>
      <template #sprints><SprintsPanel :key="project.id" :project="project" /></template>
      <template #members>
        <MembersPanel :key="project.id" :place="place" @left="leave" @gone="gone(project)">
          <template #add-hint>
            <p class="text-sm text-content-muted">
              {{ t('projects.addFromWorkspace') }}
              <RouterLink v-if="names.has(project.workspace_id)" :to="{ name: 'project-workspace', params: { id: project.workspace_id }, query: { tab: 'members' } }" class="focus-ring rounded-sm font-medium text-primary hover:underline">{{ t('projects.openWorkspaceMembers') }}</RouterLink>
            </p>
          </template>
        </MembersPanel>
      </template>
    </BaseTabs>

    <ProjectFormDialog v-if="editing" v-model:open="editing" :project="project" @saved="toast.success(t('projects.saved', { name: $event.name }))" @gone="gone(project)" />
  </template>

  <EmptyState v-else-if="query.isError.value" :title="t('projects.oneLoadFailed')" :icon="TriangleAlert">
    <template #action><BaseButton variant="secondary" @click="query.refetch()">{{ t('table.retry') }}</BaseButton></template>
  </EmptyState>

  <div v-else class="flex flex-col gap-4" role="status" aria-busy="true" :aria-label="t('table.loading')">
    <BaseSkeleton width="16rem" height="2rem" />
    <BaseSkeleton width="24rem" height="1rem" />
    <BaseSkeleton shape="block" height="14rem" />
  </div>
</template>
