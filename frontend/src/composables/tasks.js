// Aufgaben des Stammbaums für den Reiter am rechten Rand (EdgeSidebar). Neu geladen bei Anmeldung, Baumwechsel
// und wenn der Reiter aufgeht – bearbeitet werden Aufgaben an der Person bzw. Familie.
import { ref, watch } from 'vue'
import { fetchTasks } from '../api/tasks.js'
import { user } from '../auth.js'
import { currentTreeId } from '../trees.js'

export const openTasks  = ref([])
export const openTotal  = ref(0)     // offene Aufgaben insgesamt (die Liste ist begrenzt)
export const doneTasks  = ref(null)  // erledigte – erst auf Wunsch geladen
export const tasksLoading = ref(false)

let seq = 0
export async function loadTasks({ done = false } = {}) {
  const mine = ++seq
  if (!user.value || !currentTreeId.value) { openTasks.value = []; openTotal.value = 0; doneTasks.value = null; return }
  tasksLoading.value = true
  try {
    const [open, closed] = await Promise.all([fetchTasks(false), done ? fetchTasks(true) : null])
    if (mine !== seq) return
    openTasks.value = open.items ?? []
    openTotal.value = open.total ?? openTasks.value.length
    doneTasks.value = closed ? closed.items ?? [] : null
  } catch {
    if (mine === seq) { openTasks.value = []; openTotal.value = 0 }
  } finally {
    if (mine === seq) tasksLoading.value = false
  }
}
watch([() => user.value?.id, currentTreeId], () => { doneTasks.value = null; loadTasks() }, { immediate: true })

// Nach dem Speichern einer Person oder Familie (Zahl am Reiter): gebündelt, Autosave speichert oft hintereinander
let timer = null
export function refreshTasksSoon() {
  clearTimeout(timer)
  timer = setTimeout(() => loadTasks({ done: doneTasks.value !== null }), 1500)
}
