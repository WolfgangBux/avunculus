<script setup>
import RecordLink from './RecordLink.vue'
import BookmarkButton from './BookmarkButton.vue'
import { ref, computed, watch } from 'vue'
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import Select from 'openvue/select'
import Button from 'openvue/button'
import LastChange from './LastChange.vue'
import SaveStatus from './SaveStatus.vue'
import PlacePicker from './PlacePicker.vue'
import PlaceAreaMap from './PlaceAreaMap.vue'
import CitationFields from './CitationFields.vue'
import WikidataSearchDialog from './WikidataSearchDialog.vue'
import { fetchPlaceEvents, updatePlace, createPlace, mergePlace, deletePlace, fetchWikidataPlace, isParishType, placesByWikidata,
         applyWikidataMatches } from '../api/places.js'
import { searchSources, sourceLabel } from '../api/sources.js'
import { useNotify, useAsk } from '../composables/feedback.js'
import { useRecordAutosave } from '../composables/autosave.js'
import { displayDate, nameLabel } from '../format.js'
import { t } from '../i18n/index.js'
import { focusLast } from '../focusFirst.js'
import { canEdit } from '../auth.js'
import { recordHref } from '../links.js'

/** Ort bearbeiten: Name, Oberort, Typ, Koordinaten, GOV, Wikidata, andere Namen; Unterorte, Zusammenführen, Löschen */
const props = defineProps({ place: { type: Object, required: true } })
const emit  = defineEmits(['saved', 'select', 'created', 'merged', 'deleted', 'next-missing', 'open-person', 'open-family', 'advanced-search'])

const notify = useNotify()
const ask    = useAsk()

const FIELDS = ['name', 'place_type', 'latitude', 'longitude', 'gov_id', 'wikidata_id', 'notes']
const TYPES  = ['Staat', 'Land', 'Bundesland', 'Provinz', 'Regierungsbezirk', 'Bezirk', 'Landkreis', 'Amt',
                'Gemeinde', 'Stadt', 'Markt', 'Ort', 'Dorf', 'Weiler', 'Einöde', 'Ortsteil',
                'Erzbistum', 'Bistum', 'Diözese', 'Dekanat', 'Landeskirche', 'Kirchenkreis',
                'Pfarrei', 'katholische Pfarrei', 'evangelische Pfarrei', 'Kirchengemeinde', 'Expositur',
                'Kultusgemeinde', 'Kirche', 'Synagoge', 'Friedhof']

// Formular: FIELDS, names (andere Namen), parent_id und parent_name (Oberort, Name nur zur Anzeige)
const form     = ref({ ...Object.fromEntries(FIELDS.map(k => [k, ''])), names: [], parishes: [], parent_id: null, parent_name: '' })
const errors   = ref({})
const fetching = ref(false)

function fill(p) {
  const f = Object.fromEntries(FIELDS.map(k => [k, p[k] ?? '']))
  // „48.728300“ → „48.7283“
  for (const k of ['latitude', 'longitude']) if (f[k] !== '') f[k] = String(Number(f[k]))
  f.names = (p.names ?? []).map(n => ({ id: n.id ?? null, name: n.name, language: n.language ?? '', date_period: n.date_period ?? '',
    citations: (n.citations ?? []).map(c => ({ id: c.id ?? null, source_id: c.source_id, source_label: c.source_abbreviation || c.source_title || '',
      page: c.page ?? '', url: c.url ?? '', transcription: c.transcription ?? '', quality: c.quality ?? null, media: [] })) }))
  f.parishes = (p.parishes ?? []).map(r => ({ parish_id: r.parish_id, parish_name: r.parish_name ?? '',
    year_from: r.year_from ?? '', year_to: r.year_to ?? '' }))
  const parent  = p.path?.length > 1 ? p.path[p.path.length - 2] : null
  f.parent_id   = parent?.id ?? null
  f.parent_name = p.full_name?.includes(', ') ? p.full_name.slice(p.full_name.indexOf(', ') + 2) : ''
  form.value = f
  errors.value = {}
  if (wdUnitsFor !== p.id) wdUnits.value = []
  newChild.value = ''
  mergeId.value = null
  mergeName.value = ''
}

const typeOptions = computed(() => [...new Set([...(form.value.place_type ? [form.value.place_type] : []), ...TYPES])])

// ── Koordinaten ───────────────────────────────────────────
const num = v => Number(String(v).trim().replace(',', '.'))
const coordOk   = (v, limit) => String(v).trim() !== '' && Number.isFinite(num(v)) && Math.abs(num(v)) <= limit

/** „48.7283, 13.6011“ (z. B. aus einer Karte kopiert) auf beide Felder verteilen */
function onCoordPaste(e) {
  const text = e.clipboardData?.getData('text') ?? ''
  const m = text.match(/(-?\d+(?:\.\d+)?)\s*[,; ]\s*(-?\d+(?:\.\d+)?)/)
  if (!m) return
  e.preventDefault()
  form.value.latitude  = m[1]
  form.value.longitude = m[2]
}

