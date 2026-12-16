// Aufgaben an Personen und Familien (GEDCOM _TODO, siehe backend/lib/Tasks.php) – Umwandlung für Formular und API
import { t, locale } from './i18n/index.js'

export const TASK_STATUSES = ['open', 'completed', 'auto']
export const TASK_TYPES    = [0, 1, 2]                      // Forschung, Briefverkehr, Sonstiges
export const PRIORITIES    = [0, 5, 8]                      // hoch, mittel, niedrig – erlaubt sind 0 … 8

/** Priorität als Wort: 0–2 hoch, 3–5 mittel, 6–8 niedrig */
export const priorityLevel = p => p === null || p === undefined || p === '' ? null : p <= 2 ? 'high' : p <= 5 ? 'medium' : 'low'
export const priorityLabel = p => {
  const level = priorityLevel(p)
  if (!level) return ''
  return t('tasks.priorities.' + level) + (PRIORITIES.includes(Number(p)) ? '' : ` (${p})`)
}

/** heute als YYYY-MM-DD (Ortszeit) */
export function today() {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
/** YYYY-MM-DD → in der Sprache der Oberfläche, z. B. 12.03.2026 */
export function taskDate(v) {
  if (!v) return ''
  const [y, m, d] = String(v).split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(locale.value)
}
export const isDone = task => task.status === 'completed'
/** Erinnerung heute oder früher, Aufgabe noch offen */
export const isDue  = task => !isDone(task) && !!task.reminder_date && task.reminder_date <= today()

export const blankTask = () => ({
  id: null, description: '', category: '', priority: null, task_type: null, status: 'open',
  created_date: today(), completed_date: '', reminder_date: '', details: '', solution: '',
  repository_id: null, repository_name: '', uid: '',
})

export const tasksFromApi = list => (list ?? []).map(r => ({
  id: r.id ?? null, description: r.description ?? '', category: r.category ?? '',
  priority: r.priority ?? null, task_type: r.task_type ?? null, status: r.status ?? 'open',
  created_date: r.created_date ?? '', completed_date: r.completed_date ?? '', reminder_date: r.reminder_date ?? '',
  details: r.details ?? '', solution: r.solution ?? '',
  repository_id: r.repository_id ?? null, repository_name: r.repository_name ?? '', uid: r.uid ?? '',
}))

/** zu sendende Aufgaben (ohne Beschreibung entfallen sie) – dieselbe Reihenfolge wie in der Antwort */
export const filledTasks = rows => (rows ?? []).filter(r => String(r.description ?? '').trim() !== '')

export const tasksToApi = rows => filledTasks(rows).map(r => ({
  id:             r.id ?? null,
  description:    r.description.trim(),
  category:       String(r.category ?? '').trim() || null,
  priority:       r.priority ?? null,
  task_type:      r.task_type ?? null,
  status:         r.status,
  created_date:   r.created_date || null,
  completed_date: r.completed_date || null,
  reminder_date:  r.reminder_date || null,
  details:        String(r.details ?? '').trim() || null,
  solution:       String(r.solution ?? '').trim() || null,
  repository_id:  r.repository_id ?? null,
  uid:            r.uid || null,
}))

/** IDs neuer Aufgaben aus der Antwort übernehmen; false, wenn die Zahl nicht passt */
export function adoptTasks(formRows, sentRows, savedRows) {
  if (formRows.length !== (savedRows ?? []).length) return false
  formRows.forEach((r, i) => { r.id = savedRows[i].id; if (sentRows?.[i]) sentRows[i].id = savedRows[i].id })
  return true
}

/** Erledigt setzen bzw. wieder öffnen – mit Abschlussdatum */
export function setDone(task, done) {
  task.status = done ? 'completed' : 'open'
  task.completed_date = done ? (task.completed_date || today()) : ''
}
