<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Eye, Lock, MoreHorizontal, Monitor, Moon, Pencil, Plus, Sun, Trash2, UserRound } from 'lucide-vue-next'
import BaseAvatar from '@/components/data-display/BaseAvatar.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import LoadingOverlay from '@/components/feedback/LoadingOverlay.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseDrawer from '@/components/ui/BaseDrawer.vue'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import BaseTabs from '@/components/ui/BaseTabs.vue'
import { useConfirm } from '@/composables/useConfirm'
import { useTableQuery } from '@/composables/useTableQuery'
import { useTheme } from '@/composables/useTheme'
import { useToast } from '@/composables/useToast'
import { STATUS_VARIANT, statusVariant } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { parseSort } from '@/utils/tableSort'

// Developer-only preview of the shared components (route registered only when VITE_PLAYGROUND=true).
const { t } = useI18n()
const { mode, setMode } = useTheme()

const name = ref('')
const email = ref('an@')
const department = ref<string | undefined>(undefined)
const tab = ref('profile')
const dialogOpen = ref(false)
const drawerSide = ref<'left' | 'right' | null>(null)
const loading = ref(true)
const answer = ref('')

const toast = useToast()
const { confirm } = useConfirm()

async function askDelete(): Promise<void> {
  const confirmed = await confirm({ title: t('playground.askDeleteTitle'), message: t('playground.askDeleteMessage'), danger: true, confirmLabel: t('playground.menuDelete') })
  answer.value = confirmed ? t('playground.answerYes') : t('playground.answerNo')
}

function onMenu(value: string): void {
  if (value === 'delete') void askDelete()
}

const menuItems = [
  { value: 'view', label: t('playground.menuView'), icon: Eye },
  { value: 'edit', label: t('playground.menuEdit'), icon: Pencil },
  { value: 'lock', label: t('playground.menuLocked'), icon: Lock, disabled: true },
  { value: 'delete', label: t('playground.menuDelete'), icon: Trash2, danger: true },
]

const themes = [
  { mode: 'light', icon: Sun },
  { mode: 'dark', icon: Moon },
  { mode: 'system', icon: Monitor },
] as const

const departments = [
  { value: 'hr', label: t('playground.departmentHr') },
  { value: 'eng', label: t('playground.departmentEngineering') },
  { value: 'fin', label: t('playground.departmentFinance') },
  { value: 'closed', label: t('playground.departmentClosed'), disabled: true },
]

// The table demo: 53 made-up people, filtered, sorted and cut into pages here in the browser. Page, size, sort and
// filter are the real thing, in the URL, exactly as a module page keeps them.
interface DemoPerson {
  id: number
  name: string
  email: string
  status: string
}

const DEMO_STATUSES = ['ACTIVE', 'INVITED', 'LEAVE', 'SUSPENDED']
const ALL_STATUSES = 'ALL'

const people: DemoPerson[] = Array.from({ length: 53 }, (_, index) => ({
  id: index + 1,
  name: `${t('playground.tablePerson')} ${String(index + 1).padStart(2, '0')}`,
  email: `nhanvien${index + 1}@example.com`,
  status: DEMO_STATUSES[index % DEMO_STATUSES.length] ?? 'ACTIVE',
}))

const tableColumns: TableColumn[] = [
  { key: 'name', label: t('playground.tableName'), sortable: true, rowHeader: true, sticky: true },
  { key: 'email', label: t('playground.tableEmail'), sortable: true },
  { key: 'status', label: t('playground.tableStatus'), sortable: true },
  { key: 'actions', label: t('playground.tableActions'), align: 'right', hideLabel: true },
]

const query = useTableQuery({ sortable: ['name', 'email', 'status'], filterable: ['status'], defaultSort: 'name' })
const tableState = ref<'ready' | 'loading' | 'error' | 'empty'>('ready')
const selected = ref<string[]>([])

const statusOptions = [
  { value: ALL_STATUSES, label: t('playground.tableAllStatuses') },
  ...DEMO_STATUSES.map((code) => ({ value: code, label: t(`status.${code}`) })),
]