// Klick bzw. Verschieben auf der Karte (PlaceAreaMap)
function setCoords(lat, lon) {
  form.value.latitude  = String(lat)
  form.value.longitude = String(lon)
}

// ── Verknüpfungen ─────────────────────────────────────────
// Kennung oder eingefügter Link → Kennung (der Server prüft genauso)
function govOf(raw) {
  const v = raw.trim()
  const m = v.match(/gov\.genealogy\.net\/.*?(?:item\/show\/|id=)([A-Za-z0-9_-]+)/i)
  return m ? m[1] : (/^[A-Za-z0-9_-]{2,60}$/.test(v) ? v : '')
}
const wikidataOf = raw => raw.trim().match(/(?:^|[/=:])(Q\d{1,12})\b/i)?.[1]?.toUpperCase() ?? ''
const govId      = computed(() => govOf(form.value.gov_id))
const wikidataId = computed(() => wikidataOf(form.value.wikidata_id))

const govUrl      = computed(() => govId.value ? `https://gov.genealogy.net/item/show/${govId.value}` : '')
const wikidataUrl = computed(() => wikidataId.value ? `https://www.wikidata.org/wiki/${wikidataId.value}` : '')
const showWdSearch = ref(false)
const wdContext    = computed(() => (props.place.path ?? []).slice(0, -1).map(p => p.name).reverse())

function normalizeLinks() {
  if (govId.value) form.value.gov_id = govId.value
  if (wikidataId.value) form.value.wikidata_id = wikidataId.value
}

/**
 * Angaben eines Wikidata-Objekts ins Formular übernehmen (wird dann automatisch gespeichert):
 * Kennung, Koordinaten und GOV-Kennung werden ersetzt, die Art nur ergänzt, Bezeichnungen in
 * anderen Sprachen kommen als andere Namen hinzu, soweit sie vom Namen abweichen und neu sind.
 * Diese und schon vorhandene Namen, die Wikidata ebenso führt, bekommen Wikidata als Quellenangabe (Link, Sprachen;
 * Sekundärquelle) – mit der Quelle „Wikidata“ des Stammbaums, falls es sie gibt.
 */
// Quelle „Wikidata“ im Stammbaum (genau dieser Titel bzw. diese Abkürzung), sonst null
async function wikidataSource() {
  try {
    const res = await searchSources('Wikidata', { limit: 10 })
    return (res.items ?? []).find(s => [s.title, s.abbreviation].some(x => (x ?? '').trim().toLowerCase() === 'wikidata')) ?? null
  } catch { return null }
}

async function applyWikidata(qid) {
  if (!qid) return
  fetching.value = true
  try {
    const wd = await fetchWikidataPlace(qid)
    const taken = [t('place.fields.wikidata')]
    const f = form.value
    f.wikidata_id = wd.id
    if (wd.latitude != null) {
      f.latitude  = String(+wd.latitude.toFixed(6))
      f.longitude = String(+wd.longitude.toFixed(6))
      taken.push(t('place.fields.coordinates'))
    }
    if (wd.gov_id && wd.gov_id !== govId.value) { f.gov_id = wd.gov_id; taken.push('GOV') }
    if (wd.type && !f.place_type) {
      f.place_type = shortType(wd.type)
      taken.push(t('place.fields.type'))
    }
    const labels = new Map()   // Name (klein) → { name, langs }
    for (const l of wd.labels) {
      const key = l.name.trim().toLowerCase()
      if (!labels.has(key)) labels.set(key, { name: l.name.trim(), langs: [] })
      labels.get(key).langs.push(l.language)
    }
    const url    = `https://www.wikidata.org/wiki/${wd.id}`
    const source = await wikidataSource()
    const cite   = langs => ({ id: null, source_id: source?.id ?? null, source_label: source ? sourceLabel(source) : '',
      page: t('place.wikidata.citationPage', { langs: langs.join(', ') }), url, transcription: '', quality: 2, media: [] })
    const mainKey = f.name.trim().toLowerCase()
    let added = 0, cited = 0
    for (const [key, l] of labels) {
      if (key === mainKey) continue
      const have = f.names.find(n => n.name.trim().toLowerCase() === key)
      if (!have) {
        f.names.push({ id: null, name: l.name, language: l.langs.join(', ').slice(0, 40), date_period: '', citations: [cite(l.langs)] })
        added++
      } else if (!(have.citations ?? []).some(c => c.url === url)) {
        (have.citations ??= []).push(cite(l.langs))
        cited++
      }
    }
    if (added) taken.push(t('place.wikidata.namesTaken', { n: added }))
    if (cited) taken.push(t('place.wikidata.namesCited', { n: cited }))
    const units = await takeUnits(wd)
    if (units) taken.push(t('place.wikidata.unitsTaken', { n: units }))
    notify.success(t('place.wikidata.taken', { what: taken.join(', '), label: wd.label }))
  } catch {
    notify.error(t('place.wikidata.error'))
  } finally {
    fetching.value = false
  }
}

