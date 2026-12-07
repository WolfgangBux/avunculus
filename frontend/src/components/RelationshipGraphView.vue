<script setup>
// Beziehungsgraph (wie in Gramps): Personen als Kästchen, Familien als kleine Knoten dazwischen, Linien von den
// Eltern zur Familie und von dort zu den Kindern. Vorfahren über alle Elternfamilien, daher steht ein Vorfahr bei
// Ahnenschwund nur einmal im Bild und ist markiert. Layout per Graphviz (relGraph.js), Daten: GET /graph.
// Ein Klick stellt eine Person in den Mittelpunkt, ein Klick auf die Hauptperson öffnet sie, ein Klick auf eine
// Familie öffnet die Familie. Verschieben per Ziehen, Zoomen per Mausrad oder Knöpfe.
import { ref, computed, watch, nextTick } from 'vue'
import Select from 'openvue/select'
import SelectButton from 'openvue/selectbutton'
import Checkbox from 'openvue/checkbox'
import Button from 'openvue/button'
import PersonPicker from './PersonPicker.vue'
import { fetchGraph } from '../api/families.js'
import { currentTreeId } from '../trees.js'
import { t } from '../i18n/index.js'
import { nameLabel, lifeSpan, sexClass } from '../format.js'
import { ancestorPaths, buildDot, layoutGraph, renderSvg, personLines, marriageYear, FAMILY_DOT } from '../relGraph.js'

const rootId = defineModel('rootId', { default: null })   // Hauptperson (steht in der Adresse)
const props = defineProps({
  fallbackId: { type: Number, default: null },   // ohne Auswahl: Hauptperson des Stammbaums bzw. Startperson
})
const emit = defineEmits(['open-person', 'open-family'])

// ── Einstellungen (im Browser gemerkt) ────────────────────
const PREFS_KEY = 'avunculus.relGraph'
const stored = (() => { try { return JSON.parse(localStorage.getItem(PREFS_KEY) ?? '{}') } catch { return {} } })()
const inRange = (v, d) => (Number.isInteger(v) && v >= 0 && v <= 12 ? v : d)
const ancestors   = ref(inRange(stored.ancestors, 4))
const descendants = ref(inRange(stored.descendants, 2))
const collateral  = ref(!!stored.collateral)
const direction   = ref(stored.direction === 'LR' ? 'LR' : 'TB')
watch([ancestors, descendants, collateral, direction], () => {
  try {
    localStorage.setItem(PREFS_KEY, JSON.stringify({
      ancestors: ancestors.value, descendants: descendants.value, collateral: collateral.value, direction: direction.value }))
  } catch { /* kein Storage */ }
})
const genOptions = Array.from({ length: 13 }, (_, i) => ({ value: i, label: String(i) }))
const directionOptions = computed(() => [
  { value: 'TB', label: t('relGraph.directions.TB') },
  { value: 'LR', label: t('relGraph.directions.LR') },
])

// ── Daten und Layout ──────────────────────────────────────
const data    = ref({ root: null, truncated: false, limit: 0, persons: [], families: [] })
const layout  = ref(null)
const loading = ref(false)
const error   = ref('')
let seq = 0
async function load() {
  if (!currentTreeId.value) return
  const mine = ++seq
  loading.value = true
  error.value   = ''
  try {
    const res = await fetchGraph(rootId.value || props.fallbackId, {
      ancestors: ancestors.value, descendants: descendants.value, collateral: collateral.value })
    if (mine !== seq) return
    data.value = res
    await relayout(mine)
  } catch (e) {
    if (mine === seq) { error.value = e?.error || t('relGraph.loadError'); layout.value = null }
  } finally {
    if (mine === seq) loading.value = false
  }
}
watch([() => rootId.value || props.fallbackId, ancestors, descendants, collateral, currentTreeId], load, { immediate: true })
watch(direction, async () => {
  const mine = ++seq
  loading.value = true
  try { await relayout(mine) } catch (e) { if (mine === seq) error.value = e?.message || t('relGraph.loadError') } finally { if (mine === seq) loading.value = false }
})

const byId   = computed(() => new Map(data.value.persons.map(p => [Number(p.id), p])))
const famById = computed(() => new Map(data.value.families.map(f => [Number(f.id), f])))
const center = computed(() => byId.value.get(Number(data.value.root)) ?? null)
const implex = computed(() => center.value ? ancestorPaths(Number(data.value.root), byId.value, data.value.families) : new Map())
const implexCount = computed(() => [...implex.value.values()].filter(n => n > 1).length)
const dot = computed(() => center.value ? buildDot(data.value, { direction: direction.value, implex: implex.value }) : '')

