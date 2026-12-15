<script setup>
import { ref, computed, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import { fetchSource } from '../api/sources.js'
import { fetchRepository } from '../api/repositories.js'
import { fetchPlace } from '../api/places.js'
import { t } from '../i18n/index.js'

/**
 * Vor dem Zusammenführen zweier Quellen, Archive bzw. Orte (aus der Dublettensuche): beide nebeneinander, Feld für Feld.
 * Abweichende Angaben sind markiert; leere Felder der bleibenden werden beim Zusammenführen ergänzt, Notizen angehängt.
 * emit('confirm', { from, to }) – from geht in to auf
 */
const props = defineProps({
  visible:  Boolean,
  kind:     { type: String, default: 'sources' },   // 'sources' | 'repositories' | 'places'
  sourceId: { type: Number, default: null },
  targetId: { type: Number, default: null },
  busy:     Boolean,
})
const emit = defineEmits(['update:visible', 'confirm'])

const FIELDS = {
  sources: [
    ['title', 'source.fields.title'], ['abbreviation', 'source.fields.abbreviation'], ['author', 'source.fields.author'],
    ['publication', 'source.fields.publication'], ['repository_name', 'source.fields.repository'],
    ['call_number', 'source.fields.callNumber'], ['media_type', 'source.fields.mediaType'],
    ['repository_notes', 'source.fields.repositoryNotes'], ['extra_repositories', 'source.fields.extraRepository'],
    ['data_events', 'source.fields.dataEvents'], ['data_agency', 'source.fields.dataAgency'], ['data_notes', 'source.fields.dataNotes'],
    ['source_text', 'source.fields.sourceText'], ['notes', 'source.fields.notes'],
  ],
  repositories: [
    ['name', 'repository.fields.name'], ['address', 'repository.fields.address'], ['postal_code', 'repository.fields.postalCode'],
    ['city', 'repository.fields.city'], ['state', 'repository.fields.state'], ['country', 'repository.fields.country'],
    ['phone', 'repository.fields.phone'], ['email', 'repository.fields.email'], ['fax', 'repository.fields.fax'], ['website', 'repository.fields.website'], ['notes', 'person.notes.label'],
  ],
  places: [
    ['full_name', 'place.fullName'], ['place_type', 'place.fields.type'], ['coordinates', 'place.fields.coordinates'],
    ['gov_id', 'place.fields.gov'], ['wikidata_id', 'place.fields.wikidata'], ['alt_names', 'place.sections.names'],
    ['children', 'duplicates.compare.children'], ['notes', 'person.notes.label'],
  ],
}

const NO_DIFF = ['full_name', 'children']

const swapped = ref(false)
const data    = ref({})
const loading = ref(false)
const error   = ref('')
const fromId = computed(() => swapped.value ? props.targetId : props.sourceId)
const toId   = computed(() => swapped.value ? props.sourceId : props.targetId)

watch(() => [props.visible, props.sourceId, props.targetId], async ([v]) => {
  if (!v || !props.sourceId || !props.targetId) return
  swapped.value = false
  loading.value = true
  error.value = ''
  try {
    const load = { sources: fetchSource, repositories: fetchRepository, places: fetchPlace }[props.kind]
    const [a, b] = await Promise.all([load(props.sourceId), load(props.targetId)])
    data.value = { [props.sourceId]: a, [props.targetId]: b }
  } catch (e) {
    error.value = e?.error ?? e?.message ?? String(e)
  } finally {
    loading.value = false
  }
}, { immediate: true })

const norm = s => (s ?? '').toString().trim().replace(/\s+/g, ' ').toUpperCase()
const value = (rec, f) => {
  if (f === 'repository_name') return rec.repository_name ?? rec.repository?.name ?? ''
  if (f === 'coordinates') return rec.latitude != null && rec.longitude != null ? `${rec.latitude}, ${rec.longitude}` : ''
  if (f === 'alt_names')   return (rec.names ?? []).map(n => n.name).join(' · ')
  if (f === 'extra_repositories') return (rec.repositories ?? []).map(r => [r.repository_name, r.call_number].filter(Boolean).join(', ')).join(' · ')
  if (f === 'data_events') return (rec.data_events ?? []).map(e => [e.events, e.date_period, e.place].filter(Boolean).join(', ')).join(' · ')
  if (f === 'children')    return (rec.children ?? []).map(c => c.name).join(' · ')
  return (rec[f] ?? '').toString().trim()
}
/** Nutzungen: Ereignisse mit dieser Quelle bzw. an diesem Ort (dieser Baum, mit Unterorten), Quellen des Archivs */
const usage = rec => ({
  sources:      () => t('source.events', { n: rec.event_total ?? 0 }),
  repositories: () => t('repository.sources', { n: rec.sources?.length ?? 0 }),
  places:       () => t('place.eventCount', { n: rec.event_total ?? 0 })
                      + (rec.other_total ? ' · ' + t('duplicates.compare.otherTrees', { n: rec.other_total }) : ''),
})[props.kind]()

const rows = computed(() => {
  const a = data.value[fromId.value], b = data.value[toId.value]
  if (!a || !b) return []
  return FIELDS[props.kind]
    .map(([f, label]) => ({ f, label: t(label), a: value(a, f), b: value(b, f) }))
    .filter(r => r.a || r.b)
    // Ortsangabe und Unterorte: Unterschiede sind bei Orts-Dubletten der Normalfall (unvollständige Angabe)
    .map(r => ({ ...r, diff: !NO_DIFF.includes(r.f) && !!r.a && !!r.b && norm(r.a) !== norm(r.b) }))
})
const ready = computed(() => !!data.value[fromId.value] && !!data.value[toId.value])
const head  = id => {
  const r = data.value[id]
  return r ? `${r.title ?? r.full_name ?? r.name} · #${id}` : '#' + id
}
const close = () => emit('update:visible', false)
</script>

<template>
  <Dialog :visible="visible" modal :header="t(`duplicates.compare.${kind}`)" :style="{ width: 'min(54rem, 96vw)' }"
    :content-style="{ maxHeight: '75vh', overflow: 'auto' }" @update:visible="v => emit('update:visible', v)">
    <p v-if="loading" class="muted"><i class="pi pi-spin pi-spinner" /> {{ t('duplicates.compare.loading') }}</p>
    <p v-else-if="error" class="alert alert-error">{{ error }}</p>
    <template v-else-if="ready">
      <div class="record-compare-wrap">
        <table class="record-compare">
          <thead>
            <tr>
              <th />
              <th>
                <span class="record-compare-role record-compare-gone">{{ t('person.mergeCompare.gone') }}</span>
                <div>{{ head(fromId) }}</div>
                <small class="muted">{{ usage(data[fromId]) }}</small>
              </th>
              <th>
                <span class="record-compare-role record-compare-stays">{{ t('person.mergeCompare.stays') }}</span>
                <div>{{ head(toId) }}</div>
                <small class="muted">{{ usage(data[toId]) }}</small>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in rows" :key="r.label" :class="{ 'record-compare-diff': r.diff }">
              <th scope="row">{{ r.label }} <i v-if="r.diff" class="pi pi-exclamation-triangle" :title="t('person.mergeCompare.diffHint')" /></th>
              <td>{{ r.a }}<span v-if="!r.a" class="muted">–</span></td>
              <td>{{ r.b }}<span v-if="!r.b" class="muted">–</span></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="field-hint">{{ t({ sources: 'source.mergeHint', repositories: 'repository.mergeHint', places: 'place.mergeHint' }[kind]) }}</p>
      <p v-if="kind === 'places'" class="field-hint">{{ t('duplicates.compare.placesAllTrees') }}</p>
    </template>
    <template #footer>
      <Button :label="t('person.mergeCompare.swap')" icon="pi pi-arrow-right-arrow-left" severity="secondary" text
        :disabled="loading || busy" @click="swapped = !swapped" />
      <span class="record-compare-spacer" />
      <Button :label="t('action.cancel')" severity="secondary" text @click="close" />
      <Button :label="t('source.merge')" icon="pi pi-check" severity="danger" :loading="busy" :disabled="loading || !!error || !ready"
        @click="emit('confirm', { from: fromId, to: toId })" />
    </template>
  </Dialog>
</template>

<style scoped>
.record-compare-wrap { overflow-x: auto; }
.record-compare { width: 100%; border-collapse: collapse; font-size: .88rem; }
.record-compare th, .record-compare td { text-align: left; vertical-align: top; padding: .35rem .5rem; border-bottom: 1px solid var(--color-border);
  white-space: pre-line; overflow-wrap: anywhere; }
.record-compare thead th { font-weight: 600; white-space: normal; }
.record-compare thead small { font-weight: 400; }
.record-compare tbody th { font-weight: 500; color: var(--color-muted); white-space: nowrap; width: 9rem; }
.record-compare td { width: 45%; }
.record-compare-diff td, .record-compare-diff th { background: color-mix(in srgb, var(--color-warning, #d97706) 12%, transparent); }
.record-compare-diff th .pi { color: var(--color-warning, #d97706); font-size: .8rem; }
.record-compare-role { display: inline-block; font-size: .7rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em;
  padding: .05rem .4rem; border-radius: 999px; margin-bottom: .2rem; }
.record-compare-gone  { background: var(--color-surface-alt); color: var(--color-muted); }
.record-compare-stays { background: var(--color-primary-soft); color: var(--color-primary); }
.record-compare-spacer { flex: 1; }
</style>
