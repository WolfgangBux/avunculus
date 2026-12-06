<script setup>
// Erweiterte Suche: Regel-Baukasten (RuleGroup) mit Gruppen „alle / mindestens eine / keine“, Regeln zu Name, Geschlecht,
// Eltern, Ereignissen, Vorfahren/Nachkommen/Blutsverwandten einer Person und anderen gespeicherten Suchen.
// Gespeicherte Suchen (eigene und für alle freigegebene) dienen auch als Filter in Personenliste, Berichten und Export.
// In der Adresse steht die geöffnete gespeicherte Suche (routeId). Regelwerk: backend/lib/PersonFilter.php.
import { ref, computed, watch } from 'vue'
import InputText from 'openvue/inputtext'
import Select from 'openvue/select'
import Button from 'openvue/button'
import Checkbox from 'openvue/checkbox'
import RuleGroup from './RuleGroup.vue'
import RecordLink from './RecordLink.vue'
import { runAdvancedSearch, createSavedSearch, updateSavedSearch, deleteSavedSearch } from '../api/advancedSearch.js'
import { savedSearches, loadSavedSearches } from '../composables/savedSearches.js'
import { currentTreeId } from '../trees.js'
import { isAdmin } from '../auth.js'
import { useAsk, useNotify } from '../composables/feedback.js'
import { t, locale } from '../i18n/index.js'
import { nameLabel, lifeSpan, sexClass } from '../format.js'
import { blankDefinition, toEditable, toDefinition, hasRules } from '../ruleModel.js'

const routeId = defineModel('routeId', { default: null })   // ID der geöffneten gespeicherten Suche
const emit = defineEmits(['open-person'])
const ask = useAsk()
const notify = useNotify()

// ── Regelwerk ─────────────────────────────────────────────
const editing    = ref(blankDefinition())
const definition = computed(() => toDefinition(editing.value))
const empty      = computed(() => !hasRules(definition.value))

function reset() {
  editing.value = blankDefinition()
  results.value = null
  current.value = null
  routeId.value = null
  saveName.value = ''
  saveShared.value = false
}

// ── Suchen ────────────────────────────────────────────────
const results = ref(null)     // { total, items }
const loading = ref(false)
const error   = ref('')
const PAGE = 100
let seq = 0
async function search(more = false) {
  if (empty.value) return
  const mine = ++seq
  loading.value = true
  error.value = ''
  try {
    const res = await runAdvancedSearch(definition.value, more ? results.value.items.length : 0, PAGE)
    if (mine !== seq) return
    results.value = more ? { total: res.total, items: [...results.value.items, ...res.items] } : res
  } catch (e) {
    if (mine === seq) { error.value = e?.error || t('advSearch.error'); results.value = null }
  } finally {
    if (mine === seq) loading.value = false
  }
}

// ── Gespeicherte Suchen ───────────────────────────────────
const current    = ref(null)     // geöffnete gespeicherte Suche
const saveName   = ref('')
const saveShared = ref(false)
const savedOptions = computed(() => savedSearches.value.map(s => ({
  value: s.id, label: s.name + (s.mine ? (s.shared ? ' · ' + t('advSearch.sharedMark') : '') : ' · ' + (s.owner || '?')),
})))

// Baumwechsel setzt zurück – nicht beim ersten Laden (sonst ginge die Suche aus der Adresse verloren)
watch(currentTreeId, (id, old) => { if (old !== undefined) reset() })
// gespeicherte Suche aus der Adresse öffnen, sobald die Liste da ist
watch([() => routeId.value, savedSearches], ([id]) => {
  if (id && current.value?.id !== Number(id)) openSaved(Number(id))
}, { immediate: true })

function openSaved(id) {
  const s = savedSearches.value.find(x => x.id === id)
  if (!s) return
  current.value = s
  routeId.value = s.id
  editing.value = toEditable(s.definition)
  saveName.value = s.name
  saveShared.value = s.shared
  search()
}
const dirty = computed(() => !!current.value && (
  JSON.stringify(toDefinition(toEditable(current.value.definition))) !== JSON.stringify(definition.value)
  || saveName.value.trim() !== current.value.name || saveShared.value !== current.value.shared))

async function saveNew() {
  const name = saveName.value.trim()
  if (!name || empty.value) return
  try {
    const s = await createSavedSearch({ name, definition: definition.value, shared: saveShared.value })
    await loadSavedSearches()
    openSaved(s.id)
    notify.success(t('advSearch.saved', { name }))
  } catch (e) { notify.error(e?.error || t('action.saveError')) }
}
async function saveChanges() {
  if (!current.value?.mine) return
  const id = current.value.id
  try {
    await updateSavedSearch(id, { name: saveName.value.trim() || current.value.name, definition: definition.value, shared: saveShared.value })
    await loadSavedSearches()
    current.value = savedSearches.value.find(x => x.id === id) ?? null
    notify.success(t('advSearch.saved', { name: current.value?.name ?? '' }))
  } catch (e) { notify.error(e?.error || t('action.saveError')) }
}
async function removeSaved() {
  const s = current.value
  if (!s || !(s.mine || isAdmin.value)) return
  if (!(await ask(t('advSearch.deleteConfirm', { name: s.name })))) return
  try {
    await deleteSavedSearch(s.id)
    reset()
    await loadSavedSearches()
  } catch (e) { notify.error(e?.error || t('action.saveError')) }
}
</script>

