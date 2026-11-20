<script setup lang="ts">
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSwitch from '@/components/ui/BaseSwitch.vue'
import { permissionLabelKey, permissionModuleKey } from '@/modules/authorization/permissionText'
import type { PermissionInfo } from '@/modules/authorization/types'
import { DATA_SCOPES, type DataScope } from '@/types/auth'

// The permissions of a role, grouped by module: an on/off permission is a switch, a permission that reaches business data
// is a choice of scope (or none). Without `editable` it only shows what the role holds. A phone gets one permission per
// block (name above, control below) instead of a wide table.
const props = withDefaults(
  defineProps<{
    catalog: PermissionInfo[]
    // What the role holds now: permission code => scope. A permission that is not a key is not held.
    modelValue: Record<string, DataScope>
    // What is saved on the server: rows that differ from it are marked as changed.
    baseline?: Record<string, DataScope>
    editable?: boolean
  }>(),
  { editable: false, baseline: undefined },
)

const emit = defineEmits<{ 'update:modelValue': [grants: Record<string, DataScope>] }>()

const { t, te } = useI18n()
const prefix = useId()

const groups = computed(() => {
  const byModule = new Map<string, PermissionInfo[]>()
  for (const permission of props.catalog) {
    byModule.set(permission.module, [...(byModule.get(permission.module) ?? []), permission])
  }
  return [...byModule.entries()].map(([module, permissions]) => ({ module, permissions }))
})

const label = (code: string) => (te(`permissionLabels.${permissionLabelKey(code)}`) ? t(`permissionLabels.${permissionLabelKey(code)}`) : code)
const moduleLabel = (module: string) => (te(`permissionModules.${permissionModuleKey(module)}`) ? t(`permissionModules.${permissionModuleKey(module)}`) : module)
const scopeLabel = (scope: DataScope | undefined) => t(`scopes.${scope ?? 'none'}`)
const changed = (code: string) => props.baseline !== undefined && props.baseline[code] !== props.modelValue[code]

function setGrant(code: string, scope: DataScope | null): void {
  const next = { ...props.modelValue }
  if (scope === null) delete next[code]
  else next[code] = scope
  emit('update:modelValue', next)
}

function options(permission: PermissionInfo) {
  const allowed = DATA_SCOPES.filter((scope) => permission.allowed_scopes.includes(scope))
  return [{ value: 'none', label: scopeLabel(undefined) }, ...allowed.map((scope) => ({ value: scope, label: scopeLabel(scope) }))]
}

function onScope(code: string, value: string): void {
  setGrant(code, value === 'none' ? null : (value as DataScope))
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <section v-for="group in groups" :key="group.module" :aria-labelledby="`${prefix}-${group.module}`" class="rounded-lg border border-line bg-surface-raised">
      <h3 :id="`${prefix}-${group.module}`" class="border-b border-line px-4 py-3 text-base font-semibold text-content">{{ moduleLabel(group.module) }}</h3>
      <ul class="divide-y divide-line">
        <li v-for="permission in group.permissions" :key="permission.code" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4" :data-permission="permission.code">
          <div class="flex min-w-0 flex-col gap-0.5">
            <span class="flex flex-wrap items-center gap-2 text-base text-content">
              {{ label(permission.code) }}
              <BaseBadge v-if="changed(permission.code)" variant="warning">{{ t('roles.changed') }}</BaseBadge>
            </span>
            <span class="text-sm break-all text-content-muted">{{ permission.code }}</span>
          </div>

          <template v-if="editable">
            <div v-if="permission.scoped" class="w-full sm:w-52 sm:shrink-0">
              <BaseSelect
                :label="t('roles.scopeFor', { permission: label(permission.code) })"
                hide-label
                :options="options(permission)"
                :model-value="modelValue[permission.code] ?? 'none'"
                @update:model-value="onScope(permission.code, $event)"
              />
            </div>
            <BaseSwitch
              v-else
              :label="label(permission.code)"
              hide-label
              :model-value="permission.code in modelValue"
              @update:model-value="setGrant(permission.code, $event ? 'TENANT' : null)"
            />
          </template>
          <template v-else>
            <BaseBadge v-if="permission.scoped" :variant="modelValue[permission.code] === undefined ? 'neutral' : 'primary'">{{ scopeLabel(modelValue[permission.code]) }}</BaseBadge>
            <BaseBadge v-else :variant="permission.code in modelValue ? 'success' : 'neutral'">{{ permission.code in modelValue ? t('roles.on') : t('roles.off') }}</BaseBadge>
          </template>
        </li>
      </ul>
    </section>
  </div>
</template>