const tableStates = [
  { value: 'ready', label: t('playground.tableStateReady') },
  { value: 'loading', label: t('playground.tableStateLoading') },
  { value: 'error', label: t('playground.tableStateError') },
  { value: 'empty', label: t('playground.tableStateEmpty') },
] as const

const matching = computed(() => {
  if (tableState.value === 'empty') return []
  const status = query.filters.value.status
  const found = status === undefined ? [...people] : people.filter((person) => person.status === status)
  const terms = parseSort(query.sort.value)
  return found.sort((a, b) => {
    for (const { field, direction } of terms) {
      const left = String(a[field as keyof DemoPerson])
      const right = String(b[field as keyof DemoPerson])
      const order = left.localeCompare(right, 'vi', { numeric: true })
      if (order !== 0) return direction === 'asc' ? order : -order
    }
    return 0
  })
})

const pageRows = computed(() => {
  if (tableState.value === 'loading' || tableState.value === 'error') return []
  const start = (query.page.value - 1) * query.perPage.value
  return matching.value.slice(start, start + query.perPage.value)
})

const tabs = [
  { value: 'profile', label: t('playground.tabProfile') },
  { value: 'contract', label: t('playground.tabContract') },
  { value: 'history', label: t('playground.tabHistory'), disabled: true },
]
</script>

