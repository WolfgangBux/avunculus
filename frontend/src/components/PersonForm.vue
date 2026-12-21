<script setup>
// Person anzeigen und bearbeiten. Die Abschnitte (Namen, Ereignisse, Quellen, verknüpfte Personen)
// sind eigene Komponenten; hier: Kopf, Laden, Prüfen, automatisches Speichern, Wechsel zu Verwandten.
import { ref, reactive, computed, watch, onBeforeUnmount, nextTick } from 'vue'
import MultiSelect  from 'openvue/multiselect'
import Textarea     from 'openvue/textarea'
import Button       from 'openvue/button'
import LastChange from './LastChange.vue'
import BookmarkButton from './BookmarkButton.vue'
import SaveStatus from './SaveStatus.vue'
import SexSelect from './SexSelect.vue'
import PersonNames        from './PersonNames.vue'
import PersonEvents       from './PersonEvents.vue'
import PersonCitations    from './PersonCitations.vue'
import PersonAssociations from './PersonAssociations.vue'
import TaskList           from './TaskList.vue'
import PersonIdentifiers  from './PersonIdentifiers.vue'
import PersonRelations    from './PersonRelations.vue'
import PersonPlacesMap    from './PersonPlacesMap.vue'
import MediaStrip         from './MediaStrip.vue'
import { createPerson, updatePerson, mergePerson, transferEvent } from '../api/persons.js'
import EventTransferDialog from './EventTransferDialog.vue'
import PersonPicker from './PersonPicker.vue'
import PersonMergeDialog from './PersonMergeDialog.vue'
import { mediaThumbUrl, isImage } from '../api/media.js'
import { isValidGedcomDate, extractYear, toGedcomDate } from '../gedcom.js'
import { t } from '../i18n/index.js'
import { displayDate } from '../format.js'
import { canEdit, isAdmin } from '../auth.js'
import { useAsk, useNotify } from '../composables/feedback.js'
import { useRecordAutosave } from '../composables/autosave.js'
import { clearUndo } from '../composables/undo.js'
import {
  RESTRICTION_VALUES, personFromApi, personToApi, sentRows, assignIds, isPeriodType, fullName, eventTitle,
} from '../personModel.js'

const props = defineProps({
  editPerson:    { type: Object, default: null },
  startPersonId: { type: Number, default: null },   // Startperson des Baums
  refresh:       Number,   // ändert sich, wenn Beziehungen anderswo geändert wurden
  newKey:        Number,   // ändert sich bei „Neue Person“: leeres Formular (auch wenn schon keine Person gewählt ist), Fokus in den Vornamen
})
const emit = defineEmits(['person-saved', 'edit-person', 'edit-family', 'relations', 'relatives-tree', 'relationship', 'set-start', 'open-place'])

const ask    = useAsk()
const notify = useNotify()

// ── Zustand ───────────────────────────────────────────────
const form    = ref(personFromApi(null))   // sex, restriction, notes, names, events, citations, associations, media
const isEditing = computed(() => props.editPerson !== null)

// Person auf einem Bild markieren (Markierwerkzeug der Großansicht, nur gespeicherte Person):
// der Ausschnitt kommt vom Server und gilt sofort fürs Vorschaubild
const lightboxOpts = () => isEditing.value && canEdit.value ? { marks: { persons: personId.value, onSaved: onRegionSaved } } : {}
function onRegionSaved(m) {
  const crop = m.links?.find(l => l.kind === 'person' && !l.citation && l.target_id === personId.value)?.crop ?? null
  form.value.media = form.value.media.map(x => x.id === m.id ? { ...x, crop } : x)
  emit('person-saved', null, false)   // Listen und Stammbaum neu laden (Vorschaubild)
}
const personId  = computed(() => props.editPerson ? Number(props.editPerson.id) : null)

