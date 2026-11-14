/** @type {import('stylelint').Config} */
export default {
  extends: ['stylelint-config-standard', 'stylelint-config-html/vue'],
  rules: {
    // Hard-coded colours live only in styles/ (tokens); everywhere else uses var(--...) or semantic classes.
    'color-no-hex': true,
    'color-named': 'never',
    'function-disallowed-list': ['rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color'],
    // Tailwind v4 at-rules.
    'at-rule-no-unknown': [true, { ignoreAtRules: ['theme', 'source', 'utility', 'variant', 'custom-variant', 'apply', 'plugin', 'config'] }],
    'import-notation': null,
    'custom-property-pattern': null,
    'selector-class-pattern': null,
  },
  overrides: [
    {
      files: ['src/styles/**/*.css'],
      rules: {
        'color-no-hex': null,
        'color-named': null,
        'function-disallowed-list': null,
      },
    },
  ],
}
