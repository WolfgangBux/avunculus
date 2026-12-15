<script setup>
import RecordLink from './RecordLink.vue'
import BookmarkButton from './BookmarkButton.vue'
import { ref, computed } from 'vue'
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import Button from 'openvue/button'
import LastChange from './LastChange.vue'
import SaveStatus from './SaveStatus.vue'
import MediaThumb from './MediaThumb.vue'
import MediaRegions from './MediaRegions.vue'
import { updateMedia, deleteMedia, mediaFileUrl, uploadMedia } from '../api/media.js'
import { onMediaLinkClick } from '../composables/lightbox.js'
import { toGedcomDate, isValidGedcomDate } from '../gedcom.js'
import { displayDate } from '../format.js'
import { useNotify, useAsk } from '../composables/feedback.js'
import { useRecordAutosave } from '../composables/autosave.js'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import Select from 'openvue/select'
import CitationFields from './CitationFields.vue'
import IdentifierList from './IdentifierList.vue'
import { identifiersFromApi, identifiersToApi, filledIdentifiers, adoptIdentifiers } from '../identifiers.js'
import { citationFromApi, isFilledCitation, citationDetails } from '../personModel.js'

// GEDCOM-Medientypen (FILE.FORM.TYPE bzw. MEDI), siehe GedcomTags::MEDIA_TYPES
const MEDIA_TYPES = ['PHOTO', 'BOOK', 'MANUSCRIPT', 'FILM', 'FICHE', 'ELECTRONIC', 'NEWSPAPER', 'MAGAZINE',
                     'CARD', 'MAP', 'TOMBSTONE', 'AUDIO', 'VIDEO', 'OTHER']
const mediaTypeOptions = computed(() => MEDIA_TYPES.map(v => ({ value: v, label: t('source.media.' + v) })))
const blankCitation = () => ({ id: null, source_id: null, source_label: '', page: '', url: '', transcription: '', quality: null, ...citationDetails(), media: [] })

/** Ein Medium: Vorschau, Titel/Datum/Beschreibung, Dateiangaben und wo es verwendet wird */
const props = defineProps({ media: { type: Object, required: true } })
const emit  = defineEmits(['saved', 'deleted', 'open-person', 'open-family', 'open-source'])
const notify = useNotify()
const ask    = useAsk()

const form  = ref({ title: '', media_date: '', notes: '', media_type: null, citations: [], identifiers: [], files: [] })
// Quellenangaben am Medium haben keine eigenen Originale
const citationToApi = ({ source_label, media, ...c }) => ({ ...c, source_id: c.source_id || null })
const error = ref('')

// Datum in GEDCOM-Form („12.3.1890“ → „12 MAR 1890“) – zum Speichern schon beim Tippen, im Feld beim Verlassen
const gedcomDate = f => toGedcomDate(f.media_date)
const { status, flush, discard } = useRecordAutosave({
  form,
  record:  () => props.media,
  enabled: () => canEdit.value,
  load(m) {
    form.value  = { title: m.title ?? '', media_date: m.media_date ?? '', notes: m.notes ?? '', media_type: m.media_type ?? null,
                    citations: (m.citations ?? []).map(c => ({ ...citationFromApi(c), media: [] })),
                    identifiers: identifiersFromApi(m.identifiers),
                    files: (m.files ?? []).map(f => ({ id: f.id, title: f.title ?? '', media_type: f.media_type ?? null })) }
    error.value = ''
  },
  payload: f => ({ ...f, media_date: gedcomDate(f), citations: f.citations.filter(isFilledCitation).map(citationToApi),
                   identifiers: identifiersToApi(f.identifiers),
                   files: f.files.map(x => ({ id: x.id, title: x.title.trim() || null, media_type: x.media_type })) }),
  // neue Quellenangaben und Kennungen bekommen ihre IDs aus der Antwort
  before: f => ({ citations: f.citations.filter(isFilledCitation), identifiers: filledIdentifiers(f.identifiers) }),
  adopt(rows, data, m) {
    const saved = m.citations ?? []
    if (rows.citations.length !== saved.length) return false
    rows.citations.forEach((c, i) => { c.id = data.citations[i].id = saved[i].id })
    return adoptIdentifiers(rows.identifiers, data.identifiers, m.identifiers)
  },
  validate(f, { current }) {
    const d  = gedcomDate(f)
    const ok = !d || isValidGedcomDate(d)
    if (current) error.value = ok ? '' : t('person.eventFields.dateError')
    return ok
  },
  save:  (id, data) => updateMedia(id, data),
  saved: (m, shown) => emit('saved', shown ? m : null),
  onError(e, current) {
    if (current && e?.errors?.media_date) error.value = t('person.eventFields.dateError')
    return false
  },
})