// Welcher Name / welches Ereignis ist zum Bearbeiten aufgeklappt, was ist in der Leseansicht offen
const openName     = ref(0)
const openEvent    = ref(0)
const expanded     = ref({})   // Ereignisse
const assoExpanded = ref({})   // verknüpfte Personen
// Neu aufbauen beim Laden: setzt den Bedienzustand der Abschnitte zurück (z. B. aufgeklappte Quellen)
const formKey = ref(0)

// Fehler
const errors      = reactive({})
const nameErrors  = ref([])
const eventErrors = ref([])
function clearErrors() {
  Object.keys(errors).forEach(k => delete errors[k])
  nameErrors.value  = []
  eventErrors.value = []
}

// ── Kopf ──────────────────────────────────────────────────
const restrictionOptions = computed(() => RESTRICTION_VALUES.map(v => ({ value: v, label: t('person.restriction.' + v) })))
const photo      = computed(() => form.value.media.find(m => m.is_primary && isImage(m)) ?? null)
const headerName = computed(() => fullName(form.value.names[0] ?? {}) || t('person.unnamed'))
const headerLife = computed(() => {
  const date = type => form.value.events.find(e => e.event_type === type && e.event_date)?.event_date
  const b = date('BIRT') ?? date('BAPM')
  const d = date('DEAT') ?? date('BURI')
  return [b && `* ${displayDate(b)}`, d && `† ${displayDate(d)}`].filter(Boolean).join('   ')
})

// „Alles aufklappen“: Ereignisse und verknüpfte Personen in der Leseansicht
const allExpanded = computed(() => form.value.events.length > 0
  && form.value.events.every((_, i) => expanded.value[i])
  && form.value.associations.every((_, i) => assoExpanded.value[i]))
function toggleAll() {
  const open = !allExpanded.value
  expanded.value     = Object.fromEntries(form.value.events.map((_, i) => [i, open]))
  assoExpanded.value = Object.fromEntries(form.value.associations.map((_, i) => [i, open]))
}

// ── Prüfen ────────────────────────────────────────────────
/** Formularstand prüfen, ohne ihn zu ändern: { ok, missing, sex, names, events } */
function check(f) {
  const result = { ok: true, missing: false, sex: null, names: [], events: [] }
  const dates  = f.events.map(e => toGedcomDate(e.event_date, { period: isPeriodType(e.event_type) }))

  if (!f.sex) { result.sex = t('sex.error'); result.missing = true }
  const primary = f.names[0]
  if (!primary?.given_name.trim() && !primary?.surname.trim()) {
    const msg = t('person.nameFields.primaryRequired')
    result.names[0] = { given_name: msg, surname: msg }
    result.missing = true
  }

  result.events = dates.map(d => d && !isValidGedcomDate(d) ? { event_date: t('person.eventFields.dateError') } : {})

  const bi = f.events.findIndex(e => e.event_type === 'BIRT')
  const di = f.events.findIndex(e => e.event_type === 'DEAT')
  if (bi >= 0 && di >= 0) {
    const by = extractYear(dates[bi])
    const dy = extractYear(dates[di])
    if (by && dy && by > dy) result.events[di] = { ...result.events[di], event_date: t('person.eventFields.yearOrderError') }
  }

  result.ok = !result.missing && !result.events.some(e => e.event_date)
  return result
}

/** Prüfergebnis anzeigen; bei einer neuen Person fehlen Geschlecht und Name anfangs ohnehin (Hinweis statt Fehler) */
function showErrors(res, isNew) {
  clearErrors()
  if (res.sex && !isNew) errors.sex = res.sex
  nameErrors.value  = isNew ? [] : res.names
  eventErrors.value = res.events
}

// Neue Person, noch nicht angelegt: deutlich sagen, was fehlt (Geschlecht, Name)
const newMissing = computed(() => {
  if (!canEdit.value || isEditing.value) return null
  const res = check(form.value)
  const sex = !!res.sex, name = !!res.names[0]
  return sex || name ? { sex, name } : null
})

