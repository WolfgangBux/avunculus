<script setup>
// Reiter am rechten Fensterrand: Notizen, Lesezeichen und Aufgaben. Zugeklappt nur die Reiter; mit der Maus über einem Reiter klappt
// dessen Inhalt auf und überlappt die Seite. Offen bleibt die Leiste auch, solange man darin schreibt (Fokus in der Leiste);
// zu klappt sie beim Verlassen mit der Maus, mit Esc oder einem Klick außerhalb. Auf Touch-Geräten öffnet ein Tippen.
// Nur für Angemeldete mit geöffnetem Stammbaum.
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import NotesPanel from './NotesPanel.vue'
import BookmarksList from './BookmarksList.vue'
import TasksPanel from './TasksPanel.vue'
import { notes, loading } from '../composables/notepad.js'
import { bookmarks } from '../composables/bookmarks.js'
import { openTotal, doneTasks, loadTasks, tasksLoading } from '../composables/tasks.js'
import { user } from '../auth.js'
import { currentTreeId } from '../trees.js'
import { t } from '../i18n/index.js'

const emit = defineEmits(['open'])   // Lesezeichen, Aufgaben: { type, id }

const shown = computed(() => !!user.value && !!currentTreeId.value)
const TABS = computed(() => [
  { key: 'notes',     icon: 'pi-pen-to-square', label: t('notepad.title'),   count: notes.value.length },
  { key: 'bookmarks', icon: 'pi-bookmark',      label: t('bookmarks.title'), count: bookmarks.value.length },
  { key: 'tasks',     icon: 'pi-check-square',  label: t('tasks.title'),     count: openTotal.value },
])
const TAB_KEY = 'avunculus.edge.tab'
const tab = ref((() => { try { const v = localStorage.getItem(TAB_KEY); return ['bookmarks', 'tasks'].includes(v) ? v : 'notes' } catch { return 'notes' } })())
watch(tab, v => { try { localStorage.setItem(TAB_KEY, v) } catch { /* kein Storage */ } })
const current = computed(() => TABS.value.find(x => x.key === tab.value) ?? TABS.value[0])

// ── auf- und zuklappen ────────────────────────────────────
const asideEl = ref(null)
const notesEl = ref(null)
const hover   = ref(false)
const focused = ref(false)   // Schreibmarke in der Leiste
const hold    = ref(false)   // Rückfrage (Löschen) offen
const expanded = computed(() => hover.value || focused.value || hold.value)
// Aufgaben werden an Personen und Familien bearbeitet – beim Aufklappen den neuesten Stand holen
watch(() => expanded.value && tab.value === 'tasks', on => { if (on) loadTasks({ done: doneTasks.value !== null }) })

const OPEN_DELAY = 120, CLOSE_DELAY = 350   // kein Aufklappen beim bloßen Vorbeistreifen, kein Zuklappen bei kurzem Verlassen
let timer = null
function enterTab(key) {
  if (expanded.value) { tab.value = key; return }
  clearTimeout(timer)
  timer = setTimeout(() => { tab.value = key; hover.value = true }, OPEN_DELAY)
}
function enter() { if (hover.value) clearTimeout(timer) }
function leave() { clearTimeout(timer); timer = setTimeout(() => { hover.value = false }, CLOSE_DELAY) }
function clickTab(key) { clearTimeout(timer); tab.value = key; hover.value = true }
function onFocusIn() { focused.value = true }
function onFocusOut(e) { if (!asideEl.value?.contains(e.relatedTarget)) focused.value = false }
function collapse() {
  clearTimeout(timer)
  hover.value = false
  if (asideEl.value?.contains(document.activeElement)) document.activeElement.blur()
  focused.value = false
}
onBeforeUnmount(() => clearTimeout(timer))

function openBookmark(b) {
  collapse()
  emit('open', b)
}
</script>

