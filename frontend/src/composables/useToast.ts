import { readonly, ref } from 'vue'

export type ToastVariant = 'success' | 'error' | 'warning' | 'info'

export interface ToastItem {
  id: number
  variant: ToastVariant
  message: string
  title?: string
  /** Milliseconds before it closes by itself; 0 keeps it until it is dismissed. */
  duration: number
}

export interface ToastOptions {
  title?: string
  duration?: number
}

// Errors stay longer: they are the ones the user has to read.
export const TOAST_DURATIONS: Readonly<Record<ToastVariant, number>> = { success: 4000, info: 4000, warning: 6000, error: 8000 }
export const MAX_TOASTS = 5

const toasts = ref<ToastItem[]>([])
let sequence = 0

function push(variant: ToastVariant, message: string, options: ToastOptions = {}): number {
  const id = ++sequence
  toasts.value.push({ id, variant, message, title: options.title, duration: options.duration ?? TOAST_DURATIONS[variant] })
  // Past the limit the oldest goes first.
  while (toasts.value.length > MAX_TOASTS) toasts.value.shift()
  return id
}

function dismiss(id: number): void {
  toasts.value = toasts.value.filter((toast) => toast.id !== id)
}

function clear(): void {
  toasts.value = []
}

export function useToast() {
  return {
    toasts: readonly(toasts),
    success: (message: string, options?: ToastOptions) => push('success', message, options),
    error: (message: string, options?: ToastOptions) => push('error', message, options),
    warning: (message: string, options?: ToastOptions) => push('warning', message, options),
    info: (message: string, options?: ToastOptions) => push('info', message, options),
    dismiss,
    clear,
  }
}
