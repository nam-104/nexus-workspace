<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { ChevronsDownUp, ChevronsUpDown, FolderPlus, FolderTree, Info, SearchX, TriangleAlert } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseTabs, { type TabItem } from '@/components/ui/BaseTabs.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import DepartmentFormDialog from '@/modules/organization/components/DepartmentFormDialog.vue'
import DepartmentTree from '@/modules/organization/components/DepartmentTree.vue'
import OrgChart from '@/modules/organization/components/OrgChart.vue'
import MoveDepartmentDialog from '@/modules/organization/components/MoveDepartmentDialog.vue'
import { useDepartmentMutations, useDepartmentTree } from '@/modules/organization/composables/useDepartments'
import { branchIds, branchIdsFromDepth, filterDepartments, flattenDepartments } from '@/modules/organization/departmentTree'
import { organizationErrorMessage } from '@/modules/organization/organizationErrors'
import type { DepartmentNode } from '@/modules/organization/types'
import { isApiError } from '@/services/http'

// The departments of the workspace as a tree that can be searched, with what the person may do to each one. The tree shows
// only what the scope of department.view reaches; a narrower scope than the whole workspace says so above the tree.
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const permission = usePermission()
const toast = useToast()
const client = useQueryClient()

const query = useDepartmentTree()
const { remove } = useDepartmentMutations()

const nodes = computed(() => query.data.value ?? [])
const loadFailed = computed(() => query.isError.value)
const loading = computed(() => query.isPending.value)

const canCreate = computed(() => permission.can('department.create'))
const canUpdate = computed(() => permission.can('department.update'))
const canDelete = computed(() => permission.can('department.delete'))
// A department at the top needs the whole workspace; with a narrower scope the person can only add and move below their own.
const canRootOnCreate = computed(() => permission.covers('department.create', 'TENANT'))
const canRootOnMove = computed(() => permission.covers('department.update', 'TENANT'))
const narrowScope = computed(() => !permission.covers('department.view', 'TENANT'))
// With a narrow scope and nothing in reach there is no parent to add under, so the button would lead nowhere.
const canStartCreate = computed(() => canCreate.value && (canRootOnCreate.value || nodes.value.length > 0))

// The search lives in the address (replaced, not pushed: a word per key must not fill the history), so F5 and a shared link keep it.
const SEARCH_DELAY = 300
const text = ref(typeof route.query.search === 'string' ? route.query.search : '')
const search = computed(() => text.value.trim())
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => {
    const next = { ...route.query }
    if (value.trim() === '') delete next.search
    else next.search = value.trim()
    void router.replace({ query: next })
  }, SEARCH_DELAY)
})
onBeforeUnmount(() => clearTimeout(timer))

const visible = computed(() => filterDepartments(nodes.value, search.value))

// What is open: the first level when the tree first arrives, then whatever the person opens and closes. A search opens every
// branch that leads to a match, so the matches are seen in their place.
const expanded = ref<string[]>([])
let seeded = false
watch(
  nodes,
  (list) => {
    if (seeded || list.length === 0) return
    seeded = true
    expanded.value = list.filter((node) => node.children.length > 0).map((node) => node.id)
  },
  { immediate: true },
)
watch(visible, (list) => {
  if (search.value !== '') expanded.value = [...new Set([...expanded.value, ...branchIds(list)])]
})
const openAll = () => (expanded.value = branchIds(nodes.value))
const closeAll = () => (expanded.value = [])

// Tree or chart: the address keeps which one (?view=chart; the tree is the default and leaves no mark), so F5 and a shared
// link land on the same view. The search belongs to the tree only.
const VIEWS = ['tree', 'chart'] as const
const view = computed(() => (route.query.view === 'chart' ? 'chart' : 'tree'))
const tabs = computed<TabItem[]>(() => [
  { value: 'tree', label: t('organization.tabTree') },
  { value: 'chart', label: t('organization.tabChart') },
])
function setView(value: string): void {
  if (!(VIEWS as readonly string[]).includes(value) || value === view.value) return
  const next = { ...route.query }
  if (value === 'chart') next.view = 'chart'
  else delete next.view
  void router.replace({ query: next })
}