<template>
  <main class="mx-auto flex max-w-3xl flex-col gap-8 bg-surface p-4 text-base text-content sm:p-8">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="text-title font-semibold">{{ t('playground.title') }}</h1>
      <div class="flex gap-1">
        <BaseIconButton
          v-for="item in themes"
          :key="item.mode"
          :icon="item.icon"
          :aria-label="t(`theme.${item.mode}`)"
          :variant="mode === item.mode ? 'secondary' : 'ghost'"
          @click="setMode(item.mode)"
        />
      </div>
    </header>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.buttons') }}</h2>
      <div class="flex flex-wrap items-center gap-2">
        <BaseButton>{{ t('playground.primary') }}</BaseButton>
        <BaseButton variant="secondary">{{ t('playground.secondary') }}</BaseButton>
        <BaseButton variant="danger">{{ t('playground.danger') }}</BaseButton>
        <BaseButton variant="ghost">{{ t('playground.ghost') }}</BaseButton>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <BaseButton loading>{{ t('playground.loading') }}</BaseButton>
        <BaseButton disabled>{{ t('playground.disabled') }}</BaseButton>
        <BaseButton size="sm">{{ t('playground.small') }}</BaseButton>
        <BaseButton size="lg">{{ t('playground.large') }}</BaseButton>
      </div>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.iconButtons') }}</h2>
      <div class="flex flex-wrap items-center gap-2">
        <BaseIconButton :icon="Pencil" :aria-label="t('playground.edit')" />
        <BaseIconButton :icon="Trash2" :aria-label="t('playground.delete')" variant="danger" />
        <BaseIconButton :icon="Plus" :aria-label="t('playground.add')" variant="primary" />
        <BaseIconButton :icon="Plus" :aria-label="t('playground.add')" variant="secondary" disabled />
      </div>
    </section>

    <section class="flex flex-col gap-4">
      <h2 class="text-xl font-semibold">{{ t('playground.inputs') }}</h2>
      <BaseInput v-model="name" :label="t('playground.name')" :placeholder="t('playground.namePlaceholder')" :hint="t('playground.nameHint')" required />
      <BaseInput v-model="email" type="email" :label="t('playground.email')" :error="t('playground.emailError')" />
      <BaseInput :label="t('playground.locked')" model-value="NV-0042" disabled />
      <BaseTextarea :label="t('playground.note')" :hint="t('playground.nameHint')" />
    </section>

    <section class="flex flex-col gap-4">
      <h2 class="text-xl font-semibold">{{ t('playground.select') }}</h2>
      <BaseSelect v-model="department" :label="t('playground.department')" :placeholder="t('playground.departmentPlaceholder')" :options="departments" required />
      <BaseSelect :label="t('playground.department')" :placeholder="t('playground.departmentPlaceholder')" :options="departments" :error="t('playground.departmentError')" />
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.badgesAndStatus') }}</h2>
      <div class="flex flex-wrap items-center gap-2">
        <BaseBadge>{{ t('playground.badgeNew') }}</BaseBadge>
        <BaseBadge variant="primary">{{ t('playground.badgeBeta') }}</BaseBadge>
        <BaseBadge variant="success">{{ t('playground.badgeNew') }}</BaseBadge>
        <BaseBadge variant="warning">{{ t('playground.badgeNew') }}</BaseBadge>
        <BaseBadge variant="danger">{{ t('playground.badgeNew') }}</BaseBadge>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <BaseStatus v-for="code in Object.keys(STATUS_VARIANT)" :key="code" :variant="statusVariant(code)" :label="t(`status.${code}`)" />
      </div>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.avatars') }}</h2>
      <div class="flex items-center gap-3">
        <BaseAvatar name="Nguyễn Văn An" size="sm" />
        <BaseAvatar name="Nguyễn Văn An" />
        <BaseAvatar name="Trần Thị Bích" size="lg" />
        <BaseAvatar name="Lê Minh" src="/missing-avatar.png" />
      </div>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.skeleton') }}</h2>
      <div class="flex items-center gap-3" aria-busy="true">
        <BaseSkeleton shape="circle" width="2.5rem" height="2.5rem" />
        <div class="flex flex-1 flex-col gap-2">
          <BaseSkeleton width="60%" />
          <BaseSkeleton width="40%" />
        </div>
      </div>
      <BaseSkeleton shape="block" height="5rem" />
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.tabs') }}</h2>
      <BaseTabs v-model="tab" :items="tabs" :label="t('playground.tabsLabel')">
        <template #profile>{{ t('playground.tabProfileBody') }}</template>
        <template #contract>{{ t('playground.tabContractBody') }}</template>
        <template #history>{{ t('playground.tabHistoryBody') }}</template>
      </BaseTabs>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.overlays') }}</h2>
      <div class="flex flex-wrap items-center gap-2">
        <BaseButton variant="secondary" @click="dialogOpen = true">{{ t('playground.openDialog') }}</BaseButton>
        <BaseButton variant="secondary" @click="drawerSide = 'right'">{{ t('playground.openRight') }}</BaseButton>
        <BaseButton variant="secondary" @click="drawerSide = 'left'">{{ t('playground.openLeft') }}</BaseButton>
        <BaseDropdown :items="menuItems" @select="onMenu">
          <BaseIconButton :icon="MoreHorizontal" :aria-label="t('playground.menuLabel')" variant="secondary" />
        </BaseDropdown>
      </div>
      <BaseDialog v-model:open="dialogOpen" :title="t('playground.dialogTitle')" :description="t('playground.dialogDescription')" :close-label="t('common.close')">
        <p>{{ t('playground.dialogBody') }}</p>
        <BaseInput class="mt-4" :label="t('playground.name')" />
        <template #footer>
          <BaseButton variant="secondary" @click="dialogOpen = false">{{ t('common.cancel') }}</BaseButton>
          <BaseButton @click="dialogOpen = false">{{ t('playground.save') }}</BaseButton>
        </template>
      </BaseDialog>
      <BaseDrawer
        :open="drawerSide !== null"
        :side="drawerSide ?? 'right'"
        :title="t('playground.drawerTitle')"
        :close-label="t('common.close')"
        @update:open="drawerSide = null"
      >
        <p>{{ t('playground.drawerBody') }}</p>
      </BaseDrawer>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.confirmation') }}</h2>
      <div class="flex flex-wrap items-center gap-3">
        <BaseButton variant="danger" @click="askDelete">{{ t('playground.askDelete') }}</BaseButton>
        <p v-if="answer" role="status">{{ answer }}</p>
      </div>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.toasts') }}</h2>
      <div class="flex flex-wrap items-center gap-2">
        <BaseButton variant="secondary" @click="toast.success(t('playground.toastSuccess'))">{{ t('playground.toastShowSuccess') }}</BaseButton>
        <BaseButton variant="secondary" @click="toast.error(t('playground.toastError'))">{{ t('playground.toastShowError') }}</BaseButton>
        <BaseButton variant="secondary" @click="toast.warning(t('playground.toastWarning'))">{{ t('playground.toastShowWarning') }}</BaseButton>
        <BaseButton variant="secondary" @click="toast.info(t('playground.toastInfo'))">{{ t('playground.toastShowInfo') }}</BaseButton>
      </div>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.loadingSection') }}</h2>
      <BaseButton variant="secondary" class="self-start" @click="loading = !loading">{{ t('playground.toggleLoading') }}</BaseButton>
      <LoadingOverlay :active="loading" :label="t('playground.loadingLabel')" class="rounded-lg border border-line bg-surface-raised">
        <div class="flex items-center gap-3 p-4">
          <BaseAvatar name="Trần Thị Bích" />
          <span>{{ t('playground.loadingBody') }}</span>
          <BaseButton size="sm" variant="secondary">{{ t('playground.edit') }}</BaseButton>
        </div>
      </LoadingOverlay>
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.tableSection') }}</h2>
      <p class="text-base text-content-muted">{{ t('playground.tableUrlHint') }}</p>
      <div class="flex flex-wrap items-end gap-3">
        <div class="w-56">
          <BaseSelect
            :label="t('playground.tableFilter')"
            :options="statusOptions"
            :model-value="query.filters.value.status ?? ALL_STATUSES"
            @update:model-value="(value) => query.setFilter('status', value === ALL_STATUSES ? null : value)"
          />
        </div>
        <BaseButton variant="secondary" :icon-only="false" @click="query.reset()">{{ t('playground.tableReset') }}</BaseButton>
        <div class="flex flex-wrap gap-1">
          <BaseButton v-for="item in tableStates" :key="item.value" size="sm" :variant="tableState === item.value ? 'primary' : 'ghost'" @click="tableState = item.value">
            {{ item.label }}
          </BaseButton>
        </div>
      </div>
      <p v-if="selected.length > 0" class="text-sm text-content-muted" role="status">{{ t('playground.tableSelected', { count: selected.length }) }}</p>
      <BaseTable
        v-model:selected="selected"
        :label="t('playground.tableLabel')"
        :columns="tableColumns"
        :rows="pageRows"
        :loading="tableState === 'loading'"
        :error="tableState === 'error' ? t('playground.tableErrorMessage') : null"
        :sort="query.sort.value"
        default-sort="name"
        selectable
        :row-label="(row: DemoPerson) => row.name"
        :empty-title="t('playground.emptyTitle')"
        :empty-description="t('playground.emptyDescription')"
        @update:sort="query.setSort"
        @retry="tableState = 'ready'"
      >
        <template #cell-status="{ value }">
          <BaseStatus :variant="statusVariant(String(value))" :label="t(`status.${value}`)" />
        </template>
        <template #cell-actions>
          <BaseIconButton :icon="Pencil" :aria-label="t('playground.edit')" />
        </template>
      </BaseTable>
      <BasePagination
        :page="query.page.value"
        :per-page="query.perPage.value"
        :total="matching.length"
        @update:page="query.setPage"
        @update:per-page="query.setPerPage"
      />
    </section>

    <section class="flex flex-col gap-3">
      <h2 class="text-xl font-semibold">{{ t('playground.empty') }}</h2>
      <div class="rounded-lg border border-line bg-surface-raised">
        <EmptyState :title="t('playground.emptyTitle')" :description="t('playground.emptyDescription')" :icon="UserRound">
          <template #action><BaseButton :icon-only="false">{{ t('playground.emptyAction') }}</BaseButton></template>
        </EmptyState>
      </div>
    </section>
  </main>
</template>