// Wikidata-Art kürzen: „Stadt in Deutschland“ → „Stadt“, „Ortsteil von …“ → „Ortsteil“
const shortType = type => type.replace(/\s+(in|im|von|der|des)\s.*$/i, '').slice(0, 60)

/**
 * Religiöse Verwaltungseinheiten aus Wikidata (P5607, sonst P708 „Diözese“): Gibt es die Einheit schon als Ort
 * (gleiche Wikidata-Kennung), kommt sie als weitere Zeile hinzu; sonst wird sie zum Anlegen angeboten (wdUnits).
 * Die Diözese allein nur, wenn der Ort selbst eine Einheit ist oder noch keine Zuordnung hat – ein Dorf mit
 * Pfarrei bekommt nicht zusätzlich das Bistum. Ergebnis: Zahl der hinzugefügten Zeilen.
 */
const wdUnits     = ref([])     // [{ qid, label, year_from, year_to }] – in Wikidata genannt, als Ort noch nicht vorhanden
const creatingQid = ref(null)
let   wdUnitsFor  = null        // Ort, zu dem wdUnits gehören
async function takeUnits(wd) {
  wdUnits.value = []
  wdUnitsFor    = props.place.id
  const f = form.value
  let units = wd.units.filter(u => u.qid !== wd.id)
  if (units.some(u => !u.diocese)) units = units.filter(u => !u.diocese)
  else if (!isParish.value && f.parishes.some(r => r.parish_id)) units = []
  if (!units.length) return 0
  let known
  try { known = await placesByWikidata(units.map(u => u.qid)) } catch { return 0 }
  const byQid = new Map(known.map(k => [k.wikidata_id, k]))
  const skip  = new Set([props.place.id, ...props.place.parish_members.map(m => m.place_id),
                         ...(props.place.parishes_inherited?.parishes ?? []).map(r => r.parish_id)])
  let n = 0
  for (const u of units) {
    const k = byQid.get(u.qid)
    if (!k) { wdUnits.value.push(u); continue }
    if (skip.has(k.id) || f.parishes.some(r => r.parish_id === k.id)) continue
    f.parishes.push({ parish_id: k.id, parish_name: k.full_name, year_from: u.year_from ?? '', year_to: u.year_to ?? '' })
    n++
  }
  return n
}

// In Wikidata genannte Einheit als Ort anlegen (unter ihrem politischen Oberort, wenn es den mit Wikidata-Kennung
// gibt; mit Art, Koordinaten, GOV-Kennung) und zuordnen
async function createUnit(u) {
  creatingQid.value = u.qid
  try {
    const w = await fetchWikidataPlace(u.qid)
    let parentId = null
    if (w.parent) { try { parentId = (await placesByWikidata([w.parent]))[0]?.id ?? null } catch { /* oberste Ebene */ } }
    const created = await createPlace({ name: w.label, parent_id: parentId })
    await applyWikidataMatches([{ id: created.id, wikidata_id: w.id, latitude: w.latitude, longitude: w.longitude,
                                  gov_id: w.gov_id, place_type: w.type ? shortType(w.type) : null }])
    form.value.parishes.push({ parish_id: created.id, parish_name: created.full_name, year_from: u.year_from ?? '', year_to: u.year_to ?? '' })
    wdUnits.value = wdUnits.value.filter(x => x.qid !== u.qid)
    notify.success(t('place.parish.wdCreated', { name: created.full_name }))
  } catch (e) {
    notify.error(e?.error ?? t('place.wikidata.error'))
  } finally {
    creatingQid.value = null
  }
}

// ── Alternative Namen ─────────────────────────────────────
const namesEl = ref(null)
function addName() {
  form.value.names.push({ id: null, name: '', language: '', date_period: '', citations: [] })
  focusLast(namesEl, ':scope > .place-name-row')
}
const removeName = i => form.value.names.splice(i, 1)
// Quellenangaben zu einer Schreibweise: aufgeklappt je Name (Index), neue Angabe
const citOpen    = ref({})
const blankCit   = () => ({ id: null, source_id: null, source_label: '', page: '', url: '', transcription: '', quality: null, media: [] })
function addNameCitation(n, i) {
  n.citations.push(blankCit())
  citOpen.value = { ...citOpen.value, [i]: true }
  focusLast(() => namesEl.value?.querySelectorAll(':scope > .place-name-row')[i], '.sub-card')
}
const filledCit  = c => !!(c.source_id || c.page?.trim() || c.transcription?.trim() || c.url?.trim())

