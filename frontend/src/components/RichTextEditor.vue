<script setup>
// Einfacher Editor für formatierten Text (Notizblock): fett, kursiv, unterstrichen, durchgestrichen, Listen, Links.
// v-model: HTML. Eingefügt wird nur reiner Text (keine fremden Formate aus Word oder Webseiten);
// der Server bereinigt das HTML zusätzlich (backend/lib/NoteHtml.php). Links öffnen mit Strg-/Cmd-Klick.
import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { t } from '../i18n/index.js'

const model = defineModel({ type: String, default: '' })
const props = defineProps({
  placeholder: { type: String, default: '' },
  ariaLabel:   { type: String, default: '' },
})

const el      = ref(null)
const active  = ref({})      // Formate an der Schreibmarke
const linking = ref(false)   // Eingabezeile für die Adresse eines Links
const url     = ref('')
const urlEl   = ref(null)
let   saved   = null         // Auswahl beim Öffnen der Link-Zeile

const TOOLS = [
  { cmd: 'bold',                icon: 'B', cls: 'rt-b', key: 'bold' },
  { cmd: 'italic',              icon: 'I', cls: 'rt-i', key: 'italic' },
  { cmd: 'underline',           icon: 'U', cls: 'rt-u', key: 'underline' },
  { cmd: 'strikeThrough',       icon: 'S', cls: 'rt-s', key: 'strike' },
  { sep: true },
  { cmd: 'insertUnorderedList', pi: 'pi-list',       key: 'bullets' },
  { cmd: 'insertOrderedList',   icon: '1.', cls: 'rt-num', key: 'numbers' },
  { sep: true },
  { cmd: 'link',                pi: 'pi-link',       key: 'link' },
  { cmd: 'removeFormat',        pi: 'pi-eraser',     key: 'clear' },
]

// Inhalt von außen (andere Notiz, Neuladen) nur übernehmen, wenn er sich vom Editor unterscheidet – sonst springt die Schreibmarke
watch(model, v => { if (el.value && v !== el.value.innerHTML) el.value.innerHTML = v ?? '' })
onMounted(() => {
  el.value.innerHTML = model.value ?? ''
  document.addEventListener('selectionchange', updateActive)
})
onBeforeUnmount(() => document.removeEventListener('selectionchange', updateActive))

function emitInput() {
  // ein leerer Editor hinterlässt oft <br> oder <div><br></div>
  model.value = el.value.textContent.trim() === '' && !el.value.querySelector('li') ? '' : el.value.innerHTML
}

function updateActive() {
  if (!el.value || !el.value.contains(document.getSelection()?.anchorNode)) return
  const state = {}
  for (const tool of TOOLS) if (tool.cmd && !['link', 'removeFormat'].includes(tool.cmd)) {
    try { state[tool.cmd] = document.queryCommandState(tool.cmd) } catch { /* nicht unterstützt */ }
  }
  state.link = !!document.getSelection()?.anchorNode?.parentElement?.closest('a')
  active.value = state
}

function run(tool) {
  if (tool.cmd === 'link') return openLink()
  el.value.focus()
  document.execCommand(tool.cmd, false, null)
  if (tool.cmd === 'removeFormat') document.execCommand('unlink', false, null)
  emitInput()
  updateActive()
}

// ── Links ─────────────────────────────────────────────────
function openLink() {
  const sel = document.getSelection()
  if (!sel.rangeCount || !el.value.contains(sel.anchorNode)) { el.value.focus(); return }
  saved = sel.getRangeAt(0).cloneRange()
  url.value = sel.anchorNode.parentElement?.closest('a')?.getAttribute('href') ?? 'https://'
  linking.value = true
  nextTick(() => { urlEl.value?.focus(); urlEl.value?.select() })
}
function restore() {
  el.value.focus()
  if (saved) { const sel = document.getSelection(); sel.removeAllRanges(); sel.addRange(saved) }
}
function applyLink() {
  const href = url.value.trim()
  restore()
  if (!href || href === 'https://') document.execCommand('unlink', false, null)
  else {
    const full = /^(https?:\/\/|mailto:)/i.test(href) ? href : 'https://' + href
    // ohne Auswahl: die Adresse selbst als Text einfügen
    if (saved?.collapsed) document.execCommand('insertHTML', false, `<a href="${full.replace(/"/g, '&quot;')}">${full.replace(/</g, '&lt;')}</a>`)
    else document.execCommand('createLink', false, full)
  }
  linking.value = false
  emitInput()
}
function cancelLink() { linking.value = false; restore() }

