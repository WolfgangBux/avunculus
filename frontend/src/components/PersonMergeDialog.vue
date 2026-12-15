<script setup>
import { ref, computed, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import { fetchPerson } from '../api/persons.js'
import { fetchPersonFamilies } from '../api/families.js'
import { nameLabel, displayDate } from '../format.js'
import { nameTypeLabel } from '../personModel.js'
import { t } from '../i18n/index.js'

/**
 * Vor dem Zusammenführen: beide Personen nebeneinander, Zeile für Zeile (Namen, Geschlecht, je Ereignisart, Eltern,
 * Partner, Kinder, Notizen). Abweichende Angaben sind markiert – bei Geburt, Taufe, Tod … mit verschiedenem Datum
 * bleiben nach dem Zusammenführen beide Ereignisse stehen. Die Richtung lässt sich tauschen (wer erhalten bleibt).
 * emit('confirm', { from, to }) – from geht in to auf
 */
const props = defineProps({
  visible:  Boolean,
  sourceId: { type: Number, default: null },   // die Person, aus deren Formular zusammengeführt wird
  targetId: { type: Number, default: null },
  busy:     Boolean,
})
const emit = defineEmits(['update:visible', 'confirm'])

const SINGLE = ['BIRT', 'CHR', 'BAPM', 'DEAT', 'BURI', 'CREM']
const ORDER  = ['BIRT', 'CHR', 'BAPM', 'CONF', 'OCCU', 'RESI', 'MARR', 'DEAT', 'BURI', 'CREM']

const swapped = ref(false)
const data    = ref({})       // id → { person, families }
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
    const load = async id => ({ person: await fetchPerson(id), families: await fetchPersonFamilies(id).catch(() => []) })
    const [a, b] = await Promise.all([load(props.sourceId), load(props.targetId)])
    data.value = { [props.sourceId]: a, [props.targetId]: b }
  } catch (e) {
    error.value = e?.error ?? e?.message ?? String(e)
  } finally {
    loading.value = false
  }
}, { immediate: true })

const eventLabel = type => {
  const key = 'person.eventTypes.' + type
  const l = t(key)
  return l === key ? type : l.replace(/\s*\([A-Z]+\)$/, '')
}
const shortPlace = p => (p ?? '').split(',')[0].trim()
const eventText = e => [e.event_date && displayDate(e.event_date), e.event_value, shortPlace(e.event_place)].filter(Boolean).join(' · ') || '–'
const norm = s => (s ?? '').toString().trim().replace(/\s+/g, ' ').toUpperCase()

/** Angaben einer Person für den Vergleich */
function facts(id) {
  const d = data.value[id]
  if (!d) return null
  const p = d.person
  const fams = d.families ?? []
  const names = (p.names ?? []).map(n => nameLabel(n) + (n.name_type && n.name_type !== 'BIRTH' ? ` (${nameTypeLabel(n)})` : ''))
  const byType = {}
  for (const e of p.events ?? []) (byType[e.event_type] ??= []).push(e)
  const memberNames = (f, roles, self) => f.members.filter(m => roles.includes(m.role) && Number(m.person_id) !== Number(self)).map(m => m.display_name)
  return {
    names, sex: p.sex, notes: (p.notes ?? '').trim(), byType,
    parents:  fams.filter(f => f.person_role === 'CHIL').flatMap(f => memberNames(f, ['HUSB', 'WIFE'], id)),
    partners: fams.filter(f => f.person_role !== 'CHIL').flatMap(f => memberNames(f, ['HUSB', 'WIFE'], id)),
    children: fams.filter(f => f.person_role !== 'CHIL').flatMap(f => memberNames(f, ['CHIL'], id)),
  }
}
const left  = computed(() => facts(fromId.value))
const right = computed(() => facts(toId.value))

