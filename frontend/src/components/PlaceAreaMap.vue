<script setup>
// Karte in der Ortsansicht: der Ort und alle Unterorte (alle Ebenen) mit Koordinaten, dazu ein ungefährer Umriss des
// Gebiets – eine eng anliegende (konkave) Hülle mit schmalem Rand (areaHull.js; bei einem einzelnen Punkt keiner).
// Kräftig: Unterorte mit Ereignissen in diesem Stammbaum; blass: übrige. Klick auf einen Unterort öffnet ihn.
// Der Ort selbst kommt aus den Formularfeldern (lat/lon) und ist beim Bearbeiten verschiebbar; hat er noch keine
// Koordinaten, setzt ein Klick in die Karte sie. Ohne Unterorte zeigt die Karte blass die Nachbarorte (near) zur Orientierung.
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import ToggleSwitch from 'openvue/toggleswitch'
import Button from 'openvue/button'
import { t, locale } from '../i18n/index.js'
import { areaOutline } from '../areaHull.js'

const props = defineProps({
  placeId:  { type: Number, required: true },
  name:     { type: String, default: '' },
  points:   { type: Array, default: () => [] },   // [[id, name, lat, lon, n]] – Ort und Unterorte mit Koordinaten
  lat:      { type: [String, Number], default: '' },   // Koordinaten des Orts aus dem Formular
  lon:      { type: [String, Number], default: '' },
  near:     { type: Object, default: null },       // { bounds: [[S, W], [N, O]], points: [[id, name, lat, lon]] } – Nachbarorte
  editable: { type: Boolean, default: false },
})
const emit = defineEmits(['select', 'coords', 'next'])

// Schwarz-Weiß – dieselbe Einstellung wie bei den anderen Karten
const GRAY_KEY = 'avunculus.personMap.gray'
const gray = ref((() => { try { return localStorage.getItem(GRAY_KEY) === '1' } catch { return false } })())
watch(gray, v => { try { localStorage.setItem(GRAY_KEY, v ? '1' : '0') } catch { /* kein Storage */ } })

const el = ref(null)
let map = null, layer = null, selfMarker = null

const num = v => { const n = parseFloat(String(v ?? '').replace(',', '.')); return Number.isFinite(n) ? n : null }
const self = computed(() => {
  const la = num(props.lat), lo = num(props.lon)
  return la !== null && lo !== null && Math.abs(la) <= 90 && Math.abs(lo) <= 180 ? [la, lo] : null
})
const subs      = computed(() => props.points.filter(p => p[0] !== props.placeId))
const usedCount = computed(() => subs.value.filter(p => p[4] > 0).length)
const fmt = n => n.toLocaleString(locale.value)

const status = computed(() => {
  if (props.editable && !self.value) return t('place.area.clickToSet', { name: props.name })
  if (props.editable) return t(subs.value.length ? 'place.area.dragToMoveSubs' : 'place.area.dragToMove')
  return subs.value.length ? t('place.area.summary', { n: fmt(subs.value.length), used: fmt(usedCount.value) }) : ''
})

const css = (name, fallback) => getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback
const round = v => Math.round(v * 1e6) / 1e6

// ── Zeichnen ──────────────────────────────────────────────
function drawSubs() {
  layer?.remove()
  layer = L.featureGroup().addTo(map)
  const primary = css('--color-primary', '#e8641b'), muted = css('--color-muted', '#888'), surface = css('--color-surface', '#fff')
  const ring = areaOutline([...subs.value.map(p => [p[2], p[3]]), ...(self.value ? [self.value] : [])])
  if (ring) L.polygon(ring, { color: primary, weight: 1.5, dashArray: '6 5', fillColor: primary, fillOpacity: .06, interactive: false }).addTo(layer)
  // Nachbarorte: klein und hohl, nur zur Orientierung
  for (const [id, name, lat, lon] of props.near?.points ?? []) {
    L.circleMarker([lat, lon], { radius: 3.5, color: muted, weight: 1.5, fill: true, fillColor: surface, fillOpacity: .8 })
      .addTo(layer).bindTooltip(name, { direction: 'top', offset: [0, -4] }).on('click', () => emit('select', id))
  }
  // erst die blassen, dann die benutzten – so liegen die wichtigen oben
  for (const [id, name, lat, lon, n] of [...subs.value].sort((a, b) => (a[4] > 0) - (b[4] > 0))) {
    L.circleMarker([lat, lon], { radius: n ? 5 : 3.5, color: n ? surface : muted, weight: 1, fillColor: n ? primary : muted, fillOpacity: n ? .9 : .45 })
      .addTo(layer)
      .bindTooltip(name + (n ? ` · ${t('place.area.events', { n: fmt(n) })}` : ''), { direction: 'top', offset: [0, -4] })
      .on('click', () => emit('select', id))
  }
  return ring
}

