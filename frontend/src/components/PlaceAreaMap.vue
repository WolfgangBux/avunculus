<script setup>
// Karte in der Ortsansicht: der Ort und alle Unterorte (alle Ebenen) mit Koordinaten, dazu ein ungefährer Umriss des
// Gebiets – eine eng anliegende (konkave) Hülle mit schmalem Rand (areaHull.js; bei einem einzelnen Punkt keiner).
// Kräftig: Orte mit Ereignissen in diesem Stammbaum; blass: übrige. Klick auf einen Punkt öffnet den Ort.
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import ToggleSwitch from 'openvue/toggleswitch'
import { t, locale } from '../i18n/index.js'
import { areaOutline } from '../areaHull.js'

const props = defineProps({
  placeId: { type: Number, required: true },
  points:  { type: Array, default: () => [] },   // [[id, name, lat, lon, n]] – der Ort selbst (falls mit Koordinaten) zuerst
})
const emit = defineEmits(['select'])

// Schwarz-Weiß – dieselbe Einstellung wie bei den anderen Karten
const GRAY_KEY = 'avunculus.personMap.gray'
const gray = ref((() => { try { return localStorage.getItem(GRAY_KEY) === '1' } catch { return false } })())
watch(gray, v => { try { localStorage.setItem(GRAY_KEY, v ? '1' : '0') } catch { /* kein Storage */ } })

const el = ref(null)
let map = null, layer = null

const subCount = computed(() => props.points.filter(p => p[0] !== props.placeId).length)
const usedCount = computed(() => props.points.filter(p => p[4] > 0).length)
const fmt = n => n.toLocaleString(locale.value)

const css = (name, fallback) => getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback

function draw() {
  if (!map) return
  layer?.remove()
  layer = L.featureGroup().addTo(map)
  const pts = props.points
  if (!pts.length) return
  const primary = css('--color-primary', '#e8641b')
  const muted   = css('--color-muted', '#888')
  const surface = css('--color-surface', '#fff')

  const ring = areaOutline(pts.map(p => [p[2], p[3]]))
  if (ring) L.polygon(ring, { color: primary, weight: 1.5, dashArray: '6 5', fillColor: primary, fillOpacity: .06, interactive: false }).addTo(layer)

  // erst die blassen, dann die benutzten, zuletzt der Ort selbst – so liegen die wichtigen oben
  const order = [...pts].sort((a, b) => (a[0] === props.placeId) - (b[0] === props.placeId) || (a[4] > 0) - (b[4] > 0))
  for (const [id, name, lat, lon, n] of order) {
    const self = id === props.placeId
    const m = L.circleMarker([lat, lon], {
      radius: self ? 8 : n ? 5 : 3.5,
      color: self ? surface : n ? surface : muted,
      weight: self ? 2.5 : 1,
      fillColor: self || n ? primary : muted,
      fillOpacity: self || n ? .9 : .45,
    }).addTo(layer)
    m.bindTooltip(name + (n ? ` · ${t('place.area.events', { n: fmt(n) })}` : ''), { direction: 'top', offset: [0, -4] })
    if (!self) m.on('click', () => emit('select', id))
  }
  if (ring) map.fitBounds(L.latLngBounds(ring), { padding: [12, 12], maxZoom: 15 })
  else map.setView([pts[0][2], pts[0][3]], 13)
}

onMounted(() => {
  // Mausrad zoomt, sobald der Mauszeiger über der Karte steht (wie bei den anderen Karten)
  map = L.map(el.value, { scrollWheelZoom: true, worldCopyJump: true })
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 18,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
  }).addTo(map)
  draw()
})
onBeforeUnmount(() => { map?.remove(); map = null })
watch(() => [props.placeId, props.points], draw)
</script>

<template>
  <div class="place-area-map">
    <div class="place-area-tools">
      <span class="muted">
        {{ subCount ? t('place.area.summary', { n: fmt(subCount), used: fmt(usedCount) }) : t('place.area.single') }}
      </span>
      <label class="person-map-gray map-gray-toggle">
        <ToggleSwitch v-model="gray" />
        {{ t('personMap.gray') }}
      </label>
    </div>
    <!-- Klasse für Schwarz-Weiß am umgebenden Div: am Karten-Div selbst würde Vue Leaflets eigene Klassen überschreiben -->
    <div :class="{ 'map-gray': gray }">
      <div ref="el" class="map-canvas place-area-canvas" />
    </div>
    <p v-if="subCount" class="stats-sub map-legend">
      <span class="map-legend-item"><span class="place-area-key place-area-key-used" /> {{ t('place.area.used') }}</span>
      <span class="map-legend-item"><span class="place-area-key" /> {{ t('place.area.unused') }}</span>
      <span class="map-legend-item"><span class="place-area-key place-area-key-frame" /> {{ t('place.area.frame') }}</span>
    </p>
  </div>
</template>

<style scoped>
.place-area-tools { display: flex; align-items: center; gap: .6rem; font-size: .8rem; margin-bottom: .45rem; }
.place-area-canvas { height: 360px; }
.place-area-key { display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; background: var(--color-muted); opacity: .5; vertical-align: middle; }
.place-area-key-used { background: var(--color-primary); opacity: .9; width: .7rem; height: .7rem; }
.place-area-key-frame { width: 1rem; height: .6rem; border-radius: 3px; background: none; opacity: 1; border: 1.5px dashed var(--color-primary); }
</style>
