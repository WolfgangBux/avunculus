<script setup>
// Aufgaben einer Person oder Familie (GEDCOM _TODO): was noch zu erforschen, anzufragen oder zu klären ist.
// Eingeklappt eine Zeile mit Haken zum Erledigen; zum Bearbeiten aufgeklappt alle Angaben. Gespeichert wird mit dem Datensatz.
import { ref, computed, watch } from 'vue'
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import Select from 'openvue/select'
import Checkbox from 'openvue/checkbox'
import Button from 'openvue/button'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { focusFirst, focusAt, escapeCloses } from '../focusFirst.js'
import { removeWithUndo } from '../composables/undo.js'
import { fetchRepositories } from '../api/repositories.js'
import {
  TASK_STATUSES, TASK_TYPES, PRIORITIES, blankTask, priorityLabel, priorityLevel, taskDate, isDone, isDue, setDone,
} from '../tasks.js'

const tasks    = defineModel({ type: Array, required: true })
defineProps({ idPrefix: { type: String, default: 'task' } })

const open     = ref(null)   // Index in Bearbeitung
const expanded = ref({})     // Leseansicht je Index
const toggle   = i => { expanded.value = { ...expanded.value, [i]: !expanded.value[i] } }

const statusOptions = computed(() => TASK_STATUSES.map(v => ({ value: v, label: t('tasks.statuses.' + v) })))
const typeOptions   = computed(() => TASK_TYPES.map(v => ({ value: v, label: t('tasks.types.' + v) })))
// eingelesene Zwischenwerte (z. B. 3) bleiben wählbar
const priorityOptions = task => {
  const values = PRIORITIES.includes(task.priority) || task.priority === null ? PRIORITIES : [...PRIORITIES, task.priority].sort()
  return values.map(v => ({ value: v, label: priorityLabel(v) }))
}

// Archive zur Auswahl erst laden, wenn eine Aufgabe bearbeitet wird
const repositories = ref(null)
watch(open, async i => {
  if (i === null || repositories.value) return
  try { repositories.value = await fetchRepositories() } catch { repositories.value = [] }
})
const repositoryOptions = computed(() => (repositories.value ?? []).map(r => ({ value: r.id, label: r.name })))
function setRepository(task, id) {
  task.repository_id = id ?? null
  task.repository_name = repositories.value?.find(r => r.id === id)?.name ?? ''
}

const rootEl = ref(null)
const LINES  = ':scope > .name-entry > .name-line'
function add() {
  tasks.value.push(blankTask())
  open.value = tasks.value.length - 1
  focusFirst(() => rootEl.value?.querySelector(':scope > .sub-card'))
}
function remove(i) {
  removeWithUndo(tasks.value, i, t('undo.task'), () => { open.value = null; expanded.value = {} })
  focusAt(rootEl, LINES, i, '.slot-add')
}
function editEntry(i) {
  open.value = i
  focusFirst(() => rootEl.value?.querySelector(':scope > .sub-card'))
}
function closeEntry() {
  const i = open.value
  // ohne Beschreibung wird die Aufgabe nicht gespeichert – dann auch nicht stehen lassen
  if (i !== null && !String(tasks.value[i]?.description ?? '').trim()) { tasks.value.splice(i, 1); open.value = null; return }
  open.value = null
  focusAt(rootEl, LINES, i)
}
function setStatus(task, status) {
  if (status === 'completed' || isDone(task)) setDone(task, status === 'completed')
  task.status = status
}

const doneCount = computed(() => tasks.value.filter(isDone).length)
const hasMeta   = task => task.details || task.solution || task.category || task.task_type !== null || task.repository_id
                           || task.created_date || task.completed_date
</script>

