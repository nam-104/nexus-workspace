import { useI18n } from 'vue-i18n'
import { confirm } from '@/composables/useConfirm'
import { useToast } from '@/composables/useToast'
import { useWorkspaceMutations } from '@/modules/projects/composables/useProjectWorkspaces'
import { workspaceErrorMessage } from '@/modules/projects/projectWorkspaceErrors'
import type { ProjectWorkspace } from '@/modules/projects/types'
import { isApiError } from '@/services/http'

// Asks, deletes and says what came of it; the same from the list and from the page of the workspace. `leave` runs once the
// workspace is gone and before anything is read again, so its own page is not asked for a workspace that is no more.
export function useRemoveWorkspace(leave?: () => Promise<unknown>) {
  const { t } = useI18n()
  const toast = useToast()
  const { remove, refresh, forget } = useWorkspaceMutations()

  async function gone(id: string): Promise<void> {
    await leave?.()
    forget(id)
    await refresh()
  }

  async function askRemove(workspace: ProjectWorkspace): Promise<void> {
    const { id, name } = workspace
    const sure = await confirm({ title: t('projectWorkspaces.deleteTitle', { name }), message: t('projectWorkspaces.deleteMessage'), confirmLabel: t('projectWorkspaces.deleteConfirm'), danger: true })
    if (!sure) return
    try {
      await remove.mutateAsync(id)
      toast.success(t('projectWorkspaces.deleted', { name }))
      await gone(id)
    } catch (error) {
      if (!isApiError(error)) throw error
      if (error.status === 404) {
        // Someone else deleted it first: nothing is wrong, the screen only has to catch up.
        toast.info(t('projectWorkspaces.gone', { name }))
        await gone(id)
        return
      }
      const message = workspaceErrorMessage(error, t)
      if (message !== null) toast.error(message)
      else if (error.status === 409 || error.status === 422) toast.error(t('projectWorkspaces.errorGeneric'))
    }
  }

  return { askRemove, removing: remove.isPending }
}
