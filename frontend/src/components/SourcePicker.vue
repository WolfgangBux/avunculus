<script setup>
import { ref, watch } from 'vue'
import AutoComplete from 'openvue/autocomplete'
import { searchSources, sourceLabel } from '../api/sources.js'
import { t } from '../i18n/index.js'

/**
 * Auswahl einer Quelle per Server-Suche (große Bäume haben Tausende Quellen).
 *   v-model:source-id – ID der gewählten Quelle (null = keine)
 *   v-model:label     – Anzeigename (Kurztitel bzw. Titel), kommt mit der Quellenangabe vom Server
 *   v-model:text      – nur mit text-option: statt einer Quelle alle, deren Titel/Kurztitel diesen Text enthält
 *                       (erster Vorschlag „Alle Quellen mit …“)
 * Tippen sucht nur; die Auswahl ändert sich erst beim Wählen eines Treffers oder beim Leeren des Felds.
 */
const props = defineProps({
  sourceId: { type: [Number, String], default: null },
  label:    { type: String, default: '' },
  size:     { type: String, default: undefined },
  inputId:  { type: String, default: undefined },
  excludeIds:  { type: Array, default: () => [] },
  placeholder: { type: String, default: undefined },
  textOption:  { type: Boolean, default: false },
  text:        { type: String, default: '' },
})
const emit = defineEmits(['update:sourceId', 'update:label', 'update:text'])

const LIMIT       = 30
const shown = () => props.text ? t('advSearch.sourceTitle', { text: props.text }) : (props.label ?? '')
const input       = ref(shown())
const suggestions = ref([])
let   seq         = 0

watch(() => [props.label, props.text], () => { input.value = shown() })

async function search(event) {
  const my = ++seq
  try {
    const query = event.query.trim()
    const res = await searchSources(query, { limit: LIMIT })
    if (my !== seq) return
    const items = res.items.filter(s => !props.excludeIds.includes(s.id))
    suggestions.value = props.textOption && query.length >= 2 ? [{ textMatch: query }, ...items] : items
  } catch {
    if (my === seq) suggestions.value = []
  }
}

function clear() {
  input.value = ''
  emit('update:sourceId', null)
  emit('update:label', '')
  if (props.text) emit('update:text', '')
}
function onInput(v) {
  if (v == null || v === '') return clear()
  if (typeof v === 'string') input.value = v
}
const optionLabel = s => s.textMatch ? t('advSearch.sourceTitle', { text: s.textMatch }) : sourceLabel(s)
function onSelect(e) {
  if (e.value.textMatch) {
    emit('update:sourceId', null)
    emit('update:label', '')
    emit('update:text', e.value.textMatch)
    input.value = optionLabel(e.value)
    return
  }
  if (props.text) emit('update:text', '')
  input.value = sourceLabel(e.value)
  emit('update:sourceId', e.value.id)
  emit('update:label', input.value)
}
// Getippter Suchtext ohne Auswahl: wieder die gewählte Quelle zeigen
function onBlur() { input.value = shown() }

const meta = s => [s.abbreviation && s.abbreviation !== s.title ? s.title : null, s.author,
  [s.repository_name, s.call_number].filter(Boolean).join(', ')].filter(Boolean).join(' · ')
</script>

<template>
  <AutoComplete
    :model-value="input"
    :suggestions="suggestions"
    :option-label="optionLabel"
    :placeholder="placeholder ?? t('person.citations.sourceNone')"
    :input-id="inputId"
    :size="size"
    :delay="200"
    dropdown
    :show-clear="!!sourceId || !!props.text"
    fluid
    @update:model-value="onInput"
    @complete="search"
    @option-select="onSelect"
    @clear="clear"
    @blur="onBlur"
  >
    <template #option="{ option }">
      <div v-if="option.textMatch" class="source-option source-option-all">
        <i class="pi pi-search" />
        <strong>{{ optionLabel(option) }}</strong>
      </div>
      <div v-else class="source-option">
        <i class="pi pi-book" />
        <span class="source-option-text">
          <strong>{{ sourceLabel(option) }}</strong>
          <span v-if="meta(option)" class="source-option-meta">{{ meta(option) }}</span>
        </span>
      </div>
    </template>
  </AutoComplete>
</template>

<style scoped>
.source-option { display: flex; align-items: center; gap: .5rem; width: 100%; min-width: 0; }
.source-option .pi { color: var(--color-primary); font-size: .8rem; flex-shrink: 0; }
.source-option-text { display: flex; flex-direction: column; min-width: 0; }
.source-option-text > * { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.source-option-all { border-bottom: 1px solid var(--color-border); padding-bottom: .3rem; }
.source-option-meta { font-size: .75rem; color: var(--color-muted); }
</style>
