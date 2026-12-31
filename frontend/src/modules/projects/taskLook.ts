import type { BadgeVariant } from '@/components/ui/BaseBadge.vue'
import type { TaskPriority } from '@/modules/projects/types'

export const PRIORITY_VARIANT: Record<TaskPriority, BadgeVariant> = { URGENT: 'danger', HIGH: 'warning', MEDIUM: 'info', LOW: 'neutral' }
