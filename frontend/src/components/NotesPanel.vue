<script setup>
// Notizen (Reiter am rechten Rand, EdgeSidebar.vue): die Notizen des Benutzers im aktuellen Stammbaum und für alle
// freigegebene anderer. Während der Rückfrage beim Löschen meldet „hold“, dass die Leiste offen bleiben soll.
import { ref, computed } from 'vue'
import NotepadNote from './NotepadNote.vue'
import { notes, loading } from '../composables/notepad.js'
import { createNote, deleteNote } from '../api/notepad.js'
import { useAsk, useNotify } from '../composables/feedback.js'
import { t } from '../i18n/index.js'

const emit = defineEmits(['hold'])
const ask = useAsk()
const notify = useNotify()

// eingeklappte Notizen (je Browser gemerkt)
const COLLAPSED_KEY = 'avunculus.notepad.collapsed'
const collapsed = ref(new Set((() => { try { return JSON.parse(localStorage.getItem(COLLAPSED_KEY) || '[]') } catch { return [] } })()))
function toggle(id) {
  const next = new Set(collapsed.value)
  next.has(id) ? next.delete(id) : next.add(id)
  collapsed.value = next
  try { localStorage.setItem(COLLAPSED_KEY, JSON.stringify([...next])) } catch { /* kein Storage */ }
}

const mine    = computed(() => notes.value.filter(n => n.mine))
const foreign = computed(() => notes.value.filter(n => !n.mine))
const fresh   = ref(null)   // gerade angelegte Notiz: Überschrift bekommt den Fokus

async function add() {
  try {
    const n = await createNote({ title: '', body: '', shared: false })
    notes.value = [n, ...notes.value]
    fresh.value = n.id
  } catch (e) { notify.error(e?.error || t('action.saveError')) }
}

async function remove(note) {
  const empty = !note.title.trim() && !note.body
  if (!empty) {
    emit('hold', true)
    const ok = await ask(t('notepad.deleteConfirm', { name: note.title.trim() || t('notepad.untitled') }))
    emit('hold', false)
    if (!ok) return
  }
  try {
    await deleteNote(note.id)
    notes.value = notes.value.filter(n => n.id !== note.id)
  } catch (e) { notify.error(e?.error || t('action.saveError')) }
}

function saved(res) {
  const i = notes.value.findIndex(n => n.id === res.id)
  if (i >= 0) notes.value[i] = res
}

defineExpose({ add })
</script>

<template>
  <div class="notes-panel">
    <p v-if="!loading && !notes.length" class="notes-empty">{{ t('notepad.empty') }}</p>
    <NotepadNote v-for="n in mine" :key="n.id" :note="n" :collapsed="collapsed.has(n.id)" :autofocus="fresh === n.id"
      @toggle="toggle(n.id)" @remove="remove(n)" @saved="saved" />
    <template v-if="foreign.length">
      <h3 class="notes-section">{{ t('notepad.foreign') }}</h3>
      <NotepadNote v-for="n in foreign" :key="n.id" :note="n" :collapsed="collapsed.has(n.id)"
        @toggle="toggle(n.id)" @remove="remove(n)" />
    </template>
  </div>
</template>

<style scoped>
.notes-panel { padding: .6rem; display: flex; flex-direction: column; gap: .5rem; }
.notes-empty { margin: .3rem .2rem; font-size: .82rem; color: var(--color-muted); }
.notes-section { margin: .6rem .2rem 0; font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: var(--color-muted); }
</style>