// ── Automatisch speichern ─────────────────────────────────
/** Person ins Formular laden (null = leeres Formular für eine neue Person) */
function load(person) {
  clearUndo()   // Rückgängig bezieht sich auf das bisherige Formular
  form.value         = personFromApi(person)
  openName.value     = person ? null : 0
  openEvent.value    = person ? null : 0
  expanded.value     = {}
  assoExpanded.value = {}
  formKey.value++
  clearErrors()
}

const { status, flush, startNew } = useRecordAutosave({
  form, load,
  record:  () => props.editPerson,
  enabled: () => canEdit.value,
  payload: personToApi,
  validate(f, { current, isNew }) {
    const res = check(f)
    if (current) showErrors(res, isNew)
    return res.ok
  },
  save:   (id, data) => id ? updatePerson(id, data) : createPerson(data),
  before: sentRows,
  adopt:  assignIds,   // neue Namen, Ereignisse, Quellenangaben bekommen ihre IDs
  saved:  (person, shown) => emit('person-saved', person, shown),
})

watch(() => props.newKey, async () => {
  startNew()
  await nextTick()
  document.getElementById('givn0')?.focus()   // gleich den Namen tippen können
})
onBeforeUnmount(clearUndo)

// ── Wechsel zu Verwandten – erst speichern; geht das nicht, nachfragen ──
async function leaveTo(event, payload) {
  const result = await flush()
  if (result !== 'saved' && !(await ask(t('person.discardConfirm'), { acceptLabel: t('person.discard') }))) return
  emit(event, payload)
}
const goPerson = id => leaveTo('edit-person', id)
const goFamily = id => leaveTo('edit-family', id)
const goPlace  = id => leaveTo('open-place', id)
// ── Zusammenführen: doppelt erfasste Person geht in der gewählten auf (erst Ausstehendes speichern) ──
const mergeId   = ref('')
const mergeName = ref('')
const merging   = ref(false)
watch(personId, () => { mergeId.value = ''; mergeName.value = '' })
// erst beide Personen nebeneinander zeigen (PersonMergeDialog), dort wird bestätigt
const showCompare = ref(false)
async function merge() {
  if (!mergeId.value || merging.value) return
  // ungespeicherte Eingaben gingen mit der Person verloren – erst speichern, sonst abbrechen
  let saved = 'error'
  try { saved = await flush() } catch { /* unten gemeldet */ }
  if (saved !== 'saved') { notify.error(t('person.mergeUnsaved')); return }
  showCompare.value = true
}
// ── Ereignis zu einer anderen Person verschieben/kopieren (erst Ausstehendes speichern, damit es eine ID hat) ──
const transferring  = ref(null)   // das Ereignis im Dialog
const showTransfer  = ref(false)
const transferBusy  = ref(false)
const transferTitle = computed(() => {
  const e = transferring.value
  return e ? [eventTitle(e), e.event_date && displayDate(e.event_date)].filter(Boolean).join(' ') : ''
})
async function openTransfer(evt) {
  let saved = 'error'
  try { saved = await flush() } catch { /* unten gemeldet */ }
  if (saved !== 'saved' || !evt.id) { notify.error(t('person.transfer.unsaved')); return }
  transferring.value = evt
  showTransfer.value = true
}
async function doTransfer({ targetId, copy, open }) {
  const evt = transferring.value
  if (!evt?.id || transferBusy.value) return
  transferBusy.value = true
  try {
    const res  = await transferEvent(personId.value, evt.id, targetId, copy)
    const name = fullName(res.target.names?.[0] ?? {}) || '#' + targetId
    showTransfer.value = false
    notify.success(t(copy ? 'person.transfer.copied' : 'person.transfer.moved', { event: transferTitle.value, name }))
    emit('person-saved', res.source, true)   // diese Person neu zeigen (ohne das verschobene Ereignis), Listen neu laden
    if (open) emit('edit-person', targetId)
  } catch (e) {
    notify.error(e?.error ?? e?.message ?? String(e))
  } finally {
    transferBusy.value = false
  }
}

