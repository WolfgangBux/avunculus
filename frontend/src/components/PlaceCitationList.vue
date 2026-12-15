<script setup>
// Quellenangaben zu Ortsdaten (Ort, Name, Art, weitere Angabe, Zugehörigkeit) – nur die dieses Stammbaums.
// Mit parts trägt jede Angabe den Teil, den sie belegt (z. B. den Ort, den Namen, die Art).
import { ref, computed } from 'vue'
import Button from 'openvue/button'
import Select from 'openvue/select'
import CitationFields from './CitationFields.vue'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { focusLast } from '../focusFirst.js'
import { blankPlaceCitation } from '../api/places.js'

const citations = defineModel({ type: Array, required: true })
const props = defineProps({
  idPrefix: { type: String, required: true },
  parts:    { type: Array, default: null },   // z. B. ['PLACE', 'NAME', 'TYPE']
  none:     { type: String, default: '' },
})

const rootEl = ref(null)
const partOptions = computed(() => (props.parts ?? []).map(p => ({ value: p, label: t('place.cits.parts.' + p) })))
function add() {
  citations.value.push({ ...blankPlaceCitation(), ...(props.parts ? { part: props.parts[0] } : {}) })
  focusLast(rootEl, ':scope > .sub-card')
}
</script>

<template>
  <div ref="rootEl" class="place-name-citations">
    <div v-for="(c, i) in citations" :key="i" class="sub-card">
      <div v-if="parts" class="place-cit-part">
        <label :for="`${idPrefix}${i}_part`">{{ t('place.cits.part') }}</label>
        <Select :input-id="`${idPrefix}${i}_part`" v-model="c.part" :options="partOptions" option-label="label" option-value="value" size="small" />
      </div>
      <CitationFields :citation="c" :id-prefix="`${idPrefix}${i}_`" small no-media @remove="citations.splice(i, 1)" />
    </div>
    <p v-if="!citations.length && none" class="field-hint">{{ none }}</p>
    <Button v-if="canEdit" type="button" :label="t('person.citations.add')" icon="pi pi-book" text size="small" @click="add" />
  </div>
</template>
