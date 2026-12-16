<script setup>
import { ref, computed, watch } from 'vue'
import Button from 'openvue/button'
import LastChange from './LastChange.vue'
import BookmarkButton from './BookmarkButton.vue'
import SaveStatus from './SaveStatus.vue'
import Textarea from 'openvue/textarea'
import Select from 'openvue/select'
import MultiSelect from 'openvue/multiselect'
import PersonSearch from './PersonSearch.vue'
import FamilyEvents from './FamilyEvents.vue'
import MediaStrip from './MediaStrip.vue'
import CitationFields from './CitationFields.vue'
import FamilyPicker from './FamilyPicker.vue'
import FamilyMergeDialog from './FamilyMergeDialog.vue'
import {
  fetchFamily, createFamily, updateFamily, deleteFamily, mergeFamily,
  addFamilyMember, removeFamilyMember, updateFamilyMember,
} from '../api/families.js'
import { useAsk, useNotify } from '../composables/feedback.js'
import { useRecordAutosave } from '../composables/autosave.js'
import { isFilledCitation, citationMediaFromApi, citationToApi, citationDetails, RESTRICTION_VALUES } from '../personModel.js'
import { sexClass } from '../format.js'
import { extractYear } from '../gedcom.js'
import { t } from '../i18n/index.js'
import { focusLast } from '../focusFirst.js'
import { canEdit } from '../auth.js'
import IdentifierList from './IdentifierList.vue'
import { identifiersFromApi, identifiersToApi, filledIdentifiers, adoptIdentifiers } from '../identifiers.js'
import TaskList from './TaskList.vue'
import { tasksFromApi, tasksToApi, filledTasks, adoptTasks } from '../tasks.js'

const citationsEl = ref(null)
function addCitation() { form.value.citations.push(blankCitation()); focusLast(citationsEl, '.sub-card') }

const props = defineProps({
  familyId: { type: Number, default: null },
  creating: { type: Boolean, default: false },
})
const emit = defineEmits(['changed', 'created', 'deleted', 'cancel', 'show-person', 'merged'])

const ask    = useAsk()
const notify = useNotify()

const family  = ref(null)
const loading = ref(false)
// Notizen, Quellenangaben direkt an der Familie (FAM.SOUR) und Medien (z. B. Hochzeitsfoto) – werden automatisch gespeichert
const form    = ref({ notes: '', restriction: [], citations: [], media: [], identifiers: [], tasks: [] })
const restrictionOptions = computed(() => RESTRICTION_VALUES.map(v => ({ value: v, label: t('person.restriction.' + v) })))
const restrictionOf = fam => String(fam?.restriction ?? '').split(',').map(x => x.trim()).filter(Boolean)
const mediaOf = fam => (fam?.media ?? []).map(m => ({ id: m.id, title: m.title ?? '', mime_type: m.mime_type }))

const blankCitation = () => ({ source_id: null, source_label: '', page: '', url: '', transcription: '', quality: null, ...citationDetails(), media: [] })
// mit ID: das Backend gleicht ab, vorhandene Quellenangaben behalten ihre ID
const citationsOf   = fam => (fam?.citations ?? []).map(c => ({
  id: c.id ?? null, source_id: c.source_id, source_label: c.source_abbreviation || c.source_title || '', page: c.page ?? '', url: c.url ?? '', transcription: c.transcription ?? '', quality: c.quality ?? null,
  ...citationDetails(c), media: citationMediaFromApi(c),
}))
const adding  = ref(null)    // 'HUSB' | 'WIFE' | 'CHIL' | null

// Nach Änderungen an Mitgliedern/Ereignissen leise nachladen; ausstehende Notizen/Quellen bleiben (siehe useRecordAutosave)
async function load(quiet = false) {
  if (!props.familyId) { family.value = null; return }
  if (!quiet) loading.value = true
  try {
    family.value = await fetchFamily(props.familyId)
  } catch {
    notify.error(t('families.loadError'))
  } finally {
    loading.value = false
  }
}

watch(() => props.familyId, () => { adding.value = null; load() }, { immediate: true })

const membersOf  = role => family.value?.members.filter(m => m.role === role) ?? []

const PEDIGREES       = ['BIRTH', 'ADOPTED', 'FOSTER', 'SEALED', 'OTHER']
const pedigreeOptions = computed(() => PEDIGREES.map(v => ({ value: v, label: t('family.pedigree.' + v) })))

