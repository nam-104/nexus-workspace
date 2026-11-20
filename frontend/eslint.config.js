import js from '@eslint/js'
import { defineConfig } from 'eslint/config'
import globals from 'globals'
import tseslint from 'typescript-eslint'
import pluginVue from 'eslint-plugin-vue'
import vueA11y from 'eslint-plugin-vuejs-accessibility'
import intlify from '@intlify/eslint-plugin-vue-i18n'
import iconButtonLabel from './eslint-rules/icon-button-label.js'

// Tailwind's default palette (bg-red-500...) is switched off in theme.css; this is the second layer, so a hard-coded
// colour fails lint even where Tailwind would silently ignore it.
const COLOR_UTILITIES = 'bg|text|border|ring|fill|stroke|from|to|via|divide|outline|shadow|accent|caret|decoration'
const PALETTE = 'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose'
const HARD_COLOR_CLASS = `/(^|[\\s:])(${COLOR_UTILITIES})-(${PALETTE})-\\d{2,3}(\\s|$|\\/)|(^|[\\s:])(${COLOR_UTILITIES})-\\[(#|rgb|hsl|oklch)/`
const HARD_COLOR_VALUE = '/#[0-9a-fA-F]{3,8}\\b|\\b(rgb|rgba|hsl|hsla|oklch)\\(/'

const SHARED_DIRECTORIES = ['src/components/**', 'src/composables/**', 'src/services/**', 'src/types/**', 'src/styles/**']

export default defineConfig([
  { ignores: ['*.json', 'dist/**', 'coverage/**', 'node_modules/**', 'tests/fixtures/**', 'playwright-report/**', 'test-results/**', 'test-results-real/**', '.vitest/**'] },
  js.configs.recommended,
  ...tseslint.configs.recommended,
  ...pluginVue.configs['flat/recommended'],
  ...vueA11y.configs['flat/recommended'],
  intlify.configs['flat/base'],
  {
    settings: { 'vue-i18n': { localeDir: './src/locales/*.json', messageSyntaxVersion: '^11.0.0' } },
  },
  {
    languageOptions: { globals: globals.browser, parserOptions: { parser: tseslint.parser, extraFileExtensions: ['.vue'] } },
  },
  {
    files: ['**/*.js', 'vite.config.ts'],
    languageOptions: { globals: globals.node },
  },
  {
    files: ['src/**/*.{ts,vue}'],
    plugins: { local: { rules: { 'icon-button-label': iconButtonLabel } } },
    rules: {
      // alert/confirm/prompt are replaced by ConfirmDialog and ToastContainer.
      'no-alert': 'error',
      'no-restricted-globals': [
        'error',
        { name: 'alert', message: 'Use useToast / ConfirmDialog instead of alert().' },
        { name: 'confirm', message: 'Use ConfirmDialog instead of confirm().' },
        { name: 'prompt', message: 'Use a dialog with a form instead of prompt().' },
      ],
      // Rule 7 of ui-guidelines: no text typed straight into templates.
      '@intlify/vue-i18n/no-raw-text': ['error', { ignorePattern: '^[-#:()\\[\\]{}.,;!?/\\\\|+*=<>%&@~^_"\'`\\s\\d]+$' }],
      'vue/no-v-html': 'error',
      'vue/no-restricted-syntax': [
        'error',
        {
          selector: `VAttribute[directive=false][key.name='class'] > VLiteral[value=${HARD_COLOR_CLASS}]`,
          message: 'Hard-coded colour in class. Use a semantic token (bg-surface, text-danger...).',
        },
        {
          selector: `VAttribute[directive=false][key.name='style'] > VLiteral[value=${HARD_COLOR_VALUE}]`,
          message: 'Hard-coded colour in style. Use a CSS variable from styles/tokens.css.',
        },
      ],
      'vue/multi-word-component-names': 'off',
      // Layout of attributes and tags is not a policy this project enforces (no formatter); TS covers optional props.
      'vue/max-attributes-per-line': 'off',
      'vue/singleline-html-element-content-newline': 'off',
      'vue/multiline-html-element-content-newline': 'off',
      'vue/require-default-prop': 'off',
      '@intlify/vue-i18n/no-missing-keys': 'error',
      // The label's for= is bound to a generated id (useId), which the default "nesting and id" requirement cannot see.
      'vuejs-accessibility/label-has-for': ['error', { required: { some: ['nesting', 'id'] } }],
    },
  },
  {
    files: ['src/**/*.vue'],
    rules: { 'local/icon-button-label': 'error' },
  },
  {
    files: ['src/locales/*.json'],
    rules: { '@typescript-eslint/no-unused-expressions': 'off' },
  },
  {
    // Shared code does not know about feature modules and UI components do not call the API.
    files: SHARED_DIRECTORIES.map((directory) => `${directory}/*.{ts,vue}`),
    rules: {
      'no-restricted-imports': [
        'error',
        {
          patterns: [
            { group: ['@/modules/*', '**/modules/*'], message: 'Shared code must not import from a feature module.' },
          ],
        },
      ],
    },
  },
  {
    files: ['src/components/**/*.{ts,vue}'],
    rules: {
      'no-restricted-imports': [
        'error',
        {
          patterns: [
            { group: ['@/modules/*', '**/modules/*'], message: 'Shared code must not import from a feature module.' },
            { group: ['@/services/*', '**/services/*'], message: 'UI components must not call the API; use a composable.' },
          ],
        },
      ],
    },
  },
])
