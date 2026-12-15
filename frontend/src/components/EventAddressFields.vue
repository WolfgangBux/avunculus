<script setup>
// Anschrift und Kontakt eines Ereignisses (GEDCOM ADDR, PHON, EMAIL, FAX, WWW);
// bearbeitet das übergebene Ereignis direkt. Mehrere Telefonnummern usw. je in einer Zeile.
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import { t } from '../i18n/index.js'

defineProps({
  event:    { type: Object, required: true },
  idPrefix: { type: String, required: true },
  size:     { type: String, default: undefined },
})
</script>

<template>
  <div class="event-address">
    <div class="form-group event-address-wide">
      <label :for="idPrefix + 'addr'">{{ t('person.eventFields.address') }}</label>
      <Textarea :id="idPrefix + 'addr'" v-model="event.address" rows="1" auto-resize
        :placeholder="t('repository.fields.addressPlaceholder')" fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'post'">{{ t('repository.fields.postalCode') }}</label>
      <InputText :id="idPrefix + 'post'" v-model.trim="event.postal_code" :size="size" fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'city'">{{ t('repository.fields.city') }}</label>
      <InputText :id="idPrefix + 'city'" v-model.trim="event.city" :size="size" fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'stae'">{{ t('repository.fields.state') }}</label>
      <InputText :id="idPrefix + 'stae'" v-model.trim="event.state" :size="size" fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'ctry'">{{ t('repository.fields.country') }}</label>
      <InputText :id="idPrefix + 'ctry'" v-model.trim="event.country" :size="size" fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'phon'">{{ t('repository.fields.phone') }}</label>
      <Textarea :id="idPrefix + 'phon'" v-model="event.phone" rows="1" auto-resize fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'mail'">{{ t('repository.fields.email') }}</label>
      <Textarea :id="idPrefix + 'mail'" v-model="event.email" rows="1" auto-resize fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'fax'">{{ t('repository.fields.fax') }}</label>
      <Textarea :id="idPrefix + 'fax'" v-model="event.fax" rows="1" auto-resize fluid />
    </div>
    <div class="form-group">
      <label :for="idPrefix + 'www'">{{ t('repository.fields.website') }}</label>
      <Textarea :id="idPrefix + 'www'" v-model="event.website" rows="1" auto-resize placeholder="https://…" fluid />
    </div>
  </div>
</template>
