<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { CircleCheck, CircleX, FileUp, LoaderCircle, Upload } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import BaseTable from '@/components/data-display/BaseTable.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import { useToast } from '@/composables/useToast'
import { useEmployeeMutations, useImportJob } from '@/modules/employees/composables/useEmployees'
import { employeeErrorMessage } from '@/modules/employees/employeeErrors'
import type { ImportMode, ImportRowError } from '@/modules/employees/types'
import { isApiError } from '@/services/http'
import type { TableColumn } from '@/types/table'

// Imports employees from a CSV file: first a check that writes nothing (`dry_run`), then, when the file is right, the real import
// (`commit`). The server answers at once and a queue works on the file, so the dialog asks how it is going until it has ended (and
// stops asking when it is closed: the import goes on without it). One mistake anywhere and nothing is written; the report names
// the row and the column of each, never a value of the file.
const open = defineModel<boolean>('open', { required: true })

const { t, te } = useI18n()
const toast = useToast()
const client = useQueryClient()
const { startImport } = useEmployeeMutations()

// The server's own ceiling (IMPORT_MAX_BYTES); a bigger file is refused here so it is not uploaded for nothing.
const MAX_BYTES = 10 * 1024 * 1024
const fileId = useId()
const modeName = useId()

const file = ref<File | null>(null)
const mode = ref<ImportMode>('dry_run')
const fileError = ref<string | null>(null)
const formError = ref<string | null>(null)
const jobId = ref<string | null>(null)
const lastMode = ref<ImportMode>('dry_run')
const input = ref<HTMLInputElement | null>(null)

const { job, expired } = useImportJob(jobId)
const data = computed(() => job.data.value)
const ended = computed(() => data.value?.status === 'SUCCEEDED' || data.value?.status === 'FAILED')
const working = computed(() => jobId.value !== null && !ended.value && !job.isError.value && !expired.value)
const pending = computed(() => startImport.isPending.value)

// `immediate`: the page may mount the dialog already open.
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    reset()
    mode.value = 'dry_run'
  },
  { immediate: true },
)

function reset(): void {
  file.value = null
  fileError.value = null
  formError.value = null
  jobId.value = null
  if (input.value !== null) input.value.value = ''
}

// A commit that has ended well changed the employees: the list is read again, and the person is told once.
const told = ref<string | null>(null)
watch(data, (current) => {
  if (current === undefined || current.status !== 'SUCCEEDED' || current.mode !== 'COMMIT' || told.value === current.id) return
  told.value = current.id
  toast.success(t('employees.importDone', { count: current.created_count }))
  void client.invalidateQueries({ queryKey: ['employees', 'list'] })
})

function onFile(event: Event): void {
  const chosen = (event.target as HTMLInputElement).files?.[0] ?? null
  file.value = chosen
  fileError.value = null
  formError.value = null
  if (chosen !== null && chosen.size === 0) fileError.value = t('employees.importEmpty')
  else if (chosen !== null && chosen.size > MAX_BYTES) fileError.value = t('employees.importTooLarge')
}

const GROUP_KEY: Record<string, string> = { salary: 'employees.groupSalary', contract: 'employees.groupContract', personal_data: 'employees.groupPersonal' }
const columnLabel = (column: string): string => (te(`employees.importColumn.${column}`) ? t(`employees.importColumn.${column}`) : column)
const listOf = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [])

function showFailure(error: unknown): void {
  if (!isApiError(error)) throw error
  if (error.code === 'import_columns_forbidden') {
    const groups = listOf(error.details.groups).map((group) => t(GROUP_KEY[group] ?? 'employees.groupPersonal'))
    formError.value = t('employees.importColumnsForbidden', { groups: [...new Set(groups)].join(', ') })
    return
  }
  if (error.code === 'import_columns_unknown' || error.code === 'import_columns_missing') {
    const columns = listOf(error.details.columns).join(', ')
    formError.value = t(error.code === 'import_columns_unknown' ? 'employees.importColumnsUnknown' : 'employees.importColumnsMissing', { columns })
    return
  }
  const message = employeeErrorMessage(error, t)
  if (message !== null) formError.value = message
  else if (error.status === 422) fileError.value = error.fields.file?.[0] ?? t('employees.errorGeneric')
  else if (error.status === 409 || error.status === 403) formError.value = t('employees.errorGeneric')
  // 401, a plain 403, 429, server trouble and a lost network were already announced by the shared hooks.
}

