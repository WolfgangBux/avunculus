<script setup>
// Leiste „… entfernt – Rückgängig“ (siehe composables/undo.js)
import { onMounted, onBeforeUnmount } from 'vue'
import { undoOffer, undo, clearUndo } from '../composables/undo.js'
import { t } from '../i18n/index.js'

// Strg+Z außerhalb von Eingabefeldern macht das Entfernen ebenfalls rückgängig
function onKey(e) {
  if (!undoOffer.value || !(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'z' || e.shiftKey) return
  if (e.target.closest?.('input, textarea, [contenteditable="true"]')) return
  e.preventDefault()
  undo()
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <Transition name="undo-bar">
    <div v-if="undoOffer" class="undo-bar" role="status">
      <span class="undo-text">{{ undoOffer.text }}</span>
      <button type="button" class="undo-btn" @click="undo"><i class="pi pi-undo" /> {{ t('undo.button') }}</button>
      <button type="button" class="undo-close" :aria-label="t('action.close')" @click="clearUndo"><i class="pi pi-times" /></button>
    </div>
  </Transition>
</template>

<style scoped>
.undo-bar {
  position: fixed; left: 50%; transform: translateX(-50%);
  bottom: calc(1.25rem + env(safe-area-inset-bottom, 0px)); z-index: 1200;
  display: flex; align-items: center; gap: .75rem; max-width: calc(100vw - 2rem);
  padding: .55rem .6rem .55rem 1rem; border-radius: var(--radius);
  background: #2b2b2b; color: #fff; box-shadow: 0 6px 20px rgba(0, 0, 0, .25); font-size: .88rem;
}
.undo-text { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.undo-btn {
  display: inline-flex; align-items: center; gap: .35rem; flex-shrink: 0;
  background: none; border: 0; padding: .25rem .5rem; border-radius: var(--radius-sm);
  font: inherit; font-weight: 600; color: #ffb37e; cursor: pointer;
}
.undo-btn:hover, .undo-btn:focus-visible { background: rgba(255, 255, 255, .1); outline: none; }
.undo-close { background: none; border: 0; color: #bbb; cursor: pointer; padding: .25rem; border-radius: var(--radius-sm); }
.undo-close:hover { color: #fff; }
.undo-bar-enter-active, .undo-bar-leave-active { transition: opacity .15s, transform .15s; }
.undo-bar-enter-from, .undo-bar-leave-to { opacity: 0; transform: translate(-50%, .5rem); }
</style>