<template>
  <fieldset ref="rootEl" v-if="canEdit || tasks.length" class="task-list">
    <legend>{{ t('tasks.title') }}<span v-if="tasks.length" class="task-count">{{ tasks.length - doneCount }}/{{ tasks.length }}</span></legend>
    <template v-for="(task, i) in tasks" :key="task.id ?? 'n' + i">
      <!-- eingeklappt: Haken · Beschreibung · Priorität · Erinnerung -->
      <div v-if="open !== i" :class="['name-entry', 'name-entry-line', { 'task-done': isDone(task) }]">
        <div class="name-line" role="button" tabindex="0" :aria-expanded="!!expanded[i]"
          @click="toggle(i)" @keydown.enter.self="toggle(i)" @keydown.space.self.prevent="toggle(i)">
          <span class="task-check" @click.stop>
            <Checkbox :model-value="isDone(task)" binary :disabled="!canEdit" :input-id="`${idPrefix}_done${i}`"
              :aria-label="t(isDone(task) ? 'tasks.reopen' : 'tasks.markDone')" @update:model-value="v => setDone(task, v)" />
          </span>
          <span class="name-line-text task-desc">{{ task.description || t('tasks.untitled') }}</span>
          <span v-if="task.category" class="name-type-badge">{{ task.category }}</span>
          <span v-if="priorityLevel(task.priority) && !isDone(task)" :class="['task-prio', 'task-prio-' + priorityLevel(task.priority)]">
            {{ priorityLabel(task.priority) }}</span>
          <span v-if="task.reminder_date && !isDone(task)" :class="['task-date', { 'task-due': isDue(task) }]"
            :title="t('tasks.fields.reminder')"><i class="pi pi-bell" /> {{ taskDate(task.reminder_date) }}</span>
          <span v-if="isDone(task) && task.completed_date" class="task-date" :title="t('tasks.fields.completed')">
            <i class="pi pi-check" /> {{ taskDate(task.completed_date) }}</span>
          <span class="name-line-actions" @click.stop>
            <Button v-if="canEdit" icon="pi pi-pencil" text rounded size="small"
              :aria-label="t('action.edit')" v-tooltip.top="t('action.edit')" @click="editEntry(i)" />
            <Button v-if="canEdit" icon="pi pi-trash" text rounded size="small" severity="danger"
              :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="remove(i)" />
            <i :class="['pi', expanded[i] ? 'pi-chevron-up' : 'pi-chevron-down', 'event-chevron']" />
          </span>
        </div>
        <!-- Leseansicht -->
        <div v-if="expanded[i]" class="asso-view">
          <dl class="view-fields">
            <dt>{{ t('tasks.fields.status') }}</dt><dd>{{ t('tasks.statuses.' + task.status) }}</dd>
            <template v-if="task.task_type !== null"><dt>{{ t('tasks.fields.type') }}</dt><dd>{{ t('tasks.types.' + task.task_type) }}</dd></template>
            <template v-if="task.priority !== null"><dt>{{ t('tasks.fields.priority') }}</dt><dd>{{ priorityLabel(task.priority) }}</dd></template>
            <template v-if="task.category"><dt>{{ t('tasks.fields.category') }}</dt><dd>{{ task.category }}</dd></template>
            <template v-if="task.repository_id">
              <dt>{{ t('tasks.fields.repository') }}</dt>
              <dd>{{ task.repository_name || '#' + task.repository_id }}</dd>
            </template>
            <template v-if="task.created_date"><dt>{{ t('tasks.fields.created') }}</dt><dd>{{ taskDate(task.created_date) }}</dd></template>
            <template v-if="task.reminder_date"><dt>{{ t('tasks.fields.reminder') }}</dt><dd>{{ taskDate(task.reminder_date) }}</dd></template>
            <template v-if="task.completed_date"><dt>{{ t('tasks.fields.completed') }}</dt><dd>{{ taskDate(task.completed_date) }}</dd></template>
            <template v-if="task.details"><dt>{{ t('tasks.fields.details') }}</dt><dd class="view-notes">{{ task.details }}</dd></template>
            <template v-if="task.solution"><dt>{{ t('tasks.fields.solution') }}</dt><dd class="view-notes">{{ task.solution }}</dd></template>
          </dl>
          <p v-if="!hasMeta(task)" class="field-hint">{{ t('tasks.noDetails') }}</p>
        </div>
      </div>

      <!-- bearbeiten -->
      <div v-else class="sub-card task-edit" @keydown.esc.capture="escapeCloses() && closeEntry()">
        <div class="task-grid">
          <div class="form-group task-wide">
            <label :for="`${idPrefix}_desc${i}`">{{ t('tasks.fields.description') }}</label>
            <InputText :id="`${idPrefix}_desc${i}`" v-model="task.description" :placeholder="t('tasks.descriptionPlaceholder')"
              maxlength="500" fluid />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_stat${i}`">{{ t('tasks.fields.status') }}</label>
            <Select :input-id="`${idPrefix}_stat${i}`" :model-value="task.status" :options="statusOptions" option-label="label"
              option-value="value" fluid @update:model-value="v => setStatus(task, v)" />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_prio${i}`">{{ t('tasks.fields.priority') }}</label>
            <Select :input-id="`${idPrefix}_prio${i}`" v-model="task.priority" :options="priorityOptions(task)" option-label="label"
              option-value="value" :placeholder="t('tasks.none')" show-clear fluid />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_type${i}`">{{ t('tasks.fields.type') }}</label>
            <Select :input-id="`${idPrefix}_type${i}`" v-model="task.task_type" :options="typeOptions" option-label="label"
              option-value="value" :placeholder="t('tasks.none')" show-clear fluid />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_cat${i}`">{{ t('tasks.fields.category') }}</label>
            <InputText :id="`${idPrefix}_cat${i}`" v-model="task.category" maxlength="120" :placeholder="t('tasks.categoryPlaceholder')" fluid />
          </div>
          <div class="form-group task-wide-2">
            <label :for="`${idPrefix}_repo${i}`">{{ t('tasks.fields.repository') }}</label>
            <Select :input-id="`${idPrefix}_repo${i}`" :model-value="task.repository_id" :options="repositoryOptions" option-label="label"
              option-value="value" :placeholder="task.repository_name || t('tasks.none')" :loading="repositories === null"
              filter show-clear fluid @update:model-value="v => setRepository(task, v)" />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_cdate${i}`">{{ t('tasks.fields.created') }}</label>
            <InputText :id="`${idPrefix}_cdate${i}`" v-model="task.created_date" type="date" fluid />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_rdate${i}`">{{ t('tasks.fields.reminder') }}</label>
            <InputText :id="`${idPrefix}_rdate${i}`" v-model="task.reminder_date" type="date" fluid />
          </div>
          <div class="form-group">
            <label :for="`${idPrefix}_ddate${i}`">{{ t('tasks.fields.completed') }}</label>
            <InputText :id="`${idPrefix}_ddate${i}`" v-model="task.completed_date" type="date" fluid />
          </div>
          <div class="form-group task-full">
            <label :for="`${idPrefix}_det${i}`">{{ t('tasks.fields.details') }}</label>
            <Textarea :id="`${idPrefix}_det${i}`" v-model="task.details" rows="2" auto-resize :placeholder="t('tasks.detailsPlaceholder')" fluid />
          </div>
          <div class="form-group task-full">
            <label :for="`${idPrefix}_sol${i}`">{{ t('tasks.fields.solution') }}</label>
            <Textarea :id="`${idPrefix}_sol${i}`" v-model="task.solution" rows="2" auto-resize :placeholder="t('tasks.solutionPlaceholder')" fluid />
          </div>
          <div class="task-full task-actions">
            <Button icon="pi pi-trash" severity="danger" text size="small" :label="t('action.remove')" @click="remove(i)" />
            <Button :label="t('person.nameFields.done')" icon="pi pi-check" size="small" outlined @click="closeEntry" />
          </div>
        </div>
      </div>
    </template>
    <p v-if="!tasks.length" class="field-hint">{{ t('tasks.hint') }}</p>
    <Button v-if="canEdit" :label="t('tasks.add')" icon="pi pi-check-square" text size="small" class="slot-add" @click="add" />
  </fieldset>
