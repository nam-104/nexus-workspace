<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { UserPlus } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { FILTER_DELAY } from '@/composables/useFilterText'
import { useMemberCandidates, useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { workspaceErrorMessage } from '@/modules/projects/projectWorkspaceErrors'
import { WORKSPACE_ROLES, type MemberCandidate, type ProjectWorkspace, type WorkspaceRole } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// Finds the people of the tenant who are not in the workspace yet and puts them in, several in a row with the role chosen
// above. The page mounts it anew each time it opens. The API finds people by name only and gives no address, so neither does
// this dialog; whoever was just added stays in the list, marked, so that nothing moves under the pointer or the focus.
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ workspace: ProjectWorkspace }>()
const emit = defineEmits<{ gone: [] }>()

const { t } = useI18n()
const { addMember } = useWorkspaceMutations()

const PAGE_SIZE = 20
const role = ref<WorkspaceRole>('MEMBER')
const roleOptions = computed(() => WORKSPACE_ROLES.map((value) => ({ value, label: t(`projectWorkspaces.role.${value}`) })))

const text = ref('')
const query = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => (query.value = value.trim()), FILTER_DELAY)
})
onBeforeUnmount(() => clearTimeout(timer))

const params = computed(() => {
  const base: Record<string, string | number> = { page: 1, per_page: PAGE_SIZE }
  if (query.value !== '') base['filter[q]'] = query.value
  return base
})
const list = useMemberCandidates(() => props.workspace.id, params)
const rows = computed(() => list.data.value?.data ?? [])
const total = computed(() => list.data.value?.meta.total ?? 0)

const added = ref(new Map<string, WorkspaceRole>())
const busy = ref<string | null>(null)
const formError = ref<string | null>(null)
const said = ref('')

async function pick(person: MemberCandidate): Promise<void> {
  if (busy.value !== null || added.value.has(person.id)) return
  const chosen = role.value
  formError.value = null
  busy.value = person.id
  try {
    await addMember.mutateAsync({ id: props.workspace.id, userId: person.id, role: chosen })
    added.value = new Map([...added.value, [person.id, chosen]])
    said.value = t('projectWorkspaces.memberAdded', { name: person.full_name, role: t(`projectWorkspaces.role.${chosen}`) })
  } catch (error) {
    if (!isApiError(error)) throw error
    if (error.status === 404) {
      open.value = false
      emit('gone')
      return
    }
    const message = workspaceErrorMessage(error, t)
    if (message !== null) {
      // Someone else put them in first, or they have just left: the list is behind.
      formError.value = `${person.full_name}: ${message}`
      void list.refetch()
    } else if (error.status === 409 || error.status === 422) formError.value = t('projectWorkspaces.errorGeneric')
    // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <BaseDialog v-model:open="open" :title="t('projectWorkspaces.addTitle')" :description="t('projectWorkspaces.addDescription', { name: workspace.name })" :close-label="t('common.close')">
    <div class="flex flex-col gap-4">
      <BaseSelect v-model="role" :label="t('projectWorkspaces.addRole')" :options="roleOptions" :hint="t(`projectWorkspaces.roleHint.${role}`)" />
      <BaseInput v-model="text" type="search" maxlength="100" :label="t('projectWorkspaces.searchPeople')" :placeholder="t('projectWorkspaces.searchPeoplePlaceholder')" autocomplete="off" />
      <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
      <p class="sr-only" role="status">{{ said }}</p>

      <div v-if="list.isPending.value" class="flex flex-col gap-2" aria-busy="true" :aria-label="t('table.loading')">
        <BaseSkeleton v-for="n in 4" :key="n" shape="block" height="2.5rem" />
      </div>
      <p v-else-if="list.isError.value" class="flex flex-wrap items-center gap-2 text-sm text-danger-ink" role="alert">
        {{ t('projectWorkspaces.candidatesLoadFailed') }}
        <BaseButton variant="secondary" size="sm" @click="list.refetch()">{{ t('table.retry') }}</BaseButton>
      </p>
      <p v-else-if="rows.length === 0" class="py-4 text-center text-sm text-content-muted" role="status">{{ query === '' ? t('projectWorkspaces.noCandidates') : t('projectWorkspaces.noCandidateFound') }}</p>
      <ul v-else class="flex max-h-72 flex-col divide-y divide-line overflow-y-auto rounded-md border border-line" :aria-label="t('projectWorkspaces.candidates')" :aria-busy="list.isFetching.value">
        <li v-for="person in rows" :key="person.id" class="flex min-h-12 items-center justify-between gap-3 px-3 py-2">
          <span class="min-w-0 break-words text-base text-content">{{ person.full_name }}</span>
          <span v-if="added.has(person.id)" class="shrink-0 text-sm text-content-muted">{{ t('projectWorkspaces.addedAs', { role: t(`projectWorkspaces.role.${added.get(person.id)}`) }) }}</span>
          <BaseButton v-else class="shrink-0" variant="secondary" size="sm" :loading="busy === person.id" :aria-label="t('projectWorkspaces.addOf', { name: person.full_name })" @click="pick(person)">
            <UserPlus v-if="busy !== person.id" class="size-4" aria-hidden="true" />
            {{ t('projectWorkspaces.add') }}
          </BaseButton>
        </li>
      </ul>
      <p v-if="total > PAGE_SIZE" class="text-sm text-content-muted">{{ t('projectWorkspaces.refineSearch', { count: PAGE_SIZE, total }) }}</p>
    </div>
    <template #footer>
      <BaseButton variant="secondary" @click="open = false">{{ t('projectWorkspaces.done') }}</BaseButton>
    </template>
  </BaseDialog>
</template>
