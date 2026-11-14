import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// ui-guidelines: icons come from lucide-vue-next, never from emoji or pictograph characters.
const EMOJI = /(?![©®™])\p{Extended_Pictographic}|\p{Emoji_Presentation}|️/u
const SOURCE_ROOT = resolve(__dirname, '../../src')
const EXTENSIONS = ['.ts', '.vue', '.css', '.json', '.html']

function files(directory: string): string[] {
  return readdirSync(directory).flatMap((name) => {
    const path = join(directory, name)
    return statSync(path).isDirectory() ? files(path) : EXTENSIONS.some((extension) => path.endsWith(extension)) ? [path] : []
  })
}

describe('no emoji in src/', () => {
  it('detects emoji and pictographs', () => {
    expect(EMOJI.test('Lưu 😀')).toBe(true)
    expect(EMOJI.test('Xong ✅')).toBe(true)
    expect(EMOJI.test('Cảnh báo ⚠️')).toBe(true)
  })

  it('does not flag Vietnamese text or common symbols', () => {
    expect(EMOJI.test('Tổng số nhân viên: 1.250 (đang làm) - © 2026 Nexus™')).toBe(false)
  })

  it('finds none in the sources', () => {
    const offenders = files(SOURCE_ROOT)
      .filter((path) => EMOJI.test(readFileSync(path, 'utf8')))
      .map((path) => relative(SOURCE_ROOT, path))
    expect(offenders).toEqual([])
  })
})