// The chart starts closed from the third level down, so a deep company opens to its first levels; what the person closes or
// opens after that stays while they switch to the tree and back.
const CHART_OPEN_LEVELS = 2
const chartClosed = ref<string[]>([])
let chartSeeded = false
watch(
  nodes,
  (list) => {
    if (chartSeeded || list.length === 0) return
    chartSeeded = true
    chartClosed.value = branchIdsFromDepth(list, CHART_OPEN_LEVELS)
  },
  { immediate: true },
)
const chartOpenAll = () => (chartClosed.value = [])
const chartCloseAll = () => (chartClosed.value = branchIds(nodes.value))

const creatingUnder = ref<string | null>(null)
const creating = ref(false)
const editing = ref<DepartmentNode | null>(null)
const editOpen = ref(false)
const moving = ref<DepartmentNode | null>(null)
const moveOpen = ref(false)

// The menu of a row closes the moment an action is chosen, and with it the button that opened the dialog: left alone, the
// dialog would give the focus back to nothing and the keyboard user would start again from the top of the page. So the page
// remembers the row and puts the focus on its menu button when the dialog or the question is gone.
let returnTo: string | null = null
async function returnFocus(): Promise<void> {
  if (returnTo === null) return
  const id = returnTo
  await nextTick()
  const name = flattenDepartments(nodes.value).find(({ node }) => node.id === id)?.node.name
  const label = name === undefined ? null : t('organization.actionsOf', { name })
  const button = label === null ? undefined : [...document.querySelectorAll<HTMLElement>('button[aria-label]')].find((item) => item.getAttribute('aria-label') === label)
  // A department that is gone (deleted, or out of reach) has no row: the tree itself is the next best place.
  ;(button ?? document.querySelector<HTMLElement>('[role="treeitem"]'))?.focus()
}
watch([creating, editOpen, moveOpen], ([isCreating, isEditing, isMoving]) => {
  if (!isCreating && !isEditing && !isMoving) void returnFocus()
})

function startCreate(parent: DepartmentNode | null): void {
  returnTo = parent?.id ?? null
  creatingUnder.value = parent?.id ?? null
  creating.value = true
}

function startEdit(node: DepartmentNode): void {
  returnTo = node.id
  editing.value = node
  editOpen.value = true
}

function startMove(node: DepartmentNode): void {
  returnTo = node.id
  moving.value = node
  moveOpen.value = true
}

async function askRemove(node: DepartmentNode): Promise<void> {
  returnTo = node.id
  try {
    await ask(node)
  } finally {
    await returnFocus()
  }
}

async function ask(node: DepartmentNode): Promise<void> {
  const sure =await confirm({ title: t('organization.deleteDepartmentTitle', { name: node.name }), message: t('organization.deleteDepartmentMessage'), confirmLabel: t('organization.deleteDepartment'), danger: true })
  if (!sure) return
  try {
    await remove.mutateAsync(node.id)
    toast.success(t('organization.departmentDeleted', { name: node.name }))
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      // Someone else deleted it first: nothing is wrong, the tree only needs to catch up.
      toast.info(t('organization.departmentGone', { name: node.name }))
      await client.invalidateQueries({ queryKey: ['departments'] })
      return
    }
    const message = organizationErrorMessage(error, t)
    if (message !== null) toast.error(message)
  }
}
</script>

