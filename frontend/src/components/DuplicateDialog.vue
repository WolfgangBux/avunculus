<script setup>
import { ref, reactive, computed, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import SelectButton from 'openvue/selectbutton'
import PersonMergeDialog from './PersonMergeDialog.vue'
import FamilyMergeDialog from './FamilyMergeDialog.vue'
import RecordMergeDialog from './RecordMergeDialog.vue'
import { fetchDuplicates, ignoreDuplicate, resetIgnoredDuplicates, DUPLICATE_KINDS } from '../api/duplicates.js'
import { mergePerson } from '../api/persons.js'
import { mergeFamily } from '../api/families.js'
import { mergeSource } from '../api/sources.js'
import { mergeRepository } from '../api/repositories.js'
import { mergePlace } from '../api/places.js'
import { showDuplicates, duplicateMerged } from '../composables/duplicates.js'
import { useAsk, useNotify } from '../composables/feedback.js'
import { currentTreeId } from '../trees.js'
import { recordHref } from '../links.js'
import { nameLabel, lifeSpan, displayDate } from '../format.js'
import { t } from '../i18n/index.js'

/**
 * Dublettensuche im aktuellen Baum: Personen, Familien, Quellen, Archive, Orte (Bewertung im Backend, DuplicateFinder).
 * Orte gelten für alle Stammbäume – gesucht wird in der ganzen Ortsbasis, Zusammenführen wirkt in allen Bäumen.
 * Je Paar: beide Datensätze (Klick öffnet), Vergleichen & Zusammenführen, „Keine Dublette“ (blendet das Paar dauerhaft aus).
 * Ergebnisse bleiben bis zum Baumwechsel erhalten – die Suche dauert bei großen Bäumen einige Sekunden.
 */
const visible = showDuplicates
const ask     = useAsk()
const notify  = useNotify()

const PAGE   = 100
const TYPE   = { persons: 'person', families: 'family', sources: 'source', repositories: 'repository', places: 'place' }
const MERGE  = { persons: mergePerson, families: mergeFamily, sources: mergeSource, repositories: mergeRepository, places: mergePlace }

const kind    = ref('persons')
const results = reactive({})     // Art → Antwort von /duplicates
const loading = ref(false)
const error   = ref(false)
const shown   = ref(PAGE)

const kindOptions = computed(() => DUPLICATE_KINDS.map(k => ({ value: k, label: t('duplicates.kinds.' + k) })))
const result = computed(() => results[kind.value] ?? null)
const items  = computed(() => result.value?.items ?? [])

async function load() {
  const k = kind.value
  loading.value = true
  error.value   = false
  try   { results[k] = await fetchDuplicates(k); shown.value = PAGE }
  catch { error.value = true }
  finally { loading.value = false }
}
watch(visible, v => { if (v && !results[kind.value]) load() })
watch(kind, () => { shown.value = PAGE; error.value = false; if (!results[kind.value]) load() })
watch(currentTreeId, () => {
  for (const k of Object.keys(results)) delete results[k]
  if (visible.value) load()
})

// ── Anzeige ───────────────────────────────────────────

const shortPlace = p => (p ?? '').split(',')[0].trim()
const person = id => result.value?.persons?.[id]
const record = id => result.value?.records?.[id]

function personText(id) {
  const p = person(id)
  if (!p) return { title: '#' + id, sub: '' }
  return { title: nameLabel(p), sub: [lifeSpan(p), shortPlace(p.birth_place)].filter(Boolean).join(' · ') }
}
function display(id) {
  const r = record(id)
  switch (kind.value) {
    case 'persons': return personText(id)
    case 'families': {
      if (!r) return { title: '#' + id, sub: '' }
      const partner = pid => pid ? nameLabel(person(pid) ?? {}) : '?'
      return {
        title: `${partner(r.husb)} ⚭ ${partner(r.wife)}`,
        sub: [r.marriage && '⚭ ' + displayDate(r.marriage), t('duplicates.children', { n: r.children })].filter(Boolean).join(' · '),
      }
    }
    case 'sources':
      return r ? { title: r.title, sub: [r.abbreviation, r.author, r.repository, r.call_number].filter(Boolean).join(' · ') }
               : { title: '#' + id, sub: '' }
    case 'places':
      return r ? { title: r.full_name,
                   sub: [r.place_type, r.gov_id && 'GOV', r.has_coords && t('place.fields.coordinates'),
                         t('duplicates.events', { n: r.events })].filter(Boolean).join(' · ') }
               : { title: '#' + id, sub: '' }
    default:
      return r ? { title: r.name, sub: [r.city, t('repository.sources', { n: r.sources })].filter(Boolean).join(' · ') }
               : { title: '#' + id, sub: '' }
  }
}
const href = id => recordHref(TYPE[kind.value], id)

// ── Aktionen ──────────────────────────────────────────

const pair   = ref(null)      // Paar im Vergleichsdialog: { from, to } – Vorschlag, im Dialog umkehrbar
const busy   = ref(false)
/**
 * Vorgeschlagene Richtung: der ältere Datensatz (kleinere ID) bleibt – bei Familien die mit mehr Kindern,
 * damit eine leere Hülle in der vollständigen aufgeht; bei Orten der besser erfasste (GOV, Koordinaten,
 * vollständige Ortsangabe, dann mehr Ereignisse).
 */
const placeRank = r => r ? [(r.gov_id ? 4 : 0) + (r.has_coords ? 2 : 0) + (r.depth > 0 ? 1 : 0), r.depth, r.events] : [-1]
function better(x, y) {   // x besser als y? (lexikografisch)
  for (let k = 0; k < Math.max(x.length, y.length); k++) if ((x[k] ?? 0) !== (y[k] ?? 0)) return (x[k] ?? 0) > (y[k] ?? 0)
  return false
}
function compare(i) {
  let [from, to] = [i.b, i.a]
  if (kind.value === 'families' && (record(i.b)?.children ?? 0) > (record(i.a)?.children ?? 0)) [from, to] = [i.a, i.b]
  if (kind.value === 'places' && better(placeRank(record(i.b)), placeRank(record(i.a)))) [from, to] = [i.a, i.b]
  pair.value = { from, to }
}
const showPersonMerge = computed({ get: () => !!pair.value && kind.value === 'persons',  set: v => { if (!v) pair.value = null } })
const showFamilyMerge = computed({ get: () => !!pair.value && kind.value === 'families', set: v => { if (!v) pair.value = null } })
const showRecordMerge = computed({ get: () => !!pair.value && ['sources', 'repositories', 'places'].includes(kind.value),
                                   set: v => { if (!v) pair.value = null } })

/** Paare mit diesen Datensätzen aus der Liste nehmen */
function drop(k, test) {
  const r = results[k]
  if (!r) return
  const before = r.items.length
  r.items = r.items.filter(i => !test(i))
  r.total = Math.max(0, r.total - (before - r.items.length))
}

async function doMerge({ from, to }) {
  const k = kind.value
  busy.value = true
  try {
    await MERGE[k](from, to)
    pair.value = null
    duplicateMerged.value = { kind: k, from, to, n: (duplicateMerged.value?.n ?? 0) + 1 }
    notify.success(t('duplicates.merged'))
    if (k === 'persons') {
      // Personensuche dauert bei großen Bäumen – Paare mit der entfallenen Person nur herausnehmen
      // (neu bewertet bei der nächsten Suche). Familien können jetzt doppelt sein: deren Ergebnis verwerfen.
      drop(k, i => i.a === from || i.b === from)
      delete results.families
    } else {
      if (k === 'repositories') delete results.sources
      await load()   // schnell; zeigt die neuen Angaben des bleibenden Datensatzes
    }
  } catch (e) {
    notify.error(e?.error ?? e?.message ?? String(e))
  } finally {
    busy.value = false
  }
}

async function ignore(i) {
  const k = kind.value
  try {
    await ignoreDuplicate(k, i.a, i.b)
    drop(k, x => x.a === i.a && x.b === i.b)
    results[k].ignored++
  } catch (e) {
    notify.error(e?.error ?? e?.message ?? String(e))
  }
}

async function resetIgnored() {
  const k = kind.value
  if (!(await ask(t('duplicates.resetConfirm', { n: results[k]?.ignored ?? 0 }), { acceptLabel: t('duplicates.showIgnored'), danger: false }))) return
  try {
    await resetIgnoredDuplicates(k)
    await load()
  } catch (e) {
    notify.error(e?.error ?? e?.message ?? String(e))
  }
}

// Klick auf einen Datensatz: Dialog schließen, der Link navigiert (Strg+Klick öffnet einen neuen Tab, Dialog bleibt)
function follow(e) {
  if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return
  visible.value = false
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :draggable="false" :header="t('duplicates.title')"
    :style="{ width: '62rem' }" :breakpoints="{ '1040px': '95vw' }">

    <div class="dup-toolbar">
      <SelectButton v-model="kind" :options="kindOptions" option-label="label" option-value="value" :allow-empty="false" size="small" />
    </div>
    <p class="muted dialog-intro">{{ t('duplicates.intro.' + kind) }}</p>

    <p v-if="loading" class="muted"><i class="pi pi-spin pi-spinner" /> {{ t('duplicates.running') }}</p>
    <div v-else-if="error" class="alert alert-error">{{ t('duplicates.loadError') }}</div>
    <template v-else-if="result">
      <p v-if="!items.length" class="dup-ok"><i class="pi pi-check-circle" /> {{ t('duplicates.none') }}</p>
      <p v-else class="dup-summary">
        {{ t('duplicates.total', { n: result.total.toLocaleString() }) }}
        <span v-if="result.total > items.length" class="muted"> · {{ t('duplicates.truncated', { n: items.length.toLocaleString() }) }}</span>
      </p>

      <ul v-if="items.length" class="dup-list">
        <li v-for="i in items.slice(0, shown)" :key="i.a + ':' + i.b" class="dup-item">
          <span :class="['dup-badge', { sure: i.sure }]" :title="t('duplicates.score', { n: i.score })">
            {{ t(i.sure ? 'duplicates.sure' : 'duplicates.possible') }}
          </span>
          <div class="dup-pair">
            <a v-for="id in [i.a, i.b]" :key="id" class="dup-record" :href="href(id)" @click="follow">
              <span class="dup-title">{{ display(id).title }}</span>
              <span class="dup-sub">{{ display(id).sub }}<span class="dup-id"> #{{ id }}</span></span>
            </a>
          </div>
          <div class="dup-actions">
            <Button :label="t('duplicates.compareButton')" icon="pi pi-arrow-right-arrow-left" size="small" outlined
              @click="compare(i)" />
            <Button icon="pi pi-eye-slash" size="small" text rounded severity="secondary" :aria-label="t('duplicates.ignore')"
              v-tooltip.top="t('duplicates.ignoreHint')" @click="ignore(i)" />
          </div>
        </li>
      </ul>
      <Button v-if="items.length > shown" :label="t('duplicates.more')" icon="pi pi-angle-down" text size="small"
        class="dup-more" @click="shown += PAGE" />

      <p v-if="result.ignored" class="muted dup-ignored">
        {{ t('duplicates.ignoredCount', { n: result.ignored.toLocaleString() }) }}
        <Button :label="t('duplicates.showIgnored')" link size="small" class="dup-link" @click="resetIgnored" />
      </p>
    </template>

    <template #footer>
      <Button :label="t('duplicates.rerun')" icon="pi pi-refresh" severity="secondary" text :loading="loading" class="dup-rerun" @click="load" />
      <Button :label="t('action.close')" severity="secondary" outlined @click="visible = false" />
    </template>

    <PersonMergeDialog v-model:visible="showPersonMerge" :source-id="pair?.from ?? null" :target-id="pair?.to ?? null"
      :busy="busy" @confirm="doMerge" />
    <FamilyMergeDialog v-model:visible="showFamilyMerge" :source-id="pair?.from ?? null" :target-id="pair?.to ?? null"
      :busy="busy" @confirm="doMerge" />
    <RecordMergeDialog v-model:visible="showRecordMerge" :kind="kind" :source-id="pair?.from ?? null" :target-id="pair?.to ?? null"
      :busy="busy" @confirm="doMerge" />
  </Dialog>
</template>

<style scoped>
.dup-toolbar { display: flex; flex-wrap: wrap; margin-bottom: .6rem; }
.dup-ok { display: flex; align-items: center; gap: .5rem; }
.dup-ok .pi { color: var(--color-primary); }
.dup-summary { font-size: .88rem; margin: 0 0 .5rem; }
.dup-list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: .35rem; max-height: 58vh; overflow-y: auto; }
.dup-item { display: grid; grid-template-columns: 7.5rem minmax(0, 1fr) auto; align-items: center; gap: .6rem; padding: .45rem .6rem;
  border: 1px solid var(--color-border); border-radius: var(--radius-sm); background: var(--color-surface); }
.dup-badge { justify-self: start; font-size: .7rem; font-weight: 600; padding: .1rem .45rem; border-radius: 999px; cursor: help;
  background: var(--color-surface-alt); color: var(--color-muted); }
.dup-badge.sure { background: var(--color-primary-soft); color: var(--color-primary); }
.dup-pair { min-width: 0; display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; }
.dup-record { display: flex; flex-direction: column; min-width: 0; color: inherit; text-decoration: none;
  padding: .15rem .35rem; border-radius: var(--radius-sm); }
.dup-record:hover { background: var(--color-primary-soft); }
.dup-title { font-weight: 600; font-size: .88rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dup-sub { font-size: .78rem; color: var(--color-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dup-id { opacity: .7; }
.dup-actions { display: flex; gap: .25rem; }
.dup-more { margin-top: .4rem; }
.dup-ignored { font-size: .8rem; margin-top: .6rem; display: flex; align-items: center; gap: .3rem; flex-wrap: wrap; }
.dup-link { padding: 0; font-size: .8rem; }
.dup-rerun { margin-right: auto; }
@media (max-width: 640px) {
  .dup-item { grid-template-columns: minmax(0, 1fr); }
  .dup-pair { grid-template-columns: 1fr; }
}
</style>
