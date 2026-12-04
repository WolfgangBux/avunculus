<script setup>
// Fächerdiagramm: die Hauptperson in der Mitte, Vorfahren als Ringe darum (je Generation doppelt so viele Felder,
// väterliche Seite links), Nachkommen als Ringe mit Feldern nach der Zahl ihrer Nachkommen, oder beides:
// Vorfahren oben, Nachkommen unten. Ein Klick stellt eine Person in die Mitte. Daten: GET /pedigree.
import { ref, computed, watch } from 'vue'
import Select from 'openvue/select'
import SelectButton from 'openvue/selectbutton'
import Button from 'openvue/button'
import PersonPicker from './PersonPicker.vue'
import { fetchPedigree } from '../api/families.js'
import { currentTreeId } from '../trees.js'
import { t } from '../i18n/index.js'
import { nameParts, nameLabel, lifeSpan } from '../format.js'
import { dateKey } from '../gedcom.js'

const rootId = defineModel('rootId', { default: null })   // Person in der Mitte (steht in der Adresse)
const props = defineProps({
  fallbackId: { type: Number, default: null },   // ohne Auswahl: Hauptperson des Stammbaums bzw. Startperson
})
const emit = defineEmits(['open-person'])

// ── Einstellungen (im Browser gemerkt) ────────────────────
const PREFS_KEY = 'avunculus.fanChart'
const MODES = ['ancestors', 'descendants', 'both']
const SPANS = [180, 270, 360]
const stored = (() => { try { return JSON.parse(localStorage.getItem(PREFS_KEY) ?? '{}') } catch { return {} } })()
const mode        = ref(MODES.includes(stored.mode) ? stored.mode : 'ancestors')
const generations = ref(stored.generations >= 2 && stored.generations <= 8 ? stored.generations : 5)
const span        = ref(SPANS.includes(stored.span) ? stored.span : 270)
watch([mode, generations, span], () => {
  try { localStorage.setItem(PREFS_KEY, JSON.stringify({ mode: mode.value, generations: generations.value, span: span.value })) } catch { /* kein Storage */ }
})
const modeOptions = computed(() => MODES.map(m => ({ value: m, label: t('fan.modes.' + m) })))
const genOptions  = Array.from({ length: 7 }, (_, i) => ({ value: i + 2, label: String(i + 2) }))
const spanOptions = SPANS.map(s => ({ value: s, label: s + '°' }))

// ── Daten ─────────────────────────────────────────────────
const data    = ref({ root: null, persons: [], families: [] })
const loading = ref(false)
const error   = ref('')
let seq = 0
async function load() {
  const id = rootId.value || props.fallbackId
  if (!currentTreeId.value) return
  const mine = ++seq
  loading.value = true
  error.value   = ''
  try {
    const gens = generations.value
    const res  = await fetchPedigree(id, mode.value === 'descendants' ? 1 : gens, mode.value === 'ancestors' ? 1 : gens)
    if (mine === seq) data.value = res
  } catch (e) {
    if (mine === seq) error.value = e?.error || t('fan.loadError')
  } finally {
    if (mine === seq) loading.value = false
  }
}
watch([() => rootId.value || props.fallbackId, mode, generations, currentTreeId], load, { immediate: true })

const byId = computed(() => new Map(data.value.persons.map(p => [Number(p.id), p])))
const center = computed(() => byId.value.get(Number(data.value.root)) ?? null)

// Eltern je Kind (erste Elternfamilie) und Kinder je Person (nach Geburt geordnet)
const relations = computed(() => {
  const parents  = new Map()
  const children = new Map()
  for (const f of data.value.families) {
    const husb = f.members.find(m => m.role === 'HUSB')?.person_id ?? null
    const wife = f.members.find(m => m.role === 'WIFE')?.person_id ?? null
    const kids = f.members.filter(m => m.role === 'CHIL').map(m => m.person_id)
    for (const k of kids) if (!parents.has(k)) parents.set(k, { father: husb, mother: wife })
    for (const p of [husb, wife]) {
      if (p == null) continue
      const list = children.get(p) ?? []
      for (const k of kids) if (!list.includes(k)) list.push(k)
      children.set(p, list)
    }
  }
  const born = id => dateKey(byId.value.get(id)?.birth_date) ?? Infinity
  for (const list of children.values()) list.sort((a, b) => born(a) - born(b))
  return { parents, children }
})

