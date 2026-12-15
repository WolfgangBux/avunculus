<script setup>
// Datenschutz (GEDCOM RESN) als Mehrfachauswahl; der Wert ist eine Zeichenkette wie „CONFIDENTIAL, LOCKED“
import { computed } from 'vue'
import MultiSelect from 'openvue/multiselect'
import { t } from '../i18n/index.js'
import { RESTRICTION_VALUES } from '../personModel.js'

const model = defineModel({ type: String, default: '' })
defineProps({ size: { type: String, default: undefined }, inputId: { type: String, default: undefined } })

const options = computed(() => RESTRICTION_VALUES.map(v => ({ value: v, label: t('person.restriction.' + v) })))
const list    = computed({
  get: () => String(model.value ?? '').split(',').map(x => x.trim()).filter(Boolean),
  set: l => { model.value = l.join(', ') },
})
</script>

<template>
  <MultiSelect v-model="list" :options="options" option-label="label" option-value="value" :input-id="inputId"
    :placeholder="t('person.restriction.none')" :show-toggle-all="false" display="comma" :size="size" fluid />
</template>
