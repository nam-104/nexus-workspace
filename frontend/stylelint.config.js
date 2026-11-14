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
    // Token files group custom properties with blank lines and comments on purpose.
    'custom-property-empty-line-before': null,
    // &:focus-visible inside @utility is Tailwind v4 syntax; the scoping root is the generated class.
    'nesting-selector-no-missing-scoping-root': null,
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
