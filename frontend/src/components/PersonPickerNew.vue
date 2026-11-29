<script setup>
import { ref, nextTick } from 'vue'
import Button from 'openvue/button'
import InputText from 'openvue/inputtext'
import PersonPicker from './PersonPicker.vue'
import SexSelect from './SexSelect.vue'
import { createPerson } from '../api/persons.js'
import { useNotify } from '../composables/feedback.js'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'

/**
 * PersonPicker mit „Neue Person anlegen“: für Beteiligte (Paten, Zeugen …), die oft noch nicht im Baum sind.
 * Ein kleines Formular, vorbelegt mit dem zuletzt gesuchten Text, legt die Person sofort an und wählt sie aus.
 */
const id    = defineModel({ type: [Number, String], default: '' })
const label = defineModel('label', { type: String, default: '' })
defineProps({
  excludeIds:  { type: Array, default: () => [] },
  placeholder: { type: String, default: '' },
})

const notify  = useNotify()
const query   = ref('')
const open    = ref(false)
const saving  = ref(false)
const form    = ref({ given_name: '', surname: '', sex: 'U' })
const firstEl = ref(null)

// „Huber, Maria“ → Nachname, Vorname; „Maria Huber“ → letztes Wort als Nachname; ein Wort → Nachname
function split(q) {
  if (q.includes(',')) {
    const [sur, ...rest] = q.split(',')
    return { surname: sur.trim(), given_name: rest.join(',').trim() }
  }
  const words = q.split(/\s+/).filter(Boolean)
  return { surname: words.pop() ?? '', given_name: words.join(' ') }
}

async function start() {
  form.value = { ...split(query.value), sex: 'U' }
  open.value = true
  await nextTick()
  firstEl.value?.$el?.focus?.()
}

async function create() {
  const given_name = form.value.given_name.trim(), surname = form.value.surname.trim()
  if ((!given_name && !surname) || saving.value) return
  saving.value = true
  try {
    const p = await createPerson({ sex: form.value.sex, names: [{ name_type: 'BIRTH', given_name, surname }], events: [] })
    id.value    = Number(p.id)
    label.value = [surname, given_name].filter(Boolean).join(', ')
    open.value  = false
    notify.success(t('person.quickNew.created', { name: label.value }))
  } catch {
    notify.error(t('action.saveError'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="picker-new">
    <div class="picker-new-row">
      <PersonPicker v-model="id" v-model:label="label" :exclude-ids="excludeIds" :placeholder="placeholder"
        @query="q => query = q" />
      <Button v-if="canEdit && !id && !open" icon="pi pi-user-plus" text rounded size="small"
        :aria-label="t('person.quickNew.button')" v-tooltip.top="t('person.quickNew.button')" @click="start" />
    </div>
    <div v-if="open" class="picker-new-form" @keydown.enter.prevent="create" @keydown.esc.stop="open = false">
      <InputText ref="firstEl" v-model="form.given_name" size="small" :placeholder="t('person.quickNew.given')"
        :aria-label="t('person.quickNew.given')" />
      <InputText v-model="form.surname" size="small" :placeholder="t('person.quickNew.surname')"
        :aria-label="t('person.quickNew.surname')" />
      <SexSelect v-model="form.sex" />
      <span class="picker-new-actions">
        <Button :label="t('person.quickNew.create')" icon="pi pi-check" size="small" :loading="saving"
          :disabled="!form.given_name.trim() && !form.surname.trim()" @click="create" />
        <Button :label="t('action.cancel')" severity="secondary" text size="small" @click="open = false" />
      </span>
      <p class="field-hint picker-new-hint">{{ t('person.quickNew.hint') }}</p>
    </div>
  </div>
</template>

<style scoped>
.picker-new-row { display: flex; align-items: center; gap: .25rem; }
.picker-new-row > :first-child { flex: 1; min-width: 0; }
.picker-new-form {
  display: flex; flex-wrap: wrap; align-items: center; gap: .4rem;
  margin-top: .4rem; padding: .5rem; border: 1px dashed var(--color-border); border-radius: 6px;
}
.picker-new-form > .p-inputtext { flex: 1 1 8rem; min-width: 0; }
.picker-new-actions { display: flex; gap: .25rem; }
.picker-new-hint { flex-basis: 100%; margin: 0; }
</style>