// ── Pfarrei ───────────────────────────────────────────────
// Zeilen ohne gewählte Pfarrei speichert der Server nicht; leere Jahre = unbegrenzt
const addParish    = () => form.value.parishes.push({ parish_id: null, parish_name: '', year_from: '', year_to: '' })
const removeParish = i => form.value.parishes.splice(i, 1)
const yearsLabel   = r => (r.year_from || r.year_to) ? t('place.parish.years', { from: r.year_from ?? '', to: r.year_to ?? '' }) : ''
const isParish     = computed(() => isParishType(props.place.place_type) || props.place.parish_members?.length || props.place.parish_sources?.length)

// ── Automatisch speichern ─────────────────────────────────
/** Fehler wie der Server sie meldet: { feld: 'invalid' | 'missing' | 'required' } */
function checkPlace(f) {
  const e = {}
  if (!f.name.trim()) e.name = 'required'
  const lat = String(f.latitude).trim(), lon = String(f.longitude).trim()
  if (lat && !coordOk(lat, 90))   e.latitude  = 'invalid'
  if (lon && !coordOk(lon, 180))  e.longitude = 'invalid'
  if (!e.latitude && !e.longitude && !lat !== !lon) e[lat ? 'longitude' : 'latitude'] = 'missing'
  if (f.gov_id.trim() && !govOf(f.gov_id))                e.gov_id      = 'invalid'
  if (f.wikidata_id.trim() && !wikidataOf(f.wikidata_id)) e.wikidata_id = 'invalid'
  return e
}

// ── Unterort anlegen, zusammenführen, löschen ─────────────
const newChild = ref('')
async function addChild() {
  const name = newChild.value.trim()
  if (!name) return
  try {
    const created = await createPlace({ name, parent_id: props.place.id })
    notify.success(t('place.created', { name: created.name }))
    emit('created', created)
  } catch (e) {
    notify.error(e?.error ?? t('action.saveError'))
  }
}

const mergeId   = ref(null)
const mergeName = ref('')
async function merge() {
  if (!mergeId.value) return
  const n = props.place.event_total + (props.place.other_total ?? 0)
  await flush()   // ausstehende Änderungen erst speichern, sie gehen sonst mit dem Ort verloren
  if (!(await ask(t('place.mergeConfirm', { name: props.place.full_name, target: mergeName.value, n: fmt(n) }),
                  { acceptLabel: t('place.merge'), danger: false }))) return
  try {
    const target = await mergePlace(props.place.id, mergeId.value)
    notify.success(t('place.merged', { name: target.full_name }))
    emit('merged', target)
  } catch (e) {
    notify.error(e?.error ?? t('action.saveError'))
  }
}

const deletable = computed(() => !props.place.event_total && !props.place.other_total && !props.place.children.length && !props.place.parish_refs)
async function remove() {
  if (!(await ask(t('place.deleteConfirm', { name: props.place.full_name })))) return
  discard()
  try {
    await deletePlace(props.place.id)
    notify.success(t('place.deleted', { name: props.place.name }))
    emit('deleted', props.place)
  } catch (e) {
    notify.error(e?.error ?? t('action.saveError'))
  }
}

const errorText = f => errors.value[f] ? t(`place.errors.${f}`) : ''

// ── Ereignisse an diesem Ort ──────────────────────────────
const eventLabel = e => {
  const key = e.kind === 'family' ? `family.eventTypes.${e.event_type}` : `person.eventTypes.${e.event_type}`
  const label = t(key)
  return label === key ? e.event_type : label.replace(/\s*\([A-Z]+\)$/, '')
}
const ownersLabel = e => e.persons.map(nameLabel).join(' ⚭ ') || '–'
// Ort des Ereignisses nur zeigen, wenn es ein Unterort ist
const subPlace = e => {
  const own = props.place.full_name
  return e.event_place.toLowerCase() === own.toLowerCase() ? '' : e.event_place.slice(0, e.event_place.length - own.length).replace(/,\s*$/, '')
}
const fmt = n => n.toLocaleString()

// Liste: nach Datum, Filter nach Art, weitere Seiten nachladen (fetchPlaceEvents)
const evType    = ref('')
const evList    = ref([])
const evTotal   = ref(0)
const evLoading = ref(false)
watch(() => props.place, p => { evType.value = ''; evList.value = p.events ?? []; evTotal.value = p.event_total ?? 0 }, { immediate: true })
const typeLabel = type => {
  for (const k of [`person.eventTypes.${type}`, `family.eventTypes.${type}`]) { const l = t(k); if (l !== k) return l.replace(/\s*\([A-Z]+\)$/, '') }
  return type
}
const evTypeOptions = computed(() => [
  { value: '', label: t('place.ev.allTypes', { n: fmt(props.place.event_total ?? 0) }) },
  ...Object.entries(props.place.event_types ?? {}).sort((a, b) => b[1] - a[1])
    .map(([type, n]) => ({ value: type, label: `${typeLabel(type)} (${fmt(n)})` })),
])
let evSeq = 0
async function loadEvents(more = false) {
  const mine = ++evSeq
  evLoading.value = true
  try {
    const res = await fetchPlaceEvents(props.place.id, { type: evType.value, offset: more ? evList.value.length : 0 })
    if (mine !== evSeq) return
    evList.value  = more ? [...evList.value, ...res.events] : res.events
    evTotal.value = res.total
  } catch (e) { if (mine === evSeq) notify.error(e?.error || t('place.loadError')) }
  finally { if (mine === evSeq) evLoading.value = false }
}
watch(evType, () => loadEvents())