function drawSelf() {
  if (!self.value) { selfMarker?.remove(); selfMarker = null; return }
  if (selfMarker) { selfMarker.setLatLng(self.value); selfMarker.dragging?.[props.editable ? 'enable' : 'disable'](); return }
  selfMarker = L.marker(self.value, {
    draggable: props.editable, keyboard: false, zIndexOffset: 1000,
    icon: L.divIcon({ className: 'place-area-self', iconSize: [20, 20], iconAnchor: [10, 10] }),
  }).addTo(map)
  selfMarker.bindTooltip(() => props.name, { direction: 'top', offset: [0, -10] })
  selfMarker.on('dragend', () => { const p = selfMarker.getLatLng(); emit('coords', round(p.lat), round(p.lng)) })
}

// ganz neu zeichnen und einpassen (anderer Ort, andere Unterorte)
function redraw() {
  if (!map) return
  selfMarker?.remove(); selfMarker = null
  const ring = drawSubs()
  drawSelf()
  if (ring) map.fitBounds(L.latLngBounds(ring), { padding: [12, 12], maxZoom: 15 })
  else if (self.value) map.setView(self.value, 13)
  else if (subs.value.length) map.setView([subs.value[0][2], subs.value[0][3]], 13)
  else if (props.near) map.fitBounds(L.latLngBounds(props.near.bounds), { padding: [20, 20], maxZoom: 13 })
  else map.setView([30, 10], 2)
}

onMounted(() => {
  // Mausrad zoomt, sobald der Mauszeiger über der Karte steht (wie bei den anderen Karten)
  map = L.map(el.value, { scrollWheelZoom: true, worldCopyJump: true })
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 18,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
  }).addTo(map)
  // ohne Koordinaten: Klick in die Karte setzt sie (mit Koordinaten nur Verschieben – kein versehentliches Überschreiben)
  map.on('click', e => { if (props.editable && !self.value) emit('coords', round(e.latlng.lat), round(e.latlng.lng)) })
  redraw()
})
onBeforeUnmount(() => { map?.remove(); map = null })
watch(() => [props.placeId, props.points, props.near], redraw)
// Koordinaten im Formular geändert: nur den eigenen Punkt und den Umriss nachziehen, Ausschnitt bleibt
watch(self, (v, old) => {
  if (!map) return
  drawSubs()
  drawSelf()
  if (v && !old && !map.getBounds().contains(v)) map.panTo(v)
})
watch(() => props.editable, () => drawSelf())
</script>

<template>
  <div class="place-area-map">
    <div class="place-area-tools">
      <span :class="['muted', { 'place-area-cta': editable && !self }]">
        <i v-if="editable && !self" class="pi pi-map-marker" /> {{ status }}
      </span>
      <Button v-if="editable" :label="t('place.area.next')" icon="pi pi-step-forward" size="small" text class="place-area-next"
        @click="emit('next')" />
      <label class="person-map-gray map-gray-toggle">
        <ToggleSwitch v-model="gray" />
        {{ t('personMap.gray') }}
      </label>
    </div>
    <!-- Klasse für Schwarz-Weiß am umgebenden Div: am Karten-Div selbst würde Vue Leaflets eigene Klassen überschreiben -->
    <div :class="{ 'map-gray': gray, 'place-area-pick': editable && !self }">
      <div ref="el" class="map-canvas place-area-canvas" />
    </div>
    <p v-if="subs.length || near?.points?.length" class="stats-sub map-legend">
      <template v-if="subs.length">
        <span class="map-legend-item"><span class="place-area-key place-area-key-used" /> {{ t('place.area.used') }}</span>
        <span class="map-legend-item"><span class="place-area-key" /> {{ t('place.area.unused') }}</span>
        <span class="map-legend-item"><span class="place-area-key place-area-key-frame" /> {{ t('place.area.frame') }}</span>
      </template>
      <span v-if="near?.points?.length" class="map-legend-item"><span class="place-area-key place-area-key-near" /> {{ t('place.area.near') }}</span>
    </p>
  </div>
</template>

<style scoped>
.place-area-tools { display: flex; flex-wrap: wrap; align-items: center; gap: .2rem .6rem; font-size: .8rem; margin-bottom: .45rem; }
.place-area-tools > .muted { flex: 1 1 16rem; min-width: 0; }
.place-area-tools > :not(.muted) { flex-shrink: 0; white-space: nowrap; }
.place-area-cta { color: var(--color-primary); font-weight: 600; }
.place-area-tools .map-gray-toggle { margin-left: .4rem; }
.place-area-canvas { height: 360px; }
.place-area-pick :deep(.leaflet-container) { cursor: crosshair; }
.place-area-key { display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; background: var(--color-muted); opacity: .5; vertical-align: middle; }
.place-area-key-used { background: var(--color-primary); opacity: .9; width: .7rem; height: .7rem; }
.place-area-key-near { background: var(--color-surface); opacity: 1; border: 1.5px solid var(--color-muted); }
.place-area-key-frame { width: 1rem; height: .6rem; border-radius: 3px; background: none; opacity: 1; border: 1.5px dashed var(--color-primary); }
:deep(.place-area-self) { border-radius: 50%; background: var(--color-primary); border: 3px solid var(--color-surface);
                          box-shadow: 0 0 0 1px var(--color-primary), 0 1px 4px rgba(0, 0, 0, .35); }
:deep(.leaflet-marker-draggable.place-area-self) { cursor: grab; }
</style>
