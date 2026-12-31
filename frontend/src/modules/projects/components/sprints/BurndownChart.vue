<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { burndownChart } from '@/modules/projects/burndownChart'
import type { BurndownDay } from '@/modules/projects/types'
import { formatDay } from '@/utils/formatDate'

// The tasks still to do at the end of each day of a sprint, next to the ideal line. Only the lines are SVG, stretched to the
// width there is; words and dots are HTML over them, so they keep their size. The same numbers are in a table below it.
const props = defineProps<{ name: string; days: readonly BurndownDay[] }>()

const NUMBER = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 1 })
const { t } = useI18n()
const chart = computed(() => burndownChart(props.days))
const dash = '—'

const plot = ref<HTMLElement | null>(null)
const pointed = ref<number | null>(null)
const day = computed(() => (pointed.value === null ? undefined : props.days[pointed.value]))
// The last day with a number: its dot stays, and a sprint in its first day has nothing else to show.
const last = computed(() => chart.value.remaining.reduce((found, point, index) => (point === null ? found : index), -1))
const dots = computed(() => [...new Set([last.value, pointed.value])].flatMap((index) => (index === null || index < 0 ? [] : (chart.value.remaining[index] ?? []))))

function follow(event: PointerEvent): void {
  const box = plot.value?.getBoundingClientRect()
  if (box === undefined || box.width === 0) return
  const share = (event.clientX - box.left) / box.width
  pointed.value = Math.min(props.days.length - 1, Math.max(0, Math.round(share * (props.days.length - 1))))
}

const shortDay = (date: string): string => `${Number(date.slice(8, 10))}/${Number(date.slice(5, 7))}`
const number = (value: number | null): string => (value === null ? dash : NUMBER.format(value))
</script>

<template>
  <div class="flex flex-col gap-3">
    <ul class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-content" aria-hidden="true">
      <li class="flex items-center gap-2"><span class="w-5 border-t-2 border-primary" />{{ t('sprints.burndown.remaining') }}</li>
      <li class="flex items-center gap-2"><span class="w-5 border-t-2 border-dashed border-line-strong" />{{ t('sprints.burndown.ideal') }}</li>
    </ul>

    <div class="pt-2 pr-5 pb-7 pl-9" role="img" :aria-label="t('sprints.burndown.chart', { name })">
      <div ref="plot" data-plot class="relative h-52 touch-pan-y" @pointermove="follow" @pointerdown="follow" @pointerleave="pointed = null">
        <div v-for="tick in chart.ticks" :key="tick.value" class="absolute inset-x-0 border-t border-line" :style="{ top: `${tick.y}%` }">
          <span class="absolute right-full mr-2 -translate-y-1/2 text-xs text-content-muted tabular-nums">{{ tick.value }}</span>
        </div>
        <span v-for="index in chart.labelled" :key="index" class="absolute top-full mt-2 -translate-x-1/2 text-xs whitespace-nowrap text-content-muted tabular-nums" :style="{ left: `${chart.at[index]}%` }">{{ shortDay(days[index]!.date) }}</span>

        <svg class="absolute inset-0 size-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none">
          <path data-line="ideal" :d="chart.idealLine" class="fill-none stroke-line-strong" stroke-width="2" stroke-dasharray="6 5" vector-effect="non-scaling-stroke" />
          <path data-line="remaining" :d="chart.remainingLine" class="fill-none stroke-primary" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
        </svg>

        <span v-if="pointed !== null" class="absolute inset-y-0 border-l border-line-strong" :style="{ left: `${chart.at[pointed]}%` }" />
        <span v-for="dot in dots" :key="dot.x" data-dot class="absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary ring-2 ring-surface-raised" :style="{ left: `${dot.x}%`, top: `${dot.y}%` }" />

        <div
          v-if="day !== undefined && pointed !== null"
          data-tooltip
          class="pointer-events-none absolute top-0 z-10 flex flex-col gap-1 rounded-md border border-line bg-surface-raised px-3 py-2 text-sm whitespace-nowrap text-content shadow-md"
          :class="chart.at[pointed]! > 50 ? '-translate-x-full -ml-2' : 'ml-2'"
          :style="{ left: `${chart.at[pointed]}%` }"
        >
          <span class="font-medium">{{ formatDay(day.date) }}</span>
          <span v-if="day.remaining === null" class="text-content-muted">{{ t('sprints.burndown.noNumber') }}</span>
          <span v-else class="flex justify-between gap-4"><span class="text-content-muted">{{ t('sprints.burndown.remaining') }}</span><span class="font-medium tabular-nums">{{ number(day.remaining) }}</span></span>
          <span v-if="day.ideal !== null" class="flex justify-between gap-4"><span class="text-content-muted">{{ t('sprints.burndown.ideal') }}</span><span class="tabular-nums">{{ number(day.ideal) }}</span></span>
        </div>
      </div>
    </div>

    <details>
      <summary class="focus-ring w-fit cursor-pointer rounded-sm text-sm font-medium text-primary hover:underline">{{ t('sprints.burndown.table') }}</summary>
      <div class="focus-ring mt-2 max-h-72 overflow-auto rounded-md border border-line" tabindex="0" role="region" :aria-label="t('sprints.burndown.tableOf', { name })">
        <table class="w-full text-sm text-content tabular-nums">
          <thead class="sticky top-0 bg-surface-muted text-left">
            <tr>
              <th scope="col" class="px-3 py-2 font-medium">{{ t('sprints.burndown.day') }}</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('sprints.burndown.remaining') }}</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('sprints.burndown.total') }}</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('sprints.burndown.ideal') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-line">
            <tr v-for="row in days" :key="row.date">
              <th scope="row" class="px-3 py-1.5 text-left font-normal whitespace-nowrap">{{ formatDay(row.date) }}</th>
              <td v-for="(value, at) in [row.remaining, row.total, row.ideal]" :key="at" class="px-3 py-1.5 text-right">
                <template v-if="value !== null">{{ number(value) }}</template>
                <template v-else><span aria-hidden="true" class="text-content-muted">{{ dash }}</span><span class="sr-only">{{ t('sprints.burndown.noNumber') }}</span></template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </details>
  </div>
</template>