<template>
  <PageHeader :description="t('organization.departmentsSubtitle')">
    <template #actions>
      <BaseButton v-if="canStartCreate" @click="startCreate(null)">
        <FolderPlus class="size-4" aria-hidden="true" />
        {{ t('organization.createDepartment') }}
      </BaseButton>
    </template>
  </PageHeader>

  <p v-if="narrowScope && !loadFailed" class="mb-4 flex items-start gap-2 rounded-md border border-line bg-surface-muted px-3 py-2 text-sm text-content-muted">
    <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
    {{ t('organization.scopeNote') }}
  </p>

  <template v-if="loading">
    <p class="sr-only" role="status">{{ t('organization.loadingDepartments') }}</p>
    <div class="flex flex-col gap-2 rounded-lg border border-line bg-surface p-3" aria-busy="true">
      <BaseSkeleton v-for="row in 5" :key="row" shape="block" height="2.25rem" />
    </div>
  </template>

  <EmptyState v-else-if="loadFailed" :title="t('organization.loadFailedTitle')" :description="t('organization.departmentsLoadFailed')" :icon="TriangleAlert">
    <template #action><BaseButton variant="secondary" @click="query.refetch()">{{ t('organization.retry') }}</BaseButton></template>
  </EmptyState>

  <EmptyState v-else-if="nodes.length === 0" :title="t('organization.departmentsEmptyTitle')" :description="narrowScope ? t('organization.departmentsEmptyScoped') : t('organization.departmentsEmptyDescription')" :icon="FolderTree">
    <template v-if="canStartCreate" #action>
      <BaseButton @click="startCreate(null)">
        <FolderPlus class="size-4" aria-hidden="true" />
        {{ t('organization.createDepartment') }}
      </BaseButton>
    </template>
  </EmptyState>

  <BaseTabs v-else :items="tabs" :model-value="view" :label="t('organization.viewTabs')" @update:model-value="setView">
    <template #tree>
      <div class="mb-4 flex flex-wrap items-end gap-3">
        <div class="w-full min-w-0 sm:w-auto sm:max-w-sm sm:flex-1">
          <BaseInput v-model="text" type="search" :label="t('organization.searchDepartments')" :placeholder="t('organization.searchDepartmentsPlaceholder')" autocomplete="off" />
        </div>
        <div class="flex gap-2">
          <BaseButton variant="secondary" @click="openAll">
            <ChevronsUpDown class="size-4" aria-hidden="true" />
            {{ t('organization.openAll') }}
          </BaseButton>
          <BaseButton variant="secondary" @click="closeAll">
            <ChevronsDownUp class="size-4" aria-hidden="true" />
            {{ t('organization.closeAll') }}
          </BaseButton>
        </div>
      </div>

      <EmptyState v-if="visible.length === 0" :title="t('organization.searchEmptyTitle')" :description="t('organization.searchEmptyDescription', { text: search })" :icon="SearchX">
        <template #action><BaseButton variant="secondary" @click="text = ''">{{ t('organization.clearSearch') }}</BaseButton></template>
      </EmptyState>
      <DepartmentTree
        v-else
        v-model:expanded="expanded"
        :nodes="visible"
        :label="t('organization.departmentTree')"
        :can-create="canCreate"
        :can-update="canUpdate"
        :can-delete="canDelete"
        @add-child="startCreate"
        @edit="startEdit"
        @move="startMove"
        @remove="askRemove"
      />
    </template>

    <template #chart>
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="w-full min-w-0 text-sm text-content-muted sm:w-auto sm:flex-1">{{ t('organization.chartHint') }}</p>
        <div class="flex gap-2">
          <BaseButton variant="secondary" @click="chartOpenAll">
            <ChevronsUpDown class="size-4" aria-hidden="true" />
            {{ t('organization.openAll') }}
          </BaseButton>
          <BaseButton variant="secondary" @click="chartCloseAll">
            <ChevronsDownUp class="size-4" aria-hidden="true" />
            {{ t('organization.closeAll') }}
          </BaseButton>
        </div>
      </div>
      <OrgChart v-model:collapsed="chartClosed" :nodes="nodes" :label="t('organization.orgChart')" />
    </template>
  </BaseTabs>

  <DepartmentFormDialog v-model:open="creating" :parent-id="creatingUnder" :nodes="nodes" :can-root="canRootOnCreate" @saved="toast.success(t('organization.departmentCreated', { name: $event }))" />
  <DepartmentFormDialog v-if="editing" v-model:open="editOpen" :department="editing" :nodes="nodes" :can-root="canRootOnCreate" @saved="toast.success(t('organization.departmentUpdated', { name: $event }))" />
  <MoveDepartmentDialog v-if="moving" v-model:open="moveOpen" :department="moving" :nodes="nodes" :can-root="canRootOnMove" @moved="toast.success(t('organization.departmentMoved', { name: $event }))" />
</template>
