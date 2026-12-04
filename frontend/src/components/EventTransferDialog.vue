<script setup>
// Ereignis zu einer anderen Person verschieben oder dorthin kopieren (samt Quellenangaben, Medien, Beteiligten).
// Meldet confirm({ targetId, copy, open }); der Aufrufer ruft das Backend auf.
import { ref, computed, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import SelectButton from 'openvue/selectbutton'
import Checkbox from 'openvue/checkbox'
import PersonPicker from './PersonPicker.vue'
import { t } from '../i18n/index.js'

const visible = defineModel('visible', { type: Boolean, default: false })
const props = defineProps({
  eventTitle: { type: String, default: '' },   // „Taufe 12 MAR 1820“
  personId:   { type: Number, default: null }, // die Person selbst (nicht wählbar)
  busy:       { type: Boolean, default: false },
})
const emit = defineEmits(['confirm'])

const targetId    = ref('')
const targetLabel = ref('')
const mode        = ref('move')
const openTarget  = ref(false)
watch(visible, v => { if (v) { targetId.value = ''; targetLabel.value = ''; mode.value = 'move'; openTarget.value = false } })

const modeOptions = computed(() => [
  { value: 'move', label: t('person.transfer.move') },
  { value: 'copy', label: t('person.transfer.copy') },
])
const hint = computed(() => t(mode.value === 'copy' ? 'person.transfer.copyHint' : 'person.transfer.moveHint',
  { event: props.eventTitle, name: targetLabel.value || '…' }))

function submit() {
  if (!targetId.value || props.busy) return
  emit('confirm', { targetId: Number(targetId.value), copy: mode.value === 'copy', open: openTarget.value })
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :draggable="false" :header="t('person.transfer.title', { event: eventTitle })"
    :style="{ width: '30rem' }" :breakpoints="{ '600px': '95vw' }">
    <form class="transfer-form" novalidate @submit.prevent="submit">
      <SelectButton v-model="mode" :options="modeOptions" option-label="label" option-value="value" :allow-empty="false" />
      <div class="form-group">
        <label>{{ t('person.transfer.target') }}</label>
        <PersonPicker v-model="targetId" v-model:label="targetLabel" :exclude-ids="personId ? [personId] : []"
          :placeholder="t('person.transfer.targetPlaceholder')" />
      </div>
      <small class="field-hint">{{ hint }}</small>
      <label class="transfer-open">
        <Checkbox v-model="openTarget" binary input-id="transfer-open" />
        {{ t('person.transfer.openTarget') }}
      </label>
      <button type="submit" hidden />
    </form>
    <template #footer>
      <Button :label="t('action.cancel')" severity="secondary" outlined @click="visible = false" />
      <Button :label="mode === 'copy' ? t('person.transfer.copy') : t('person.transfer.move')"
        :icon="mode === 'copy' ? 'pi pi-clone' : 'pi pi-arrow-right'" :disabled="!targetId" :loading="busy" @click="submit" />
    </template>
  </Dialog>
</template>

<style scoped>
.transfer-form { display: flex; flex-direction: column; gap: 0.9rem; }
.transfer-form .form-group { margin: 0; }
.transfer-open { display: flex; align-items: center; gap: 0.5rem; cursor: pointer; }
</style>
