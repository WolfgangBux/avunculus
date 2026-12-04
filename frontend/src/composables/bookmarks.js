// Lesezeichen: gemeinsamer Stand für den Stern in den Formularen und die Liste in der Kopfzeile.
// Gespeichert auf dem Server je Benutzer und Stammbaum; neu geladen bei Anmeldung und Baumwechsel.
import { ref, watch } from 'vue'
import { fetchBookmarks, setBookmark } from '../api/bookmarks.js'
import { user } from '../auth.js'
import { currentTreeId } from '../trees.js'

export const bookmarks = ref([])   // [{ type, id, label, detail, sex }]

let seq = 0
export async function loadBookmarks() {
  const mine = ++seq
  if (!user.value || !currentTreeId.value) { bookmarks.value = []; return }
  try {
    const res = await fetchBookmarks()
    if (mine === seq) bookmarks.value = res.items ?? []
  } catch {
    if (mine === seq) bookmarks.value = []
  }
}
watch([() => user.value?.id, currentTreeId], loadBookmarks, { immediate: true })

export const isBookmarked = (type, id) => bookmarks.value.some(b => b.type === type && b.id === Number(id))

/** Lesezeichen umschalten; liefert den neuen Zustand (wirft bei einem Fehler) */
export async function toggleBookmark(type, id) {
  const on  = !isBookmarked(type, id)
  const res = await setBookmark(type, Number(id), on)
  ++seq   // ein laufendes Nachladen soll diesen Stand nicht überschreiben
  bookmarks.value = res.items ?? []
  return on
}