// ── Geometrie ─────────────────────────────────────────────
// Winkel in Grad, 0 = rechts, im Uhrzeigersinn (SVG). Ringe: innen breit genug für quer laufende Namen,
// außen breiter für Namen entlang des Radius.
const R0 = 66
const ringWidth = g => (g <= 3 ? 80 : 108)
const radius = g => { let r = R0; for (let i = 1; i <= g; i++) r += ringWidth(i); return r }
const rad = a => a * Math.PI / 180
const pt  = (r, a) => [r * Math.cos(rad(a)), r * Math.sin(rad(a))]

const segments = computed(() => {
  const out = []
  const gens = generations.value
  const rootPid = Number(data.value.root)
  if (!rootPid) return out
  const seg = (pid, g, a0, a1, side) => out.push({ key: `${side}${g}:${a0.toFixed(3)}`, pid, g, a0, a1, r0: radius(g - 1), r1: radius(g) })

  // Vorfahren: Vater in die erste, Mutter in die zweite Hälfte; fehlende Eltern als leeres Feld
  function ancestors(pid, g, a0, a1) {
    if (g > gens) return
    const par = relations.value.parents.get(pid)
    const mid = (a0 + a1) / 2
    for (const [p, b0, b1] of [[par?.father ?? null, a0, mid], [par?.mother ?? null, mid, a1]]) {
      seg(p, g, b0, b1, 'a')
      if (p != null) ancestors(p, g + 1, b0, b1)
    }
  }
  // Nachkommen: Felder nach der Zahl der Nachkommen in der äußersten gezeigten Generation
  const weights = new Map()
  const weight = (pid, g) => {
    const key = pid + ':' + g
    if (!weights.has(key)) {
      const kids = g < gens ? relations.value.children.get(pid) ?? [] : []
      weights.set(key, Math.max(1, kids.reduce((s, k) => s + weight(k, g + 1), 0)))
    }
    return weights.get(key)
  }
  function descendants(pid, g, a0, a1) {
    if (g > gens) return
    const kids = relations.value.children.get(pid) ?? []
    const total = kids.reduce((s, k) => s + weight(k, g), 0)
    let a = a0
    for (const k of kids) {
      const b = a + (a1 - a0) * weight(k, g) / total
      seg(k, g, a, b, 'd')
      descendants(k, g + 1, a, b)
      a = b
    }
  }

  if (mode.value === 'ancestors')   ancestors(rootPid, 1, -90 - span.value / 2, -90 + span.value / 2)
  if (mode.value === 'descendants') descendants(rootPid, 1, 90 + span.value / 2, 90 - span.value / 2)
  if (mode.value === 'both') {
    ancestors(rootPid, 1, -180, 0)     // oben, von links nach rechts
    descendants(rootPid, 1, 180, 0)    // unten, von links nach rechts
  }
  return out
})

/** Ringausschnitt als SVG-Pfad */
function arcPath(s) {
  let lo = Math.min(s.a0, s.a1), hi = Math.max(s.a0, s.a1)
  if (hi - lo >= 359.99) hi = lo + 359.99
  const large = hi - lo > 180 ? 1 : 0
  const [x1, y1] = pt(s.r1, lo), [x2, y2] = pt(s.r1, hi), [x3, y3] = pt(s.r0, hi), [x4, y4] = pt(s.r0, lo)
  return `M${x1},${y1} A${s.r1},${s.r1} 0 ${large} 1 ${x2},${y2} L${x3},${y3} A${s.r0},${s.r0} 0 ${large} 0 ${x4},${y4} Z`
}