async function relayout(mine) {
  if (!dot.value) { layout.value = null; return }
  await new Promise(r => setTimeout(r, 20))   // Ladeanzeige zeichnen lassen, das Layout blockiert kurz
  const l = await layoutGraph(dot.value)
  if (mine !== seq) return
  layout.value = l
  await nextTick()
  fit(true)
}

// Knoten zum Zeichnen
const personNodes = computed(() => {
  const l = layout.value
  if (!l) return []
  const out = []
  for (const [name, n] of l.nodes) {
    if (name[0] !== 'p') continue
    const p = byId.value.get(Number(name.slice(1)))
    if (!p) continue
    const [given, surname, span] = personLines(p)
    out.push({ key: name, p, ...n, given, surname, span,
      root: Number(p.id) === Number(data.value.root), paths: implex.value.get(Number(p.id)) ?? 0 })
  }
  return out
})
const familyNodes = computed(() => {
  const l = layout.value
  if (!l) return []
  const out = []
  for (const [name, n] of l.nodes) {
    if (name[0] !== 'f') continue
    const f = famById.value.get(Number(name.slice(1)))
    if (f) out.push({ key: name, f, ...n, year: marriageYear(f) })
  }
  return out
})

const shorten = (text, max) => (text && text.length > max ? text.slice(0, max - 1) + '…' : text)
const tooltip = n => {
  const parts = [nameLabel(n.p), lifeSpan(n.p)].filter(Boolean)
  if (n.paths > 1) parts.push(t('relGraph.implexTimes', { n: n.paths }))
  return parts.join(' · ')
}
const familyTooltip = f => {
  const names = f.members.filter(m => m.role !== 'CHIL').map(m => byId.value.get(m.person_id)).filter(Boolean).map(nameLabel)
  const year = marriageYear(f)
  return [names.join(' ⚭ '), year].filter(Boolean).join(' · ')
}

// ── Verschieben und Zoomen ────────────────────────────────
const box  = ref(null)
const view = ref({ x: 0, y: 0, k: 1 })
const PAD = 24
const READABLE = 0.75   // kleinster Maßstab, bei dem die Namen noch gut lesbar sind
/** Ganzen Graphen zeigen; mit readable nur, wenn er dabei lesbar bleibt – sonst die Hauptperson in die Mitte */
function fit(readable = false) {
  const l = layout.value, el = box.value
  if (!l || !el) return
  const w = el.clientWidth, h = el.clientHeight
  const k = Math.min(1.2, (w - 2 * PAD) / Math.max(1, l.width), (h - 2 * PAD) / Math.max(1, l.height))
  if (readable && k < READABLE) {
    const r = l.nodes.get('p' + data.value.root)
    // Hauptperson waagrecht mittig, senkrecht im unteren Drittel (darüber stehen die Vorfahren)
    view.value = { k: READABLE, x: w / 2 - (r?.x ?? l.width / 2) * READABLE, y: h * 0.62 - (r?.y ?? l.height / 2) * READABLE }
    return
  }
  view.value = { k, x: (w - l.width * k) / 2, y: (h - l.height * k) / 2 }
}
function zoomAt(factor, cx, cy) {
  const v = view.value
  const k = Math.min(3, Math.max(0.05, v.k * factor))
  const f = k / v.k
  view.value = { k, x: cx - (cx - v.x) * f, y: cy - (cy - v.y) * f }
}
function zoomButton(factor) {
  const el = box.value
  if (el) zoomAt(factor, el.clientWidth / 2, el.clientHeight / 2)
}
function onWheel(e) {
  const r = box.value.getBoundingClientRect()
  zoomAt(Math.exp(-e.deltaY * (e.deltaMode === 1 ? 0.05 : 0.0015)), e.clientX - r.left, e.clientY - r.top)
}
let drag = null
const moved = ref(false)
function onPointerDown(e) {
  if (e.button !== 0) return
  drag = { id: e.pointerId, sx: e.clientX, sy: e.clientY, x: view.value.x, y: view.value.y }
  moved.value = false
}
function onPointerMove(e) {
  if (!drag || e.pointerId !== drag.id) return
  const dx = e.clientX - drag.sx, dy = e.clientY - drag.sy
  if (!moved.value && Math.hypot(dx, dy) < 4) return
  if (!moved.value) box.value.setPointerCapture?.(e.pointerId)
  moved.value = true
  view.value = { ...view.value, x: drag.x + dx, y: drag.y + dy }
}
function onPointerUp() { drag = null }
const transform = computed(() => `translate(${view.value.x},${view.value.y}) scale(${view.value.k})`)

// ── Klicks ────────────────────────────────────────────────
function clickPerson(p) {
  if (moved.value) return
  if (Number(p.id) === Number(data.value.root)) emit('open-person', Number(p.id))
  else rootId.value = Number(p.id)
}
function clickFamily(f) {
  if (!moved.value) emit('open-family', Number(f.id))
}