<template>
  <aside v-if="shown" ref="asideEl" :class="['edge', { 'edge-expanded': expanded }]"
    @mouseenter="enter" @mouseleave="leave" @focusin="onFocusIn" @focusout="onFocusOut" @keydown.esc="collapse">
    <!-- Reiter (auch aufgeklappt sichtbar: darüberfahren wechselt) -->
    <div class="edge-tabs" role="tablist" :aria-label="t('edge.label')">
      <button v-for="x in TABS" :key="x.key" type="button" role="tab" :class="['edge-tab', { 'edge-tab-active': expanded && tab === x.key }]"
        :aria-selected="expanded && tab === x.key" :aria-label="x.label" @mouseenter="enterTab(x.key)" @click="clickTab(x.key)">
        <i :class="['pi', x.icon]" />
        <span class="edge-tab-label">{{ x.label }}</span>
        <span v-if="x.count" class="edge-tab-count">{{ x.count }}</span>
      </button>
    </div>

    <!-- Inhalt (bleibt eingehängt, damit Eingaben und laufendes Speichern erhalten bleiben) -->
    <div v-show="expanded" class="edge-panel" role="tabpanel">
      <header class="edge-head">
        <i :class="['pi', current.icon]" />
        <h2>{{ current.label }}</h2>
        <i v-if="(tab === 'notes' && loading) || (tab === 'tasks' && tasksLoading)" class="pi pi-spin pi-spinner edge-spinner" />
        <button v-if="tab === 'notes'" type="button" class="edge-btn edge-add" :title="t('notepad.add')" @click="notesEl?.add()">
          <i class="pi pi-plus" /> {{ t('notepad.addShort') }}
        </button>
        <button type="button" :class="['edge-btn', { 'edge-close-alone': tab !== 'notes' }]" :title="t('edge.close')" :aria-label="t('edge.close')" @click="collapse">
          <i class="pi pi-angle-double-right" />
        </button>
      </header>
      <div class="edge-body">
        <NotesPanel v-show="tab === 'notes'" ref="notesEl" @hold="v => hold = v" />
        <BookmarksList v-show="tab === 'bookmarks'" @open="openBookmark" />
        <TasksPanel v-show="tab === 'tasks'" @open="openBookmark" />
      </div>
    </div>
  </aside>
</template>

<style scoped>
/* nur Reiter und Inhalt nehmen die Maus an – der Rest der Randspalte bleibt für die Seite bedienbar */
.edge { position: fixed; top: var(--header-h); right: 0; bottom: 0; z-index: 40; display: flex; align-items: flex-start; pointer-events: none; }
.edge-tabs, .edge-panel { pointer-events: auto; }
.edge-tabs { display: flex; flex-direction: column; gap: .4rem; margin-top: .75rem; }
.edge-tab { width: 1.6rem; display: flex; flex-direction: column; align-items: center; gap: .45rem; padding: .65rem 0;
            border: 1px solid var(--color-border); border-right: 0; border-radius: var(--radius-sm) 0 0 var(--radius-sm);
            background: var(--color-surface); color: var(--color-muted); box-shadow: var(--shadow-sm); cursor: pointer;
            font: inherit; font-size: .75rem; }
.edge-tab:hover { color: var(--color-primary); border-color: var(--color-primary); }
.edge-tab-active { color: var(--color-primary); background: var(--color-surface-alt); border-color: var(--color-border); }
.edge-tab .pi { font-size: .8rem; }
.edge-tab-label { writing-mode: vertical-rl; letter-spacing: .04em; }
.edge-tab-count { min-width: 1.1rem; padding: 0 .2rem; border-radius: 999px; background: var(--color-surface-alt);
                  font-size: .68rem; line-height: 1.1rem; text-align: center; }
.edge-tab-active .edge-tab-count { background: var(--color-surface); }
/* aufgeklappt: überlappt den Inhalt */
.edge-panel { align-self: stretch; width: min(var(--notepad-w), calc(100vw - 1.6rem)); display: flex; flex-direction: column;
              background: var(--color-surface-alt); border-left: 1px solid var(--color-border); box-shadow: -6px 0 18px rgba(0, 0, 0, .12);
              animation: edge-in .15s ease-out; }
@keyframes edge-in { from { transform: translateX(1.5rem); opacity: .4; } to { transform: none; opacity: 1; } }
@media (prefers-reduced-motion: reduce) { .edge-panel { animation: none; } }
.edge-head { display: flex; align-items: center; gap: .45rem; padding: .55rem .6rem .55rem .9rem; border-bottom: 1px solid var(--color-border);
             background: var(--color-surface); }
.edge-head > .pi:first-child { color: var(--color-primary); }
.edge-head h2 { margin: 0; font-size: .95rem; font-weight: 600; }
.edge-spinner { font-size: .8rem; color: var(--color-muted); }
.edge-btn { display: inline-flex; align-items: center; gap: .3rem; height: 1.8rem; padding: 0 .45rem; border: 0; border-radius: 4px;
            background: none; color: var(--color-muted); font: inherit; font-size: .8rem; cursor: pointer; }
.edge-btn:hover { background: var(--color-surface-alt); color: var(--color-text); }
.edge-add { margin-left: auto; color: var(--color-primary); }
.edge-close-alone { margin-left: auto; }
.edge-body { flex: 1; overflow-y: auto; }
</style>
