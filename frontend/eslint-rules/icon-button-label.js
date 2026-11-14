// BaseIconButton has no visible text, so it must carry an accessible name (ui-guidelines: tooltip + aria-label).
const COMPONENT_NAMES = new Set(['BaseIconButton', 'base-icon-button'])

function hasAriaLabel(element) {
  return element.startTag.attributes.some((attribute) => {
    if (attribute.directive) {
      return attribute.key.name.name === 'bind' && attribute.key.argument?.name === 'aria-label'
    }
    return attribute.key.name === 'aria-label' && attribute.value !== null && attribute.value.value.trim() !== ''
  })
}

export default {
  meta: {
    type: 'problem',
    schema: [],
    messages: {
      missing: 'BaseIconButton needs an aria-label (an icon-only button has no accessible name otherwise).',
    },
  },
  create(context) {
    return context.sourceCode.parserServices.defineTemplateBodyVisitor({
      VElement(node) {
        if (COMPONENT_NAMES.has(node.rawName) && !hasAriaLabel(node)) {
          context.report({ node, messageId: 'missing' })
        }
      },
    })
  },
}
