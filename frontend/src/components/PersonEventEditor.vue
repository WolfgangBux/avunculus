<script setup>
// Ein Ereignis bzw. Merkmal bearbeiten: Art, Wert, Datum, Ort, Details, Quellen, Beteiligte, Medien.
// Bearbeitet das übergebene Objekt direkt.
import { ref, computed, watch } from 'vue'
import LdsFields from './LdsFields.vue'
import { fetchPersonFamilies } from '../api/families.js'
import InputText from 'openvue/inputtext'
import Select from 'openvue/select'
import Textarea from 'openvue/textarea'
import Button from 'openvue/button'
import PlacePicker from './PlacePicker.vue'
import MediaStrip from './MediaStrip.vue'
import CitationFields from './CitationFields.vue'
import EventAddressFields from './EventAddressFields.vue'
import RestrictionSelect from './RestrictionSelect.vue'
import AssociationFields from './AssociationFields.vue'
import CitationCopyButton from './CitationCopyButton.vue'
import { t, locale } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { focusFirst, focusLast } from '../focusFirst.js'
import { removeWithUndo } from '../composables/undo.js'
import {
  EVENT_TYPE_VALUES, ATTRIBUTE_VALUES, LDS_VALUES, FAMC_EVENT_TYPES, ADOPTER_VALUES, isOrdinance, blankCitation, blankAssociation,
  hasValueField, hasDescriptor, hasDetails, hasAddress, datePreview, normalizeEventDate, eventTitle, citationChoices,
} from '../personModel.js'

const rootEl = ref(null)
function addCitation()    { props.event.citations.push(blankCitation());    focusLast(rootEl, '.sub-cit') }
function copyCitation(c) { props.event.citations.push(c);                 focusLast(rootEl, '.sub-cit') }
function addAssociation() { props.event.associations.push(blankAssociation()); focusLast(rootEl, '.sub-asso') }

const props = defineProps({
  event:      { type: Object, required: true },
  index:      { type: Number, required: true },   // für eindeutige IDs
  dateError:  { type: String, default: '' },
  excludeIds: { type: Array, default: () => [] }, // die Person selbst (nicht als Beteiligte wählbar)
  otherEvents: { type: Array, default: () => [] }, // die übrigen Ereignisse der Person (Quellenangaben übernehmen)
  canTransfer: { type: Boolean, default: false },   // zu einer anderen Person verschieben/kopieren (nur gespeicherte Person)
  personId:   { type: Number, default: null },       // für die Elternfamilien (FAMC bei Geburt, Taufe, Adoption, Siegelung)
})
// Quellenangaben der anderen Ereignisse zum Übernehmen (Geburt ↔ Taufe, Tod ↔ Beerdigung zuerst)
const copyChoices = computed(() => citationChoices(props.event,
  props.otherEvents.map(e => ({ event_type: e.event_type, title: eventTitle(e), citations: e.citations }))))
// Details und Medienbereich aufgeklappt (bleibt beim Zu- und Wiederaufklappen erhalten)
// detailsOpen: undefined = automatisch (offen, wenn etwas eingetragen ist) – deshalb ohne type: Boolean
const detailsOpen = defineModel('detailsOpen', { default: undefined })
const mediaOpen   = defineModel('mediaOpen', { type: Boolean, default: false })
defineEmits(['remove', 'done', 'transfer'])

// Ereignisse und Merkmale mit Zwischenüberschriften. Bewusst flache Liste: Select mit Gruppen
// *und* Suchfeld wählt beim Klick auf einen Treffer die falsche Zeile.
// Innerhalb jeder Gruppe alphabetisch nach dem angezeigten Namen (sprachabhängig)
const sortedTypes = values => values
  .map(v => ({ value: v, label: t('person.eventTypes.' + v) }))
  .sort((a, b) => a.label.localeCompare(b.label, locale.value))