const SEX = { M: '♂', F: '♀', X: '⚧' }
/** Zeilen: [Beschriftung, links (Liste), rechts (Liste), abweichend?] */
const rows = computed(() => {
  const a = left.value, b = right.value
  if (!a || !b) return []
  const list = (x, y) => {
    const xs = new Set(x.map(norm)), ys = new Set(y.map(norm))
    return x.length > 0 && y.length > 0 && ![...xs].some(v => ys.has(v))   // nichts gemeinsam
  }
  const out = [
    { label: t('person.mergeCompare.names'), a: a.names, b: b.names, diff: list(a.names, b.names) },
    { label: t('person.mergeCompare.sex'), a: [SEX[a.sex] ?? '?'], b: [SEX[b.sex] ?? '?'],
      diff: !!SEX[a.sex] && !!SEX[b.sex] && a.sex !== b.sex },
  ]
  const types = [...new Set([...Object.keys(a.byType), ...Object.keys(b.byType)])]
    .sort((x, y) => ((ORDER.indexOf(x) + 1) || 99) - ((ORDER.indexOf(y) + 1) || 99))
  for (const ty of types) {
    const ea = a.byType[ty] ?? [], eb = b.byType[ty] ?? []
    // bei Geburt, Taufe, Tod …: verschiedene Daten bleiben nach dem Zusammenführen getrennt stehen
    const dates = es => es.map(e => norm(e.event_date)).filter(Boolean)
    const diff = SINGLE.includes(ty) && dates(ea).length > 0 && dates(eb).length > 0 && !dates(ea).some(d => dates(eb).includes(d))
    out.push({ label: eventLabel(ty), a: ea.map(eventText), b: eb.map(eventText), diff })
  }
  out.push(
    { label: t('person.mergeCompare.parents'), a: a.parents, b: b.parents, diff: list(a.parents, b.parents) },
    { label: t('person.mergeCompare.partners'), a: a.partners, b: b.partners, diff: list(a.partners, b.partners) },
    { label: t('person.mergeCompare.children'), a: a.children, b: b.children, diff: false },
  )
  if (a.notes || b.notes) out.push({ label: t('person.mergeCompare.notes'), a: a.notes ? [a.notes] : [], b: b.notes ? [b.notes] : [], diff: false })
  return out
})
const diffCount = computed(() => rows.value.filter(r => r.diff).length)
const title = id => {
  const p = data.value[id]?.person
  return p ? (nameLabel(p.names?.[0] ?? {}) || t('person.unnamed')) + ' · #' + id : '#' + id
}

const close = () => emit('update:visible', false)
</script>

<template>
  <Dialog :visible="visible" modal :header="t('person.mergeCompare.title')" :style="{ width: 'min(60rem, 96vw)' }"
    :content-style="{ maxHeight: '75vh', overflow: 'auto' }" @update:visible="v => emit('update:visible', v)">
    <p v-if="loading" class="muted"><i class="pi pi-spin pi-spinner" /> {{ t('person.mergeCompare.loading') }}</p>
    <p v-else-if="error" class="alert alert-error">{{ error }}</p>
    <template v-else-if="left && right">
      <div class="merge-compare-wrap">
        <table class="merge-compare">
          <thead>
            <tr>
              <th />
              <th>
                <span class="merge-compare-role merge-compare-gone">{{ t('person.mergeCompare.gone') }}</span>
                <div>{{ title(fromId) }}</div>
              </th>
              <th>
                <span class="merge-compare-role merge-compare-stays">{{ t('person.mergeCompare.stays') }}</span>
                <div>{{ title(toId) }}</div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in rows" :key="r.label" :class="{ 'merge-compare-diff': r.diff }">
              <th scope="row">{{ r.label }} <i v-if="r.diff" class="pi pi-exclamation-triangle" :title="t('person.mergeCompare.diffHint')" /></th>
              <td><div v-for="(v, i) in r.a" :key="i">{{ v }}</div><span v-if="!r.a.length" class="muted">–</span></td>
              <td><div v-for="(v, i) in r.b" :key="i">{{ v }}</div><span v-if="!r.b.length" class="muted">–</span></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="diffCount" class="merge-compare-note"><i class="pi pi-exclamation-triangle" /> {{ t('person.mergeCompare.diffNote', { n: diffCount }) }}</p>
      <p class="field-hint">{{ t('person.mergeCompare.explain') }}</p>
    </template>
    <template #footer>
      <Button :label="t('person.mergeCompare.swap')" icon="pi pi-arrow-right-arrow-left" severity="secondary" text
        :disabled="loading || busy" @click="swapped = !swapped" />
      <span class="merge-compare-spacer" />
      <Button :label="t('action.cancel')" severity="secondary" text @click="close" />
      <Button :label="t('person.merge')" icon="pi pi-check" severity="danger" :loading="busy" :disabled="loading || !!error || !left || !right"
        @click="emit('confirm', { from: fromId, to: toId })" />
    </template>
  </Dialog>
</template>

<style scoped>
.merge-compare-wrap { overflow-x: auto; }
.merge-compare { width: 100%; border-collapse: collapse; font-size: .88rem; }
.merge-compare th, .merge-compare td { text-align: left; vertical-align: top; padding: .35rem .5rem; border-bottom: 1px solid var(--color-border); }
.merge-compare thead th { font-weight: 600; }
.merge-compare tbody th { font-weight: 500; color: var(--color-muted); white-space: nowrap; width: 9rem; }
.merge-compare td { width: 45%; }
.merge-compare-diff td, .merge-compare-diff th { background: color-mix(in srgb, var(--color-warning, #d97706) 12%, transparent); }
.merge-compare-diff th .pi { color: var(--color-warning, #d97706); font-size: .8rem; }
.merge-compare-role { display: inline-block; font-size: .7rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em;
  padding: .05rem .4rem; border-radius: 999px; margin-bottom: .2rem; }
.merge-compare-gone  { background: var(--color-surface-alt); color: var(--color-muted); }
.merge-compare-stays { background: var(--color-primary-soft); color: var(--color-primary); }
.merge-compare-note { color: var(--color-warning, #d97706); margin: .6rem 0 .2rem; font-size: .88rem; }
.merge-compare-spacer { flex: 1; }
</style>
