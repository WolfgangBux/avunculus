// Gespeicherte Suchen des Baums (eigene und für alle freigegebene): gemeinsamer Stand für die erweiterte Suche
// und die Auswahl als Filter (Personenliste, Berichte, Export). Neu geladen bei Anmeldung und Baumwechsel.
import { ref, watch } from 'vue'
import { fetchSavedSearches } from '../api/advancedSearch.js'
import { user } from '../auth.js'
import { currentTreeId } from '../trees.js'

export const savedSearches = ref([])   // [{ id, name, definition, shared, mine, owner }]

let seq = 0
export async function loadSavedSearches() {
  const mine = ++seq
  if (!user.value || !currentTreeId.value) { savedSearches.value = []; return }
  try {
    const res = await fetchSavedSearches()
    if (mine === seq) savedSearches.value = res.items ?? []
  } catch {
    if (mine === seq) savedSearches.value = []
  }
}
watch([() => user.value?.id, currentTreeId], loadSavedSearches, { immediate: true })

export const savedSearchName = id => savedSearches.value.find(s => s.id === Number(id))?.name ?? ''