async function doMerge({ from, to }) {
  merging.value = true
  try {
    const target = await mergePerson(from, to)
    showCompare.value = false
    notify.success(t('person.merged', { name: fullName(target.names?.[0] ?? {}) || '#' + to }))
    emit('person-saved', target, true)   // die bleibende Person anzeigen, Listen und Stammbaum neu laden
  } catch (e) {
    notify.error(e?.error ?? e?.message ?? String(e))
  } finally {
    merging.value = false
  }
}

// Neuer Stammbaum mit allen Verwandten dieser Person (nur Administratoren legen Bäume an)
const relativesTree = () => emit('relatives-tree', { id: personId.value, name: headerName.value })
</script>

<template>
<div class="card person-form">
  <form :class="{ 'read-only': !canEdit }" @submit.prevent="flush" novalidate>

    <!-- ── Kopf: wer wird bearbeitet? ────────────────────── -->
    <div class="person-header">
      <div :class="['avatar', 'avatar-lg', 'sex-' + (form.sex || 'U'), { 'avatar-photo': photo }]" aria-hidden="true">
        <img v-if="photo" :src="mediaThumbUrl(photo.id, photo.crop)" alt="" />
        <svg v-else viewBox="0 0 32 32" fill="currentColor"><circle cx="16" cy="12" r="6"/><path d="M4 32c0-7 5.4-11 12-11s12 4 12 11z"/></svg>
      </div>
      <div class="person-header-text">
        <div v-if="canEdit" class="person-header-kicker">
          {{ isEditing ? t('person.titleEdit') : t('person.titleNew') }}
          <SaveStatus :status="status" :is-new="!isEditing" :incomplete="t('autosave.incompletePerson')" @retry="flush" />
        </div>
        <h2 class="person-header-name">{{ headerName }}<BookmarkButton type="person" :id="personId" /></h2>
        <div v-if="headerLife" class="person-header-life">{{ headerLife }}</div>
      </div>
      <div :class="['person-header-sex', { needed: newMissing?.sex }]">
        <SexSelect v-model="form.sex" :invalid="!!errors.sex" />
        <small v-if="errors.sex" class="error-msg">{{ errors.sex }}</small>
        <MultiSelect v-if="canEdit" v-model="form.restriction" :options="restrictionOptions" option-label="label" option-value="value"
          :placeholder="t('person.restriction.none')" :show-toggle-all="false" display="comma" size="small"
          :class="['restriction-select', { active: form.restriction.length }]" :aria-label="t('person.restriction.label')">
          <template #dropdownicon><i :class="['pi', form.restriction.length ? 'pi-lock' : 'pi-lock-open']" /></template>
        </MultiSelect>
      </div>
    </div>

    <div v-if="newMissing" class="alert alert-warning unsaved-hint" role="status">
      <i class="pi pi-exclamation-triangle" />
      <div>
        <strong>{{ t('person.unsaved.title') }}</strong>
        {{ t(newMissing.sex && newMissing.name ? 'person.unsaved.both' : newMissing.sex ? 'person.unsaved.sex' : 'person.unsaved.name') }}
      </div>
    </div>

    <p v-if="editPerson?.private" class="alert privacy-hint"><i class="pi pi-lock" /> {{ t('privacy.hiddenPerson') }}</p>

    <div v-if="isEditing" class="form-toolbar">
      <span v-if="personId === startPersonId" class="start-badge" v-tooltip.bottom="t('startPerson.isStartHint')">
        <i class="pi pi-flag-fill" /> {{ t('startPerson.isStart') }}</span>
      <Button v-else-if="isAdmin" :label="t('startPerson.set')" icon="pi pi-flag" text size="small"
        v-tooltip.bottom="t('startPerson.setHint')" @click="emit('set-start', personId)" />
      <Button :label="t('kinship.button')" icon="pi pi-share-alt" text size="small"
        v-tooltip.bottom="t('kinship.buttonHint')" @click="emit('relationship', personId)" />
      <Button v-if="isAdmin" :label="t('relativesTree.button')" icon="pi pi-sitemap" text size="small"
        v-tooltip.bottom="t('relativesTree.buttonHint')" @click="relativesTree" />
      <Button :label="allExpanded ? t('person.collapseAll') : t('person.expandAll')"
        :icon="allExpanded ? 'pi pi-angle-double-up' : 'pi pi-angle-double-down'" text size="small" @click="toggleAll" />
    </div>

    <PersonNames :key="'n' + formKey" v-model="form.names" v-model:open="openName"
      :errors="nameErrors" :editing="isEditing" @reordered="clearErrors" />

    <PersonEvents :key="'e' + formKey" v-model="form.events" v-model:open="openEvent" v-model:expanded="expanded"
      :person-id="personId" :errors="eventErrors" :refresh="refresh" :associated-in="editPerson?.associated_in"
      @go-person="goPerson" @go-family="goFamily" @transfer="openTransfer" />
    <EventTransferDialog v-model:visible="showTransfer" :event-title="transferTitle" :person-id="personId"
      :busy="transferBusy" @confirm="doTransfer" />

    <!-- ── Beziehungen: Eltern, Geschwister, Partner, Kinder (anklickbar) ── -->
    <PersonRelations class="relations-section" v-if="isEditing" :person-id="personId" :person="editPerson" :refresh="refresh"
      @edit-person="goPerson" @edit-family="goFamily" @manage="adding => emit('relations', editPerson, adding)" />

    <PersonCitations :key="'c' + formKey" v-model="form.citations" />

    <PersonAssociations :key="'a' + formKey" v-model="form.associations" v-model:expanded="assoExpanded"
      :person-id="personId" @go-person="goPerson" />

    <!-- ── Kennungen: FamilySearch, WikiTree … und Nummern aus anderen Programmen ── -->
    <PersonIdentifiers :key="'i' + formKey" v-model="form.identifiers" v-model:links="form.links" :person="form" />

    <!-- ── Aufgaben: was an dieser Person noch zu tun ist ── -->
    <TaskList :key="'t' + formKey" v-model="form.tasks" id-prefix="ptask" />

    <!-- ── Medien der Person: Fotos, Dokumente; ★ = Hauptbild ── -->
    <fieldset>
      <legend>{{ t('media.title') }}</legend>
      <MediaStrip v-model="form.media" allow-primary size="md" :lightbox="lightboxOpts" />
      <p v-if="!form.media.length" class="field-hint">{{ t('media.personHint') }}</p>
    </fieldset>

    <!-- ── Anmerkungen ───────────────────────────────────── -->
    <fieldset>
      <legend>{{ t('person.sections.notes') }}</legend>
      <Textarea id="notes" v-model="form.notes" rows="2" auto-resize :placeholder="t('person.notes.placeholder')"
        :aria-label="t('person.notes.label')" fluid />
    </fieldset>

    <!-- ── Karte: alle Orte der Person und ihrer Familien ── -->
    <PersonPlacesMap v-if="isEditing" :person-id="personId" :person="editPerson" :refresh="refresh"
      @open-place="goPlace" />

    <!-- ── Zusammenführen: doppelt erfasste Person ── -->
    <fieldset v-if="canEdit && isEditing" class="place-section">
      <legend>{{ t('person.mergeTitle') }}</legend>
      <div class="place-add-row">
        <PersonPicker v-model="mergeId" v-model:label="mergeName" :exclude-ids="[personId]" :placeholder="t('person.mergePlaceholder')" />
        <Button type="button" :label="t('person.merge')" icon="pi pi-arrow-right-arrow-left" size="small" outlined
          :disabled="!mergeId || merging" :loading="merging" @click="merge" />
      </div>
      <small class="field-hint">{{ t('person.mergeHint') }}</small>
      <PersonMergeDialog v-model:visible="showCompare" :source-id="personId" :target-id="mergeId ? Number(mergeId) : null"
        :busy="merging" @confirm="doMerge" />
    </fieldset>

    <LastChange type="person" :id="editPerson?.id" :label="headerName" :stamp="editPerson" />

  </form>
</div>
</template>