const shorten = (text, width, fs) => {
  const max = Math.max(1, Math.floor(width / (fs * 0.56)))
  return text.length <= max ? text : text.slice(0, Math.max(1, max - 1)) + '…'
}
const personLines = p => {
  if (!p) return []
  const n = nameParts(p)
  return [n.given, n.surname, p.private ? '' : lifeSpan(p)].filter(Boolean)
}

/** Beschriftung eines Felds: quer (breite Felder innen) oder entlang des Radius (schmale Felder außen) */
function label(s) {
  const lines = personLines(byId.value.get(Number(s.pid)))
  if (!lines.length) return null
  const lo = Math.min(s.a0, s.a1), hi = Math.max(s.a0, s.a1)
  const mid = (lo + hi) / 2
  const thick = s.r1 - s.r0
  const rMid = (s.r0 + s.r1) / 2
  const arcInner = rad(hi - lo) * (s.r0 + thick * 0.25)
  const across = arcInner >= thick * 0.9
  const [w, h] = across ? [arcInner * 0.92, thick - 8] : [thick - 10, rad(hi - lo) * (s.r0 + 4) * 0.92]
  const norm = ((mid % 360) + 360) % 360
  let rotate
  if (across) rotate = norm > 0 && norm < 180 ? mid - 90 : mid + 90       // unten: Schrift nicht kopfüber
  else        rotate = norm > 90 && norm < 270 ? mid + 180 : mid          // links: von außen nach innen lesen
  for (let n = lines.length; n >= 1; n--) {
    const fs = Math.min(12, h / (n * 1.18))
    if (fs < 6.5) continue
    const [x, y] = pt(rMid, mid)
    return {
      x, y, rotate, fs,
      lines: lines.slice(0, n).map((l, i) => ({ text: shorten(l, w, fs), dy: (i - (n - 1) / 2) * fs * 1.15 })),
    }
  }
  return null
}
const drawn = computed(() => segments.value.map(s => ({ ...s, path: arcPath(s), label: s.pid != null ? label(s) : null })))

// Ausschnitt: alle Ringe samt Mitte
const viewBox = computed(() => {
  // mindestens so groß wie der erste Ring, damit die Mitte allein nicht riesig erscheint
  const r1 = radius(1)
  let minX = -r1, maxX = r1, minY = -r1, maxY = r1
  for (const s of segments.value) {
    const lo = Math.min(s.a0, s.a1), hi = Math.max(s.a0, s.a1)
    for (let a = lo; a <= hi + 0.001; a += Math.max(1, (hi - lo) / 12)) {
      const [x, y] = pt(s.r1, Math.min(a, hi))
      minX = Math.min(minX, x); maxX = Math.max(maxX, x); minY = Math.min(minY, y); maxY = Math.max(maxY, y)
    }
  }
  const pad = 8
  return `${minX - pad} ${minY - pad} ${maxX - minX + 2 * pad} ${maxY - minY + 2 * pad}`
})

const centerLines = computed(() => personLines(center.value).map((l, i, all) => ({
  text: shorten(l, 2 * R0 - 14, i === 0 ? 13 : 11.5), dy: (i - (all.length - 1) / 2) * 15, strong: i < 2,
})))
const fill = p => p ? 'sex-' + (['M', 'F', 'X'].includes(p.sex) ? p.sex : 'U') : 'fan-empty'
const tooltip = p => p ? [nameLabel(p), lifeSpan(p)].filter(Boolean).join(' · ') : t('fan.unknown')
function recenter(pid) {
  if (pid == null) return
  if (Number(pid) === Number(data.value.root)) emit('open-person', Number(pid))
  else rootId.value = Number(pid)
}
const empty = computed(() => !loading.value && !error.value && !center.value)
const noDescendants = computed(() => mode.value === 'descendants' && center.value && !loading.value && !segments.value.length)
</script>