// ── Eingaben ──────────────────────────────────────────────
function onPaste(e) {
  e.preventDefault()
  document.execCommand('insertText', false, e.clipboardData.getData('text/plain'))
}
function onKeydown(e) {
  if (!(e.ctrlKey || e.metaKey)) return
  const k = e.key.toLowerCase()
  if (k === 'k') { e.preventDefault(); openLink() }   // b, i, u erledigt der Browser selbst
}
function onClick(e) {
  const a = e.target.closest?.('a')
  if (a && (e.ctrlKey || e.metaKey)) { e.preventDefault(); window.open(a.href, '_blank', 'noopener') }
}
</script>

<template>
  <div class="rt">
    <div class="rt-toolbar" role="toolbar" :aria-label="t('notepad.format')" @mousedown.prevent>
      <template v-for="(tool, i) in TOOLS" :key="i">
        <span v-if="tool.sep" class="rt-sep" />
        <button v-else type="button" :class="['rt-btn', tool.cls, { 'rt-active': active[tool.cmd] }]"
          :title="t('notepad.tools.' + tool.key)" :aria-label="t('notepad.tools.' + tool.key)" :aria-pressed="!!active[tool.cmd]"
          @click="run(tool)">
          <i v-if="tool.pi" :class="['pi', tool.pi]" /><template v-else>{{ tool.icon }}</template>
        </button>
      </template>
    </div>
    <form v-if="linking" class="rt-link" @submit.prevent="applyLink" @keydown.esc.stop.prevent="cancelLink">
      <input ref="urlEl" v-model="url" type="text" class="rt-link-input" :aria-label="t('notepad.linkUrl')" placeholder="https://" />
      <button type="submit" class="rt-btn" :title="t('notepad.linkApply')" :aria-label="t('notepad.linkApply')"><i class="pi pi-check" /></button>
      <button type="button" class="rt-btn" :title="t('action.cancel')" :aria-label="t('action.cancel')" @click="cancelLink"><i class="pi pi-times" /></button>
    </form>
    <div ref="el" class="rt-content note-html" contenteditable="true" role="textbox" aria-multiline="true"
      :aria-label="ariaLabel || undefined" :data-placeholder="placeholder"
      @input="emitInput" @paste="onPaste" @keydown="onKeydown" @click="onClick" />
  </div>
</template>

<style scoped>
.rt { border: 1px solid var(--color-border); border-radius: var(--radius-sm); background: var(--color-surface); }
.rt:focus-within { border-color: var(--color-primary); }
.rt-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: .1rem; padding: .2rem .3rem; border-bottom: 1px solid var(--color-border); }
.rt-btn { display: inline-flex; align-items: center; justify-content: center; width: 1.75rem; height: 1.6rem; padding: 0; border: 0;
          border-radius: 4px; background: none; color: var(--color-muted); font: inherit; font-size: .85rem; cursor: pointer; }
.rt-btn .pi { font-size: .8rem; }
.rt-btn:hover { background: var(--color-surface-alt); color: var(--color-text); }
.rt-btn.rt-active { background: var(--color-surface-alt); color: var(--color-primary); }
.rt-num { font-size: .78rem; font-weight: 600; }
.rt-b { font-weight: 700; } .rt-i { font-style: italic; font-family: Georgia, serif; } .rt-u { text-decoration: underline; } .rt-s { text-decoration: line-through; }
.rt-sep { width: 1px; height: 1rem; margin: 0 .2rem; background: var(--color-border); }
.rt-link { display: flex; align-items: center; gap: .2rem; padding: .25rem .3rem; border-bottom: 1px solid var(--color-border); }
.rt-link-input { flex: 1; min-width: 0; padding: .2rem .4rem; border: 1px solid var(--color-border); border-radius: 4px;
                 background: var(--color-surface); color: var(--color-text); font: inherit; font-size: .82rem; }
.rt-content { min-height: 5rem; max-height: 50vh; overflow-y: auto; padding: .45rem .6rem; outline: none; font-size: .85rem; }
.rt-content:empty::before { content: attr(data-placeholder); color: var(--color-muted); pointer-events: none; }
</style>