async function setPedigree(m, value) {
  try {
    await updateFamilyMember(props.familyId, m.person_id, { pedigree: value })
    await changed()
  } catch {
    notify.error(t('action.saveError'))
  }
}
const excludeIds = computed(() => family.value?.members.map(m => m.person_id) ?? [])

// Notiz zur Zugehörigkeit eines Mitglieds (GEDCOM FAMC.NOTE bzw. FAMS.NOTE), gespeichert beim Verlassen des Felds
const noteFor  = ref(null)   // Mitglied, dessen Notiz gerade offen ist
const noteText = ref('')
function toggleNote(m) {
  if (noteFor.value === m) { noteFor.value = null; return }
  noteFor.value  = m
  noteText.value = m.notes ?? ''
}
async function saveNote(m) {
  if ((m.notes ?? '') === noteText.value.trim()) return
  try {
    await updateFamilyMember(props.familyId, m.person_id, { notes: noteText.value })
    m.notes = noteText.value.trim()
    await changed()
  } catch {
    notify.error(t('action.saveError'))
  }
}

const { status, flush, discard } = useRecordAutosave({
  form,
  record:  () => family.value,
  enabled: () => canEdit.value,
  load(fam) {
    form.value = { notes: fam?.notes ?? '', restriction: restrictionOf(fam), citations: citationsOf(fam), media: mediaOf(fam),
                   identifiers: identifiersFromApi(fam?.identifiers), tasks: tasksFromApi(fam?.tasks) }
  },
  payload: f => ({ notes: f.notes, restriction: f.restriction.join(', '), citations: f.citations.map(citationToApi),
                   media: f.media.map(m => ({ id: m.id })), identifiers: identifiersToApi(f.identifiers), tasks: tasksToApi(f.tasks) }),
  validate: () => true,
  save:    (id, data) => updateFamily(id, data),
  // neue Quellenangaben bekommen ihre ID (sonst beim nächsten Speichern doppelt); leere übergeht der Server
  before:  f => ({ citations: f.citations.filter(isFilledCitation), identifiers: filledIdentifiers(f.identifiers), tasks: filledTasks(f.tasks) }),
  adopt(rows, data, fam) {
    const saved = fam.citations ?? []
    if (rows.citations.length !== saved.length) return false
    const sent = data.citations.filter(isFilledCitation)
    rows.citations.forEach((c, i) => { c.id = sent[i].id = saved[i].id })
    return adoptIdentifiers(rows.identifiers, data.identifiers, fam.identifiers) && adoptTasks(rows.tasks, data.tasks, fam.tasks)
  },
  saved(fam, shown) {
    if (shown) family.value = fam
    emit('changed')
  },
})

async function changed() {
  emit('changed')
  await load(true)
}

async function addMember(person, role) {
  adding.value = null
  try {
    await addFamilyMember(props.familyId, { person_id: person.id, role })
    await changed()
  } catch {
    notify.error(t('action.saveError'))
  }
}

async function removeMember(m) {
  if (!(await ask(t('families.removeConfirm', { name: m.display_name }), { acceptLabel: t('action.remove') }))) return
  try {
    await removeFamilyMember(props.familyId, m.person_id, { keep: true })
    await changed()
  } catch {
    notify.error(t('family.error.remove'))
  }
}

async function removeFamily() {
  const name = [...membersOf('HUSB'), ...membersOf('WIFE')].map(m => m.display_name).join(' & ') || t('families.noPartners')
  if (!(await ask(t('families.deleteConfirm', { name })))) return
  discard()
  try {
    await deleteFamily(props.familyId)
    emit('deleted', props.familyId)
  } catch {
    notify.error(t('family.error.delete'))
  }
}

async function createWith(person) {
  try {
    const fam = await createFamily({ members: [{ person_id: person.id, role: person.sex === 'F' ? 'WIFE' : 'HUSB' }] })
    notify.success(t('families.created'))
    emit('created', fam.id)
  } catch {
    notify.error(t('action.saveError'))
  }
}

// ── Zusammenführen: doppelt erfasste Familie geht in der gewählten auf – erst beide nebeneinander zeigen ──
const mergeId     = ref('')
const mergeName   = ref('')
const merging     = ref(false)
const showCompare = ref(false)
watch(() => props.familyId, () => { mergeId.value = ''; mergeName.value = '' })
async function merge() {
  if (!mergeId.value || merging.value) return
  let saved = 'error'
  try { saved = await flush() } catch { /* unten gemeldet */ }
  if (saved !== 'saved') { notify.error(t('family.mergeUnsaved')); return }
  showCompare.value = true
}
async function doMerge({ from, to }) {
  merging.value = true
  try {
    await mergeFamily(from, to)
    showCompare.value = false
    notify.success(t('family.merged'))
    emit('merged', to)   // die bleibende Familie anzeigen, Listen neu laden
  } catch (e) {
    notify.error(e?.error ?? e?.message ?? String(e))
  } finally {
    merging.value = false
  }
}
</script>

