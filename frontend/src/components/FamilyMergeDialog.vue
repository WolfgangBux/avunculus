<script setup>
import { ref, computed, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import { fetchFamily } from '../api/families.js'
import { displayDate } from '../format.js'
import { t } from '../i18n/index.js'

/**
 * Vor dem Zusammenführen zweier Familien: beide nebeneinander (Partner, je Ereignisart, Kinder, Notizen).
 * Abweichende Angaben sind markiert. Verschiedene Partner (bzw. eine Person in beiden in verschiedenen Rollen)
 * verhindern das Zusammenführen – das meldet der Dialog gleich und sperrt den Knopf (das Backend lehnt es ebenso ab).
 * emit('confirm', { from, to }) – from geht in to auf
 */
const props = defineProps({
  visible:  Boolean,
  sourceId: { type: Number, default: null },
  targetId: { type: Number, default: null },
  busy:     Boolean,
})
const emit = defineEmits(['update:visible', 'confirm'])

const SINGLE = ['MARR', 'DIV', 'ANUL']
const ORDER  = ['ENGA', 'MARB', 'MARC', 'MARL', 'MARS', 'MARR', 'RESI', 'CENS', 'DIV', 'DIVF', 'ANUL', 'NCHI', 'EVEN', 'SLGS']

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
    const [a, b] = await Promise.all([fetchFamily(props.sourceId), fetchFamily(props.targetId)])
    data.value = { [props.sourceId]: a, [props.targetId]: b }
  } catch (e) {
    error.value = e?.error ?? e?.message ?? String(e)
  } finally {
    loading.value = false
  }
}, { immediate: true })

const eventLabel = type => {
  const key = 'family.eventTypes.' + type
  const l = t(key)
  return l === key ? type : l.replace(/\s*\([A-Z]+\)$/, '')
}
const shortPlace = p => (p ?? '').split(',')[0].trim()
const eventText = e => [e.event_date && displayDate(e.event_date), e.event_value, shortPlace(e.event_place)].filter(Boolean).join(' · ') || '–'
const norm = s => (s ?? '').toString().trim().replace(/\s+/g, ' ').toUpperCase()
const life = m => [m.birth_date && '* ' + displayDate(m.birth_date), m.death_date && '† ' + displayDate(m.death_date)].filter(Boolean).join(' ')
const memberText = m => m.display_name + (life(m) ? ` (${life(m)})` : '')

const fam = id => data.value[id] ?? null
const membersOf = (f, role) => (f?.members ?? []).filter(m => m.role === role)

/** Warum die beiden nicht zusammengeführt werden können (null = geht) */
const blocker = computed(() => {
  const a = fam(fromId.value), b = fam(toId.value)
  if (!a || !b) return null
  for (const role of ['HUSB', 'WIFE']) {
    const pa = membersOf(a, role).map(m => Number(m.person_id)), pb = membersOf(b, role).map(m => Number(m.person_id))
    if (pa.length && pb.length && !pa.some(id => pb.includes(id))) return t('family.mergeCompare.differentPartners')
  }
  for (const ma of a.members) for (const mb of b.members) {
    if (Number(ma.person_id) === Number(mb.person_id) && ma.role !== mb.role) return t('family.mergeCompare.differentRoles')
  }
  return null
})

