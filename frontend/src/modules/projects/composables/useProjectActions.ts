import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { confirm } from '@/composables/useConfirm'
import { useToast } from '@/composables/useToast'
import { useProjectMutations } from '@/modules/projects/composables/useProjects'
import { projectErrorMessage } from '@/modules/projects/projectErrors'
import type { Project, ProjectStatus } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// What can be done to a project besides editing it: asks where it must, does it and says what came of it; the same from the
// list and from the page of the project. `leave` runs once the project is gone and before anything is read again, so its own
// page is not asked for a project that is no more.
export function useProjectActions(leave?: () => Promise<unknown>) {
  const { t } = useI18n()
  const toast = useToast()
  const { changeStatus, archive, restore, remove, refresh, forget } = useProjectMutations()
  const busy = computed(() => changeStatus.isPending.value || archive.isPending.value || restore.isPending.value || remove.isPending.value)

  async function gone(id: string): Promise<void> {
    await leave?.()
    forget(id)
    await refresh()
  }

  async function run(project: Project, action: () => Promise<unknown>, done: string): Promise<boolean> {
    try {
      await action()
      toast.success(done)
      return true
    } catch (error) {
      if (!isApiError(error)) throw error
      if (error.status === 404) {
        // Someone else deleted it first: nothing is wrong, the screen only has to catch up.
        toast.info(t('projects.gone', { name: project.name }))
        await gone(project.id)
        return false
      }
      const message = projectErrorMessage(error, t)
      if (message !== null) {
        // Refused for the state it is in now, which someone else changed: say so and show that state.
        toast.error(message)
        await refresh()
      } else if (error.status === 409 || error.status === 422) toast.error(t('projects.errorGeneric'))
      return false
    }
  }

  async function move(project: Project, status: ProjectStatus): Promise<void> {
    await run(project, () => changeStatus.mutateAsync({ id: project.id, status }), t('projects.moved', { name: project.name, status: t(`status.${status}`) }))
  }

  async function askArchive(project: Project): Promise<void> {
    const { id, name } = project
    if (!(await confirm({ title: t('projects.archiveTitle', { name }), message: t('projects.archiveMessage'), confirmLabel: t('projects.archive') }))) return
    await run(project, () => archive.mutateAsync(id), t('projects.archived', { name }))
  }

  async function bringBack(project: Project): Promise<void> {
    await run(project, () => restore.mutateAsync(project.id), t('projects.restored', { name: project.name }))
  }

  async function askRemove(project: Project): Promise<void> {
    const { id, name } = project
    if (!(await confirm({ title: t('projects.deleteTitle', { name }), message: t('projects.deleteMessage'), confirmLabel: t('projects.deleteConfirm'), danger: true }))) return
    if (await run(project, () => remove.mutateAsync(id), t('projects.deleted', { name }))) await gone(id)
  }

  return { move, askArchive, bringBack, askRemove, busy }
}