const eventTypeOptions = computed(() => [
  { value: '__events', label: t('person.eventGroups.events'), header: true },
  ...sortedTypes(EVENT_TYPE_VALUES),
  { value: '__attributes', label: t('person.eventGroups.attributes'), header: true },
  ...sortedTypes(ATTRIBUTE_VALUES),
  { value: '__lds', label: t('person.eventGroups.lds'), header: true },
  ...sortedTypes(LDS_VALUES),
])
// Familie des Ereignisses (FAMC): Eltern bei Geburt und Taufe, Adoptiveltern, Siegelung an die Eltern –
// zur Auswahl stehen die Familien, in denen die Person Kind ist
const parentFamilies = ref(null)
const hasFamc = computed(() => FAMC_EVENT_TYPES.includes(props.event.event_type) && props.event.event_type !== 'SLGC')
const famcOptions = computed(() => {
  const list = parentFamilies.value ?? []
  const cur  = props.event.famc_id
  return cur && !list.some(f => f.value === cur) ? [...list, { value: cur, label: t('lds.familyNo', { id: cur }) }] : list
})
// Bezeichnung der gewählten Familie für die Leseansicht nachziehen
watch(() => [props.event.famc_id, parentFamilies.value], ([id, list]) => {
  if (!id) { props.event.famc_label = ''; return }
  const found = list?.find(f => f.value === id)
  if (found) props.event.famc_label = found.label
})
const adopterOptions = computed(() => ADOPTER_VALUES.map(v => ({ value: v, label: t('person.eventFields.adopters.' + v) })))
watch(() => [props.event.event_type, props.personId], async ([type, id]) => {
  if (!FAMC_EVENT_TYPES.includes(type) || parentFamilies.value !== null) return
  parentFamilies.value = []
  if (!id) return
  try {
    parentFamilies.value = (await fetchPersonFamilies(id)).filter(f => f.person_role === 'CHIL').map(f => ({
      value: f.id,
      label: f.members.filter(m => m.role !== 'CHIL').map(m => m.display_name).join(' & ') || t('lds.familyNo', { id: f.id }),
    }))
  } catch { /* ohne Auswahl */ }
}, { immediate: true })
const valuePlaceholder = type => {
  const key = 'person.eventFields.valuePlaceholders.' + type
  return t(key) === key ? '' : t(key)
}
// Details offen, wenn ausdrücklich aufgeklappt oder etwas eingetragen ist
const showDetails = computed(() => detailsOpen.value ?? hasDetails(props.event))
// Anschrift und Kontakt: eigener Abschnitt, offen, wenn etwas eingetragen ist oder per Knopf
const addressOpen = ref(false)
const addressEl   = ref(null)
const showAddress = computed(() => addressOpen.value || hasAddress(props.event))
function openAddress() { addressOpen.value = true; focusFirst(addressEl) }
const detailsEl = ref(null)
function openDetails() { detailsOpen.value = true; focusFirst(detailsEl) }
const evt = computed(() => props.event)
const ei  = computed(() => props.index)
</script>

