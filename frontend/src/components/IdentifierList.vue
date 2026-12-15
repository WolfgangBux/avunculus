<script setup>
// Kennungen eines Datensatzes (Familie, Quelle, Archiv, Medium): eigene Referenznummer (REFN mit Art),
// eindeutige Kennung (UID) und externe Kennung (EXID mit URI als Art). Die Zeilen werden im Array geändert.
import { computed } from 'vue'
import InputText from 'openvue/inputtext'
import Select from 'openvue/select'
import Button from 'openvue/button'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'

const props = defineProps({
  rows:     { type: Array, required: true },
  idPrefix: { type: String, default: 'idn' },
})

let key = 0
const KINDS = ['REFN', 'UID', 'EXID']
const kindOptions = computed(() => KINDS.map(k => ({ value: k, label: t('identifiers.kinds.' + k) })))
const add    = () => props.rows.push({ id: null, key: `n${++key}`, kind: 'REFN', value: '', type: '' })
const remove = i => props.rows.splice(i, 1)
const typePlaceholder = r => t(r.kind === 'EXID' ? 'identifiers.typeUri' : 'identifiers.type')
</script>

<template>
  <div class="identifier-list">
    <div v-for="(r, i) in rows" :key="r.id ?? r.key" class="identifier-row">
      <Select v-model="r.kind" :options="kindOptions" option-label="label" option-value="value" size="small"
        :input-id="`${idPrefix}_kind${i}`" :aria-label="t('identifiers.kind')" />
      <InputText v-model.trim="r.value" size="small" :id="`${idPrefix}_val${i}`" :placeholder="t('identifiers.value')"
        :aria-label="t('identifiers.value')" />
      <InputText v-if="r.kind !== 'UID'" v-model.trim="r.type" size="small" :placeholder="typePlaceholder(r)"
        :aria-label="typePlaceholder(r)" />
      <span v-else />
      <Button v-if="canEdit" type="button" icon="pi pi-trash" text rounded severity="danger" size="small"
        :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="remove(i)" />
    </div>
    <Button v-if="canEdit" type="button" :label="t('identifiers.add')" icon="pi pi-hashtag" text size="small" @click="add" />
  </div>
</template>
