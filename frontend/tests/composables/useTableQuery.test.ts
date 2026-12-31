import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, type LocationQueryRaw } from 'vue-router'
import { describe, expect, it } from 'vitest'
import { DEFAULT_PER_PAGE, PER_PAGE_OPTIONS, useTableQuery, type TableQueryOptions } from '@/composables/useTableQuery'

async function setup(query: LocationQueryRaw = {}, options: TableQueryOptions = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { render: () => h('div') } }] })
  await router.push({ path: '/', query })
  await router.isReady()
  let api!: ReturnType<typeof useTableQuery>
  mount(
    defineComponent({
      setup() {
        api = useTableQuery(options)
        return () => h('div')
      },
    }),
    { global: { plugins: [router] } },
  )
  return { router, api }
}

describe('useTableQuery: reading the URL', () => {
  it('uses the defaults for a bare URL', async () => {
    const { api } = await setup()
    expect(api.page.value).toBe(1)
    expect(api.perPage.value).toBe(DEFAULT_PER_PAGE)
    expect(api.sort.value).toBe('')
    expect(api.filters.value).toEqual({})
  })

  it('reads page, per_page, sort and filters', async () => {
    const { api } = await setup({ page: '3', per_page: '50', sort: '-name', 'filter[status]': 'ACTIVE' })
    expect(api.page.value).toBe(3)
    expect(api.perPage.value).toBe(50)
    expect(api.sort.value).toBe('-name')
    expect(api.filters.value).toEqual({ status: 'ACTIVE' })
  })

  it.each(['abc', '0', '-2', '1.5', '', '1e3', '9999999999'])('falls back to page 1 for page=%s', async (page) => {
    const { api } = await setup({ page })
    expect(api.page.value).toBe(1)
  })

  it.each(['abc', '0', '15', '1000', ''])('falls back to the default size for per_page=%s', async (per_page) => {
    const { api } = await setup({ per_page })
    expect(api.perPage.value).toBe(DEFAULT_PER_PAGE)
  })

  it('accepts every size offered by the pagination', async () => {
    for (const size of PER_PAGE_OPTIONS) {
      const { api } = await setup({ per_page: String(size) })
      expect(api.perPage.value).toBe(size)
    }
  })

  it('uses the configured defaults', async () => {
    const { api } = await setup({}, { defaultSort: '-created_at', defaultPerPage: 50 })
    expect(api.sort.value).toBe('-created_at')
    expect(api.perPage.value).toBe(50)
  })

  it('falls back to the default sort for a field outside the whitelist', async () => {
    const { api } = await setup({ sort: 'password' }, { sortable: ['name'], defaultSort: 'name' })
    expect(api.sort.value).toBe('name')
  })

  it('keeps a whitelisted sort and an empty one means the default', async () => {
    expect((await setup({ sort: '-name' }, { sortable: ['name'], defaultSort: 'name' })).api.sort.value).toBe('-name')
    expect((await setup({ sort: '' }, { sortable: ['name'], defaultSort: 'name' })).api.sort.value).toBe('name')
  })

  it('takes the first value when a key is repeated', async () => {
    const { api } = await setup({ page: ['4', '9'] })
    expect(api.page.value).toBe(4)
  })

  it('ignores filters that are empty or outside the whitelist', async () => {
    const { api } = await setup({ 'filter[status]': 'ACTIVE', 'filter[role]': '', 'filter[secret]': 'x' }, { filterable: ['status', 'role'] })
    expect(api.filters.value).toEqual({ status: 'ACTIVE' })
  })

  it('keeps every filter when no whitelist is given', async () => {
    const { api } = await setup({ 'filter[a]': '1', 'filter[b]': '2' })
    expect(api.filters.value).toEqual({ a: '1', b: '2' })
  })
})

