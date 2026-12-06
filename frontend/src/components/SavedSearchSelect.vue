<script setup>
// Auswahl einer gespeicherten Suche als Filter (v-model: ID oder null = keiner). Nur für Angemeldete sichtbar.
import { computed } from 'vue'
import Select from 'openvue/select'
import { user } from '../auth.js'
import { savedSearches } from '../composables/savedSearches.js'
import { t } from '../i18n/index.js'

const model = defineModel({ default: null })
const props = defineProps({
  size:     { type: String, default: 'small' },   // '' = normale Größe
  fluid:    { type: Boolean, default: false },
  inputId:  { type: String, default: undefined },
  exclude:  { type: Number, default: null },   // diese Suche nicht anbieten (sie selbst im Regel-Baukasten)
  kind:     { type: String, default: null },   // nur Suchen dieser Art (person, family); null = beide, Familien gekennzeichnet
})
const NONE = 0
const options = computed(() => [{ value: NONE, label: t('advSearch.noFilter') },
  ...savedSearches.value.filter(s => !props.kind || s.kind === props.kind)
    .map(s => ({ value: s.id, label: s.name + (!props.kind && s.kind === 'family' ? ' · ' + t('advSearch.kindMark.family') : '') }))])
</script>

<template>
  <Select v-if="user" :model-value="model ?? NONE" :options="options.filter(o => o.value !== exclude)" option-label="label" option-value="value"
    :size="size || undefined" :fluid="fluid" :input-id="inputId" :disabled="options.length < 2" filter
    @update:model-value="v => model = v || null" />
</template>
