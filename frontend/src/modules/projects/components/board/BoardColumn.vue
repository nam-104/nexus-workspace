<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '@/components/ui/BaseButton.vue'
import { useDropColumn } from '@/modules/projects/components/board/useBoardDrag'
import type { BoardColumn } from '@/modules/projects/types'

// A column: its name, how many cards it has, and its cards in the slot. More of them are read shortly before the end is scrolled to;
// the button there does the same, and is the way on after a failure. `still` while the cards must not change (a drag).
const props = defineProps<{ column: BoardColumn; canDrop: boolean; loadingMore: boolean; failedMore: boolean; still: boolean }>()
const emit = defineEmits<{ more: [] }>()

const { t } = useI18n()
const headingId = useId()
const area = ref<HTMLElement | null>(null)
useDropColumn(() => props.column.id, area)

const left = computed(() => props.column.total - props.column.tasks.length)
const statusName = computed(() => t(`status.${props.column.status}`))

const end = ref<HTMLElement | null>(null)
const endSeen = ref(false)
let observer: IntersectionObserver | null = null
watch(
  end,
  (element) => {
    observer?.disconnect()
    endSeen.value = false
    if (element === null || typeof IntersectionObserver === 'undefined') return
    observer = new IntersectionObserver((entries) => (endSeen.value = entries.at(-1)?.isIntersecting ?? false), { root: area.value, rootMargin: '0px 0px 200px 0px' })
    observer.observe(element)
  },
  { flush: 'post' },
)
onBeforeUnmount(() => observer?.disconnect())

// The end may still be in view once more cards are there: ask again.
watch([endSeen, () => props.column.tasks.length, () => props.still], () => {
  if (endSeen.value && !props.still && !props.failedMore && !props.loadingMore) emit('more')
}, { flush: 'post' })
</script>

<template>
  <section class="flex max-h-[max(24rem,calc(100dvh-12rem))] min-h-96 w-72 shrink-0 flex-col rounded-lg border border-line bg-surface-muted" :aria-labelledby="headingId" :data-column="column.id">
    <header class="flex items-start justify-between gap-2 px-3 pt-3 pb-2">
      <div class="min-w-0">
        <h2 :id="headingId" class="text-base font-semibold break-words text-content">{{ column.name }}</h2>
        <p v-if="column.name !== statusName" class="text-sm text-content-muted">{{ statusName }}</p>
      </div>
      <span class="shrink-0 text-sm font-medium text-content-muted">{{ column.total }}<span class="sr-only"> {{ t('board.cards') }}</span></span>
    </header>
    <div ref="area" class="focus-ring flex min-h-32 flex-1 flex-col gap-2 overflow-y-auto rounded-lg px-2 pb-2" :tabindex="canDrop ? undefined : 0" role="group" :aria-labelledby="headingId">
      <ul v-if="column.tasks.length > 0" class="flex flex-col gap-2" :aria-labelledby="headingId"><slot /></ul>
      <p v-else-if="column.total === 0" class="grid flex-1 place-items-center rounded-lg border border-dashed border-line-strong p-3 text-center text-sm text-content-muted">{{ canDrop ? t('board.dropHere') : t('board.columnEmpty') }}</p>
      <div v-if="left > 0" ref="end" class="flex flex-col items-center gap-1 py-1">
        <p v-if="failedMore" class="text-sm text-danger-ink" role="alert">{{ t('board.moreFailed') }}</p>
        <BaseButton variant="ghost" size="sm" :loading="loadingMore" @click="emit('more')">{{ t('board.more', { count: left }) }}</BaseButton>
      </div>
    </div>
  </section>
</template>