// ── Export ────────────────────────────────────────────────
function download(text, type, ext) {
  const url = URL.createObjectURL(new Blob([text], { type }))
  const a = document.createElement('a')
  const name = center.value ? nameLabel(center.value).replace(/[^\p{L}\p{N}]+/gu, '_').replace(/^_|_$/g, '') : 'graph'
  a.href = url
  a.download = `${t('relGraph.fileName')}_${name}.${ext}`
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
const exporting = ref(false)
async function exportSvg() {
  exporting.value = true
  try { download(await renderSvg(dot.value), 'image/svg+xml', 'svg') } finally { exporting.value = false }
}
function exportDot() { download(dot.value, 'text/vnd.graphviz', 'gv') }

const empty = computed(() => !loading.value && !error.value && !center.value)
</script>

<template>
  <div class="stats-page relgraph-page">
    <div class="stats-head">
      <h1 class="stats-title">{{ t('relGraph.title') }}</h1>
      <i v-if="loading" class="pi pi-spin pi-spinner muted" />
    </div>

    <div class="card relgraph-toolbar">
      <PersonPicker class="relgraph-root" :model-value="center ? Number(center.id) : ''" :label="center ? nameLabel(center) : ''"
        :placeholder="t('person.search.placeholder')" @update:model-value="v => v && (rootId = Number(v))" />
      <label class="relgraph-field">{{ t('relGraph.ancestors') }}
        <Select v-model="ancestors" :options="genOptions" option-label="label" option-value="value" size="small" />
      </label>
      <label class="relgraph-field">{{ t('relGraph.descendants') }}
        <Select v-model="descendants" :options="genOptions" option-label="label" option-value="value" size="small" />
      </label>
      <label class="relgraph-field" :title="t('relGraph.collateralHint')">
        <Checkbox v-model="collateral" binary />{{ t('relGraph.collateral') }}
      </label>
      <SelectButton v-model="direction" :options="directionOptions" option-label="label" option-value="value" :allow-empty="false" size="small" />
      <span class="relgraph-actions">
        <Button v-if="center" :label="t('relGraph.open')" icon="pi pi-user" size="small" outlined
          @click="emit('open-person', Number(center.id))" />
        <Button v-if="layout" label="SVG" icon="pi pi-download" size="small" outlined :loading="exporting"
          :title="t('relGraph.exportSvg')" @click="exportSvg" />
        <Button v-if="layout" label="DOT" icon="pi pi-download" size="small" outlined
          :title="t('relGraph.exportDot')" @click="exportDot" />
      </span>
    </div>
    <p class="stats-sub relgraph-hint">{{ t('relGraph.hint') }}</p>

    <p v-if="error" class="card alert">{{ error }}</p>
    <p v-else-if="empty" class="card field-hint">{{ t('relGraph.empty') }}</p>

    <div v-else-if="center" class="card relgraph-card">
      <div class="relgraph-info">
        <span>{{ t('relGraph.count', { persons: data.persons.length, families: data.families.length }) }}</span>
        <span v-if="implexCount" class="relgraph-legend">
          <span class="relgraph-swatch" />{{ t('relGraph.implex', { n: implexCount }) }}
        </span>
        <span v-if="data.truncated" class="relgraph-warn"><i class="pi pi-exclamation-triangle" /> {{ t('relGraph.truncated', { n: data.limit }) }}</span>
        <span class="relgraph-zoom">
          <Button icon="pi pi-minus" size="small" text rounded :aria-label="t('relGraph.zoomOut')" :title="t('relGraph.zoomOut')" @click="zoomButton(1 / 1.25)" />
          <Button icon="pi pi-plus" size="small" text rounded :aria-label="t('relGraph.zoomIn')" :title="t('relGraph.zoomIn')" @click="zoomButton(1.25)" />
          <Button icon="pi pi-expand" size="small" text rounded :aria-label="t('relGraph.fit')" :title="t('relGraph.fit')" @click="fit()" />
        </span>
      </div>
      <div ref="box" class="relgraph-box" @wheel.prevent="onWheel" @pointerdown="onPointerDown"
        @pointermove="onPointerMove" @pointerup="onPointerUp" @pointercancel="onPointerUp">
        <svg v-if="layout" class="relgraph-svg" role="img" :aria-label="t('relGraph.title') + ': ' + nameLabel(center)">
          <g :transform="transform">
            <path v-for="(e, i) in layout.edges" :key="i" :d="e.d" :class="['relgraph-edge', { dashed: e.dashed }]" />
            <g v-for="n in familyNodes" :key="n.key" class="relgraph-family" @click="clickFamily(n.f)">
              <title>{{ familyTooltip(n.f) }}</title>
              <ellipse v-if="n.year" :cx="n.x" :cy="n.y" :rx="n.w / 2" :ry="n.h / 2" class="relgraph-marr" />
              <circle v-else :cx="n.x" :cy="n.y" :r="FAMILY_DOT / 2" class="relgraph-dot" />
              <text v-if="n.year" :x="n.x" :y="n.y" text-anchor="middle" dominant-baseline="central" font-size="8">⚭ {{ n.year }}</text>
            </g>
            <g v-for="n in personNodes" :key="n.key"
              :class="['relgraph-person', sexClass(n.p), { root: n.root, implex: n.paths > 1 }]" @click="clickPerson(n.p)">
              <title>{{ tooltip(n) }}</title>
              <rect :x="n.x - n.w / 2" :y="n.y - n.h / 2" :width="n.w" :height="n.h" rx="6" />
              <text :x="n.x" text-anchor="middle">
                <tspan :x="n.x" :y="n.y - (n.span ? 9 : 4)" font-size="9.5">{{ shorten(n.given, 26) }}</tspan>
                <tspan :x="n.x" :y="n.y + (n.span ? 3 : 8)" font-size="10" font-weight="700">{{ shorten(n.surname, 24) }}</tspan>
                <tspan v-if="n.span" :x="n.x" :y="n.y + 15" font-size="8.5" class="relgraph-span">{{ n.span }}</tspan>
              </text>
              <g v-if="n.paths > 1" class="relgraph-badge">
                <circle :cx="n.x + n.w / 2 - 2" :cy="n.y - n.h / 2 + 2" r="8" />
                <text :x="n.x + n.w / 2 - 2" :y="n.y - n.h / 2 + 2" text-anchor="middle" dominant-baseline="central" font-size="8">×{{ n.paths }}</text>
              </g>
            </g>
          </g>
        </svg>
      </div>
    </div>
  </div>
</template>

<style scoped>
.relgraph-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem 1rem; margin: 0; }
.relgraph-root { flex: 1; min-width: 14rem; max-width: 24rem; }
.relgraph-field { display: flex; align-items: center; gap: .4rem; font-size: .85rem; color: var(--color-muted); cursor: pointer; }
.relgraph-actions { display: flex; gap: .4rem; margin-left: auto; flex-wrap: wrap; }
.relgraph-hint { margin: -.6rem 0 0; }
.relgraph-card { margin: 0; padding: .5rem; display: flex; flex-direction: column; gap: .4rem; }
.relgraph-info { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem 1.2rem; font-size: .85rem; color: var(--color-muted); padding: 0 .25rem; }
.relgraph-legend { display: inline-flex; align-items: center; gap: .4rem; }
.relgraph-swatch { width: 1.4rem; height: .8rem; border: 2px dashed var(--color-primary); border-radius: 3px; }
.relgraph-warn { color: var(--color-primary-dark); }
.relgraph-zoom { margin-left: auto; display: flex; }
.relgraph-box {
  height: calc(100vh - 17rem); min-height: 24rem; overflow: hidden; position: relative;
  border-radius: 6px; background: var(--color-surface-alt); cursor: grab; touch-action: none; user-select: none;
}
.relgraph-box:active { cursor: grabbing; }
.relgraph-svg { width: 100%; height: 100%; display: block; }
.relgraph-edge { fill: none; stroke: #8a8f98; stroke-width: 1; }
.relgraph-edge.dashed { stroke-dasharray: 4 3; }
.relgraph-family { cursor: pointer; }
.relgraph-dot { fill: var(--color-primary); }
.relgraph-marr { fill: #fdebd9; stroke: var(--color-primary); stroke-width: 1; }
.relgraph-family text { fill: var(--color-text); pointer-events: none; }
.relgraph-family:hover .relgraph-dot, .relgraph-family:hover .relgraph-marr { filter: brightness(.9); }
.relgraph-person { cursor: pointer; }
.relgraph-person rect { fill: var(--sex-bg, var(--sex-u-bg)); stroke: var(--sex-fg, var(--sex-u-fg)); stroke-width: 1; transition: filter .12s; }
.relgraph-person:hover rect { filter: brightness(.94); }
.relgraph-person.root rect { stroke: var(--color-primary); stroke-width: 2.5; }
.relgraph-person.implex rect { stroke: var(--color-primary); stroke-width: 2; stroke-dasharray: 5 3; }
.relgraph-person text { fill: var(--color-text); pointer-events: none; font-family: inherit; }
.relgraph-span { fill: var(--color-muted); }
.relgraph-badge circle { fill: var(--color-primary); }
.relgraph-badge text { fill: #fff; font-weight: 700; }
</style>
