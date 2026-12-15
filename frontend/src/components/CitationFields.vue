<script setup>
// Eingabefelder einer Quellenangabe (bearbeitet das übergebene Objekt direkt).
// Slot: weitere Inhalte unter den Feldern, z. B. „Fertig“
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import Button from 'openvue/button'
import QualitySelect from './QualitySelect.vue'
import SourcePicker from './SourcePicker.vue'
import MediaStrip from './MediaStrip.vue'
import { ref, computed, useId } from 'vue'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { toGedcomDate } from '../gedcom.js'
import { EVENT_TYPE_VALUES, ATTRIBUTE_VALUES, FAMILY_EVENT_VALUES, ROLE_VALUES, CITATION_DETAILS, hasCitationDetails,
  citedEventLabel, citedRoleLabel } from '../personModel.js'

const props = defineProps({
  citation: { type: Object, required: true },
  idPrefix: { type: String, required: true },   // eindeutige IDs für die Labels
  small:    { type: Boolean, default: false },  // kleine Felder (im Ereignis-Formular der Familie)
  noMedia:  { type: Boolean, default: false },  // ohne Originale (z. B. Quellenangaben zu Ortsnamen)
})
defineEmits(['remove'])
const size = props.small ? 'small' : undefined
// ältere Formularzustände ohne Medien
if (!Array.isArray(props.citation.media)) props.citation.media = []
for (const k of CITATION_DETAILS) props.citation[k] ??= ''

// Weitere Angaben (Datum des Eintrags, zitiertes Ereignis, Rolle, Notiz): aufgeklappt, wenn etwas eingetragen ist
const showDetails = ref(hasCitationDetails(props.citation))
// Vorschläge als Kürzel mit Bezeichnung; Freitext ist ebenso erlaubt
const listId      = useId()
const eventChoices = computed(() => [...new Set([...EVENT_TYPE_VALUES, ...FAMILY_EVENT_VALUES, ...ATTRIBUTE_VALUES])]
  .map(v => ({ value: v, label: citedEventLabel(v) })))
const roleChoices  = computed(() => ROLE_VALUES.filter(v => v !== 'OTHER').map(v => ({ value: v, label: citedRoleLabel(v) })))
const convertDate  = () => { props.citation.entry_date = toGedcomDate(props.citation.entry_date) }

// Großansicht eines Originals: zeigt den markierten Bereich; mit dem Markierwerkzeug lässt er sich setzen
// (gespeichert wird mit der Quellenangabe)
const lightboxOpts = medium => ({
  crop: medium.crop,
  marks: canEdit.value ? { citation: {
    save: crop => { props.citation.media = props.citation.media.map(m => m.id === medium.id ? { ...m, crop } : m) },
  } } : null,
})
</script>

<template>
  <div class="sub-grid">
    <div class="form-group">
      <label>{{ t('person.citations.sourceLabel') }}</label>
      <SourcePicker v-model:source-id="citation.source_id" v-model:label="citation.source_label" :size="size" />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'page'">{{ t('person.citations.pageLabel') }}</label>
      <InputText :id="idPrefix + 'page'" v-model.trim="citation.page" :size="size" :placeholder="t('person.citations.pagePlaceholder')" fluid />
    </div>
    <Button v-if="canEdit" icon="pi pi-trash" severity="danger" text rounded :size="size" class="sub-remove"
      :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="$emit('remove')" />
    <div class="form-group">
      <label>{{ t('person.citations.quality.label') }}</label>
      <QualitySelect v-model="citation.quality" :size="size" />
    </div>
    <div class="form-group sub-wide">
      <label :for="idPrefix + 'url'">{{ t('person.citations.urlLabel') }}</label>
      <InputText :id="idPrefix + 'url'" v-model.trim="citation.url" type="url" :size="size" placeholder="https://…" fluid />
    </div>
    <div class="form-group sub-wide">
      <label :for="idPrefix + 'tran'">{{ t('person.citations.transcriptionLabel') }}</label>
      <Textarea :id="idPrefix + 'tran'" v-model="citation.transcription" rows="1" auto-resize
        :placeholder="t('person.citations.transcriptionPlaceholder')" fluid />
    </div>
    <div v-if="!showDetails" class="sub-wide">
      <Button :label="t('person.citations.moreDetails')" icon="pi pi-angle-down" text size="small" @click="showDetails = true" />
    </div>
    <template v-else>
      <div class="form-group">
        <label :for="idPrefix + 'edate'">{{ t('person.citations.entryDateLabel') }}</label>
        <InputText :id="idPrefix + 'edate'" v-model.trim="citation.entry_date" :size="size" @blur="convertDate"
          :placeholder="t('person.citations.entryDatePlaceholder')" v-tooltip.top="t('person.citations.entryDateHint')" fluid />
      </div>
      <div class="form-group">
        <label :for="idPrefix + 'cev'">{{ t('person.citations.citedEventLabel') }}</label>
        <InputText :id="idPrefix + 'cev'" v-model.trim="citation.cited_event" :size="size" :list="listId + 'ev'"
          :placeholder="t('person.citations.citedEventPlaceholder')" v-tooltip.top="t('person.citations.citedEventHint')" fluid />
        <datalist :id="listId + 'ev'"><option v-for="o in eventChoices" :key="o.value" :value="o.value">{{ o.label }}</option></datalist>
      </div>
      <div class="form-group">
        <label :for="idPrefix + 'crole'">{{ t('person.citations.citedRoleLabel') }}</label>
        <InputText :id="idPrefix + 'crole'" v-model.trim="citation.cited_role" :size="size" :list="listId + 'role'"
          :placeholder="t('person.citations.citedRolePlaceholder')" fluid />
        <datalist :id="listId + 'role'"><option v-for="o in roleChoices" :key="o.value" :value="o.value">{{ o.label }}</option></datalist>
      </div>
      <div class="form-group sub-wide">
        <label :for="idPrefix + 'cnote'">{{ t('person.citations.notesLabel') }}</label>
        <Textarea :id="idPrefix + 'cnote'" v-model="citation.notes" rows="1" auto-resize fluid />
      </div>
    </template>
    <div v-if="!noMedia" class="form-group sub-wide">
      <label>{{ t('person.citations.mediaLabel') }}</label>
      <MediaStrip v-model="citation.media" :lightbox="lightboxOpts" />
    </div>
    <slot />
  </div>
</template>
