<script setup lang="ts">
import { computed, ref } from 'vue'
import { Plus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import CreateRoleDialog from '@/modules/authorization/components/CreateRoleDialog.vue'
import { useRoleList } from '@/modules/authorization/composables/useRoles'
import type { Role } from '@/modules/authorization/types'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// The roles of the workspace: a sortable, paged list (page, size and sort live in the URL), and the way to create one.
const { t } = useI18n()
const router = useRouter()
const permission = usePermission()

const query = useTableQuery({ sortable: ['name', 'created_at'], defaultSort: 'name' })
const list = useRoleList(query.apiParams)

const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const creating = ref(false)

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('roles.colName'), sortable: true, rowHeader: true },
  { key: 'code', label: t('roles.colCode') },
  { key: 'type', label: t('roles.colType') },
  { key: 'permissions', label: t('roles.colPermissions'), align: 'right' },
  { key: 'created_at', label: t('roles.colCreated'), sortable: true },
])

// The owner role holds every permission without having rows of its own, so it is not counted from its grants.
const permissionCount = (role: Role) => (role.editable ? t('roles.permissionCount', { count: role.permissions.length }) : t('roles.allPermissions'))

function openCreated(role: Role): void {
  void router.push({ name: 'role', params: { id: role.id } })
}
</script>

<template>
  <PageHeader :description="t('roles.subtitle')">
    <template #actions>
      <BaseButton v-if="permission.can('role.create')" @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('roles.create') }}
      </BaseButton>
    </template>
  </PageHeader>

  <BaseTable
    :label="t('roles.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('roles.loadFailed') : null"
    :sort="query.sort.value"
    default-sort="name"
    :empty-title="t('roles.emptyTitle')"
    :empty-description="t('roles.emptyDescription')"
    @update:sort="query.setSort"
    @retry="list.refetch()"
  >
    <template #cell-name="{ row }">
      <RouterLink :to="{ name: 'role', params: { id: (row as Role).id } }" class="focus-ring rounded-sm font-medium text-primary hover:underline">{{ (row as Role).name }}</RouterLink>
    </template>
    <template #cell-type="{ row }">
      <BaseBadge :variant="(row as Role).is_system ? 'info' : 'neutral'">{{ (row as Role).is_system ? t('roles.typeSystem') : t('roles.typeCustom') }}</BaseBadge>
    </template>
    <template #cell-permissions="{ row }">{{ permissionCount(row as Role) }}</template>
    <template #cell-created_at="{ row }">{{ formatDate((row as Role).created_at) }}</template>
  </BaseTable>

  <BasePagination
    v-if="total > 0"
    :page="query.page.value"
    :per-page="query.perPage.value"
    :total="total"
    @update:page="query.setPage"
    @update:per-page="query.setPerPage"
  />

  <CreateRoleDialog v-model:open="creating" @created="openCreated" />
</template>
