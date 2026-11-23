<script setup lang="ts">
import { computed, ref } from 'vue'
import { Plus, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'
import { useAuth } from '@/composables/useAuth'
import { useConfirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { useToast } from '@/composables/useToast'
import { abilityLabelKey, expiryState } from '@/modules/integrations/abilities'
import CreateTokenDialog from '@/modules/integrations/components/CreateTokenDialog.vue'
import { useTokenList, useTokenMutations } from '@/modules/integrations/composables/useTokens'
import type { IntegrationToken } from '@/modules/integrations/types'
import { useMemberList } from '@/modules/members/composables/useMembers'
import { isApiError } from '@/services/http'
import type { TableColumn } from '@/types/table'
import { formatDate, formatDateTime } from '@/utils/formatDate'

// The tokens other systems (an ERP, a script) use to call the API of this workspace: the list, making one (the secret is
// shown once, in the dialog) and revoking one (it stops working at once).
const { t } = useI18n()
const permission = usePermission()
const auth = useAuth()
const toast = useToast()
const { confirm } = useConfirm()

const list = useTokenList()
const { revoke } = useTokenMutations()
const creating = ref(false)

const rows = computed(() => list.data.value ?? [])

// The list names the creator only by id. The names come from the member list, and only for a person who may read it
// (asking anyway would be a 403); the first 100 members are enough to name the people who issue tokens.
const mayListMembers = computed(() => permission.can('member.view'))
const members = useMemberList({ per_page: 100 }, mayListMembers)
const names = computed(() => new Map((members.data.value?.data ?? []).map((member) => [member.id, member.full_name || member.email])))

function creator(token: IntegrationToken): string {
  if (token.created_by_user_id === null) return t('integrationTokens.creatorUnknown')
  if (token.created_by_user_id === auth.user?.id) return t('integrationTokens.creatorYou', { name: auth.user.full_name })
  const name = names.value.get(token.created_by_user_id)
  if (name !== undefined) return name
  return mayListMembers.value && members.isPending.value ? '—' : t('integrationTokens.creatorUnknown')
}

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('integrationTokens.colName'), rowHeader: true },
  { key: 'abilities', label: t('integrationTokens.colAbilities') },
  { key: 'last_used_at', label: t('integrationTokens.colLastUsed') },
  { key: 'expires_at', label: t('integrationTokens.colExpires') },
  { key: 'created_at', label: t('integrationTokens.colCreated') },
  { key: 'created_by', label: t('integrationTokens.colCreator') },
  { key: 'actions', label: t('integrationTokens.colActions'), hideLabel: true, align: 'right' },
])

async function revokeToken(token: IntegrationToken): Promise<void> {
  const sure = await confirm({
    title: t('integrationTokens.revokeTitle', { name: token.name }),
    message: t('integrationTokens.revokeMessage'),
    confirmLabel: t('integrationTokens.revoke'),
    danger: true,
  })
  if (!sure) return
  try {
    await revoke.mutateAsync(token.id)
    toast.success(t('integrationTokens.revoked', { name: token.name }))
  } catch (error) {
    if (!isApiError(error)) throw error
    // Already gone (revoked elsewhere): the list has been read again, there is nothing left to do.
    if (error.status === 404) toast.info(t('integrationTokens.alreadyGone', { name: token.name }))
  }
}
</script>

<template>
  <PageHeader :description="t('integrationTokens.subtitle')">
    <template #actions>
      <BaseButton @click="creating = true">
        <Plus class="size-4" aria-hidden="true" />
        {{ t('integrationTokens.create') }}
      </BaseButton>
    </template>
  </PageHeader>

  <BaseTable
    :label="t('integrationTokens.list')"
    :columns="columns"
    :rows="rows"
    :loading="list.isFetching.value"
    :error="list.isError.value ? t('integrationTokens.loadFailed') : null"
    :empty-title="t('integrationTokens.emptyTitle')"
    :empty-description="t('integrationTokens.emptyDescription')"
    @retry="list.refetch()"
  >
    <template #cell-abilities="{ row }">
      <div class="flex flex-wrap gap-1">
        <BaseBadge v-for="ability in (row as IntegrationToken).abilities" :key="ability" :variant="ability === '*' ? 'warning' : 'neutral'">{{ t(abilityLabelKey(ability)) }}</BaseBadge>
      </div>
    </template>
    <template #cell-last_used_at="{ row }">
      <template v-if="(row as IntegrationToken).last_used_at">{{ formatDateTime((row as IntegrationToken).last_used_at as string) }}</template>
      <span v-else class="text-content-muted">{{ t('integrationTokens.neverUsed') }}</span>
    </template>
    <template #cell-expires_at="{ row }">
      <div class="flex flex-col items-start gap-1">
        <span v-if="(row as IntegrationToken).expires_at">{{ formatDate((row as IntegrationToken).expires_at as string) }}</span>
        <span v-else class="text-content-muted">{{ t('integrationTokens.noExpiry') }}</span>
        <BaseBadge v-if="expiryState((row as IntegrationToken).expires_at) === 'expired'" variant="danger">{{ t('integrationTokens.expired') }}</BaseBadge>
        <BaseBadge v-else-if="expiryState((row as IntegrationToken).expires_at) === 'soon'" variant="warning">{{ t('integrationTokens.expiresSoon') }}</BaseBadge>
      </div>
    </template>
    <template #cell-created_at="{ row }">{{ formatDate((row as IntegrationToken).created_at) }}</template>
    <template #cell-created_by="{ row }">{{ creator(row as IntegrationToken) }}</template>
    <template #cell-actions="{ row }">
      <BaseIconButton :icon="Trash2" variant="ghost" :aria-label="t('integrationTokens.revokeToken', { name: (row as IntegrationToken).name })" @click="revokeToken(row as IntegrationToken)" />
    </template>
  </BaseTable>

  <CreateTokenDialog v-model:open="creating" />
</template>