<template>
  <div class="stats-page adv-page">
    <div class="stats-head">
      <h1 class="stats-title">{{ current ? current.name : t('advSearch.title') }}</h1>
      <i v-if="loading" class="pi pi-spin pi-spinner muted" />
    </div>

    <!-- Gespeicherte Suchen -->
    <div class="card adv-saved">
      <Select :model-value="current?.id ?? null" :options="savedOptions" option-label="label" option-value="value" size="small" filter
        :placeholder="savedSearches.length ? t('advSearch.openSaved') : t('advSearch.noSaved')" :disabled="!savedSearches.length"
        class="adv-saved-select" @update:model-value="openSaved" />
      <Button :label="t('advSearch.new')" icon="pi pi-file" text size="small" @click="reset" />
    </div>

    <form class="card adv-form" novalidate @submit.prevent="search()">
      <RuleGroup :group="editing" :self-id="current?.id ?? null" />
      <p class="field-hint adv-hint">{{ t('advSearch.hint') }}</p>

      <div class="adv-actions">
        <Button type="submit" :label="t('advSearch.search')" icon="pi pi-search" :disabled="empty" :loading="loading" />
        <span class="adv-save">
          <InputText v-model="saveName" size="small" :placeholder="t('advSearch.saveName')" :aria-label="t('advSearch.saveName')" />
          <label class="adv-shared"><Checkbox v-model="saveShared" binary /> {{ t('advSearch.shared') }}</label>
          <Button v-if="current?.mine" :label="t('advSearch.saveChanges')" icon="pi pi-save" size="small" outlined
            :disabled="empty || !dirty" @click="saveChanges" />
          <Button :label="current?.mine ? t('advSearch.saveAsNew') : t('advSearch.save')" icon="pi pi-bookmark" size="small" outlined
            :disabled="empty || !saveName.trim()" @click="saveNew" />
          <Button v-if="current && (current.mine || isAdmin)" icon="pi pi-trash" text rounded size="small" severity="danger"
            :aria-label="t('action.delete')" v-tooltip.top="t('action.delete')" @click="removeSaved" />
        </span>
      </div>
      <p v-if="current" class="field-hint adv-use">{{ t('advSearch.useHint') }}</p>
    </form>

    <p v-if="error" class="card alert">{{ error }}</p>

    <div v-else-if="results" class="card adv-results">
      <h2 class="card-title">{{ t('advSearch.results', { n: results.total.toLocaleString(locale) }) }}</h2>
      <p v-if="!results.total" class="field-hint">{{ t('advSearch.none') }}</p>
      <ul class="adv-list">
        <li v-for="p in results.items" :key="p.id">
          <RecordLink type="person" :id="p.id" :class="['adv-person', sexClass(p)]" @click="emit('open-person', p.id)">
            <span class="adv-name">{{ nameLabel(p) }}</span>
            <span class="adv-life">{{ lifeSpan(p) }}</span>
            <span class="adv-birthplace muted">{{ p.birth_place }}</span>
          </RecordLink>
        </li>
      </ul>
      <Button v-if="results.items.length < results.total" :label="t('advSearch.more', { n: results.total - results.items.length })"
        text size="small" :loading="loading" @click="search(true)" />
    </div>
  </div>
</template>

<style scoped>
.adv-saved { display: flex; align-items: center; gap: .6rem; margin: 0; padding-block: .6rem; }
.adv-saved-select { min-width: 16rem; }
.adv-form { margin: 0; display: flex; flex-direction: column; gap: .5rem; }
.adv-hint, .adv-use { margin: 0; }
.adv-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem 1rem; margin-top: .4rem; padding-top: .8rem; border-top: 1px solid var(--color-border); }
.adv-save { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-left: auto; }
.adv-shared { display: inline-flex; align-items: center; gap: .35rem; font-size: .85rem; cursor: pointer; }
.adv-results { margin: 0; }
.adv-list { list-style: none; margin: 0 0 .5rem; padding: 0; columns: 2 26rem; column-gap: 1.5rem; }
.adv-list li { break-inside: avoid; }
.adv-person { display: flex; align-items: baseline; gap: .5rem; padding: .3rem .5rem; border-left: 3px solid var(--sex-fg, var(--sex-u-fg));
              border-radius: 4px; text-decoration: none; color: var(--color-text); font-size: .85rem; margin-bottom: .2rem; }
.adv-person:hover { background: var(--color-surface-alt); }
.adv-name { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.adv-life { font-size: .78rem; color: var(--color-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
.adv-birthplace { font-size: .75rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
</style>
