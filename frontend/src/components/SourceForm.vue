<script>
import { ref, reactive, computed, watch, onMounted, defineComponent } from 'vue'
import { createSource, updateSource, mergeSource, sourceLabel } from '../api/sources.js'
import { useNotify, useAsk } from '../composables/feedback.js'
import SourcePicker from './SourcePicker.vue'
import BookmarkButton from './BookmarkButton.vue'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { currentTreeId } from '../trees.js'
import { displayDate, nameLabel } from '../format.js'
import { useRecordAutosave } from '../composables/autosave.js'
import SaveStatus from './SaveStatus.vue'
import InputText from 'openvue/inputtext'
import Textarea  from 'openvue/textarea'
import Button    from 'openvue/button'
import LastChange from './LastChange.vue'
import Select    from 'openvue/select'
import { fetchRepositories } from '../api/repositories.js'
import MediaStrip from './MediaStrip.vue'
import PlacePicker from './PlacePicker.vue'
import { recordHref } from '../links.js'
import IdentifierList from './IdentifierList.vue'
import { identifiersFromApi, identifiersToApi, filledIdentifiers, adoptIdentifiers } from '../identifiers.js'

// GEDCOM-Medientypen (REPO.CALN.MEDI), siehe GedcomTags::MEDIA_TYPES
const MEDIA_TYPES = ['BOOK', 'MANUSCRIPT', 'FILM', 'FICHE', 'ELECTRONIC', 'PHOTO', 'NEWSPAPER', 'MAGAZINE',
                     'CARD', 'MAP', 'TOMBSTONE', 'AUDIO', 'VIDEO', 'OTHER']

const blank = () => ({
  title: '', abbreviation: '', author: '',
  publication: '', repository_id: null, parish_id: null, parish_name: '', call_number: '', media_type: null, source_text: '', notes: '',
  repository_notes: '',
  repositories: [],   // weitere Archive mit Signatur (REPO/CALN über das erste hinaus)
  data_events: [],    // erfasste Ereignisse (DATA.EVEN mit Zeitraum und Gebiet)
  data_agency: '', data_notes: '',
  identifiers: [],    // REFN, UID, EXID
  media: [],   // verknüpfte Medien (Scans, Fotos der Quelle)
})

let rowKey = 0
const blankRepository = () => ({ id: null, key: ++rowKey, repository_id: null, call_number: '', media_type: null, notes: '' })
const blankDataEvent  = () => ({ id: null, key: ++rowKey, events: '', date_period: '', place: '' })
const filled = (r, fields) => fields.some(f => typeof r[f] === 'string' ? r[f].trim() !== '' : r[f] != null)
const REPO_FIELDS = ['repository_id', 'call_number', 'media_type', 'notes']
const DATA_FIELDS = ['events', 'date_period', 'place']

