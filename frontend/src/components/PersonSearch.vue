<script setup>
import { ref, nextTick, onMounted } from 'vue'
import AutoComplete from 'openvue/autocomplete'
import Button from 'openvue/button'
import InputText from 'openvue/inputtext'
import SexSelect from './SexSelect.vue'
import { searchPersons, createPerson } from '../api/persons.js'
import { extractYear } from '../gedcom.js'
import { nameLabel } from '../format.js'
import { splitNameQuery } from '../personModel.js'
import { useNotify } from '../composables/feedback.js'
import { t } from '../i18n/index.js'

/**
 * Person suchen und wählen (select). Mit allowNew lässt sich eine noch nicht erfasste Person gleich
 * anlegen: kleines Formular, vorbelegt mit dem Suchtext, Geschlecht (newSex) und ggf. Nachnamen (newSurname).
 */
const props = defineProps({
  excludeIds:  { type: Array,  default: () => [] },
  placeholder: { type: String, default: '' },
  allowNew:    { type: Boolean, default: false },
  newSex:      { type: String, default: 'U' },
  newSurname:  { type: String, default: '' },
})
const emit = defineEmits(['select', 'cancel'])

const notify      = useNotify()
const selected    = ref(null)
const suggestions = ref([])
let   seq         = 0
let   lastQuery   = ''


function lifeSpan(p) {
  const b = extractYear(p.birth_date)
  const d = extractYear(p.death_date)
  return [b ? `* ${b}` : null, d ? `† ${d}` : null].filter(Boolean).join('  ')
}

// Vorschläge kommen vom Server (Namen und/oder Jahreszahl, z. B. „Müller 1879“)
async function search(event) {
  const my = ++seq
  lastQuery = event.query.trim()
  try {
    const res = await searchPersons(lastQuery, { limit: 15, exclude: props.excludeIds })
    if (my === seq) suggestions.value = res.items
  } catch {
    if (my === seq) suggestions.value = []
  }
}

function onSelect(event) {
  emit('select', event.value)
  selected.value = null
}

// In einem Dialog setzt dieser beim Öffnen den Fokus selbst (auf „Schließen“) – außer es gibt ein Feld mit autofocus
const rootEl = ref(null)
onMounted(() => rootEl.value?.querySelector('input')?.setAttribute('autofocus', ''))

// ── Neue Person anlegen ──
const open    = ref(false)
const saving  = ref(false)
const form    = ref({ given_name: '', surname: '', sex: 'U' })
const firstEl = ref(null)

async function start() {
  // Suchtext übernehmen; ohne Komma und mit nur einem Wort ist es eher der Vorname, wenn ein Nachname vorgegeben ist
  const q    = typeof selected.value === 'string' ? selected.value.trim() : lastQuery
  const name = props.newSurname && q && !q.includes(',') && !/\s/.test(q)
    ? { given_name: q, surname: props.newSurname }
    : q ? splitNameQuery(q) : { given_name: '', surname: props.newSurname }
  form.value = { ...name, sex: props.newSex }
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
    notify.success(t('person.quickNew.created', { name: [surname, given_name].filter(Boolean).join(', ') }))
    open.value = false
    emit('select', { id: Number(p.id), sex: form.value.sex, given_name, surname })
  } catch {
    notify.error(t('action.saveError'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div v-if="!open" ref="rootEl" class="person-search">
    <AutoComplete
      v-model="selected"
      :suggestions="suggestions"
      :option-label="nameLabel"
      :placeholder="placeholder || t('person.search.placeholder')"
      :delay="250"
      :empty-search-message="t('person.search.noMatch')"
      dropdown
      fluid
      auto-focus
      complete-on-focus
      @complete="search"
      @option-select="onSelect"
    >
      <template #option="{ option }">
        <div :class="['search-option', 'sex-' + (option.sex || 'U')]">
          <span class="search-dot" />
          <span class="search-option-name">{{ nameLabel(option) }}</span>
          <span class="search-option-years">{{ lifeSpan(option) }}</span>
        </div>
      </template>
    </AutoComplete>
    <Button v-if="allowNew" icon="pi pi-user-plus" text rounded size="small"
      :aria-label="t('person.quickNew.button')" v-tooltip.top="t('person.quickNew.button')" @click="start" />
    <Button :label="t('action.cancel')" severity="secondary" text size="small" @click="emit('cancel')" />
  </div>

  <div v-else class="search-new-form" @keydown.enter.prevent="create" @keydown.esc.stop="open = false">
    <InputText ref="firstEl" v-model="form.given_name" size="small" :placeholder="t('person.quickNew.given')"
      :aria-label="t('person.quickNew.given')" />
    <InputText v-model="form.surname" size="small" :placeholder="t('person.quickNew.surname')"
      :aria-label="t('person.quickNew.surname')" />
    <SexSelect v-model="form.sex" />
    <span class="search-new-actions">
      <Button :label="t('person.quickNew.create')" icon="pi pi-check" size="small" :loading="saving"
        :disabled="!form.given_name.trim() && !form.surname.trim()" @click="create" />
      <Button :label="t('action.cancel')" severity="secondary" text size="small" @click="open = false" />
    </span>
    <p class="field-hint search-new-hint">{{ t('person.quickNew.hint') }}</p>
  </div>
</template>

<style scoped>
.person-search { display: flex; gap: .4rem; align-items: center; }
.person-search > :first-child { flex: 1; }

.search-option { display: flex; align-items: center; gap: .5rem; width: 100%; }
.search-dot {
  width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0;
  background: var(--sex-fg, var(--sex-u-fg));
}
.search-option-name  { flex: 1; }
.search-option-years { font-size: .78rem; color: var(--color-muted); font-variant-numeric: tabular-nums; }

.search-new-form {
  display: flex; flex-wrap: wrap; align-items: center; gap: .4rem;
  padding: .5rem; border: 1px dashed var(--color-border); border-radius: 6px;
}
.search-new-form > .p-inputtext { flex: 1 1 8rem; min-width: 0; }
.search-new-actions { display: flex; gap: .25rem; }
.search-new-hint { flex-basis: 100%; margin: 0; }
</style>