// „Als erweiterte Suche“: Ereignisse (dieser Art) an diesem Ort samt Unterorten – Heiraten usw. als Familiensuche
const FAMILY_ONLY = ['MARR', 'MARB', 'MARC', 'MARL', 'MARS', 'ENGA', 'DIV', 'DIVF', 'ANUL']
function asAdvancedSearch() {
  const kind = FAMILY_ONLY.includes(evType.value) ? 'family' : 'person'
  emit('advanced-search', { kind, definition: { match: 'all', rules: [
    { rule: 'event', has: true, type: evType.value, place: props.place.id, place_label: props.place.full_name } ] } })
}

// erst hier: fill() braucht alle obigen Zustände
const { status, flush, discard } = useRecordAutosave({
  form,
  record:  () => props.place,
  load:    fill,
  enabled: () => canEdit.value,
  payload: f => ({
    ...Object.fromEntries(FIELDS.map(k => [k, f[k]])),
    gov_id:      govOf(f.gov_id) || f.gov_id,
    wikidata_id: wikidataOf(f.wikidata_id) || f.wikidata_id,
    parent_id:   f.parent_id,
    parishes:    f.parishes.filter(r => r.parish_id).map(r => ({ parish_id: r.parish_id, year_from: r.year_from, year_to: r.year_to })),
    names:       f.names.map(n => ({ id: n.id ?? null, name: n.name, language: n.language, date_period: n.date_period,
      citations: (n.citations ?? []).filter(filledCit).map(c => ({ id: c.id ?? null, source_id: c.source_id || null, page: c.page,
        url: c.url, transcription: c.transcription, quality: c.quality ?? null })) })),
  }),
  // neue Namen und Quellenangaben bekommen ihre IDs aus der Antwort – sonst legte das nächste Speichern sie neu an
  // (und Quellenangaben an einem neu angelegten Namen gingen verloren)
  before: f => f.names.filter(n => n.name.trim()).map(n => ({ row: n, cits: (n.citations ?? []).filter(filledCit) })),
  adopt(rows, data, place) {
    const saved = place?.names ?? []
    const sent  = data.names.filter(n => n.name.trim())
    if (rows.length !== saved.length) return false
    rows.forEach((r, i) => {
      r.row.id = sent[i].id = saved[i].id
      const sc = saved[i].citations ?? []
      if (r.cits.length !== sc.length) return
      r.cits.forEach((c, j) => { c.id = sent[i].citations[j].id = sc[j].id })
    })
    return true
  },
  validate(f, { current }) {
    const e = checkPlace(f)
    if (current) errors.value = e
    return !Object.keys(e).length
  },
  save:  (id, data) => updatePlace(id, data),
  saved: (place, shown) => emit('saved', place, shown),
  onError(e, current) {
    if (!current) return false
    if (e?.errors) { errors.value = e.errors; return true }
    if (e?.error)  { errors.value = { conflict: e.error }; return true }   // z. B. gleichnamiger Ort unter demselben Oberort
    return false
  },
})

</script>

