<script setup lang="ts">
import { computed, ref } from 'vue'
import { UserCog, UserMinus, UserPlus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BasePagination from '@/components/data-display/BasePagination.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import { useAuth } from '@/composables/useAuth'
import { confirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useTableQuery } from '@/composables/useTableQuery'
import { useToast } from '@/composables/useToast'
import AddMembersDialog from '@/modules/projects/components/AddMembersDialog.vue'
import MemberRoleDialog from '@/modules/projects/components/MemberRoleDialog.vue'
import { usePlaceMemberMutations, usePlaceMembers } from '@/modules/projects/composables/usePlaceMembers'
import { PLACE_KINDS, type MemberPlace } from '@/modules/projects/memberPlaces'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import type { MemberRole, PlaceMember } from '@/modules/projects/types'
import { isApiError } from '@/services/http'
import { statusVariant } from '@/types/status'
import type { TableColumn } from '@/types/table'
import { formatDate } from '@/utils/formatDate'

// Who is in a project workspace or a project, and with which role. Page, size and sort live in the URL. `left` says the
// person took themselves out and can no longer count on seeing the place; `gone` that the place is no more. The slot
// add-hint goes into the dialog that adds people.
const props = defineProps<{ place: MemberPlace; heading?: string }>()
const emit = defineEmits<{ left: []; gone: [] }>()

const { t, te } = useI18n()
const kind = computed(() => PLACE_KINDS[props.place.kind])
const say = (key: string, named: Record<string, unknown> = {}): string => t(`${kind.value.words}.${key}`, named)
const auth = useAuth()
const permission = usePermission()
const toast = useToast()
const { removeMember, refresh } = usePlaceMemberMutations(() => props.place)

const query = useTableQuery({ sortable: ['created_at', 'role'], filterable: [], defaultSort: 'created_at' })
const list = usePlaceMembers(() => props.place, query.apiParams)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)
const canManage = computed(() => props.place.canManage)

const nameOf = (member: PlaceMember): string => member.full_name ?? say('unknownPerson')
const isSelf = (member: PlaceMember): boolean => member.user_id === auth.user?.id
const statusLabel = (code: string): string => (te(`status.${code}`) ? t(`status.${code}`) : code)

const columns = computed<TableColumn[]>(() => [
  { key: 'full_name', label: say('colPerson'), rowHeader: true, sticky: true },
  { key: 'role', label: say('colRole'), sortable: true },
  { key: 'status', label: say('colStatus') },
  { key: 'created_at', label: say('colJoined'), sortable: true },
  ...(canManage.value ? [{ key: 'actions', label: say('colActions'), hideLabel: true, align: 'right' as const }] : []),
])

const adding = ref(false)
const changing = ref<PlaceMember | null>(null)
const changeOpen = ref(false)

function startChange(member: PlaceMember): void {
  changing.value = member
  changeOpen.value = true
}

function roleSaved(role: MemberRole): void {
  if (changing.value !== null) toast.success(say('roleSaved', { name: nameOf(changing.value), role: say(`role.${role}`) }))
}

// The person, or the whole place, is no longer there: reading again tells which, and the page answers for the second.
async function memberGone(name: string): Promise<void> {
  toast.info(say('memberGone', { name }))
  await refresh()
}

async function askRemove(member: PlaceMember): Promise<void> {
  const name = nameOf(member)
  const self = isSelf(member)
  const sure = await confirm({
    title: self ? say('leaveTitle', { place: props.place.name }) : say('removeTitle', { name }),
    message: self ? say(permission.scopeOf(kind.value.manage) === 'TENANT' ? 'leaveMessageAdmin' : 'leaveMessage') : say('removeMessage'),
    confirmLabel: self ? say('leaveConfirm') : say('removeConfirm'),
    danger: true,
  })
  if (!sure) return
  try {
    await removeMember.mutateAsync(member.user_id)
    toast.success(self ? say('left', { place: props.place.name }) : say('removed', { name }))
    // Seen only as a member of it (not by the whole tenant): the page may no longer be theirs to read.
    if (self && permission.scopeOf(kind.value.view) !== 'TENANT') return emit('left')
    if (rows.value.length === 1 && query.page.value > 1) await query.setPage(query.page.value - 1)
    await refresh()
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) return memberGone(name)
    const message = projectErrorMessage(error, t)
    if (message !== null) toast.error(message)
    else if (error.status === 409 || error.status === 422) toast.error(say('errorGeneric'))
  }
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <div v-if="canManage || heading" class="flex flex-wrap items-center justify-between gap-3">
      <h2 v-if="heading" class="text-lg font-semibold text-content">{{ heading }}</h2>
      <BaseButton v-if="canManage" class="ml-auto" @click="adding = true">
        <UserPlus class="size-4" aria-hidden="true" />
        {{ say('addPeople') }}
      </BaseButton>
    </div>

    <BaseTable
      :label="say('memberList')"
      :columns="columns"
      :rows="rows"
      row-key="user_id"
      :loading="list.isFetching.value"
      :error="list.isError.value ? say('membersLoadFailed') : null"
      :sort="query.sort.value"
      default-sort="created_at"
      :empty-title="say('membersEmptyTitle')"
      :empty-description="canManage ? say('membersEmptyManage') : undefined"
      @update:sort="query.setSort"
      @retry="list.refetch()"
    >
      <template #cell-full_name="{ row }">
        <div class="min-w-32 break-words">
          {{ nameOf(row) }}
          <span v-if="isSelf(row)" class="font-normal text-content-muted">{{ say('you') }}</span>
        </div>
      </template>
      <template #cell-role="{ row }"><BaseBadge :variant="row.role === kind.lead ? 'primary' : 'neutral'">{{ say(`role.${row.role}`) }}</BaseBadge></template>
      <template #cell-status="{ row }"><BaseStatus :variant="statusVariant(row.status)" :label="statusLabel(row.status)" /></template>
      <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ formatDate(row.created_at) }}</span></template>
      <template #cell-actions="{ row }">
        <div class="flex justify-end">
          <BaseIconButton :icon="UserCog" :aria-label="say('changeRoleOf', { name: nameOf(row) })" @click="startChange(row)" />
          <BaseIconButton :icon="UserMinus" :aria-label="isSelf(row) ? say('leave') : say('removeOf', { name: nameOf(row) })" @click="askRemove(row)" />
        </div>
      </template>
    </BaseTable>

    <BasePagination v-if="total > 0" :page="query.page.value" :per-page="query.perPage.value" :total="total" @update:page="query.setPage" @update:per-page="query.setPerPage" />

    <AddMembersDialog v-if="adding" v-model:open="adding" :place="place" @gone="emit('gone')"><slot name="add-hint" /></AddMembersDialog>
    <MemberRoleDialog
      v-if="changing"
      :key="changing.user_id"
      v-model:open="changeOpen"
      :place="place"
      :member="changing"
      :name="nameOf(changing)"
      :self="isSelf(changing)"
      @saved="roleSaved"
      @gone="memberGone(nameOf(changing))"
    />
  </div>
</template>