export default defineComponent({
  components: { IdentifierList, InputText, Textarea, Button, Select, MediaStrip, LastChange, SaveStatus, SourcePicker, PlacePicker, BookmarkButton },
  props: { editSource: { type: Object, default: null } },
  emits: ['source-saved', 'open-repository', 'merged'],

  setup(props, { emit }) {
    const form   = ref(blank())
    const errors = reactive({})

    const isEditing = () => props.editSource !== null

    // Archive des Baums für die Auswahl
    const repositories = ref([])
    onMounted(async () => { try { repositories.value = await fetchRepositories() } catch { /* ohne Auswahl */ } })
    const repositoryOptions = computed(() => repositories.value.map(r => ({ value: r.id, label: r.name })))
    const mediaOptions      = computed(() => MEDIA_TYPES.map(v => ({ value: v, label: t('source.media.' + v) })))

    function clearErrors() { Object.keys(errors).forEach(k => delete errors[k]) }

    // auch beim (Wieder-)Aufbau, z. B. nach Tab-Wechsel; null = neue Quelle (leeres Formular)
    function load(source) {
      form.value = !source ? blank() : {
        title:        source.title        ?? '',
        abbreviation: source.abbreviation ?? '',
        author:       source.author       ?? '',
        publication:  source.publication  ?? '',
        repository_id: source.repository_id ?? null,
        parish_id:    source.parish_id    ?? null,
        parish_name:  source.parish_name  ?? '',
        call_number:  source.call_number  ?? '',
        media_type:   source.media_type   ?? null,
        source_text:  source.source_text  ?? '',
        notes:        source.notes        ?? '',
        repository_notes: source.repository_notes ?? '',
        repositories: (source.repositories ?? []).map(r => ({ ...blankRepository(), id: r.id, repository_id: r.repository_id ?? null,
                        call_number: r.call_number ?? '', media_type: r.media_type ?? null, notes: r.notes ?? '' })),
        data_events:  (source.data_events ?? []).map(e => ({ ...blankDataEvent(), id: e.id, events: e.events ?? '',
                        date_period: e.date_period ?? '', place: e.place ?? '' })),
        data_agency:  source.data_agency  ?? '',
        data_notes:   source.data_notes   ?? '',
        identifiers:  identifiersFromApi(source.identifiers),
        media:        (source.media ?? []).map(m => ({ id: m.id, title: m.title ?? '', mime_type: m.mime_type })),
      }
      clearErrors()
    }

    const { status, flush } = useRecordAutosave({
      form, load,
      record:  () => props.editSource,
      enabled: () => canEdit.value,
      payload: ({ parish_name, ...f }) => ({
        ...f, media: f.media.map(m => ({ ...m })),
        repositories: f.repositories.filter(r => filled(r, REPO_FIELDS)).map(({ key, ...r }) => r),
        data_events:  f.data_events.filter(e => filled(e, DATA_FIELDS)).map(({ key, ...e }) => e),
        identifiers:  identifiersToApi(f.identifiers),
      }),
      // neue Zeilen bekommen ihre IDs aus der Antwort (gleiche Reihenfolge wie gesendet)
      before: f => ({ repositories: f.repositories.filter(r => filled(r, REPO_FIELDS)),
                      data_events:  f.data_events.filter(e => filled(e, DATA_FIELDS)),
                      identifiers:  filledIdentifiers(f.identifiers) }),
      adopt(rows, data, rec) {
        if (!adoptIdentifiers(rows.identifiers, data.identifiers, rec.identifiers)) return false
        const lists = [[rows.repositories, data.repositories, rec.repositories], [rows.data_events, data.data_events, rec.data_events]]
        if (!lists.every(([form, , saved]) => form.length === (saved ?? []).length)) return false
        for (const [form, sent, saved] of lists) form.forEach((r, i) => { r.id = sent[i].id = saved[i].id })
        return true
      },
      validate(f, { current, isNew }) {
        const ok = !!f.title.trim()
        if (current) {
          clearErrors()
          if (!ok && !isNew) errors.title = t('source.fields.titleError')
        }
        return ok
      },
      save:  (id, data) => id ? updateSource(id, data) : createSource(data),
      saved: (source, shown) => emit('source-saved', source, shown),
    })

    // ── Ereignisse, die diese Quelle zitieren ─────────────────
    const events     = computed(() => props.editSource?.events ?? [])
    const eventTotal = computed(() => props.editSource?.event_total ?? 0)
    const eventLabel = e => {
      const key = e.kind === 'family' ? `family.eventTypes.${e.event_type}` : `person.eventTypes.${e.event_type}`
      const label = t(key)
      return label === key ? e.event_type : label.replace(/\s*\([A-Z]+\)$/, '')
    }
    const ownersLabel = e => e.persons.map(nameLabel).join(' ⚭ ') || '–'
    // Person bzw. Familie in einem neuen Fenster öffnen (die App stellt die Ansicht aus der Adresse her)
    const eventHref = e => `${location.pathname}#/${currentTreeId.value}/${e.kind === 'family' ? 'families' : 'persons'}/${e.owner_id}`
    const fmt = n => n.toLocaleString()

    // ── Zusammenführen: diese Quelle geht in einer anderen auf ─────
    const notify    = useNotify()
    const ask       = useAsk()
    const mergeId   = ref(null)
    const mergeName = ref('')
    watch(() => props.editSource?.id, () => { mergeId.value = null; mergeName.value = '' })
    async function merge() {
      if (!mergeId.value) return
      await flush()   // ausstehende Änderungen erst speichern, sie gehen sonst mit der Quelle verloren
      const name = sourceLabel(props.editSource)
      if (!(await ask(t('source.mergeConfirm', { name, target: mergeName.value, n: fmt(eventTotal.value) }),
                      { acceptLabel: t('source.merge'), danger: false }))) return
      try {
        const target = await mergeSource(props.editSource.id, mergeId.value)
        notify.success(t('source.merged', { name: sourceLabel(target) }))
        emit('merged', target)
      } catch (e) {
        notify.error(e?.error ?? t('action.saveError'))
      }
    }

    // Notiz zum Archiv und Inhaltsangaben erst auf Wunsch zeigen, wenn noch leer
    const showRepoNotes = ref(false)
    const showData      = ref(false)
    watch(() => props.editSource?.id, () => { showRepoNotes.value = false; showData.value = false })
    const hasData = computed(() => form.value.data_events.length > 0 || !!form.value.data_agency || !!form.value.data_notes)
    const addRepository = () => form.value.repositories.push(blankRepository())
    const addDataEvent  = () => { form.value.data_events.push(blankDataEvent()); showData.value = true }
    const removeRow = (list, i) => list.splice(i, 1)

    return { showRepoNotes, showData, hasData, addRepository, addDataEvent, removeRow,
             canEdit, t, form, errors, status, flush, isEditing, repositoryOptions, mediaOptions, emit,
             events, eventTotal, eventLabel, ownersLabel, eventHref, displayDate, fmt, mergeId, mergeName, merge, recordHref }
  },
})
</script>

