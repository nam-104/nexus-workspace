import { resolve } from 'node:path'
import stylelint from 'stylelint'
import { describe, expect, it } from 'vitest'

async function rules(filePath: string, code: string): Promise<string[]> {
  const result = await stylelint.lint({ code, codeFilename: resolve(__dirname, '../..', filePath), cwd: resolve(__dirname, '../..') })
  return (result.results[0]?.warnings ?? []).map((warning) => warning.rule)
}

const vueStyle = (css: string) => `<template><div class="a" /></template>\n<style scoped>\n${css}\n</style>\n`

describe('Stylelint keeps raw colours inside styles/', () => {
  const violations: Array<[string, string, string, string]> = [
    ['hex colour in a component', 'src/modules/hrm/Page.vue', vueStyle('.a {\n  color: #fff;\n}'), 'color-no-hex'],
    ['named colour in a component', 'src/modules/hrm/Page.vue', vueStyle('.a {\n  color: red;\n}'), 'color-named'],
    ['rgb() in a component', 'src/modules/hrm/Page.vue', vueStyle('.a {\n  color: rgb(0 0 0);\n}'), 'function-disallowed-list'],
    ['hsl() in a component', 'src/modules/hrm/Page.vue', vueStyle('.a {\n  background: hsl(10 20% 30%);\n}'), 'function-disallowed-list'],
    ['hex colour in a css file outside styles/', 'src/modules/hrm/page.css', '.a {\n  color: #fff;\n}\n', 'color-no-hex'],
  ]

  it.each(violations)('%s', async (_name, filePath, code, expected) => {
    expect(await rules(filePath, code)).toContain(expected)
  })

  it('allows token colours in styles/', async () => {
    expect(await rules('src/styles/tokens.css', ':root {\n  --surface: #fff;\n}\n')).toEqual([])
  })

  it('allows var() in components', async () => {
    expect(await rules('src/modules/hrm/Page.vue', vueStyle('.a {\n  color: var(--text);\n}'))).toEqual([])
  })
})