<template>
  <div class="card place-form">
    <nav class="place-path" :aria-label="t('place.path')">
      <template v-for="(p, i) in place.path" :key="p.id">
        <i v-if="i" class="pi pi-angle-right" aria-hidden="true" />
        <RecordLink v-if="p.id !== place.id" type="place" :id="p.id" class="place-path-link" @click="emit('select', p.id)">{{ p.name }}</RecordLink>
        <span v-else class="place-path-current">{{ p.name }}</span>
      </template>
    </nav>
    <div class="place-head">
      <div class="card-title-row">
        <h2 class="card-title">{{ place.name }}</h2>
        <BookmarkButton type="place" :id="place.id" />
        <SaveStatus v-if="canEdit" :status="status" @retry="flush" />
      </div>
      <Button v-if="canEdit && (deletable)" icon="pi pi-trash" :label="t('action.delete')" size="small" severity="danger" text @click="remove" />
    </div>

    <form :class="{ 'read-only': !canEdit }" novalidate @submit.prevent="flush">
      <div class="place-grid">
        <div class="form-group">
          <label for="place_name">{{ t('place.fields.name') }} *</label>
          <InputText id="place_name" v-model.trim="form.name" :invalid="!!errors.name" fluid />
          <small v-if="errors.name" class="error-msg">{{ t('place.errors.name') }}</small>
          <small v-if="errors.conflict" class="error-msg">{{ errors.conflict }}</small>
        </div>
        <div class="form-group">
          <label for="place_type">{{ t('place.fields.type') }}</label>
          <Select id="place_type" v-model="form.place_type" :options="typeOptions" editable show-clear
            :placeholder="t('place.fields.typePlaceholder')" fluid />
        </div>
        <div class="form-group">
          <label for="place_lat" :title="t('place.coordHint')">
            {{ t('place.fields.latitude') }}
          </label>
          <InputText id="place_lat" v-model.trim="form.latitude" inputmode="decimal" placeholder="48.7283"
            :title="t('place.coordHint')" :invalid="!!errors.latitude" fluid @paste="onCoordPaste" />
          <small v-if="errors.latitude" class="error-msg">{{ errorText('latitude') }}</small>
        </div>
        <div class="form-group">
          <label for="place_lon" :title="t('place.coordHint')">{{ t('place.fields.longitude') }}</label>
          <InputText id="place_lon" v-model.trim="form.longitude" inputmode="decimal" placeholder="13.6011"
            :title="t('place.coordHint')" :invalid="!!errors.longitude" fluid @paste="onCoordPaste" />
          <small v-if="errors.longitude" class="error-msg">{{ errorText('longitude') }}</small>
        </div>

        <div class="form-group span-half">
          <label for="place_parent" :title="t('place.parentHint')">{{ t('place.fields.parent') }}</label>
          <PlacePicker v-model:place-id="form.parent_id" v-model:place-name="form.parent_name" input-id="place_parent"
            :allow-new="false" :exclude-ids="[place.id]" :placeholder="t('place.fields.parentNone')" />
        </div>
        <div class="form-group span-half">
          <label for="place_gov">{{ t('place.fields.gov') }}</label>
          <div class="repo-select-row">
            <InputText id="place_gov" v-model.trim="form.gov_id" :invalid="!!errors.gov_id" :title="t('place.linkHint')"
              :placeholder="t('place.fields.govPlaceholder')" fluid @blur="normalizeLinks" />
            <a v-if="govUrl" :href="govUrl" target="_blank" rel="noopener" class="repo-link"
              :title="t('place.openGov')"><i class="pi pi-external-link" /></a>
          </div>
          <small v-if="errors.gov_id" class="error-msg">{{ errorText('gov_id') }}</small>
        </div>

        <div class="form-group span-all">
          <label for="place_wd">{{ t('place.fields.wikidata') }}</label>
          <div class="repo-select-row">
            <InputText id="place_wd" v-model.trim="form.wikidata_id" :invalid="!!errors.wikidata_id" :title="t('place.linkHint')"
              :placeholder="t('place.fields.wikidataPlaceholder')" fluid @blur="normalizeLinks" />
            <a v-if="wikidataUrl" :href="wikidataUrl" target="_blank" rel="noopener" class="repo-link"
              :title="t('place.openWikidata')"><i class="pi pi-external-link" /></a>
            <Button v-if="canEdit" type="button" icon="pi pi-search" size="small" severity="secondary" outlined
              :label="t('place.searchWikidata')" :loading="fetching && !wikidataId" @click="showWdSearch = true" />
            <Button v-if="canEdit && (wikidataId)" type="button" icon="pi pi-download" size="small" severity="secondary" outlined
              :label="t('place.wikidata.fetch')" :loading="fetching" @click="applyWikidata(wikidataId)" />
          </div>
          <small v-if="errors.wikidata_id" class="error-msg">{{ errorText('wikidata_id') }}</small>
        </div>
      </div>
      <WikidataSearchDialog v-model:visible="showWdSearch" :query="place.name" :context="wdContext" @select="applyWikidata" />

      <fieldset class="place-compact">
        <legend>
          {{ t('place.parish.title') }}
          <Button v-if="canEdit" type="button" :label="t('place.parish.add')" icon="pi pi-plus" size="small" text class="legend-btn" @click="addParish" />
        </legend>
        <div v-for="(r, i) in form.parishes" :key="i" class="place-parish-row">
          <PlacePicker v-model:place-id="r.parish_id" v-model:place-name="r.parish_name" :allow-new="false" size="small"
            :parish="isParish ? 'upper' : true" :exclude-ids="[place.id, ...place.parish_members.map(m => m.place_id)]"
            :placeholder="t(isParish ? 'place.parish.upperPlaceholder' : 'place.parish.placeholder')" />
          <InputText v-model.trim="r.year_from" size="small" inputmode="numeric" maxlength="4" :placeholder="t('place.parish.from')"
            :aria-label="t('place.parish.from')" />
          <InputText v-model.trim="r.year_to" size="small" inputmode="numeric" maxlength="4" :placeholder="t('place.parish.to')"
            :aria-label="t('place.parish.to')" />
          <button v-if="canEdit" type="button" class="icon-btn danger" :title="t('action.delete')" :aria-label="t('action.delete')"
            @click="removeParish(i)"><i class="pi pi-trash" /></button>
        </div>
        <p v-if="!form.parishes.length && place.parishes_inherited" class="field-hint place-parish-inherited">
          {{ place.parishes_inherited.hierarchy ? t('place.parish.inParent') : t('place.parish.inherited', { via: place.parishes_inherited.via.name }) }}
          <template v-for="(r, i) in place.parishes_inherited.parishes" :key="r.id">
            <span v-if="i">, </span>
            <RecordLink type="place" :id="r.parish_id" @click="emit('select', r.parish_id)">{{ r.parish_name }}</RecordLink>
            <span v-if="yearsLabel(r)"> ({{ yearsLabel(r) }})</span>
          </template>
        </p>
        <p v-else-if="!form.parishes.length && !wdUnits.length" class="field-hint">{{ t('place.parish.none') }}</p>
        <div v-if="canEdit && wdUnits.length" class="place-parish-wd">
          <span class="field-hint">{{ t('place.parish.wdNamed') }}</span>
          <span v-for="u in wdUnits" :key="u.qid" class="place-parish-wd-item">
            <a :href="`https://www.wikidata.org/wiki/${u.qid}`" target="_blank" rel="noopener">{{ u.label }}</a>
            <span v-if="u.year_from || u.year_to" class="place-chip-years">{{ yearsLabel(u) }}</span>
            <Button type="button" icon="pi pi-plus" size="small" text :label="t('place.parish.wdCreate')"
              :loading="creatingQid === u.qid" :disabled="!!creatingQid" @click="createUnit(u)" />
          </span>
        </div>
        <small v-if="canEdit" class="field-hint">{{ t(isParish ? 'place.parish.upperHint' : 'place.parish.hint') }}</small>
      </fieldset>

      <fieldset ref="namesEl" class="place-compact">
        <legend>
          {{ t('place.sections.names') }}
          <Button v-if="canEdit" type="button" :label="t('place.names.add')" icon="pi pi-plus" size="small" text class="legend-btn" @click="addName" />
        </legend>
        <div v-for="(n, i) in form.names" :key="i" class="place-name-row">
          <InputText v-model="n.name" size="small" :placeholder="t('place.names.name')" :aria-label="t('place.names.name')" />
          <InputText v-model="n.language" size="small" :placeholder="t('place.names.language')" :aria-label="t('place.names.language')" />
          <InputText v-model="n.date_period" size="small" :placeholder="t('place.names.period')" :aria-label="t('place.names.period')" />
          <button type="button" :class="['place-name-cits', { active: n.citations.length }]" :aria-expanded="!!citOpen[i]"
            :title="t('place.names.citationsHint')" @click="citOpen = { ...citOpen, [i]: !citOpen[i] }">
            <i class="pi pi-book" /> {{ n.citations.length || '' }}
          </button>
          <button v-if="canEdit" type="button" class="icon-btn danger" :title="t('action.delete')" :aria-label="t('action.delete')"
            @click="removeName(i)"><i class="pi pi-trash" /></button>
          <!-- Quellenangaben zu dieser Schreibweise (nur die dieses Stammbaums) -->
          <div v-if="citOpen[i]" class="place-name-citations">
            <div v-for="(c, ci) in n.citations" :key="ci" class="sub-card">
              <CitationFields :citation="c" :id-prefix="`pn${i}_${ci}_`" small no-media @remove="n.citations.splice(ci, 1)" />
            </div>
            <p v-if="!n.citations.length" class="field-hint">{{ t('place.names.citationsNone') }}</p>
            <Button v-if="canEdit" type="button" :label="t('person.citations.add')" icon="pi pi-book" text size="small"
              @click="addNameCitation(n, i)" />
          </div>
        </div>
      </fieldset>

      <fieldset class="place-compact">
        <legend>{{ t('person.sections.notes') }}</legend>
        <Textarea v-model="form.notes" rows="1" auto-resize :aria-label="t('person.notes.label')" fluid />
      </fieldset>

    </form>

    <!-- Karte: Ort und Unterorte; beim Bearbeiten setzt ein Klick bzw. Verschieben die Koordinaten -->
    <fieldset v-if="place.map?.length || form.latitude || (canEdit && place.map_near)" class="place-section">
      <legend>{{ t(place.map?.some(p => p[0] !== place.id) ? 'place.area.title' : 'place.area.location') }}</legend>
      <PlaceAreaMap :place-id="place.id" :name="form.name || place.name" :points="place.map" :lat="form.latitude" :lon="form.longitude"
        :near="place.map_near" :editable="canEdit" @select="id => emit('select', id)" @coords="setCoords" @next="emit('next-missing')" />
    </fieldset>

    <!-- Ab hier: Aktionen und Übersichten, die eigene Schaltflächen haben -->
    <fieldset class="place-section">
      <legend>{{ t('place.children', { n: place.children.length }) }}</legend>
      <div v-if="canEdit" class="place-add-row">
        <InputText v-model="newChild" size="small" :placeholder="t('place.newChildPlaceholder', { name: place.name })"
          :aria-label="t('place.newChild')" @keydown.enter.prevent="addChild" />
        <Button type="button" :label="t('place.newChild')" icon="pi pi-plus" size="small" outlined
          :disabled="!newChild.trim()" @click="addChild" />
      </div>
      <div v-if="place.children.length" class="place-children">
        <RecordLink v-for="c in place.children" :key="c.id" type="place" :id="c.id" :class="['place-chip', { 'place-chip-unused': !c.total }]"
          @click="emit('select', c.id)">
          {{ c.name }}
          <span v-if="c.total" class="place-chip-count" :title="t('place.eventCount', { n: fmt(c.total) })">{{ fmt(c.total) }}</span>
          <i v-if="!c.has_coords && !c.has_children" class="pi pi-map-marker place-chip-nocoords" :title="t('place.childNoCoords')" />
        </RecordLink>
      </div>
    </fieldset>

    <!-- Ist dieser Ort Pfarrei: eingepfarrte Orte und Quellen (Kirchenbücher) dieses Stammbaums -->
    <fieldset v-if="isParish" class="place-section">
      <legend>{{ t('place.parish.members', { n: place.parish_members.length }) }}</legend>
      <div v-if="place.parish_members.length" class="place-children">
        <RecordLink v-for="m in place.parish_members" :key="m.id" type="place" :id="m.place_id" class="place-chip"
          @click="emit('select', m.place_id)">
          {{ m.place_name }}<span v-if="yearsLabel(m)" class="place-chip-years"> {{ yearsLabel(m) }}</span>
        </RecordLink>
      </div>
      <p v-else class="field-hint">{{ t('place.parish.none') }}</p>
      <template v-if="place.parish_sources.length">
        <h4 class="place-subhead">{{ t('place.parish.sources', { n: place.parish_sources.length }) }}</h4>
        <div class="place-children">
          <a v-for="s in place.parish_sources" :key="s.id" :href="recordHref('source', s.id)" target="_blank" rel="noopener" class="place-chip">
            <i class="pi pi-book" /> {{ s.abbreviation || s.title }}
          </a>
        </div>
      </template>
    </fieldset>

    <fieldset class="place-section">
      <legend>{{ t('place.events', { n: fmt(place.event_total) }) }}</legend>
      <p v-if="!place.event_total" class="field-hint">{{ t('place.noEvents') }}</p>
      <template v-else>
        <div class="place-ev-tools">
          <Select v-model="evType" :options="evTypeOptions" option-label="label" option-value="value" size="small"
            :aria-label="t('place.ev.type')" class="place-ev-type-select" />
          <i v-if="evLoading" class="pi pi-spin pi-spinner muted" />
          <Button v-if="canEdit" type="button" :label="t('place.ev.asSearch')" icon="pi pi-filter" size="small" text
            class="place-ev-search" v-tooltip.top="t('place.ev.asSearchHint')" @click="asAdvancedSearch" />
        </div>
        <ul class="repo-sources place-ev-list">
          <li v-for="e in evList" :key="e.kind + e.id">
            <RecordLink :type="e.kind === 'family' ? 'family' : 'person'" :id="e.owner_id" class="repo-source place-ev-link"
              @click="emit(e.kind === 'family' ? 'open-family' : 'open-person', e.owner_id)">
              <i :class="['pi', e.kind === 'family' ? 'pi-users' : 'pi-user']" />
              <span class="repo-source-caln place-ev-date">{{ displayDate(e.event_date) }}</span>
              <span class="place-ev-type">{{ eventLabel(e) }}</span>
              <span class="repo-source-title">{{ ownersLabel(e) }}<span v-if="subPlace(e)" class="place-ev-sub"> · {{ subPlace(e) }}</span></span>
            </RecordLink>
          </li>
        </ul>
        <Button v-if="evList.length < evTotal" type="button" text size="small" :loading="evLoading"
          :label="t('place.ev.more', { n: fmt(Math.min(300, evTotal - evList.length)), rest: fmt(evTotal - evList.length) })"
          @click="loadEvents(true)" />
      </template>
      <p v-if="place.other_total" class="field-hint">{{ t('place.otherTrees', { n: fmt(place.other_total) }) }}</p>
    </fieldset>

    <fieldset v-if="canEdit" class="place-section">
      <legend>{{ t('place.mergeTitle') }}</legend>
      <div class="place-add-row">
        <PlacePicker v-model:place-id="mergeId" v-model:place-name="mergeName" :allow-new="false" size="small"
          :exclude-ids="[place.id]" :placeholder="t('place.mergePlaceholder')" />
        <Button type="button" :label="t('place.merge')" icon="pi pi-arrow-right-arrow-left" size="small" outlined
          :disabled="!mergeId" @click="merge" />
      </div>
      <small class="field-hint">{{ t('place.mergeHint') }}</small>
    </fieldset>
    <LastChange type="place" :id="place.id" :label="place.full_name" :stamp="place" />
  </div>
</template>
