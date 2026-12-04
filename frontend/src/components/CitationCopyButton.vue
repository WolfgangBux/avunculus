<script setup>
// Knopf „Quelle übernehmen“: Menü mit den Quellenangaben anderer Ereignisse (siehe citationChoices);
// die gewählte kommt als Kopie zurück. Ohne Auswahl wird nichts angezeigt.
import { ref, computed, useId } from 'vue'
import Button from 'openvue/button'
import Menu from 'openvue/menu'
import { t } from '../i18n/index.js'
import { copyCitation } from '../personModel.js'

const props = defineProps({
  choices: { type: Array, required: true },   // [{ event, citation }]
  size:    { type: String, default: 'small' },
})
const emit = defineEmits(['copy'])

const menu   = ref(null)
const menuId = useId()
const describe = c => [c.source_label || (c.source_id ? '' : t('person.citations.copyNoSource')), c.page]
  .filter(Boolean).join(', ') || (c.transcription ?? '').slice(0, 40)
const items = computed(() => props.choices.map(({ event, citation }) => ({
  label:   `${event} – ${describe(citation)}`,
  command: () => emit('copy', copyCitation(citation)),
})))
</script>

<template>
  <template v-if="choices.length">
    <Button :label="t('person.citations.copy')" icon="pi pi-clone" text :size="size"
      aria-haspopup="true" :aria-controls="menuId" v-tooltip.top="t('person.citations.copyHint')"
      @click="menu.toggle($event)" />
    <Menu :id="menuId" ref="menu" :model="items" popup />
  </template>
</template>
