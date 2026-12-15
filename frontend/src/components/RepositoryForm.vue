<script setup>
import RecordLink from './RecordLink.vue'
import BookmarkButton from './BookmarkButton.vue'
import { ref, computed, watch } from 'vue'
import InputText from 'openvue/inputtext'
import Select from 'openvue/select'
import Button from 'openvue/button'
import Textarea from 'openvue/textarea'
import LastChange from './LastChange.vue'
import SaveStatus from './SaveStatus.vue'
import { createRepository, updateRepository, mergeRepository, fetchRepositories } from '../api/repositories.js'
import { useNotify, useAsk } from '../composables/feedback.js'
import { useRecordAutosave } from '../composables/autosave.js'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import IdentifierList from './IdentifierList.vue'
import { identifiersFromApi, identifiersToApi, filledIdentifiers, adoptIdentifiers } from '../identifiers.js'

/** Archiv / Aufbewahrungsort (GEDCOM REPO) anlegen oder bearbeiten */
const props = defineProps({ editRepository: { type: Object, default: null } })
const emit  = defineEmits(['saved', 'open-source', 'merged'])

const FIELDS = ['name', 'address', 'postal_code', 'city', 'state', 'country', 'phone', 'email', 'fax', 'website', 'notes']
const blank  = () => ({ ...Object.fromEntries(FIELDS.map(f => [f, ''])), identifiers: [] })

const form  = ref(blank())
const error = ref('')

const isEditing = computed(() => !!props.editRepository)
const sources   = computed(() => props.editRepository?.sources ?? [])

const { status, flush } = useRecordAutosave({
  form,
  record:  () => props.editRepository,
  enabled: () => canEdit.value,
  load(repo) {
    form.value  = { ...blank(), ...(repo ? Object.fromEntries(FIELDS.map(f => [f, repo[f] ?? ''])) : {}),
                    identifiers: identifiersFromApi(repo?.identifiers) }
    error.value = ''
  },
  payload: f => ({ ...f, identifiers: identifiersToApi(f.identifiers) }),
  before:  f => filledIdentifiers(f.identifiers),
  adopt:   (rows, data, repo) => adoptIdentifiers(rows, data.identifiers, repo.identifiers),
  validate(f, { current, isNew }) {
    const ok = !!f.name.trim()
    // neues Archiv: bis ein Name da ist, nur der Hinweis oben
    if (current) error.value = ok || isNew ? '' : t('repository.nameRequired')
    return ok
  },
  save:  (id, data) => id ? updateRepository(id, data) : createRepository(data),
  saved: (repo, shown) => emit('saved', repo, shown),
})

// ── Zusammenführen: dieses Archiv geht in einem anderen auf ─────
const notify  = useNotify()
const ask     = useAsk()
const others  = ref([])
const mergeId = ref(null)
watch(() => props.editRepository?.id, async id => {
  mergeId.value = null
  if (!id || !canEdit.value) return
  try { others.value = (await fetchRepositories()).filter(r => r.id !== id) } catch { others.value = [] }
}, { immediate: true })
const mergeOptions = computed(() => others.value.map(r => ({ value: r.id, label: r.name })))
async function merge() {
  if (!mergeId.value) return
  await flush()   // ausstehende Änderungen erst speichern, sie gehen sonst mit dem Archiv verloren
  const target = others.value.find(r => r.id === mergeId.value)
  if (!(await ask(t('repository.mergeConfirm', { name: props.editRepository.name, target: target?.name ?? '', n: sources.value.length }),
                  { acceptLabel: t('repository.merge'), danger: false }))) return
  try {
    const repo = await mergeRepository(props.editRepository.id, mergeId.value)
    notify.success(t('repository.merged', { name: repo.name }))
    emit('merged', repo)
  } catch (e) {
    notify.error(e?.error ?? t('action.saveError'))
  }
}

