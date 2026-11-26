import { ESLint } from 'eslint'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'

// Each case lints a virtual file with the real project config: a rule that stops working fails here.
// Formatting-only rules are switched off so the "allowed" cases prove the policy rules, not the layout of the snippets.
const FORMATTING = ['vue/html-indent', 'vue/singleline-html-element-content-newline', 'vue/multiline-html-element-content-newline', 'vue/max-attributes-per-line', 'vue/html-self-closing', 'vue/html-closing-bracket-newline']
// The first case loads ESLint and the whole project config, which takes longer than the default 5 s on a busy machine.
vi.setConfig({ testTimeout: 30_000 })

const eslint = new ESLint({
  cwd: resolve(__dirname, '../..'),
  overrideConfig: { rules: Object.fromEntries(FORMATTING.map((rule) => [rule, 'off'])) },
})

async function ruleIds(filePath: string, code: string): Promise<string[]> {
  const [result] = await eslint.lintText(code, { filePath: resolve(__dirname, '../..', filePath) })
  return (result?.messages ?? []).map((message) => message.ruleId ?? `parse-error: ${message.message}`)
}

const vue = (template: string, script = '') => `<script setup lang="ts">\n${script}</script>\n<template>\n${template}\n</template>\n`

describe('ESLint blocks what the UI rules forbid', () => {
  const violations: Array<[string, string, string, string]> = [
    ['alert()', 'src/modules/hrm/a.ts', "alert('x')\n", 'no-alert'],
    ['window.confirm()', 'src/modules/hrm/a.ts', "window.confirm('x')\n", 'no-alert'],
    ['prompt()', 'src/modules/hrm/a.ts', "prompt('x')\n", 'no-alert'],
    ['shared code importing a module (alias)', 'src/components/ui/Bad.ts', "import { x } from '@/modules/hrm/x'\nexport { x }\n", 'no-restricted-imports'],
    ['shared code importing a module (relative)', 'src/composables/useBad.ts', "import { x } from '../modules/hrm/x'\nexport { x }\n", 'no-restricted-imports'],
    ['UI component calling services', 'src/components/ui/Bad.ts', "import { api } from '@/services/api'\nexport { api }\n", 'no-restricted-imports'],
    ['raw text in a template', 'src/modules/hrm/Page.vue', vue('<p>Xin chào</p>'), '@intlify/vue-i18n/no-raw-text'],
    ['palette colour class', 'src/modules/hrm/Page.vue', vue('<div class="bg-red-500" />'), 'vue/no-restricted-syntax'],
    ['palette colour class with variant', 'src/modules/hrm/Page.vue', vue('<div class="p-2 hover:text-blue-600" />'), 'vue/no-restricted-syntax'],
    ['arbitrary hex colour class', 'src/modules/hrm/Page.vue', vue('<div class="bg-[#fff]" />'), 'vue/no-restricted-syntax'],
    ['inline style hex', 'src/modules/hrm/Page.vue', vue('<div style="color: #fff" />'), 'vue/no-restricted-syntax'],
    ['BaseIconButton without aria-label', 'src/modules/hrm/Page.vue', vue('<BaseIconButton />'), 'local/icon-button-label'],
    ['BaseIconButton with empty aria-label', 'src/modules/hrm/Page.vue', vue('<BaseIconButton aria-label="" />'), 'local/icon-button-label'],
    ['kebab-case icon button without aria-label', 'src/modules/hrm/Page.vue', vue('<base-icon-button />'), 'local/icon-button-label'],
    ['image without alt', 'src/modules/hrm/Page.vue', vue('<img src="a.png">'), 'vuejs-accessibility/alt-text'],
    ['translation key missing from vi.json', 'src/modules/hrm/Page.vue', vue('<p>{{ t("hrm.nothing") }}</p>', 'const t = (key: string) => key\n'), '@intlify/vue-i18n/no-missing-keys'],
    ['v-html', 'src/modules/hrm/Page.vue', vue('<div v-html="html" />', 'const html = ""\n'), 'vue/no-v-html'],
  ]

  it.each(violations)('%s', async (_name, filePath, code, expected) => {
    expect(await ruleIds(filePath, code)).toContain(expected)
  })

  const allowed: Array<[string, string, string]> = [
    ['translated text and semantic classes', 'src/modules/hrm/Page.vue', vue('<p class="bg-surface text-danger hover:bg-surface-muted">{{ t("status.ACTIVE") }}</p>', 'const t = (key: string) => key\n')],
    ['BaseIconButton with static aria-label', 'src/modules/hrm/Page.vue', vue('<BaseIconButton aria-label="Edit" />')],
    ['BaseIconButton with bound aria-label', 'src/modules/hrm/Page.vue', vue('<BaseIconButton :aria-label="label" />', 'const label = "Edit"\n')],
    ['a module importing its own files', 'src/modules/hrm/a.ts', "import { x } from './x'\nexport { x }\n"],
    ['a module importing shared code', 'src/modules/hrm/a.ts', "import { x } from '@/composables/useX'\nexport { x }\n"],
    ['a service importing a service', 'src/services/a.ts', "import { x } from '@/services/x'\nexport { x }\n"],
  ]

  it.each(allowed)('allows: %s', async (_name, filePath, code) => {
    expect(await ruleIds(filePath, code)).toEqual([])
  })
})
