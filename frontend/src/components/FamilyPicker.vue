<script setup>
import { ref, watch } from 'vue'
import AutoComplete from 'openvue/autocomplete'
import { searchFamilies } from '../api/families.js'
import { nameLabel } from '../format.js'
import { extractYear } from '../gedcom.js'
import RecordLink from './RecordLink.vue'
import { t } from '../i18n/index.js'

/**
 * Eingabefeld zur Auswahl einer Familie per Server-Suche über die Namen der Partner („Baumgartner Sachsenhauser“)
 * oder die Familiennummer („123“, „#123“).
 * v-model ist die Familien-ID ('' = keine); label zeigt die Partner einer gewählten Familie an.
 */
const props = defineProps({
  modelValue:  { type: [Number, String], default: '' },
  label:       { type: String, default: '' },
  excludeIds:  { type: Array, default: () => [] },
  placeholder: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue', 'update:label'])

const selected    = ref(null)
const suggestions = ref([])
let   seq         = 0

watch(() => [props.modelValue, props.label], ([id, label]) => {
  if (!id) selected.value = null
  else if (selected.value?.id !== Number(id)) selected.value = { id: Number(id), label: label || `#${id}`, detail: '' }
}, { immediate: true })

/** „Baumgartner, Wolfgang ⚭ Sachsenhauser, Birgit“, darunter Heiratsjahr und Kinderzahl */
function option(f, persons) {
  const byId = new Map((persons ?? []).map(p => [Number(p.id), p]))
  const partners = (f.members ?? []).filter(m => m.role === 'HUSB' || m.role === 'WIFE')
    .map(m => byId.get(Number(m.person_id))).filter(Boolean).map(nameLabel)
  const children = (f.members ?? []).filter(m => m.role === 'CHIL').length
  const marr = extractYear((f.events ?? []).find(e => e.event_type === 'MARR')?.event_date ?? '')
  return { id: Number(f.id), label: partners.join(' ⚭ ') || `#${f.id}`,
           detail: [marr && '⚭ ' + marr, children && t('search.children', { n: children }), '#' + f.id].filter(Boolean).join(' · ') }
}

async function search(event) {
  const my = ++seq
  try {
    const res = await searchFamilies(event.query.trim(), { limit: 15, partners: true })
    if (my === seq) suggestions.value = res.families.filter(f => !props.excludeIds.map(Number).includes(Number(f.id))).map(f => option(f, res.persons))
  } catch {
    if (my === seq) suggestions.value = []
  }
}

function onSelect(e) { emit('update:modelValue', e.value.id); emit('update:label', e.value.label) }
function onClear()   { selected.value = null; emit('update:modelValue', '') }
</script>

<template>
  <AutoComplete v-model="selected" :suggestions="suggestions" option-label="label" :placeholder="placeholder"
    :delay="250" force-selection fluid @complete="search" @option-select="onSelect" @clear="onClear">
    <!-- Vorschlag als Link: Klick wählt aus, Rechtsklick/mittlere Maustaste öffnen die Familie in neuem Tab -->
    <template #option="{ option: o }">
      <RecordLink type="family" :id="o.id" wrap>
        <div class="family-option">
          <span class="family-option-name">{{ o.label }}</span>
          <span class="family-option-detail">{{ o.detail }}</span>
        </div>
      </RecordLink>
    </template>
  </AutoComplete>
</template>

<style scoped>
.family-option { display: flex; align-items: baseline; gap: .5rem; width: 100%; }
.family-option-name { flex: 1; }
.family-option-detail { font-size: .78rem; color: var(--color-muted); white-space: nowrap; }
</style>
