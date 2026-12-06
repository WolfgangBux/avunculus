<script setup>
// Übersicht der Orte (rechts, solange kein Ort gewählt ist): Zahlen zum Pflegestand, jede führt zum passenden Filter
// der Ortsliste; „Verorten“ springt zum ersten benutzten Ort ohne Koordinaten.
import { computed } from 'vue'
import Button from 'openvue/button'
import { canEdit } from '../auth.js'
import { t, locale } from '../i18n/index.js'

const props = defineProps({
  stats: { type: Object, default: null },   // { total, used, noCoords, noParent, noLinks, unused, unusedAll, missing }
})
const emit = defineEmits(['filter', 'locate'])
const fmt = n => (n ?? 0).toLocaleString(locale.value)

const rows = computed(() => !props.stats ? [] : [
  { key: 'noCoords',  icon: 'pi-map-marker', n: props.stats.noCoords },
  { key: 'noParent',  icon: 'pi-sitemap',    n: props.stats.noParent },
  { key: 'noLinks',   icon: 'pi-link',       n: props.stats.noLinks },
  { key: 'unused',    icon: 'pi-eye-slash',  n: props.stats.unused },
  { key: 'unusedAll', icon: 'pi-trash',      n: props.stats.unusedAll },
].filter(r => r.n))
</script>

<template>
  <div class="card place-overview">
    <h2 class="card-title">{{ t('place.overview.title') }}</h2>
    <p class="muted place-overview-intro">{{ t('place.selectHint') }}</p>
    <template v-if="stats?.total">
      <p class="place-overview-total">
        {{ t('place.overview.total', { n: fmt(stats.total), used: fmt(stats.used) }) }}
      </p>
      <ul class="place-overview-list">
        <li v-for="r in rows" :key="r.key">
          <button type="button" class="place-overview-row" @click="emit('filter', r.key)">
            <i :class="['pi', r.icon]" />
            <span class="place-overview-label">{{ t('place.show.' + r.key) }}</span>
            <span class="place-overview-n">{{ fmt(r.n) }}</span>
            <i class="pi pi-angle-right place-overview-go" />
          </button>
        </li>
      </ul>
      <div v-if="canEdit && stats.missing" class="place-overview-locate">
        <span>{{ t('place.overview.missing', { n: fmt(stats.missing) }) }}</span>
        <Button :label="t('place.overview.locate')" icon="pi pi-map-marker" size="small" @click="emit('locate')" />
      </div>
    </template>
  </div>
</template>

<style scoped>
.place-overview-intro { margin: 0 0 1rem; font-size: .85rem; }
.place-overview-total { margin: 0 0 .5rem; font-weight: 600; font-size: .9rem; }
.place-overview-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .25rem; max-width: 34rem; }
.place-overview-row { width: 100%; display: flex; align-items: center; gap: .6rem; padding: .45rem .7rem; border: 1px solid var(--color-border);
                      border-radius: var(--radius-sm); background: var(--color-surface); color: var(--color-text); font: inherit; font-size: .85rem;
                      cursor: pointer; text-align: left; }
.place-overview-row:hover { border-color: var(--color-primary); }
.place-overview-row .pi { color: var(--color-muted); font-size: .8rem; }
.place-overview-label { flex: 1; }
.place-overview-n { font-variant-numeric: tabular-nums; font-weight: 600; }
.place-overview-row:hover .place-overview-go { color: var(--color-primary); }
.place-overview-locate { display: flex; align-items: center; gap: .8rem; flex-wrap: wrap; margin-top: 1rem; padding: .7rem .8rem; max-width: 34rem;
                         border-radius: var(--radius-sm); background: var(--color-surface-alt); font-size: .85rem; }
.place-overview-locate span { flex: 1; min-width: 12rem; }
</style>