const mime    = computed(() => props.media.mime_type ?? '')
const kind    = computed(() => props.media.url ? 'url' : props.media.missing ? 'missing'
  : mime.value.startsWith('image/') && !/tiff|heic/.test(mime.value) ? 'image'
  : mime.value === 'application/pdf' ? 'pdf'
  : mime.value.startsWith('video/') ? 'video'
  : mime.value.startsWith('audio/') ? 'audio' : 'other')
const fileUrl = computed(() => mediaFileUrl(props.media.id))
// Großansicht: Bearbeiter können dort alle verknüpften Personen markieren (wie beim Klick aufs Bild)
const lightboxOpts = () => kind.value === 'image' && canEdit.value
  ? { marks: { persons: 'all', onSaved: m => emit('saved', m) } } : {}

// Datei hochladen für dieses Medium: fehlende Hauptdatei ({}), weitere Datei ({ add: true }) oder fehlende weitere
// Datei ({ fileId }). Erst Ausstehendes speichern – das Formular übernimmt danach den Stand vom Server.
const fileInput  = ref(null)
const extraInput = ref(null)
const attaching  = ref(0)      // Fortschritt 0–1; 0 = nicht aktiv
const attachTo   = ref({})     // Ziel des nächsten Uploads
function pickFile(target, input) { attachTo.value = target; input.click() }
async function attachFile(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (!file) return
  attaching.value = 0.01
  try {
    await flush()
    const m = await uploadMedia(file, p => { attaching.value = Math.max(0.01, p) }, undefined, { mediaId: props.media.id, ...attachTo.value })
    notify.success(t(attachTo.value.add ? 'media.files.added' : 'media.fileAttached'))
    emit('saved', m)
  } catch (err) {
    notify.error(err?.error || err?.message || t('media.fileAttachFailed'))
  } finally {
    attaching.value = 0
  }
}

// weitere Dateien (GEDCOM: weitere FILE im OBJE) – Anzeige aus dem Datensatz, Titel und Art im Formular
const extraFiles = computed(() => form.value.files.map(x => {
  const f = (props.media.files ?? []).find(y => y.id === x.id) ?? {}
  return { form: x, file: f, thumb: { ...f, id: props.media.id, file_id: f.id },
           info: f.missing || f.url ? (f.url || f.file_ref || '') : [f.original_name, formatSize(f.file_size ?? 0),
                 f.width && f.height ? `${f.width} × ${f.height} px` : null].filter(Boolean).join(' · ') }
}))
async function removeFile(i) {
  const f = extraFiles.value[i]
  if (!(await ask(t('media.files.removeConfirm', { title: f.form.title || f.file.original_name || f.file.file_ref || '' })))) return
  form.value.files.splice(i, 1)
}

function formatSize(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}
const fileInfo = computed(() => kind.value === 'missing' || kind.value === 'url' ? props.media.original_name : [
  props.media.original_name,
  formatSize(props.media.file_size ?? 0),
  props.media.width && props.media.height ? `${props.media.width} × ${props.media.height} px` : null,
].filter(Boolean).join(' · '))

function convertDate() { form.value.media_date = toGedcomDate(form.value.media_date) }

async function remove() {
  const n   = props.media.links?.length ?? 0
  const msg = n ? t('media.deleteConfirmLinked', { title: props.media.title || props.media.original_name, n })
                : t('media.deleteConfirm', { title: props.media.title || props.media.original_name })
  if (!(await ask(msg))) return
  discard()
  await deleteMedia(props.media.id)
  notify.success(t('media.deleted'))
  emit('deleted', props.media)
}

// „Verwendet bei“: Person/Ereignis → Person öffnen, Familie(nereignis) → Familie, Quelle → Quelle
const links = computed(() => (props.media.links ?? []).map(l => ({
  ...l,
  icon: { person: 'pi-user', event: 'pi-calendar', family: 'pi-users', family_event: 'pi-heart', source: 'pi-book' }[l.kind],
  detail: [l.kind === 'event' ? t('person.eventTypes.' + l.event_type)
         : l.kind === 'family_event' ? t('family.eventTypes.' + l.event_type)
         : l.kind === 'person' && l.is_primary ? t('media.primary') : '',
           l.citation ? t('media.viaCitation') : ''].filter(Boolean).join(' · '),
})))
const linkType = l => l.kind === 'person' || l.kind === 'event' ? 'person' : l.kind === 'source' ? 'source' : 'family'
function openLink(l) {
  if (l.kind === 'person' || l.kind === 'event') emit('open-person', l.target_id)
  else if (l.kind === 'source') emit('open-source', l.target_id)
  else emit('open-family', l.target_id)
}
</script>

