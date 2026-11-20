import { onBeforeUnmount, ref } from 'vue'

// A wait that counts down in whole seconds (the time a 429 asked for, the pause before a mail may be asked for again).
// `seconds` is 0 when nothing is being waited for; the timer stops with the component that started it.
export function useCountdown() {
  const seconds = ref(0)
  let timer: ReturnType<typeof setInterval> | null = null

  function stop(): void {
    if (timer !== null) clearInterval(timer)
    timer = null
  }

  function start(total: number): void {
    stop()
    seconds.value = Math.max(0, Math.ceil(total))
    if (seconds.value === 0) return
    timer = setInterval(() => {
      seconds.value -= 1
      if (seconds.value <= 0) {
        seconds.value = 0
        stop()
      }
    }, 1000)
  }

  onBeforeUnmount(stop)

  return { seconds, start, stop }
}
