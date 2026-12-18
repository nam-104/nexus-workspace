<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import PageHeader from '@/app/layouts/PageHeader.vue'
import BaseTabs, { type TabItem } from '@/components/ui/BaseTabs.vue'
import { usePermission } from '@/composables/usePermission'
import InvitationsTab from '@/modules/members/components/InvitationsTab.vue'
import MembersTab from '@/modules/members/components/MembersTab.vue'

// The people of the workspace and the invitations sent to those who are not yet: a tab each, shown to the person who may see it
// (member.view, member.invite), and a tab asks its API only while it is on screen. The tab is kept in the address (?tab=invitations),
// so F5 and a shared link keep it; the first tab has no mark.
const { t } = useI18n()
const permission = usePermission()
const route = useRoute()
const router = useRouter()

const tabs = computed<TabItem[]>(() => [
  ...(permission.can('member.view') ? [{ value: 'members', label: t('members.tabMembers') }] : []),
  ...(permission.can('member.invite') ? [{ value: 'invitations', label: t('members.tabInvitations') }] : []),
])

const active = computed(() => {
  const wanted = route.query.tab === 'invitations' ? 'invitations' : 'members'
  return tabs.value.some((tab) => tab.value === wanted) ? wanted : (tabs.value[0]?.value ?? 'members')
})

// A tab keeps its own page, search and filters in the address: changing tabs starts the next one clean.
const select = (value: string) => router.push({ query: value === 'members' ? {} : { tab: value } })
</script>

<template>
  <PageHeader :description="t('members.subtitle')" />

  <BaseTabs v-if="tabs.length > 1" :items="tabs" :model-value="active" :label="t('members.tabs')" @update:model-value="select">
    <template #members><MembersTab /></template>
    <template #invitations><InvitationsTab /></template>
  </BaseTabs>
  <MembersTab v-else-if="active === 'members'" />
  <InvitationsTab v-else />
</template>