<template>
<div class="card">
  <div class="card-title-row">
    <h2 class="card-title">{{ isEditing() ? (canEdit ? t('source.titleEdit') : form.title) : t('source.titleNew') }}</h2>
    <BookmarkButton type="source" :id="editSource?.id ?? null" />
    <SaveStatus v-if="canEdit" :status="status" :is-new="!isEditing()" :incomplete="t('autosave.incompleteSource')" @retry="flush" />
  </div>

  <form :class="{ 'read-only': !canEdit }" @submit.prevent="flush" novalidate>

    <fieldset>
      <legend>{{ t('source.sections.main') }}</legend>
      <div class="form-row">
        <div class="form-group span-2">
          <label for="src_title">{{ t('source.fields.title') }} *</label>
          <InputText id="src_title" v-model.trim="form.title" :invalid="!!errors.title"
            :placeholder="t('source.fields.titlePlaceholder')" fluid />
          <small v-if="errors.title" class="error-msg">{{ errors.title }}</small>
        </div>
        <div class="form-group">
          <label for="src_abbr">{{ t('source.fields.abbreviation') }}</label>
          <InputText id="src_abbr" v-model.trim="form.abbreviation" :placeholder="t('source.fields.abbreviationPlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label for="src_author">{{ t('source.fields.author') }}</label>
          <InputText id="src_author" v-model.trim="form.author" :placeholder="t('source.fields.authorPlaceholder')" fluid />
        </div>
      </div>
    </fieldset>

    <fieldset>
      <legend>{{ t('source.sections.publication') }}</legend>
      <div class="form-row">
        <div class="form-group span-2">
          <label for="src_publ">{{ t('source.fields.publication') }}</label>
          <Textarea id="src_publ" v-model="form.publication" rows="2" auto-resize
            :placeholder="t('source.fields.publicationPlaceholder')" fluid />
        </div>
        <div class="form-group span-2">
          <label for="src_repo">{{ t('source.fields.repository') }}</label>
          <div class="repo-select-row">
            <Select input-id="src_repo" v-model="form.repository_id" :options="repositoryOptions" option-label="label" option-value="value"
              :placeholder="t('source.fields.repositoryNone')" filter show-clear fluid />
            <Button v-if="form.repository_id" icon="pi pi-external-link" text rounded :aria-label="t('source.fields.openRepository')"
              v-tooltip.top="t('source.fields.openRepository')" @click="emit('open-repository', form.repository_id)" />
          </div>
        </div>
        <div class="form-group span-2">
          <label for="src_parish" :title="t('source.fields.parishHint')">{{ t('source.fields.parish') }}</label>
          <div class="repo-select-row">
            <PlacePicker v-model:place-id="form.parish_id" v-model:place-name="form.parish_name" input-id="src_parish"
              :allow-new="false" parish :placeholder="t('source.fields.parishPlaceholder')" />
            <a v-if="form.parish_id" :href="recordHref('place', form.parish_id)" target="_blank" rel="noopener" class="repo-link"
              :title="t('source.fields.openParish')"><i class="pi pi-external-link" /></a>
          </div>
        </div>
        <div class="form-group">
          <label for="src_caln">{{ t('source.fields.callNumber') }}</label>
          <InputText id="src_caln" v-model.trim="form.call_number" :placeholder="t('source.fields.callNumberPlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label for="src_medi">{{ t('source.fields.mediaType') }}</label>
          <Select input-id="src_medi" v-model="form.media_type" :options="mediaOptions" option-label="label" option-value="value"
            :placeholder="t('source.fields.mediaNone')" show-clear fluid />
        </div>
        <div v-if="form.repository_notes || showRepoNotes" class="form-group span-2">
          <label for="src_repo_notes">{{ t('source.fields.repositoryNotes') }}</label>
          <Textarea id="src_repo_notes" v-model="form.repository_notes" rows="2" auto-resize fluid />
        </div>
      </div>

      <div v-for="(r, i) in form.repositories" :key="r.key" class="source-extra-row">
        <div class="form-row">
          <div class="form-group span-2">
            <label :for="'src_xrepo' + r.key">{{ t('source.fields.extraRepository') }}</label>
            <Select :input-id="'src_xrepo' + r.key" v-model="r.repository_id" :options="repositoryOptions" option-label="label" option-value="value"
              :placeholder="t('source.fields.repositoryNone')" filter show-clear fluid />
          </div>
          <div class="form-group">
            <label :for="'src_xcaln' + r.key">{{ t('source.fields.callNumber') }}</label>
            <InputText :id="'src_xcaln' + r.key" v-model.trim="r.call_number" fluid />
          </div>
          <div class="form-group">
            <label :for="'src_xmedi' + r.key">{{ t('source.fields.mediaType') }}</label>
            <Select :input-id="'src_xmedi' + r.key" v-model="r.media_type" :options="mediaOptions" option-label="label" option-value="value"
              :placeholder="t('source.fields.mediaNone')" show-clear fluid />
          </div>
          <div class="form-group span-2">
            <label :for="'src_xnotes' + r.key">{{ t('source.fields.repositoryNotes') }}</label>
            <Textarea :id="'src_xnotes' + r.key" v-model="r.notes" rows="1" auto-resize fluid />
          </div>
        </div>
        <Button v-if="canEdit" type="button" icon="pi pi-trash" text rounded severity="danger" size="small" class="source-extra-remove"
          :aria-label="t('source.fields.removeRepository')" v-tooltip.top="t('source.fields.removeRepository')"
          @click="removeRow(form.repositories, i)" />
      </div>
      <div v-if="canEdit" class="source-extra-actions">
        <Button v-if="!form.repository_notes && !showRepoNotes" type="button" :label="t('source.fields.addRepositoryNotes')"
          icon="pi pi-comment" text size="small" @click="showRepoNotes = true" />
        <Button type="button" :label="t('source.fields.addRepository')" icon="pi pi-plus" text size="small" @click="addRepository" />
      </div>
    </fieldset>

    <fieldset v-if="hasData || showData">
      <legend>{{ t('source.sections.data') }}</legend>
      <p class="field-hint">{{ t('source.fields.dataHint') }}</p>
      <div v-for="(e, i) in form.data_events" :key="e.key" class="source-extra-row">
        <div class="form-row">
          <div class="form-group">
            <label :for="'src_devents' + e.key">{{ t('source.fields.dataEvents') }}</label>
            <InputText :id="'src_devents' + e.key" v-model.trim="e.events" :placeholder="t('source.fields.dataEventsPlaceholder')" fluid />
          </div>
          <div class="form-group">
            <label :for="'src_ddate' + e.key">{{ t('source.fields.dataPeriod') }}</label>
            <InputText :id="'src_ddate' + e.key" v-model.trim="e.date_period" :placeholder="t('source.fields.dataPeriodPlaceholder')" fluid />
          </div>
          <div class="form-group span-2">
            <label :for="'src_dplace' + e.key">{{ t('source.fields.dataPlace') }}</label>
            <InputText :id="'src_dplace' + e.key" v-model.trim="e.place" fluid />
          </div>
        </div>
        <Button v-if="canEdit" type="button" icon="pi pi-trash" text rounded severity="danger" size="small" class="source-extra-remove"
          :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="removeRow(form.data_events, i)" />
      </div>
      <div v-if="canEdit" class="source-extra-actions">
        <Button type="button" :label="t('source.fields.addDataEvent')" icon="pi pi-plus" text size="small" @click="addDataEvent" />
      </div>
      <div class="form-row">
        <div class="form-group span-2">
          <label for="src_agency">{{ t('source.fields.dataAgency') }}</label>
          <InputText id="src_agency" v-model.trim="form.data_agency" :placeholder="t('source.fields.dataAgencyPlaceholder')" fluid />
        </div>
        <div class="form-group span-2">
          <label for="src_dnotes">{{ t('source.fields.dataNotes') }}</label>
          <Textarea id="src_dnotes" v-model="form.data_notes" rows="2" auto-resize fluid />
        </div>
      </div>
    </fieldset>
    <div v-else-if="canEdit" class="source-extra-actions">
      <Button type="button" :label="t('source.fields.addData')" icon="pi pi-list" text size="small" @click="addDataEvent" />
    </div>

    <fieldset>
      <legend>{{ t('source.sections.transcription') }}</legend>
      <div class="form-group">
        <label for="src_text">{{ t('source.fields.sourceText') }}</label>
        <Textarea id="src_text" v-model="form.source_text" rows="5" auto-resize
          :placeholder="t('source.fields.sourceTextPlaceholder')" fluid />
      </div>
    </fieldset>

    <fieldset>
      <legend>{{ t('media.title') }}</legend>
      <MediaStrip v-model="form.media" size="md" />
      <p v-if="!form.media.length" class="field-hint">{{ t('media.sourceHint') }}</p>
    </fieldset>

    <fieldset>
      <legend>{{ t('identifiers.title') }}</legend>
      <IdentifierList :rows="form.identifiers" id-prefix="src_idn" />
      <p v-if="!form.identifiers.length" class="field-hint">{{ t('identifiers.hint') }}</p>
    </fieldset>

    <fieldset>
      <legend>{{ t('source.sections.notes') }}</legend>
      <div v-if="canEdit" class="form-group">
        <label for="src_notes">{{ t('source.fields.notes') }}</label>
        <Textarea id="src_notes" v-model="form.notes" rows="3" auto-resize
          :placeholder="t('source.fields.notesPlaceholder')" fluid />
      </div>
    </fieldset>

  </form>

  <fieldset v-if="isEditing()" class="place-section">
    <legend>{{ t('source.events', { n: fmt(eventTotal) }) }}</legend>
    <p v-if="!events.length" class="field-hint">{{ t('source.noEvents') }}</p>
    <ul v-else class="repo-sources">
      <li v-for="e in events" :key="e.kind + e.id">
        <a :href="eventHref(e)" target="_blank" rel="noopener" class="repo-source place-ev-link">
          <i :class="['pi', e.kind === 'family' ? 'pi-users' : 'pi-user']" />
          <span class="place-ev-type">{{ eventLabel(e) }}</span>
          <span class="repo-source-title">{{ ownersLabel(e) }}<span v-if="e.event_place" class="place-ev-sub"> · {{ e.event_place }}</span><span v-if="e.page" class="place-ev-sub"> · {{ e.page }}</span></span>
          <span class="repo-source-caln">{{ displayDate(e.event_date) }}</span>
          <i class="pi pi-external-link place-ev-ext" aria-hidden="true" />
        </a>
      </li>
    </ul>
    <p v-if="eventTotal > events.length" class="field-hint">
      {{ t('source.moreEvents', { n: fmt(events.length), total: fmt(eventTotal) }) }}
    </p>
  </fieldset>

  <fieldset v-if="canEdit && isEditing()" class="place-section">
    <legend>{{ t('source.mergeTitle') }}</legend>
    <div class="place-add-row">
      <SourcePicker v-model:source-id="mergeId" v-model:label="mergeName" size="small"
        :exclude-ids="[editSource.id]" :placeholder="t('source.mergePlaceholder')" />
      <Button type="button" :label="t('source.merge')" icon="pi pi-arrow-right-arrow-left" size="small" outlined
        :disabled="!mergeId" @click="merge" />
    </div>
    <small class="field-hint">{{ t('source.mergeHint') }}</small>
  </fieldset>
  <LastChange type="source" :id="editSource?.id" :label="editSource?.title" :stamp="editSource" />
</div>
</template>
