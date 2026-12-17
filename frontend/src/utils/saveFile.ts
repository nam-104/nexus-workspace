// Hands a file the application holds to the person: the browser saves it (or asks where) under the name given. The temporary
// address that points at the file is dropped again right after the click, so the file is not kept in memory.
export function saveFile(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.rel = 'noopener'
  document.body.append(link)
  link.click()
  link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}
