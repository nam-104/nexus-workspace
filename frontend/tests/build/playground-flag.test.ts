import { resolve } from 'node:path'
import { beforeEach, describe, expect, it } from 'vitest'
import { build } from 'vite'

// Builds the real app in memory, once with the playground flag off (the default for builds) and once on.
const root = resolve(__dirname, '../..')

async function chunkNames(): Promise<string[]> {
  const result = await build({ root, logLevel: 'silent', build: { write: false } })
  const outputs = (Array.isArray(result) ? result : [result]).flatMap((item) => ('output' in item ? item.output : []))
  return outputs.map((item) => item.fileName)
}

// Vitest itself runs with the flag on (dev server mode), so each case starts from an unset variable.
beforeEach(() => {
  delete process.env.VITE_PLAYGROUND
})

describe('playground in builds', () => {
  it('is left out of a production build by default', async () => {
    expect((await chunkNames()).filter((name) => name.includes('Playground'))).toEqual([])
  }, 60_000)

  it('is included when VITE_PLAYGROUND=true', async () => {
    process.env.VITE_PLAYGROUND = 'true'
    expect((await chunkNames()).some((name) => name.includes('Playground'))).toBe(true)
  }, 60_000)
})
