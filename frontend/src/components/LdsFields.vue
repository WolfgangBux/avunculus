<script setup>
// Angaben einer LDS-Verordnung (BAPL, CONL, ENDL, INIL, SLGC, SLGS): Tempel, Status und seit wann er gilt;
// bei der Siegelung an die Eltern (SLGC) die Familie. Bearbeitet das übergebene Ereignis direkt.
import { computed } from 'vue'
import InputText from 'openvue/inputtext'
import Select from 'openvue/select'
import { t } from '../i18n/index.js'
import { toGedcomDate } from '../gedcom.js'
import { displayDate } from '../format.js'
import { LDS_STATUSES } from '../personModel.js'

const props = defineProps({
  event:    { type: Object, required: true },
  idPrefix: { type: String, required: true },
  small:    { type: Boolean, default: false },
  families: { type: Array, default: null },   // nur bei SLGC: [{ value: Familien-ID, label }]
})
const size = props.small ? 'small' : undefined

// ein unbekannter Status aus einer GEDCOM-Datei bleibt wählbar
const statusOptions = computed(() => {
  const list = LDS_STATUSES.map(v => ({ value: v, label: t('lds.statuses.' + v) }))
  const cur  = props.event.ordinance_status
  return cur && !LDS_STATUSES.includes(cur) ? [...list, { value: cur, label: cur }] : list
})
const familyOptions = computed(() => {
  const list = props.families ?? []
  const cur  = props.event.famc_id
  return cur && !list.some(f => f.value === cur) ? [...list, { value: cur, label: t('lds.familyNo', { id: cur }) }] : list
})
const convertDate = () => { props.event.status_date = toGedcomDate(props.event.status_date) }
</script>

<template>
  <div class="details-grid">
    <div class="form-group">
      <label :for="idPrefix + 'temp'">{{ t('lds.temple') }}</label>
      <InputText :id="idPrefix + 'temp'" v-model.trim="event.temple" :size="size" :placeholder="t('lds.templePlaceholder')"
        maxlength="20" fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'stat'">{{ t('lds.status') }}</label>
      <Select :input-id="idPrefix + 'stat'" v-model="event.ordinance_status" :options="statusOptions" option-label="label"
        option-value="value" :size="size" :placeholder="t('lds.statusNone')" show-clear fluid />
    </div>
    <div v-if="event.ordinance_status" class="form-group">
      <label :for="idPrefix + 'sdat'">{{ t('lds.statusDate') }}</label>
      <InputText :id="idPrefix + 'sdat'" v-model="event.status_date" :size="size" class="gedcom-date" autocomplete="off"
        spellcheck="false" :placeholder="t('person.eventFields.datePlaceholder')" fluid @blur="convertDate" />
      <small v-if="event.status_date" class="field-hint">{{ displayDate(event.status_date) }}</small>
    </div>
    <div v-if="families" class="form-group">
      <label :for="idPrefix + 'famc'">{{ t('lds.family') }}</label>
      <Select :input-id="idPrefix + 'famc'" v-model="event.famc_id" :options="familyOptions" option-label="label"
        option-value="value" :size="size" :placeholder="t('lds.familyNone')" show-clear fluid />
    </div>
  </div>
</template>