</template>

<style scoped>
.task-count { margin-left: .45rem; font-size: .75rem; font-weight: 500; color: var(--color-muted); }
.task-check { display: inline-flex; flex-shrink: 0; }
.task-done .task-desc { text-decoration: line-through; color: var(--color-muted); font-weight: 400; }
.task-prio { flex-shrink: 0; font-size: .72rem; font-weight: 600; padding: .05rem .45rem; border-radius: 999px; }
.task-prio-high   { color: var(--color-error); border: 1px solid currentColor; }
.task-prio-medium { color: var(--color-muted); border: 1px solid var(--color-border); }
.task-prio-low    { color: var(--color-faint); border: 1px dashed var(--color-border); }
.task-date { flex-shrink: 0; font-size: .78rem; color: var(--color-muted); white-space: nowrap; }
.task-date .pi { font-size: .7rem; }
.task-due { color: var(--color-error); font-weight: 600; }
.task-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .4rem .6rem; align-items: end; }
.task-wide   { grid-column: 1 / -1; }
.task-wide-2 { grid-column: span 2; }
.task-full   { grid-column: 1 / -1; }
.task-actions { display: flex; justify-content: space-between; }
@media (max-width: 700px) {
  .task-grid { grid-template-columns: 1fr 1fr; }
  .task-wide-2 { grid-column: 1 / -1; }
}
</style>
