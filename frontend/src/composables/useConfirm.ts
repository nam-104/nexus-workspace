import { readonly, shallowRef } from 'vue'

export interface ConfirmOptions {
  title: string
  message?: string
  confirmLabel?: string
  cancelLabel?: string
  /** A destructive action: the confirm button is red and the safe answer gets the focus. */
  danger?: boolean
}

interface Pending {
  options: ConfirmOptions
  resolve: (confirmed: boolean) => void
}

const pending = shallowRef<Pending | null>(null)

function settle(confirmed: boolean): void {
  const current = pending.value
  pending.value = null
  current?.resolve(confirmed)
}

/**
 * Asks the user and resolves true (confirmed) or false (cancelled, Escape, replaced by a newer question, the host went
 * away or the route changed). It is the replacement for window.confirm(); ConfirmHost shows the question.
 */
export function confirm(options: ConfirmOptions): Promise<boolean> {
  settle(false)
  return new Promise<boolean>((resolve) => {
    pending.value = { options, resolve }
  })
}

/** Answers "no" to the open question, if any; called when the route changes or the host unmounts. */
export function cancelPendingConfirm(): void {
  settle(false)
}

export function useConfirm() {
  return {
    confirm,
    pending: readonly(pending),
    accept: () => settle(true),
    cancel: () => settle(false),
  }
}
