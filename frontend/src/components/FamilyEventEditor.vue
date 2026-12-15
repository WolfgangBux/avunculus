<script setup>
import Select from 'openvue/select'
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import Button from 'openvue/button'
import PlacePicker from './PlacePicker.vue'
import MediaStrip from './MediaStrip.vue'
import AssociationFields from './AssociationFields.vue'
import CitationFields from './CitationFields.vue'
import EventAddressFields from './EventAddressFields.vue'
import RestrictionSelect from './RestrictionSelect.vue'
import CitationCopyButton from './CitationCopyButton.vue'
import LdsFields from './LdsFields.vue'
import { citationChoices, citationDetails, hasAddress, blankAssociation } from '../personModel.js'
import { ref, computed } from 'vue'
import { t } from '../i18n/index.js'
import { focusFirst, focusLast } from '../focusFirst.js'
import { toGedcomDate, normalizeGedcomDate, isValidGedcomDate } from '../gedcom.js'

/** Formular für ein Familienereignis inkl. Quellenangaben (wird von FamilyEvents genutzt) */
const props = defineProps({
  model:         { type: Object,  required: true },   // { event_type, event_date, place_id, event_place, Details …, citations }
  typeOptions:   { type: Array,   required: true },
  error:         { type: String,  default: '' },
  saving:        { type: Boolean, default: false },
  otherEvents:   { type: Array,   default: () => [] },  // [{ event_type, title, citations }] – zum Übernehmen von Quellenangaben
})
const emit = defineEmits(['save', 'cancel', 'clear-error'])

const blankCitation = () => ({ source_id: null, source_label: '', page: '', url: '', transcription: '', quality: null, ...citationDetails(), media: [] })

// „1960-1970“ beim Wohnort als Zeitraum, sonst als unsichere Angabe (z. B. Heirat zwischen 1960 und 1970)
const opts       = () => ({ period: props.model.event_type === 'RESI' })
const convert    = () => { props.model.event_date = toGedcomDate(props.model.event_date, opts()) }
const preview    = () => {
  const d = props.model.event_date
  if (!d?.trim()) return ''
  const out = toGedcomDate(d, opts())
  return out !== normalizeGedcomDate(d) && isValidGedcomDate(out) ? out : ''
}

// Details aufgeklappt, wenn schon etwas eingetragen ist
const DETAIL_FIELDS = ['event_time', 'husb_age', 'wife_age', 'cause', 'agency', 'religion', 'notes', 'restriction']
// Art (TYPE) und Wert anderer Typen als EVEN/NCHI (z. B. „MARR / TYPE kirchlich“) stehen bei den Details
const otherValue    = () => !['EVEN', 'NCHI', 'SLGS'].includes(props.model.event_type)
const showDetails   = ref(DETAIL_FIELDS.some(f => props.model[f]) || (props.model.event_type !== 'EVEN' && !!props.model.event_descriptor)
  || (otherValue() && !!props.model.event_value))
const showMedia     = ref(false)
// Anschrift und Kontakt: eigener Abschnitt, offen, wenn etwas eingetragen ist oder per Knopf
const showAddress   = ref(hasAddress(props.model))
const detailsEl     = ref(null)
function openDetails() { showDetails.value = true; focusFirst(detailsEl) }

// Beteiligte (Trauzeugen …), als Person im Stammbaum oder nur mit Namen
const rootEl = ref(null)
function addAssociation() {
  props.model.associations.push({ ...blankAssociation(), role: 'WITN' })
  focusLast(rootEl, '.sub-asso')
}
function addCitation() { props.model.citations.push(blankCitation()); focusLast(rootEl, '.sub-cit') }
// Quellenangabe eines anderen Ereignisses der Familie übernehmen (Aufgebot ↔ Trauung zuerst)
const copyChoices = computed(() => citationChoices(props.model, props.otherEvents))
function copyCitation(c) {
  props.model.citations.push({ ...c, source_id: c.source_id || null })
  focusLast(rootEl, '.sub-cit')
}
</script>