<template>
  <div :class="['card', 'family-editor', { 'read-only': !canEdit }]">
    <!-- Neue Familie: erste Person wählen -->
    <template v-if="creating">
      <h2 class="card-title">{{ t('families.newTitle') }}</h2>
      <p class="muted dialog-intro">{{ t('families.newHint') }}</p>
      <PersonSearch :placeholder="t('person.search.placeholder')" @select="createWith" @cancel="emit('cancel')" />
    </template>

    <p v-else-if="loading" class="muted">{{ t('common.loading') }}</p>

    <template v-else-if="family">
      <div class="card-title-row">
        <h2 class="card-title">{{ t('families.editTitle') }}</h2>
        <BookmarkButton type="family" :id="familyId" />
        <MultiSelect v-if="canEdit" v-model="form.restriction" :options="restrictionOptions" option-label="label" option-value="value"
          :placeholder="t('person.restriction.none')" :show-toggle-all="false" display="comma" size="small"
          :class="['restriction-select', { active: form.restriction.length }]" :aria-label="t('person.restriction.label')">
          <template #dropdownicon><i :class="['pi', form.restriction.length ? 'pi-lock' : 'pi-lock-open']" /></template>
        </MultiSelect>
        <SaveStatus v-if="canEdit" :status="status" @retry="flush" />
      </div>

      <!-- Partner -->
      <fieldset>
        <legend>{{ t('families.partners') }}</legend>
        <div class="partner-slots">
          <div v-for="role in ['HUSB', 'WIFE']" :key="role" class="partner-slot">
            <div class="partner-slot-label">{{ t('families.slot.' + role) }}</div>
            <div v-for="m in membersOf(role)" :key="m.person_id" :class="['member-chip', 'member-chip-lg', sexClass(m)]">
              <button class="chip-link" @click="emit('show-person', m)">{{ m.display_name }}</button>
              <span v-if="m.birth_date" class="chip-year muted">* {{ extractYear(m.birth_date) }}</span>
              <button v-if="canEdit || m.notes" :class="['chip-note', { active: m.notes }]" :title="t('family.memberNote')" @click="toggleNote(m)">
                <i class="pi pi-comment" /></button>
              <button v-if="canEdit" class="chip-remove" :title="t('action.remove')" @click="removeMember(m)"><i class="pi pi-times" /></button>
            </div>
            <div v-for="m in membersOf(role).filter(x => x === noteFor)" :key="'n' + m.person_id" class="member-note">
              <Textarea v-model="noteText" rows="1" auto-resize fluid :readonly="!canEdit" :placeholder="t('family.memberNoteHint')"
                :aria-label="t('family.memberNote')" @blur="saveNote(m)" />
            </div>
            <PersonSearch v-if="adding === role" :exclude-ids="excludeIds" allow-new :new-sex="role === 'HUSB' ? 'M' : 'F'"
              @select="p => addMember(p, role)" @cancel="adding = null" />
            <Button v-else-if="canEdit && (!membersOf(role).length)" :label="t('families.choose')" icon="pi pi-plus" text size="small"
              class="slot-add" @click="adding = role" />
          </div>
        </div>
      </fieldset>

      <!-- Kinder -->
      <fieldset>
        <legend>{{ t('family.children') }}</legend>
        <div class="chip-row">
          <div v-for="m in membersOf('CHIL')" :key="m.person_id" :class="['member-chip', 'child-chip', sexClass(m)]">
            <button class="chip-link" @click="emit('show-person', m)">{{ m.display_name }}</button>
            <span v-if="m.birth_date" class="chip-year muted">* {{ extractYear(m.birth_date) }}</span>
            <Select :model-value="m.pedigree || 'BIRTH'" :options="pedigreeOptions" option-label="label" option-value="value"
              size="small" :class="['chip-pedigree', { special: m.pedigree && m.pedigree !== 'BIRTH' }]"
              :aria-label="t('family.pedigree.label')" @update:model-value="v => setPedigree(m, v)" />
            <button v-if="canEdit || m.notes" :class="['chip-note', { active: m.notes }]" :title="t('family.memberNote')" @click="toggleNote(m)">
              <i class="pi pi-comment" /></button>
            <button v-if="canEdit" class="chip-remove" :title="t('action.remove')" @click="removeMember(m)"><i class="pi pi-times" /></button>
          </div>
          <span v-if="!membersOf('CHIL').length && adding !== 'CHIL'" class="muted">–</span>
        </div>
        <div v-for="m in membersOf('CHIL').filter(x => x === noteFor)" :key="'n' + m.person_id" class="member-note">
          <Textarea v-model="noteText" rows="1" auto-resize fluid :readonly="!canEdit" :placeholder="t('family.memberNoteHint')"
            :aria-label="t('family.memberNote') + ': ' + m.display_name" @blur="saveNote(m)" />
        </div>
        <div v-if="adding === 'CHIL'" class="search-panel">
          <PersonSearch :exclude-ids="excludeIds" :placeholder="t('family.searchFor', { what: t('family.child') })" allow-new
            @select="p => addMember(p, 'CHIL')" @cancel="adding = null" />
        </div>
        <Button v-else-if="canEdit" :label="t('family.addChild')" icon="pi pi-plus" text size="small" class="slot-add" @click="adding = 'CHIL'" />
      </fieldset>

      <!-- Ereignisse -->
      <fieldset>
        <legend>{{ t('family.events.label') }}</legend>
        <FamilyEvents :family="family" bare person-links @changed="changed" @go-person="id => emit('show-person', { person_id: id })" />
      </fieldset>

      <!-- Quellen der Familie (nicht an ein Ereignis gebunden) -->
      <fieldset ref="citationsEl">
        <legend>{{ t('families.sources') }}</legend>
        <div v-for="(cit, ci) in form.citations" :key="ci" class="sub-card">
          <CitationFields :citation="cit" :id-prefix="`f${ci}_`" @remove="form.citations.splice(ci, 1)" />
        </div>
        <p v-if="!form.citations.length" class="field-hint">{{ t('families.sourcesHint') }}</p>
        <Button v-if="canEdit" :label="t('person.citations.add')" icon="pi pi-book" text size="small" class="slot-add"
          @click="addCitation" />
      </fieldset>

      <!-- Medien der Familie -->
      <fieldset>
        <legend>{{ t('media.title') }}</legend>
        <MediaStrip v-model="form.media" size="md" />
        <p v-if="!form.media.length" class="field-hint">{{ t('media.familyHint') }}</p>
      </fieldset>

      <!-- Aufgaben: was an dieser Familie noch zu tun ist -->
      <TaskList :key="'t' + familyId" v-model="form.tasks" id-prefix="ftask" />

      <!-- Kennungen (REFN, UID, EXID) -->
      <fieldset>
        <legend>{{ t('identifiers.title') }}</legend>
        <IdentifierList :rows="form.identifiers" id-prefix="fam_idn" />
        <p v-if="!form.identifiers.length" class="field-hint">{{ t('identifiers.hint') }}</p>
      </fieldset>

      <!-- Notizen -->
      <fieldset>
        <legend>{{ t('person.sections.notes') }}</legend>
        <div class="form-group">
          <Textarea v-model="form.notes" rows="3" auto-resize :placeholder="t('families.notesPlaceholder')"
            :aria-label="t('person.notes.label')" fluid />
        </div>
      </fieldset>

      <!-- Zusammenführen: doppelt erfasste Familie -->
      <fieldset v-if="canEdit" class="place-section">
        <legend>{{ t('family.mergeTitle') }}</legend>
        <div class="place-add-row">
          <FamilyPicker v-model="mergeId" v-model:label="mergeName" :exclude-ids="[familyId]" :placeholder="t('family.mergePlaceholder')" />
          <Button type="button" :label="t('family.merge')" icon="pi pi-arrow-right-arrow-left" size="small" outlined
            :disabled="!mergeId || merging" :loading="merging" @click="merge" />
        </div>
        <small class="field-hint">{{ t('family.mergeHint') }}</small>
        <FamilyMergeDialog v-model:visible="showCompare" :source-id="familyId" :target-id="mergeId ? Number(mergeId) : null"
          :busy="merging" @confirm="doMerge" />
      </fieldset>

      <div class="form-actions">
        <Button v-if="canEdit" :label="t('family.deleteFamily')" icon="pi pi-trash" severity="danger" text class="form-actions-left" @click="removeFamily" />
      </div>
      <LastChange type="family" :id="familyId" :stamp="family"
        :label="family.members.filter(m => m.role !== 'CHIL').map(m => m.display_name).join(' ⚭ ')" />
    </template>
  </div>
</template>
