import { vi } from 'vitest'

type Listener = (event: { matches: boolean }) => void

// A window of a given width for matchMedia, which jsdom does not implement. Only "(min-width: Npx)" queries are
// understood, which is all the layout asks. setWidth() resizes the window and tells every listener whose answer changed.
export function fakeViewport(initialWidth: number) {
  let width = initialWidth
  const lists = new Set<{ matches: boolean; query: string; listeners: Set<Listener> }>()
  const answer = (query: string) => {
    const min = /\(min-width:\s*(\d+)px\)/.exec(query)
    if (min === null) throw new Error(`fakeViewport does not understand "${query}"`)
    return width >= Number(min[1])
  }

  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => {
      const list = { matches: answer(query), query, listeners: new Set<Listener>() }
      lists.add(list)
      return {
        get matches() {
          return list.matches
        },
        media: query,
        addEventListener: (_type: string, listener: Listener) => list.listeners.add(listener),
        removeEventListener: (_type: string, listener: Listener) => list.listeners.delete(listener),
      }
    }),
  )

  return {
    setWidth(next: number): void {
      width = next
      for (const list of lists) {
        const matches = answer(list.query)
        if (matches === list.matches) continue
        list.matches = matches
        list.listeners.forEach((listener) => listener({ matches }))
      }
    },
  }
}