async function submit(chosen: ImportMode = mode.value): Promise<void> {
  formError.value = null
  if (pending.value || working.value) return
  if (file.value === null) {
    fileError.value = t('employees.importFileRequired')
    return
  }
  if (fileError.value !== null) return
  try {
    const started = await startImport.mutateAsync({ file: file.value, mode: chosen })
    lastMode.value = chosen
    jobId.value = started.id
  } catch (error) {
    showFailure(error)
  }
}

// Back to choosing a file, keeping the mode.
function another(): void {
  const keep = mode.value
  reset()
  mode.value = keep
}

const wholeFileFailure = computed(() => data.value?.status === 'FAILED' && data.value.errors.length === 1 && data.value.errors[0]?.row === 0)
const failureText = (error: ImportRowError | undefined): string => (error !== undefined && te(`employees.importWhole.${error.code}`) ? t(`employees.importWhole.${error.code}`) : t('employees.importWholeUnknown'))
const codeText = (code: string): string => (te(`employees.importCode.${code}`) ? t(`employees.importCode.${code}`) : t('employees.importCodeUnknown', { code }))

interface ErrorRow {
  id: number
  row: number
  column: string
  problem: string
}

const errorRows = computed<ErrorRow[]>(() => (data.value?.errors ?? []).map((error, index) => ({ id: index, row: error.row, column: error.column === null ? '—' : columnLabel(error.column), problem: codeText(error.code) })))
const columns = computed<TableColumn[]>(() => [
  { key: 'row', label: t('employees.importColRow'), align: 'right' },
  { key: 'column', label: t('employees.importColColumn') },
  { key: 'problem', label: t('employees.importColProblem') },
])
const hiddenErrors = computed(() => Math.max(0, (data.value?.error_count ?? 0) - errorRows.value.length))
const progressText = computed(() => (lastMode.value === 'commit' ? t('employees.importRunningCommit') : t('employees.importRunningDry')))
</script>

