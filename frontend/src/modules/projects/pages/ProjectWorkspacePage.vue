<script setup lang="ts">
import { computed, ref } from 'vue'
import { Pencil, ShieldAlert, Trash2, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import BaseTabs from '@/components/ui/BaseTabs.vue'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import MembersPanel from '@/modules/projects/components/MembersPanel.vue'
import WorkspaceFormDialog from '@/modules/projects/components/WorkspaceFormDialog.vue'
import WorkspaceProjects from '@/modules/projects/components/WorkspaceProjects.vue'
import { useWorkspace, useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { useRemoveWorkspace } from '@/modules/projects/composables/useRemoveWorkspace'
import type { MemberPlace } from '@/modules/projects/memberPlaces'
import type { ProjectWorkspace } from '@/modules/projects/types'
import { isApiError } from '@/services/http'
import { formatDate } from '@/utils/formatDate'

// One project workspace: what it is, its projects and its people. The open tab is in the URL (?tab=members), and so are the
// page, sort and filters of the table in it: they belong to that table, so changing the tab drops them.
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const permission = usePermission()
const toast = useToast()

const id = computed(() => String(route.params.id))
const query = useWorkspace(id)
const { refresh, forget } = useWorkspaceMutations()

const workspace = computed(() => query.data.value ?? null)
const status = computed(() => (isApiError(query.error.value) ? query.error.value.status : null))
// A refusal answers for now, whatever was read before it: the person may just have been taken out of the workspace.
const notFound = computed(() => status.value === 404)
const forbidden = computed(() => status.value === 403)

const place = computed<MemberPlace>(() => ({ kind: 'workspace', id: id.value, name: workspace.value?.name ?? '', canManage: workspace.value?.abilities.manage_members ?? false }))

const canSeeProjects = computed(() => permission.can('project.view'))
const tabs = computed(() => [
  ...(canSeeProjects.value ? [{ value: 'projects', label: t('projectWorkspaces.tabProjects') }] : []),
  { value: 'members', label: t('projectWorkspaces.tabMembers') },
])
const tab = computed(() => (route.query.tab === 'members' || !canSeeProjects.value ? 'members' : 'projects'))
const setTab = (value: string) => router.push({ query: value === 'members' ? { tab: 'members' } : {} })

const editing = ref(false)
const toList = () => router.replace({ name: 'project-workspaces' })
const { askRemove, removing } = useRemoveWorkspace(toList)

// Deleted by someone else while the page was open.
function gone(current: ProjectWorkspace): void {
  toast.info(t('projectWorkspaces.gone', { name: current.name }))
  void leave()
}

async function leave(): Promise<void> {
  const left = id.value
  await toList()
  forget(left)
  await refresh()
}
</script>

<template>
  <EmptyState v-if="notFound || forbidden" :title="forbidden ? t('projectWorkspaces.forbiddenTitle') : t('projectWorkspaces.notFoundTitle')" :description="forbidden ? t('projectWorkspaces.forbiddenDescription') : t('projectWorkspaces.notFoundDescription')" :icon="forbidden ? ShieldAlert : undefined">
    <template #action>
      <RouterLink :to="{ name: 'project-workspaces' }" class="focus-ring rounded-sm font-medium text-primary hover:underline">{{ t('projectWorkspaces.back') }}</RouterLink>
    </template>
  </EmptyState>

  <template v-else-if="workspace !== null">
    <PageHeader :title="workspace.name" :breadcrumb="[{ label: t('menu.projectGroup') }, { label: t('menu.projectWorkspaces'), to: '/project-workspaces' }, { label: workspace.name }]">
      <template #actions>
        <BaseButton v-if="workspace.abilities.update" variant="secondary" @click="editing = true">
          <Pencil class="size-4" aria-hidden="true" />
          {{ t('projectWorkspaces.edit') }}
        </BaseButton>
        <BaseButton v-if="workspace.abilities.delete" variant="danger" :loading="removing" @click="askRemove(workspace)">
          <Trash2 v-if="!removing" class="size-4" aria-hidden="true" />
          {{ t('projectWorkspaces.delete') }}
        </BaseButton>
      </template>
    </PageHeader>

    <div class="mb-6 flex flex-col gap-3">
      <p v-if="workspace.description" class="max-w-prose break-words whitespace-pre-line text-base text-content">{{ workspace.description }}</p>
      <dl class="flex flex-wrap gap-x-8 gap-y-2 text-sm">
        <div class="flex gap-2">
          <dt class="text-content-muted">{{ t('projectWorkspaces.fieldCode') }}</dt>
          <dd class="font-medium break-all text-content">{{ workspace.code }}</dd>
        </div>
        <div class="flex gap-2">
          <dt class="text-content-muted">{{ t('projectWorkspaces.colCreated') }}</dt>
          <dd class="font-medium text-content">{{ formatDate(workspace.created_at) }}</dd>
        </div>
      </dl>
    </div>

    <BaseTabs :items="tabs" :model-value="tab" :label="t('projectWorkspaces.tabs')" @update:model-value="setTab">
      <template #projects><WorkspaceProjects :key="workspace.id" :workspace="workspace" /></template>
      <template #members><MembersPanel :key="workspace.id" :place="place" @left="leave" @gone="gone(workspace)" /></template>
    </BaseTabs>

    <WorkspaceFormDialog v-if="editing" v-model:open="editing" :workspace="workspace" @saved="toast.success(t('projectWorkspaces.saved', { name: $event.name }))" @gone="gone(workspace)" />
  </template>

  <EmptyState v-else-if="query.isError.value" :title="t('projectWorkspaces.oneLoadFailed')" :icon="TriangleAlert">
    <template #action><BaseButton variant="secondary" @click="query.refetch()">{{ t('table.retry') }}</BaseButton></template>
  </EmptyState>

  <div v-else class="flex flex-col gap-4" role="status" aria-busy="true" :aria-label="t('table.loading')">
    <BaseSkeleton width="16rem" height="2rem" />
    <BaseSkeleton width="24rem" height="1rem" />
    <BaseSkeleton shape="block" height="14rem" />
  </div>
</template>