<template>
  <div class="stats-page fan-page">
    <div class="stats-head">
      <h1 class="stats-title">{{ t('fan.title') }}</h1>
      <i v-if="loading" class="pi pi-spin pi-spinner muted" />
    </div>

    <div class="card fan-toolbar">
      <PersonPicker class="fan-root" :model-value="center ? Number(center.id) : ''" :label="center ? nameLabel(center) : ''"
        :placeholder="t('person.search.placeholder')" @update:model-value="v => v && (rootId = Number(v))" />
      <SelectButton v-model="mode" :options="modeOptions" option-label="label" option-value="value" :allow-empty="false" size="small" />
      <label class="fan-field">{{ t('fan.generations') }}
        <Select v-model="generations" :options="genOptions" option-label="label" option-value="value" size="small" />
      </label>
      <label v-if="mode !== 'both'" class="fan-field">{{ t('fan.span') }}
        <Select v-model="span" :options="spanOptions" option-label="label" option-value="value" size="small" />
      </label>
      <Button v-if="center" :label="t('fan.open')" icon="pi pi-user" size="small" outlined class="fan-open"
        @click="emit('open-person', Number(center.id))" />
    </div>
    <p class="stats-sub fan-hint">{{ t('fan.hint') }}</p>

    <p v-if="error" class="card alert">{{ error }}</p>
    <p v-else-if="empty" class="card field-hint">{{ t('fan.empty') }}</p>

    <div v-else-if="center" class="card fan-card">
      <p v-if="noDescendants" class="field-hint fan-none">{{ t('fan.noDescendants') }}</p>
      <svg class="fan-svg" :viewBox="viewBox" role="img" :aria-label="t('fan.title') + ': ' + nameLabel(center)">
        <g v-for="s in drawn" :key="s.key" :class="['fan-seg', fill(byId.get(Number(s.pid))), { 'fan-click': s.pid != null }]"
          @click="recenter(s.pid)">
          <title>{{ tooltip(byId.get(Number(s.pid))) }}</title>
          <path :d="s.path" />
          <text v-if="s.label" :transform="`translate(${s.label.x},${s.label.y}) rotate(${s.label.rotate})`"
            :font-size="s.label.fs" text-anchor="middle" dominant-baseline="central">
            <tspan v-for="(l, i) in s.label.lines" :key="i" x="0" :y="l.dy" :font-weight="i === 0 ? 600 : 400">{{ l.text }}</tspan>
          </text>
        </g>
        <g :class="['fan-seg', 'fan-center', 'fan-click', fill(center)]" @click="emit('open-person', Number(center.id))">
          <title>{{ tooltip(center) }} – {{ t('fan.open') }}</title>
          <circle :r="R0" />
          <text text-anchor="middle" dominant-baseline="central">
            <tspan v-for="(l, i) in centerLines" :key="i" x="0" :y="l.dy" :font-size="l.strong ? 13 : 11.5" :font-weight="i === 0 ? 700 : 500">{{ l.text }}</tspan>
          </text>
        </g>
      </svg>
    </div>
  </div>
</template>

<style scoped>
.fan-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem 1rem; margin: 0; }
.fan-root { flex: 1; min-width: 14rem; max-width: 24rem; }
.fan-field { display: flex; align-items: center; gap: .4rem; font-size: .85rem; color: var(--color-muted); }
.fan-open { margin-left: auto; }
.fan-hint { margin: -.6rem 0 0; }
.fan-card { margin: 0; padding: .5rem; display: flex; flex-direction: column; align-items: center; }
.fan-none { margin: .5rem 0 0; }
.fan-svg { width: 100%; max-height: calc(100vh - 16rem); min-height: 22rem; display: block; }
.fan-seg path, .fan-seg circle { fill: var(--sex-bg, var(--sex-u-bg)); stroke: var(--color-surface); stroke-width: 1.5; transition: filter .12s; }
.fan-seg text { fill: var(--color-text); pointer-events: none; font-family: inherit; }
.fan-empty path { fill: var(--color-surface-alt); stroke: var(--color-border); stroke-dasharray: 3 3; }
.fan-click { cursor: pointer; }
.fan-click:hover path, .fan-click:hover circle { filter: brightness(.93); }
.fan-center circle { stroke: var(--sex-fg, var(--sex-u-fg)); stroke-width: 2.5; }
</style>