<template>
  <BaseDialog v-model:open="open" size="lg" :title="t('employees.importTitle')" :description="t('employees.importDescription')" :close-label="t('common.close')">
    <div class="flex flex-col gap-4">
      <template v-if="jobId === null">
        <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>

        <div class="flex flex-col gap-1.5">
          <span class="text-sm font-medium text-content" aria-hidden="true">{{ t('employees.importFile') }}<span class="text-danger-ink"> *</span></span>
          <!-- The box of the browser writes its own words in its own language, so it is hidden and a button of ours opens it; the
               input stays in the page, reachable by keyboard and named by the label below. -->
          <div class="flex flex-wrap items-center gap-3">
            <input :id="fileId" ref="input" type="file" accept=".csv,text/csv" :aria-invalid="fileError ? 'true' : undefined" class="peer sr-only" @change="onFile">
            <label
              :for="fileId"
              class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-md border border-line-strong bg-surface-raised px-4 text-base text-content hover:bg-surface-muted peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-(--focus)"
              :class="fileError ? 'border-danger' : ''"
            >
              <FileUp class="size-4" aria-hidden="true" />
              {{ t('employees.importChoose') }}
            </label>
            <span class="min-w-0 break-all text-base" :class="file ? 'text-content' : 'text-content-muted'">{{ file ? file.name : t('employees.importNoFile') }}</span>
          </div>
          <p v-if="fileError" class="text-sm text-danger-ink" role="alert">{{ fileError }}</p>
          <p class="text-sm text-content-muted">{{ t('employees.importFileHint') }}</p>
        </div>

        <fieldset class="flex flex-col gap-2">
          <legend class="mb-1 text-sm font-medium text-content">{{ t('employees.importMode') }}</legend>
          <label class="flex cursor-pointer items-start gap-2 text-base">
            <input v-model="mode" type="radio" :name="modeName" value="dry_run" class="mt-1 size-4 accent-primary">
            <span><span class="font-medium">{{ t('employees.importModeDry') }}</span><span class="block text-sm text-content-muted">{{ t('employees.importModeDryHint') }}</span></span>
          </label>
          <label class="flex cursor-pointer items-start gap-2 text-base">
            <input v-model="mode" type="radio" :name="modeName" value="commit" class="mt-1 size-4 accent-primary">
            <span><span class="font-medium">{{ t('employees.importModeCommit') }}</span><span class="block text-sm text-content-muted">{{ t('employees.importModeCommitHint') }}</span></span>
          </label>
        </fieldset>

        <div class="flex justify-end gap-2">
          <BaseButton variant="secondary" @click="open = false">{{ t('common.cancel') }}</BaseButton>
          <BaseButton :loading="pending" :disabled="file === null || fileError !== null" @click="submit()">
            <Upload class="size-4" aria-hidden="true" />
            {{ mode === 'commit' ? t('employees.importStartCommit') : t('employees.importStartDry') }}
          </BaseButton>
        </div>
      </template>

      <template v-else>
        <p v-if="expired && !ended" class="rounded-md border border-warning bg-warning-soft px-3 py-2 text-sm text-warning-ink" role="alert">{{ t('employees.importExpired') }}</p>

        <p v-else-if="job.isError.value && !ended" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">
          {{ t('employees.importLoadFailed') }}
          <button type="button" class="underline" @click="job.refetch()">{{ t('employees.retry') }}</button>
        </p>

        <div v-else-if="working" class="flex flex-col gap-2" role="status" aria-live="polite">
          <p class="flex items-center gap-2 text-base"><LoaderCircle class="size-5 animate-spin text-primary" aria-hidden="true" />{{ progressText }}</p>
          <p class="text-sm text-content-muted">{{ t('employees.importRunningHint') }}</p>
        </div>

        <template v-else-if="data?.status === 'SUCCEEDED'">
          <p class="flex items-start gap-2 rounded-md border border-success bg-success-soft px-3 py-2 text-base text-success-ink" role="status">
            <CircleCheck class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <span v-if="data.mode === 'DRY_RUN'">{{ t('employees.importDryOk', { count: data.total_rows ?? 0 }) }}</span>
            <span v-else>{{ t('employees.importCommitOk', { count: data.created_count }) }}</span>
          </p>
          <div class="flex justify-end gap-2">
            <BaseButton v-if="data.mode === 'DRY_RUN'" variant="secondary" @click="another">{{ t('employees.importAnother') }}</BaseButton>
            <BaseButton v-if="data.mode === 'DRY_RUN'" :loading="pending" @click="submit('commit')">
              <Upload class="size-4" aria-hidden="true" />
              {{ t('employees.importStartCommit') }}
            </BaseButton>
            <BaseButton v-else @click="open = false">{{ t('common.close') }}</BaseButton>
          </div>
        </template>

        <template v-else-if="data?.status === 'FAILED'">
          <p v-if="formError" class="rounded-md border border-danger bg-danger-soft px-3 py-2 text-sm text-danger-ink" role="alert">{{ formError }}</p>
          <p class="flex items-start gap-2 rounded-md border border-danger bg-danger-soft px-3 py-2 text-base text-danger-ink" role="alert">
            <CircleX class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <span v-if="wholeFileFailure">{{ failureText(data.errors[0]) }}</span>
            <span v-else>{{ t('employees.importFailed', { count: data.error_count }) }}</span>
          </p>
          <template v-if="!wholeFileFailure">
            <div class="max-h-72 overflow-y-auto">
              <BaseTable :label="t('employees.importErrors')" :columns="columns" :rows="errorRows" :empty-title="t('employees.importErrorsEmpty')" />
            </div>
            <p v-if="hiddenErrors > 0" class="text-sm text-content-muted">{{ t('employees.importMoreErrors', { shown: errorRows.length, count: data.error_count }) }}</p>
          </template>
          <div class="flex justify-end gap-2">
            <BaseButton variant="secondary" @click="open = false">{{ t('common.close') }}</BaseButton>
            <BaseButton @click="another">{{ t('employees.importAnother') }}</BaseButton>
          </div>
        </template>
      </template>
    </div>
  </BaseDialog>
</template>
