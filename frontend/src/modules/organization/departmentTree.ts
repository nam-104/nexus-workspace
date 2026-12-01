import type { DepartmentNode } from '@/modules/organization/types'

export interface FlatDepartment {
  node: DepartmentNode
  depth: number
}

// Every node in reading order (a parent, then what is under it), with how deep it sits: for a list of places to choose from.
export function flattenDepartments(nodes: DepartmentNode[], depth = 0): FlatDepartment[] {
  return nodes.flatMap((node) => [{ node, depth }, ...flattenDepartments(node.children, depth + 1)])
}

export function countDepartments(nodes: DepartmentNode[]): number {
  return nodes.reduce((sum, node) => sum + 1 + countDepartments(node.children), 0)
}

// How deep the deepest node sits (a lone root is 1).
export function treeDepth(nodes: DepartmentNode[]): number {
  return nodes.reduce((deepest, node) => Math.max(deepest, 1 + treeDepth(node.children)), 0)
}

// Lower case without accents, so "ke toan" finds "Kế toán".
export function foldText(text: string): string {
  return text
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .replace(/đ/gi, 'd')
    .toLowerCase()
}

// What is left of the tree for a search: a department whose name or code contains the text, with every department above it
// (so the match keeps its place in the organisation) and everything below it (what a match contains is part of it).
// Nodes are copied, the tree of the server is never changed. No text keeps the whole tree.
export function filterDepartments(nodes: DepartmentNode[], text: string): DepartmentNode[] {
  const needle = foldText(text.trim())
  if (needle === '') return nodes
  const walk = (list: DepartmentNode[]): DepartmentNode[] =>
    list.flatMap((node) => {
      if (foldText(node.name).includes(needle) || foldText(node.code).includes(needle)) return [node]
      const children = walk(node.children)
      return children.length > 0 ? [{ ...node, children }] : []
    })
  return walk(nodes)
}

// The ids of the nodes that have children and sit `depth` levels or more below the top (the top is 0): the branches an
// organisation chart starts closed, so a deep company opens to its first levels and not to a wall of boxes.
export function branchIdsFromDepth(nodes: DepartmentNode[], depth: number, level = 0): string[] {
  return nodes.flatMap((node) => [...(node.children.length > 0 && level >= depth ? [node.id] : []), ...branchIdsFromDepth(node.children, depth, level + 1)])
}

// The ids of every node that has children: what "open everything" and an open search result expand.
export function branchIds(nodes: DepartmentNode[]): string[] {
  return nodes.flatMap((node) => (node.children.length > 0 ? [node.id, ...branchIds(node.children)] : []))
}