<template>
  <div class="card media-form">
    <div class="media-preview">
      <!-- Bild mit markierten Personen (Ausschnitt fürs Vorschaubild); Klick aufs Bild oder „Öffnen“ → Großansicht -->
      <MediaRegions v-if="kind === 'image'" :media="media" @saved="m => emit('saved', m)" />
      <iframe v-else-if="kind === 'pdf'" :src="fileUrl" :title="form.title || media.original_name" />
      <video v-else-if="kind === 'video'" :src="fileUrl" controls preload="metadata" />
      <audio v-else-if="kind === 'audio'" :src="fileUrl" controls preload="metadata" />
      <div v-else-if="kind === 'missing'" class="media-preview-missing">
        <MediaThumb :media="media" size="lg" />
        <p><strong>{{ t('media.missingFile') }}</strong></p>
        <p v-if="media.file_ref" class="muted media-file-ref">{{ media.file_ref }}</p>
        <p class="field-hint">{{ t('media.missingFileHint') }}</p>
        <Button v-if="canEdit" :label="attaching ? t('media.attaching', { n: Math.round(attaching * 100) }) : t('media.attachFile')" icon="pi pi-upload"
          :loading="!!attaching" size="small" @click="pickFile({}, fileInput)" />
      </div>
      <div v-else-if="kind === 'url'" class="media-preview-missing">
        <MediaThumb :media="media" size="lg" />
        <a :href="media.url" target="_blank" rel="noopener noreferrer" class="media-file-ref">{{ media.url }}</a>
      </div>
      <div v-else class="media-preview-icon"><MediaThumb :media="media" size="lg" /></div>
    </div>

    <div class="media-file-line">
      <span class="muted">{{ fileInfo }}</span>
      <span class="media-file-actions">
        <BookmarkButton type="media" :id="media.id" />
        <template v-if="kind !== 'missing' && kind !== 'url'">
        <Button as="a" :href="fileUrl" target="_blank" rel="noopener" icon="pi pi-external-link" :label="t('media.open')" text size="small"
          @click="onMediaLinkClick($event, media, lightboxOpts())" />
        <Button as="a" :href="mediaFileUrl(media.id, { download: true })" icon="pi pi-download" :label="t('media.download')" text size="small" />
        </template>
      </span>
    </div>

    <input v-if="canEdit" ref="fileInput" type="file" hidden @change="attachFile" />
    <input v-if="canEdit" ref="extraInput" type="file" hidden @change="attachFile" />

    <form :class="{ 'read-only': !canEdit }" novalidate @submit.prevent="flush">
      <fieldset>
        <legend>{{ t('media.sections.description') }}</legend>
        <div class="form-group">
          <label for="media-title">{{ t('media.fields.title') }}</label>
          <InputText id="media-title" v-model="form.title" :placeholder="media.original_name" fluid />
        </div>
        <div class="form-group">
          <label for="media-date">{{ t('media.fields.date') }}</label>
          <InputText id="media-date" v-model="form.media_date" class="gedcom-date" :invalid="!!error"
            :placeholder="t('person.eventFields.datePlaceholder')" autocomplete="off" spellcheck="false"
            @blur="convertDate" />
          <small v-if="error" class="error-msg">{{ error }}</small>
          <small v-else-if="form.media_date" class="field-hint">{{ displayDate(form.media_date) }}</small>
        </div>
        <div class="form-group">
          <label for="media-notes">{{ t('media.fields.notes') }}</label>
          <Textarea id="media-notes" v-model="form.notes" rows="3" auto-resize :placeholder="t('media.fields.notesPlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label for="media-type">{{ t('media.fields.mediaType') }}</label>
          <Select input-id="media-type" v-model="form.media_type" :options="mediaTypeOptions" option-label="label" option-value="value"
            :placeholder="t('source.fields.mediaNone')" show-clear fluid />
        </div>
      </fieldset>

      <fieldset v-if="form.files.length || canEdit">
        <legend>{{ t('media.files.title') }}</legend>
        <p v-if="!form.files.length" class="field-hint">{{ t('media.files.hint') }}</p>
        <div v-for="(x, i) in extraFiles" :key="x.form.id" class="media-extra-file">
          <a v-if="!x.file.missing" :href="x.file.url || mediaFileUrl(media.id, { file: x.file.id })" target="_blank" rel="noopener"
            :title="t('media.open')"><MediaThumb :media="x.thumb" size="sm" /></a>
          <MediaThumb v-else :media="x.thumb" size="sm" />
          <div class="media-extra-fields">
            <InputText v-model="x.form.title" :placeholder="x.file.original_name || t('media.fields.title')" :aria-label="t('media.fields.title')" size="small" fluid />
            <Select v-model="x.form.media_type" :options="mediaTypeOptions" option-label="label" option-value="value"
              :placeholder="t('source.fields.mediaNone')" :aria-label="t('media.fields.mediaType')" show-clear size="small" fluid />
            <small class="muted media-file-ref">
              <template v-if="x.file.missing">{{ t('media.missingFile') }} · </template>{{ x.info }}
            </small>
          </div>
          <span v-if="canEdit" class="media-extra-actions">
            <button v-if="x.file.missing" type="button" class="icon-btn" :title="t('media.attachFile')" :aria-label="t('media.attachFile')"
              :disabled="!!attaching" @click="pickFile({ fileId: x.file.id }, extraInput)"><i class="pi pi-upload" /></button>
            <a v-else-if="!x.file.url" class="icon-btn" :href="mediaFileUrl(media.id, { file: x.file.id, download: true })"
              :title="t('media.download')" :aria-label="t('media.download')"><i class="pi pi-download" /></a>
            <button type="button" class="icon-btn danger" :title="t('action.remove')" :aria-label="t('action.remove')"
              @click="removeFile(i)"><i class="pi pi-times" /></button>
          </span>
        </div>
        <Button v-if="canEdit" type="button" :label="attaching && attachTo.add ? t('media.attaching', { n: Math.round(attaching * 100) }) : t('media.files.add')"
          icon="pi pi-plus" text size="small" :loading="!!attaching && !!attachTo.add" @click="pickFile({ add: true }, extraInput)" />
      </fieldset>

      <fieldset>
        <legend>{{ t('media.sections.citations') }}</legend>
        <div v-for="(cit, ci) in form.citations" :key="cit.id ?? 'n' + ci" class="sub-card">
          <CitationFields :citation="cit" :id-prefix="`mc${ci}_`" no-media @remove="form.citations.splice(ci, 1)" />
        </div>
        <p v-if="!form.citations.length" class="field-hint">{{ t('media.citationsHint') }}</p>
        <Button v-if="canEdit" type="button" :label="t('person.citations.add')" icon="pi pi-book" text size="small"
          @click="form.citations.push(blankCitation())" />
      </fieldset>

      <fieldset>
        <legend>{{ t('identifiers.title') }}</legend>
        <IdentifierList :rows="form.identifiers" id-prefix="media_idn" />
        <p v-if="!form.identifiers.length" class="field-hint">{{ t('identifiers.hint') }}</p>
      </fieldset>

      <fieldset>
        <legend>{{ t('media.sections.links') }}</legend>
        <p v-if="!links.length" class="field-hint">{{ t('media.noLinks') }}</p>
        <ul v-else class="media-links">
          <li v-for="(l, i) in links" :key="i" role="button" tabindex="0" @click="openLink(l)" @keydown.enter="openLink(l)">
            <RecordLink :type="linkType(l)" :id="l.target_id" wrap>
            <i :class="['pi', l.icon]" />
            <span class="media-link-label">{{ l.label }}</span>
            <span v-if="l.detail" class="muted">{{ l.detail }}<template v-if="canEdit && (l.event_date)"> · {{ displayDate(l.event_date) }}</template></span>
            <i class="pi pi-angle-right media-link-go" />
            </RecordLink>
          </li>
        </ul>
      </fieldset>

      <div class="form-actions">
        <Button :label="t('action.delete')" icon="pi pi-trash" severity="danger" text @click="remove" />
        <span class="spacer" />
        <SaveStatus v-if="canEdit" :status="status" @retry="flush" />
      </div>
    </form>
    <LastChange type="media" :id="media.id" :label="media.title || media.original_name" :stamp="media" />
  </div>
</template>
