<script setup>
// Quellen der Person, die nicht an ein Ereignis gebunden sind (INDI.SOUR); eine zum Bearbeiten aufgeklappt
import { ref } from 'vue'
import Button from 'openvue/button'
import CitationView from './CitationView.vue'
import CitationFields from './CitationFields.vue'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { focusFirst, focusAt, escapeCloses } from '../focusFirst.js'
import { blankCitation } from '../personModel.js'
import { removeWithUndo } from '../composables/undo.js'

const citations = defineModel({ type: Array, required: true })
const open = ref(null)   // Index der Quellenangabe in Bearbeitung

const rootEl = ref(null)
function add() {
  citations.value.push(blankCitation())
  open.value = citations.value.length - 1
  focusFirst(() => rootEl.value?.querySelector(':scope > .sub-card'))
}
function remove(i) {
  removeWithUndo(citations.value, i, t('undo.citation'), () => { open.value = null })
  focusAt(rootEl, LINES, i, '.slot-add')
}

// Tastatur: Bearbeiten setzt den Fokus ins erste Feld, Fertig/Escape zurück auf die Zeile
const LINES = ':scope > .name-entry .name-line-actions > :first-child'
function editEntry(i) {
  open.value = i
  focusFirst(() => rootEl.value?.querySelector(':scope > .sub-card'))
}
function closeEntry() {
  const i = open.value
  open.value = null
  focusAt(rootEl, LINES, i)
}
</script>

<template>
  <fieldset ref="rootEl">
    <legend>{{ t('person.sections.sources') }}</legend>
    <template v-for="(cit, ci) in citations" :key="ci">
      <div v-if="open !== ci" class="name-entry name-entry-line">
        <div class="name-line view-cit-line">
          <CitationView :citation="cit" />
          <span class="name-line-actions" @click.stop>
            <Button v-if="canEdit" icon="pi pi-pencil" text rounded size="small"
              :aria-label="t('action.edit')" v-tooltip.top="t('action.edit')" @click="editEntry(ci)" />
            <Button v-if="canEdit" icon="pi pi-trash" text rounded size="small" severity="danger"
              :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="remove(ci)" />
          </span>
        </div>
      </div>
      <div v-else class="sub-card person-cit" @keydown.esc.capture="escapeCloses() && closeEntry()">
        <CitationFields :citation="cit" :id-prefix="`p${ci}_`" @remove="remove(ci)">
          <div class="sub-wide asso-done">
            <Button :label="t('person.nameFields.done')" icon="pi pi-check" size="small" outlined @click="closeEntry" />
          </div>
        </CitationFields>
      </div>
    </template>
    <p v-if="!citations.length" class="field-hint">{{ t('person.sourcesHint') }}</p>
    <Button v-if="canEdit" :label="t('person.citations.add')" icon="pi pi-book" text size="small" class="slot-add" @click="add" />
  </fieldset>
</template>