<template>
  <form ref="rootEl" class="fam-event-editor" novalidate @submit.prevent="emit('save')">
    <div class="fam-event-form">
      <Select v-model="model.event_type" :options="typeOptions" option-label="label" option-value="value"
        size="small" fluid :aria-label="t('family.events.type')" />
      <InputText v-model="model.event_date" size="small" fluid class="gedcom-date" :invalid="!!error"
        :placeholder="t('person.eventFields.datePlaceholder')" :aria-label="t('person.eventFields.dateLabel')"
        autocomplete="off" spellcheck="false" @input="emit('clear-error')" @blur="convert" />
      <PlacePicker v-model:place-id="model.place_id" v-model:place-name="model.event_place" size="small"
        :placeholder="t('person.eventFields.placePlaceholder')" />
      <span class="fam-event-form-actions">
        <Button type="submit" icon="pi pi-check" size="small" rounded :loading="saving" :aria-label="t('action.save')" />
        <Button icon="pi pi-times" size="small" rounded text severity="secondary" :aria-label="t('action.cancel')" @click="emit('cancel')" />
      </span>
      <small v-if="error" class="error-msg fam-event-error">{{ error }}</small>
      <small v-else-if="preview()" class="date-preview fam-event-error"><i class="pi pi-arrow-right" /> {{ t('person.eventFields.datePreview') }} <strong>{{ preview() }}</strong></small>
      <small v-else class="field-hint fam-event-error">{{ t('person.eventFields.dateHint') }}</small>
    </div>

    <!-- Anzahl der Kinder (NCHI) -->
    <div v-if="model.event_type === 'NCHI'" class="details-grid fam-even-grid">
      <div class="form-group">
        <label>{{ t('person.eventFields.value') }}</label>
        <InputText v-model.trim="model.event_value" size="small" inputmode="numeric" fluid />
      </div>
    </div>
    <!-- Sonstiges Ereignis: Beschreibung und genauere Art -->
    <div v-if="model.event_type === 'EVEN'" class="details-grid fam-even-grid">
      <div class="form-group">
        <label>{{ t('person.eventFields.description') }}</label>
        <InputText v-model="model.event_value" size="small" :placeholder="t('family.events.valuePlaceholder')" fluid />
      </div>
      <div class="form-group">
        <label>{{ t('person.eventFields.descriptor') }}</label>
        <InputText v-model="model.event_descriptor" size="small" :placeholder="t('family.events.descriptorPlaceholder')" fluid />
      </div>
    </div>

    <!-- Siegelung der Ehepartner (LDS): Tempel, Status -->
    <div v-if="model.event_type === 'SLGS'" class="event-sub">
      <div class="event-sub-title">{{ t('lds.title') }}</div>
      <LdsFields :event="model" id-prefix="slgs_" small />
    </div>

    <!-- Details: Alter beider Partner, Ursache, zuständige Stelle, Notiz -->
    <div v-if="showDetails" ref="detailsEl" class="event-sub">
      <div class="event-sub-title">{{ t('person.eventFields.details') }}</div>
      <div class="fam-details-grid">
        <div v-if="model.event_type !== 'EVEN'" class="form-group">
          <label>{{ t('person.eventFields.descriptor') }}</label>
          <InputText v-model="model.event_descriptor" size="small" :placeholder="t('family.events.descriptorPlaceholder')" fluid />
        </div>
        <div v-if="otherValue() && model.event_value" class="form-group">
          <label>{{ t('person.eventFields.value') }}</label>
          <InputText v-model="model.event_value" size="small" fluid />
        </div>
        <div v-if="model.event_date" class="form-group">
          <label>{{ t('person.eventFields.time') }}</label>
          <InputText v-model.trim="model.event_time" size="small" placeholder="14:30" autocomplete="off" fluid />
        </div>
        <div class="form-group">
          <label>{{ t('family.events.husbAge') }}</label>
          <InputText v-model="model.husb_age" size="small" :placeholder="t('person.eventFields.agePlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label>{{ t('family.events.wifeAge') }}</label>
          <InputText v-model="model.wife_age" size="small" :placeholder="t('person.eventFields.agePlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label>{{ t('person.eventFields.cause') }}</label>
          <InputText v-model="model.cause" size="small" fluid />
        </div>
        <div class="form-group">
          <label>{{ t('person.eventFields.agency') }}</label>
          <InputText v-model="model.agency" size="small" :placeholder="t('person.eventFields.agencyPlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label>{{ t('person.eventFields.religion') }}</label>
          <InputText v-model="model.religion" size="small" :placeholder="t('person.eventFields.religionPlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label for="fe_resn">{{ t('person.restriction.label') }}</label>
          <RestrictionSelect v-model="model.restriction" input-id="fe_resn" size="small" />
        </div>
        <div class="form-group fam-details-wide">
          <label>{{ t('person.eventFields.notes') }}</label>
          <Textarea v-model="model.notes" rows="1" auto-resize fluid />
        </div>
      </div>
    </div>

    <!-- Quellenangaben -->
    <div v-if="model.citations.length" class="event-sub">
      <div class="event-sub-title">{{ t('person.citations.title') }}</div>
      <div v-for="(cit, ci) in model.citations" :key="ci" class="sub-card sub-cit">
        <CitationFields :citation="cit" :id-prefix="`fe${ci}_`" small @remove="model.citations.splice(ci, 1)" />
      </div>
    </div>
    <!-- Beteiligte Personen (Trauzeugen …) -->
    <div v-if="model.associations.length" class="event-sub">
      <div class="event-sub-title">{{ t('person.associations.title') }}</div>
      <div v-for="(asso, ai) in model.associations" :key="ai" class="sub-card sub-asso">
        <AssociationFields :association="asso" with-name with-notes @remove="model.associations.splice(ai, 1)" />
      </div>
    </div>

    <!-- Anschrift und Kontakt (ADDR, PHON, EMAIL, FAX, WWW) -->
    <div v-if="showAddress" class="event-sub">
      <div class="event-sub-title">{{ t('person.eventFields.addressSection') }}</div>
      <EventAddressFields :event="model" id-prefix="fea_" size="small" />
    </div>

    <!-- Medien (Heiratsurkunde, Hochzeitsfoto …) -->
    <div v-if="model.media.length || showMedia" class="event-sub">
      <div class="event-sub-title">{{ t('media.title') }}</div>
      <MediaStrip v-model="model.media" />
    </div>
    <Button v-if="!showDetails" :label="t('person.eventFields.details')" icon="pi pi-plus" text size="small" class="fam-event-add"
      @click="openDetails" />
    <Button :label="t('person.associations.add')" icon="pi pi-users" text size="small" class="fam-event-add" @click="addAssociation" />
    <Button v-if="!model.media.length && !showMedia" :label="t('media.title')" icon="pi pi-image" text size="small" class="fam-event-add"
      @click="showMedia = true" />
    <Button v-if="!showAddress" :label="t('person.eventFields.addressButton')" icon="pi pi-map-marker" text size="small" class="fam-event-add"
      @click="showAddress = true" />
    <Button :label="t('person.citations.add')" icon="pi pi-book" text size="small" class="fam-event-add"
      @click="addCitation" />
    <CitationCopyButton :choices="copyChoices" class="fam-event-add" @copy="copyCitation" />
  </form>
</template>