const rows = computed(() => {
  const a = fam(fromId.value), b = fam(toId.value)
  if (!a || !b) return []
  const partnerRow = (role, label) => {
    const ma = membersOf(a, role), mb = membersOf(b, role)
    const diff = ma.length > 0 && mb.length > 0 && !ma.some(x => mb.some(y => Number(y.person_id) === Number(x.person_id)))
    return { label, a: ma.map(memberText), b: mb.map(memberText), diff }
  }
  const out = [partnerRow('HUSB', t('family.mergeCompare.husband')), partnerRow('WIFE', t('family.mergeCompare.wife'))]
  const byType = f => { const o = {}; for (const e of f.events ?? []) (o[e.event_type] ??= []).push(e); return o }
  const ta = byType(a), tb = byType(b)
  const types = [...new Set([...Object.keys(ta), ...Object.keys(tb)])]
    .sort((x, y) => ((ORDER.indexOf(x) + 1) || 99) - ((ORDER.indexOf(y) + 1) || 99))
  for (const ty of types) {
    const ea = ta[ty] ?? [], eb = tb[ty] ?? []
    const dates = es => es.map(e => norm(e.event_date)).filter(Boolean)
    const diff = SINGLE.includes(ty) && dates(ea).length > 0 && dates(eb).length > 0 && !dates(ea).some(d => dates(eb).includes(d))
    out.push({ label: eventLabel(ty), a: ea.map(eventText), b: eb.map(eventText), diff })
  }
  out.push({ label: t('family.mergeCompare.children'), a: membersOf(a, 'CHIL').map(memberText), b: membersOf(b, 'CHIL').map(memberText), diff: false })
  if ((a.notes ?? '').trim() || (b.notes ?? '').trim()) {
    out.push({ label: t('family.mergeCompare.notes'), a: a.notes?.trim() ? [a.notes.trim()] : [], b: b.notes?.trim() ? [b.notes.trim()] : [], diff: false })
  }
  return out
})
const diffCount = computed(() => rows.value.filter(r => r.diff).length)
const title = id => {
  const f = fam(id)
  const names = (f?.members ?? []).filter(m => m.role !== 'CHIL').map(m => m.display_name).join(' ⚭ ')
  return (names || t('family.mergeCompare.noPartners')) + ' · #' + id
}
const close = () => emit('update:visible', false)
</script>

<template>
  <Dialog :visible="visible" modal :header="t('family.mergeCompare.title')" :style="{ width: 'min(60rem, 96vw)' }"
    :content-style="{ maxHeight: '75vh', overflow: 'auto' }" @update:visible="v => emit('update:visible', v)">
    <p v-if="loading" class="muted"><i class="pi pi-spin pi-spinner" /> {{ t('family.mergeCompare.loading') }}</p>
    <p v-else-if="error" class="alert alert-error">{{ error }}</p>
    <template v-else-if="fam(fromId) && fam(toId)">
      <div class="merge-compare-wrap">
        <table class="merge-compare">
          <thead>
            <tr>
              <th />
              <th><span class="merge-compare-role merge-compare-gone">{{ t('person.mergeCompare.gone') }}</span><div>{{ title(fromId) }}</div></th>
              <th><span class="merge-compare-role merge-compare-stays">{{ t('person.mergeCompare.stays') }}</span><div>{{ title(toId) }}</div></th>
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
      <p v-if="blocker" class="alert alert-error merge-compare-block"><i class="pi pi-ban" /> {{ blocker }}</p>
      <p v-else-if="diffCount" class="merge-compare-note"><i class="pi pi-exclamation-triangle" /> {{ t('family.mergeCompare.diffNote', { n: diffCount }) }}</p>
      <p class="field-hint">{{ t('family.mergeCompare.explain') }}</p>
    </template>
    <template #footer>
      <Button :label="t('person.mergeCompare.swap')" icon="pi pi-arrow-right-arrow-left" severity="secondary" text
        :disabled="loading || busy" @click="swapped = !swapped" />
      <span class="merge-compare-spacer" />
      <Button :label="t('action.cancel')" severity="secondary" text @click="close" />
      <Button :label="t('family.merge')" icon="pi pi-check" severity="danger" :loading="busy"
        :disabled="loading || !!error || !!blocker || !fam(fromId) || !fam(toId)" @click="emit('confirm', { from: fromId, to: toId })" />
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
.merge-compare-block { margin: .6rem 0 .2rem; }
.merge-compare-spacer { flex: 1; }
</style>