const websiteHref = computed(() => { const w = form.value.website; return /^https?:\/\//i.test(w) ? w : w ? 'https://' + w : '' })
</script>

<template>
  <div class="card">
    <div class="card-title-row">
      <h2 class="card-title">{{ isEditing ? (canEdit ? t('repository.editTitle') : form.name) : t('repository.newTitle') }}</h2>
      <BookmarkButton type="repository" :id="editRepository?.id ?? null" />
      <SaveStatus v-if="canEdit" :status="status" :is-new="!isEditing" :incomplete="t('autosave.incompleteRepository')" @retry="flush" />
    </div>

    <form :class="{ 'read-only': !canEdit }" novalidate @submit.prevent="flush">
      <fieldset>
        <legend>{{ t('repository.sections.main') }}</legend>
        <div class="form-row">
          <div class="form-group span-2">
            <label for="repo_name">{{ t('repository.fields.name') }} *</label>
            <InputText id="repo_name" v-model.trim="form.name" :invalid="!!error" :placeholder="t('repository.fields.namePlaceholder')"
              fluid />
            <small v-if="error" class="error-msg">{{ error }}</small>
          </div>
        </div>
      </fieldset>

      <fieldset>
        <legend>{{ t('repository.sections.address') }}</legend>
        <div class="form-row">
          <div class="form-group span-2">
            <label for="repo_addr">{{ t('repository.fields.address') }}</label>
            <Textarea id="repo_addr" v-model="form.address" rows="1" auto-resize :placeholder="t('repository.fields.addressPlaceholder')" fluid />
          </div>
          <div class="form-group">
            <label for="repo_post">{{ t('repository.fields.postalCode') }}</label>
            <InputText id="repo_post" v-model.trim="form.postal_code" fluid />
          </div>
          <div class="form-group">
            <label for="repo_city">{{ t('repository.fields.city') }}</label>
            <InputText id="repo_city" v-model.trim="form.city" fluid />
          </div>
          <div class="form-group">
            <label for="repo_stae">{{ t('repository.fields.state') }}</label>
            <InputText id="repo_stae" v-model.trim="form.state" fluid />
          </div>
          <div class="form-group">
            <label for="repo_ctry">{{ t('repository.fields.country') }}</label>
            <InputText id="repo_ctry" v-model.trim="form.country" fluid />
          </div>
        </div>
      </fieldset>

      <fieldset>
        <legend>{{ t('repository.sections.contact') }}</legend>
        <div class="form-row">
          <div class="form-group">
            <label for="repo_phon">{{ t('repository.fields.phone') }}</label>
            <InputText id="repo_phon" v-model.trim="form.phone" fluid />
          </div>
          <div class="form-group">
            <label for="repo_mail">{{ t('repository.fields.email') }}</label>
            <InputText id="repo_mail" v-model.trim="form.email" type="email" fluid />
          </div>
          <div class="form-group">
            <label for="repo_fax">{{ t('repository.fields.fax') }}</label>
            <InputText id="repo_fax" v-model.trim="form.fax" fluid />
          </div>
          <div class="form-group span-2">
            <label for="repo_www">{{ t('repository.fields.website') }}</label>
            <div class="repo-select-row">
              <InputText id="repo_www" v-model.trim="form.website" placeholder="https://…" fluid />
              <a v-if="websiteHref" :href="websiteHref" target="_blank" rel="noopener" class="repo-link"
                :title="t('repository.openWebsite')"><i class="pi pi-external-link" /></a>
            </div>
          </div>
        </div>
      </fieldset>

      <fieldset>
        <legend>{{ t('identifiers.title') }}</legend>
        <IdentifierList :rows="form.identifiers" id-prefix="repo_idn" />
        <p v-if="!form.identifiers.length" class="field-hint">{{ t('identifiers.hint') }}</p>
      </fieldset>

      <fieldset>
        <legend>{{ t('person.sections.notes') }}</legend>
        <Textarea v-model="form.notes" rows="2" auto-resize :aria-label="t('person.notes.label')" fluid />
      </fieldset>

      <!-- Quellen in diesem Archiv -->
      <fieldset v-if="isEditing">
        <legend>{{ t('repository.sources', { n: sources.length }) }}</legend>
        <p v-if="!sources.length" class="field-hint">{{ t('repository.noSources') }}</p>
        <ul v-else class="repo-sources">
          <li v-for="s in sources" :key="s.id">
            <RecordLink type="source" :id="s.id" class="repo-source" @click="emit('open-source', s.id)">
              <i class="pi pi-book" />
              <span class="repo-source-title">{{ s.title }}</span>
              <span v-if="canEdit && (s.call_number)" class="repo-source-caln">{{ s.call_number }}</span>
            </RecordLink>
          </li>
        </ul>
      </fieldset>

    </form>

    <fieldset v-if="canEdit && isEditing && mergeOptions.length" class="place-section">
      <legend>{{ t('repository.mergeTitle') }}</legend>
      <div class="place-add-row">
        <Select v-model="mergeId" :options="mergeOptions" option-label="label" option-value="value" size="small"
          :placeholder="t('repository.mergePlaceholder')" filter show-clear fluid />
        <Button type="button" :label="t('repository.merge')" icon="pi pi-arrow-right-arrow-left" size="small" outlined
          :disabled="!mergeId" @click="merge" />
      </div>
      <small class="field-hint">{{ t('repository.mergeHint') }}</small>
    </fieldset>
    <LastChange type="repository" :id="editRepository?.id" :label="editRepository?.name" :stamp="editRepository" />
  </div>
</template>