<template>
  <div ref="rootEl" class="event-editor">
    <div class="event-grid">
      <div class="form-group">
        <label>{{ t('person.eventFields.typeLabel') }}</label>
        <Select v-model="evt.event_type" :options="eventTypeOptions" option-label="label" option-value="value"
          option-disabled="header" filter fluid>
          <template #option="{ option }">
            <span :class="{ 'select-group-header': option.header }">{{ option.label }}</span>
          </template>
        </Select>
      </div>
      <div v-if="hasValueField(evt.event_type)" class="form-group event-value-field">
        <label :for="'val' + ei">{{ evt.event_type === 'EVEN' ? t('person.eventFields.description') : t('person.eventFields.value') }}</label>
        <InputText :id="'val' + ei" v-model="evt.event_value" :placeholder="valuePlaceholder(evt.event_type)" fluid />
      </div>
      <div v-if="hasDescriptor(evt.event_type)" class="form-group">
        <label :for="'typ' + ei">{{ t('person.eventFields.descriptor') }}</label>
        <InputText :id="'typ' + ei" v-model="evt.event_descriptor" :placeholder="t('person.eventFields.descriptorPlaceholder')" fluid />
      </div>
      <div class="form-group">
        <label :for="'date' + ei">{{ t('person.eventFields.dateLabel') }}</label>
        <InputText :id="'date' + ei" v-model="evt.event_date" :invalid="!!dateError"
          :placeholder="t('person.eventFields.datePlaceholder')" autocomplete="off" spellcheck="false"
          class="gedcom-date" fluid @blur="normalizeEventDate(evt)" />
      </div>
      <div class="form-group">
        <label :for="'plac' + ei">{{ t('person.eventFields.placeLabel') }}</label>
        <PlacePicker :input-id="'plac' + ei" v-model:place-id="evt.place_id" v-model:place-name="evt.event_place"
          :placeholder="t('person.eventFields.placePlaceholder')" />
      </div>
    </div>
    <small v-if="dateError" class="error-msg">{{ dateError }}</small>
    <small v-else-if="datePreview(evt)" class="date-preview"><i class="pi pi-arrow-right" /> {{ t('person.eventFields.datePreview') }} <strong>{{ datePreview(evt) }}</strong></small>
    <small v-else class="field-hint">{{ t('person.eventFields.dateHint') }}</small>

    <!-- Details: Uhrzeit, Alter, Ursache, zuständige Stelle, Konfession, Notiz -->
    <div v-if="showDetails" ref="detailsEl" class="event-sub">
      <div class="event-sub-title">{{ t('person.eventFields.details') }}</div>
      <div class="details-grid">
        <div v-if="!hasDescriptor(evt.event_type)" class="form-group">
          <label :for="'dtyp' + ei">{{ t('person.eventFields.descriptor') }}</label>
          <InputText :id="'dtyp' + ei" v-model="evt.event_descriptor" :placeholder="t('person.eventFields.descriptorPlaceholder')" fluid />
        </div>
        <div v-if="!hasValueField(evt.event_type) && evt.event_value" class="form-group">
          <label :for="'dval' + ei">{{ t('person.eventFields.value') }}</label>
          <InputText :id="'dval' + ei" v-model="evt.event_value" fluid />
        </div>
        <div v-if="evt.event_date" class="form-group">
          <label :for="'time' + ei">{{ t('person.eventFields.time') }}</label>
          <InputText :id="'time' + ei" v-model.trim="evt.event_time" placeholder="14:30" autocomplete="off" fluid />
        </div>
        <div class="form-group">
          <label :for="'age' + ei">{{ t('person.eventFields.age') }}</label>
          <InputText :id="'age' + ei" v-model.trim="evt.age" :placeholder="t('person.eventFields.agePlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label :for="'caus' + ei">{{ t('person.eventFields.cause') }}</label>
          <InputText :id="'caus' + ei" v-model.trim="evt.cause" :placeholder="t('person.eventFields.causePlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label :for="'agnc' + ei">{{ t('person.eventFields.agency') }}</label>
          <InputText :id="'agnc' + ei" v-model.trim="evt.agency" :placeholder="t('person.eventFields.agencyPlaceholder')" fluid />
        </div>
        <div v-if="evt.event_type !== 'RELI'" class="form-group">
          <label :for="'reli' + ei">{{ t('person.eventFields.religion') }}</label>
          <InputText :id="'reli' + ei" v-model.trim="evt.religion" :placeholder="t('person.eventFields.religionPlaceholder')" fluid />
        </div>
        <div v-if="hasFamc" class="form-group">
          <label :for="'famc' + ei">{{ evt.event_type === 'ADOP' ? t('person.eventFields.adoptiveFamily') : t('person.eventFields.parentFamily') }}</label>
          <Select :input-id="'famc' + ei" v-model="evt.famc_id" :options="famcOptions" option-label="label" option-value="value"
            :placeholder="t('lds.familyNone')" show-clear fluid />
        </div>
        <div v-if="evt.event_type === 'ADOP' && evt.famc_id" class="form-group">
          <label :for="'adby' + ei">{{ t('person.eventFields.adoptedBy') }}</label>
          <Select :input-id="'adby' + ei" v-model="evt.adopted_by" :options="adopterOptions" option-label="label" option-value="value"
            :placeholder="t('person.eventFields.adoptedByNone')" show-clear fluid />
        </div>
        <div class="form-group">
          <label :for="'resn' + ei">{{ t('person.restriction.label') }}</label>
          <RestrictionSelect v-model="evt.restriction" :input-id="'resn' + ei" />
        </div>
        <div class="form-group details-wide">
          <label :for="'enote' + ei">{{ t('person.eventFields.notes') }}</label>
          <Textarea :id="'enote' + ei" v-model="evt.notes" rows="1" auto-resize fluid />
        </div>
      </div>
    </div>

    <!-- Quellenangaben: nur vorhandene, neue per Knopf -->
    <div v-if="evt.citations.length" class="event-sub">
      <div class="event-sub-title">{{ t('person.citations.title') }}</div>
      <div v-for="(cit, ci) in evt.citations" :key="ci" class="sub-card sub-cit">
        <CitationFields :citation="cit" :id-prefix="`e${ei}_${ci}_`" @remove="removeWithUndo(evt.citations, ci, t('undo.citation'))" />
      </div>
    </div>

    <!-- Beteiligte Personen -->
    <div v-if="evt.associations.length" class="event-sub">
      <div class="event-sub-title">{{ t('person.associations.title') }}</div>
      <div v-for="(asso, ai) in evt.associations" :key="ai" class="sub-card sub-asso">
        <AssociationFields :association="asso" :exclude-ids="excludeIds" with-name with-notes
          @remove="removeWithUndo(evt.associations, ai, t('undo.association'))" />
      </div>
    </div>

    <!-- Medien zum Ereignis (Urkunde, Grabfoto …) -->
    <div v-if="evt.media.length || mediaOpen" class="event-sub">
      <div class="event-sub-title">{{ t('media.title') }}</div>
      <MediaStrip v-model="evt.media" />
    </div>

    <!-- LDS-Verordnung: Tempel, Status, bei SLGC die Familie -->
    <div v-if="isOrdinance(evt.event_type)" class="event-sub">
      <div class="event-sub-title">{{ t('lds.title') }}</div>
      <LdsFields :event="evt" :id-prefix="'lds' + ei + '_'" :families="evt.event_type === 'SLGC' ? (parentFamilies ?? []) : null" />
    </div>

    <!-- Anschrift und Kontakt (ADDR, PHON, EMAIL, FAX, WWW) -->
    <div v-if="showAddress" ref="addressEl" class="event-sub">
      <div class="event-sub-title">{{ t('person.eventFields.addressSection') }}</div>
      <EventAddressFields :event="evt" :id-prefix="`ea${ei}_`" />
    </div>

    <div class="event-editor-actions">
      <Button v-if="!showDetails" :label="t('person.eventFields.details')" icon="pi pi-plus" text size="small"
        @click="openDetails" />
      <Button v-if="!evt.media.length && !mediaOpen" :label="t('media.title')" icon="pi pi-image" text size="small"
        @click="mediaOpen = true" />
      <Button v-if="canEdit && !showAddress" :label="t('person.eventFields.addressButton')" icon="pi pi-map-marker" text size="small"
        @click="openAddress" />
      <Button v-if="canEdit" :label="t('person.citations.add')" icon="pi pi-book" text size="small" @click="addCitation" />
      <CitationCopyButton v-if="canEdit" :choices="copyChoices" @copy="copyCitation" />
      <Button v-if="canEdit" :label="t('person.associations.add')" icon="pi pi-users" text size="small" @click="addAssociation" />
      <span class="spacer" />
      <Button v-if="canEdit && canTransfer" icon="pi pi-arrow-right-arrow-left" text rounded :aria-label="t('person.transfer.button')"
        v-tooltip.top="t('person.transfer.button')" @click="$emit('transfer')" />
      <Button v-if="canEdit" icon="pi pi-trash" text rounded severity="danger" :aria-label="t('action.remove')"
        v-tooltip.top="t('action.remove')" @click="$emit('remove')" />
      <Button :label="t('person.nameFields.done')" icon="pi pi-check" size="small" outlined @click="$emit('done')" />
    </div>
  </div>
</template>
