<script setup>
// Eine Notiz im Notizblock: Überschrift und formatierter Text, automatisch gespeichert; ein- und ausklappbar.
// Fremde (für alle freigegebene) Notizen nur zum Lesen.
import { ref, computed, watch, onBeforeUnmount, nextTick } from 'vue'
import RichTextEditor from './RichTextEditor.vue'
import SaveStatus from './SaveStatus.vue'
import { updateNote } from '../api/notepad.js'
import { currentTreeId } from '../trees.js'
import { isAdmin } from '../auth.js'
import { t } from '../i18n/index.js'

const props = defineProps({
  note:      { type: Object, required: true },   // { id, title, body, shared, mine, owner }
  collapsed: { type: Boolean, default: false },
  autofocus: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle', 'remove', 'saved'])

const title  = ref(props.note.title)
const body   = ref(props.note.body)
const shared = ref(props.note.shared)
const status = ref('saved')
const titleEl = ref(null)
const treeId = currentTreeId.value   // beim Speichern nach einem Baumwechsel noch der Baum dieser Notiz

// ── automatisch speichern ─────────────────────────────────
const DELAY = 700
let timer = null
let dirty = {}
function queue(field, value) {
  if (!props.note.mine) return
  dirty[field] = value
  status.value = 'pending'
  clearTimeout(timer)
  timer = setTimeout(save, DELAY)
}
async function save() {
  clearTimeout(timer); timer = null
  const data = dirty; dirty = {}
  if (!Object.keys(data).length) return
  status.value = 'saving'
  try {
    const res = await updateNote(props.note.id, data, treeId)
    if (!timer && !Object.keys(dirty).length) status.value = 'saved'
    emit('saved', res)
  } catch {
    dirty = { ...data, ...dirty }
    status.value = 'error'
  }
}
watch(title,  v => queue('title', v))
watch(body,   v => queue('body', v))
watch(shared, v => queue('shared', v))
onBeforeUnmount(() => { if (timer || Object.keys(dirty).length) save() })

const heading = computed(() => title.value.trim() || t('notepad.untitled'))
const canDelete = computed(() => props.note.mine || isAdmin.value)

if (props.autofocus) nextTick(() => titleEl.value?.focus())

// Links in fremden Notizen in neuem Tab öffnen
function openLink(e) {
  const a = e.target.closest?.('a')
  if (a) { e.preventDefault(); window.open(a.href, '_blank', 'noopener') }
}
</script>

<template>
  <article :class="['np-note', { 'np-collapsed': collapsed, 'np-foreign': !note.mine }]">
    <header class="np-note-head">
      <button type="button" class="np-toggle" :aria-expanded="!collapsed" :aria-label="collapsed ? t('notepad.expand') : t('notepad.collapse')"
        @click="emit('toggle')">
        <i :class="['pi', collapsed ? 'pi-chevron-right' : 'pi-chevron-down']" />
      </button>
      <input v-if="note.mine && !collapsed" ref="titleEl" v-model="title" type="text" class="np-title-input" maxlength="200"
        :placeholder="t('notepad.titlePlaceholder')" :aria-label="t('notepad.title')" />
      <button v-else type="button" class="np-title" @click="emit('toggle')">{{ heading }}</button>
      <i v-if="note.shared" class="pi pi-users np-shared-icon" :title="note.mine ? t('notepad.sharedMine') : t('notepad.sharedBy', { name: note.owner || '?' })" />
      <button v-if="canDelete" type="button" class="np-icon-btn" :title="t('action.delete')" :aria-label="t('action.delete')" @click="emit('remove')">
        <i class="pi pi-trash" />
      </button>
    </header>

    <div v-if="!collapsed" class="np-note-body">
      <template v-if="note.mine">
        <RichTextEditor v-model="body" :placeholder="t('notepad.bodyPlaceholder')" :aria-label="heading" />
        <div class="np-note-foot">
          <label class="np-share"><input v-model="shared" type="checkbox" /> {{ t('notepad.share') }}</label>
          <SaveStatus :status="status" @retry="save" />
        </div>
      </template>
      <template v-else>
        <p class="np-owner">{{ t('notepad.sharedBy', { name: note.owner || '?' }) }}</p>
        <!-- vom Server bereinigt (NoteHtml) -->
        <div v-if="note.body" class="note-html np-readonly" @click="openLink" v-html="note.body" />
      </template>
    </div>
  </article>
</template>

<style scoped>
.np-note { border: 1px solid var(--color-border); border-radius: var(--radius-sm); background: var(--color-surface); }
.np-note-head { display: flex; align-items: center; gap: .25rem; padding: .3rem .35rem; }
.np-toggle, .np-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 1.6rem; height: 1.6rem; flex-shrink: 0;
                           padding: 0; border: 0; border-radius: 4px; background: none; color: var(--color-muted); cursor: pointer; }
.np-toggle .pi, .np-icon-btn .pi { font-size: .75rem; }
.np-toggle:hover, .np-icon-btn:hover { background: var(--color-surface-alt); color: var(--color-text); }
.np-icon-btn:hover .pi-trash { color: var(--color-danger, #c0392b); }
.np-title, .np-title-input { flex: 1; min-width: 0; padding: .2rem .3rem; border: 1px solid transparent; border-radius: 4px; background: none;
                             font: inherit; font-size: .9rem; font-weight: 600; color: var(--color-text); text-align: left; }
.np-title { cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.np-title-input:hover { border-color: var(--color-border); }
.np-title-input:focus { outline: none; border-color: var(--color-primary); background: var(--color-surface); }
.np-shared-icon { font-size: .75rem; color: var(--color-muted); }
.np-note-body { padding: 0 .5rem .5rem; }
.np-note-foot { display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin-top: .35rem; font-size: .78rem; min-height: 1.4rem; }
.np-share { display: inline-flex; align-items: center; gap: .3rem; color: var(--color-muted); cursor: pointer; }
.np-owner { margin: 0 0 .3rem; font-size: .75rem; color: var(--color-muted); }
.np-readonly { font-size: .85rem; padding: .2rem .1rem; }
.np-foreign { background: var(--color-surface-alt); }
</style>
