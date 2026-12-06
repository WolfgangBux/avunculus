// Notizen (Reiter am rechten Fensterrand, EdgeSidebar.vue): die Notizen des Benutzers im aktuellen Stammbaum.
// Geladen bei Anmeldung und Baumwechsel.
import { ref, computed, watch } from 'vue'
import { fetchNotes } from '../api/notepad.js'
import { user } from '../auth.js'
import { currentTreeId } from '../trees.js'

/** sichtbar nur für Angemeldete mit geöffnetem Stammbaum */
export const notepadShown = computed(() => !!user.value && !!currentTreeId.value)

export const notes   = ref([])
export const loading = ref(false)
let seq = 0
export async function loadNotes() {
  const mine = ++seq
  if (!notepadShown.value) { notes.value = []; return }
  loading.value = true
  try {
    const res = await fetchNotes()
    if (mine === seq) notes.value = res.items ?? []
  } catch {
    if (mine === seq) notes.value = []
  } finally {
    if (mine === seq) loading.value = false
  }
}
watch([() => user.value?.id, currentTreeId], loadNotes, { immediate: true })