describe('useTableQuery: writing the URL', () => {
  it('writes the page and leaves page 1 out', async () => {
    const { api, router } = await setup()
    await api.setPage(3)
    expect(router.currentRoute.value.query).toEqual({ page: '3' })
    await api.setPage(1)
    expect(router.currentRoute.value.query).toEqual({})
  })

  it('never writes a page below 1 or a fraction', async () => {
    const { api, router } = await setup()
    await api.setPage(0)
    expect(api.page.value).toBe(1)
    await api.setPage(2.9)
    expect(router.currentRoute.value.query.page).toBe('2')
  })

  it('starts again from page 1 when the size changes', async () => {
    const { api, router } = await setup({ page: '4' })
    await api.setPerPage(50)
    expect(router.currentRoute.value.query).toEqual({ per_page: '50' })
  })

  it('starts again from page 1 when the sort changes', async () => {
    const { api, router } = await setup({ page: '4' })
    await api.setSort('-name')
    expect(router.currentRoute.value.query).toEqual({ sort: '-name' })
  })

  it('starts again from page 1 when a filter changes, and keeps the other filters', async () => {
    const { api, router } = await setup({ page: '4', 'filter[status]': 'ACTIVE' })
    await api.setFilter('role', 'ADMIN')
    expect(router.currentRoute.value.query).toEqual({ 'filter[status]': 'ACTIVE', 'filter[role]': 'ADMIN' })
  })

  it('removes a filter set to null or an empty string', async () => {
    const { api, router } = await setup({ 'filter[status]': 'ACTIVE', 'filter[role]': 'ADMIN' })
    await api.setFilter('status', null)
    expect(router.currentRoute.value.query).toEqual({ 'filter[role]': 'ADMIN' })
    await api.setFilter('role', '')
    expect(router.currentRoute.value.query).toEqual({})
  })

  it('writes the search, trimmed, from page 1, and an empty search leaves the URL', async () => {
    const { api, router } = await setup({ page: '3', 'filter[status]': 'ACTIVE' })
    await api.setSearch('  an  ')
    expect(router.currentRoute.value.query).toEqual({ 'filter[status]': 'ACTIVE', search: 'an' })
    await api.setSearch('')
    expect(router.currentRoute.value.query).toEqual({ 'filter[status]': 'ACTIVE' })
  })

  it('keeps the search while the page, size, sort or a filter changes', async () => {
    const { api, router } = await setup({ search: 'an' })
    await api.setPage(2)
    await api.setSort('name')
    await api.setFilter('role_id', 'r1')
    expect(router.currentRoute.value.query).toEqual({ search: 'an', sort: 'name', 'filter[role_id]': 'r1' })
  })

  it('leaves default values out of the URL', async () => {
    const { api, router } = await setup({ per_page: '50' }, { defaultSort: '-created_at' })
    await api.setSort('-created_at')
    await api.setPerPage(DEFAULT_PER_PAGE)
    expect(router.currentRoute.value.query).toEqual({})
  })

  it('keeps query keys the table does not own', async () => {
    const { api, router } = await setup({ tab: 'members', page: '2' })
    await api.setSort('name')
    expect(router.currentRoute.value.query).toEqual({ tab: 'members', sort: 'name' })
  })

  it('leaves the filters outside its whitelist alone, also on reset: they are of another view of the page', async () => {
    const { api, router } = await setup({ 'filter[status]': 'ACTIVE', 'filter[other]': 'x' }, { filterable: ['status'] })
    await api.setSort('name')
    expect(router.currentRoute.value.query).toEqual({ sort: 'name', 'filter[status]': 'ACTIVE', 'filter[other]': 'x' })
    await api.reset()
    expect(router.currentRoute.value.query).toEqual({ 'filter[other]': 'x' })
  })

  it('reset clears page, size, sort, search and filters but not other keys', async () => {
    const { api, router } = await setup({ tab: 'members', page: '2', per_page: '50', sort: 'name', search: 'an', 'filter[status]': 'ACTIVE' })
    await api.reset()
    expect(router.currentRoute.value.query).toEqual({ tab: 'members' })
  })

  it('follows the back button', async () => {
    const { api, router } = await setup()
    await api.setPage(2)
    await api.setPage(3)
    router.back()
    await new Promise((resolve) => setTimeout(resolve, 10))
    expect(api.page.value).toBe(2)
  })

  it('survives a reload: the same URL gives the same state', async () => {
    const first = await setup()
    await first.api.setSort('-name')
    await first.api.setFilter('status', 'ACTIVE')
    await first.api.setPage(2)
    const query = first.router.currentRoute.value.query
    const reloaded = await setup(query)
    expect(reloaded.api.sort.value).toBe('-name')
    expect(reloaded.api.filters.value).toEqual({ status: 'ACTIVE' })
    expect(reloaded.api.page.value).toBe(2)
  })
})

describe('useTableQuery: apiParams', () => {
  it('writes every value out, even the defaults, in the API names', async () => {
    const { api } = await setup()
    expect(api.apiParams.value).toEqual({ page: 1, per_page: 20 })
  })

  it('adds sort and filters in the API syntax', async () => {
    const { api } = await setup({ page: '2', per_page: '50', sort: '-name', 'filter[status]': 'ACTIVE' })
    expect(api.apiParams.value).toEqual({ page: 2, per_page: 50, sort: '-name', 'filter[status]': 'ACTIVE' })
  })

  it('adds the search only when there is one', async () => {
    expect((await setup({ search: '   ' })).api.apiParams.value).toEqual({ page: 1, per_page: 20 })
    expect((await setup({ search: 'an' })).api.apiParams.value).toEqual({ page: 1, per_page: 20, search: 'an' })
  })

  it('sends the default sort too', async () => {
    const { api } = await setup({}, { defaultSort: '-created_at' })
    expect(api.apiParams.value.sort).toBe('-created_at')
  })
})
