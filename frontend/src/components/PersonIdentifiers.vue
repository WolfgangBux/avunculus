<script setup>
// Kennungen der Person bei Online-Anbietern (FamilySearch, WikiTree …) und in anderen Programmen, dazu eigene Links
// (z. B. der Eintrag im eigenen Stammbaum bei MyHeritage). Eine Liste; der Anbieter entscheidet, was eine Zeile ist:
//   – Kennung: gespeichert als Kennnummer (IDNO), die Nummer als Wert, Anbieter bzw. eigene Art als Art; wird exportiert.
//     Wo der Anbieter feste Profiladressen hat, wird die Nummer zum Link.
//   – Link: Bezeichnung und Adresse (person_links), wird nie exportiert und ist nur für Angemeldete sichtbar.
// Kennnummern mit Datum, Ort oder Quellen stehen weiter bei den Ereignissen.
import { ref, computed } from 'vue'
import InputText from 'openvue/inputtext'
import Select from 'openvue/select'
import Button from 'openvue/button'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { focusLast } from '../focusFirst.js'
import { blankIdentifier, isLinkUrl } from '../personModel.js'
import { PROVIDERS, providerOf, identifierLabel, identifierUrl } from '../personIds.js'
import { LOOKUPS, lookupFacts, parseProfileUrl } from '../personLookup.js'

const props = defineProps({
  person: { type: Object, required: true },   // Formularstand: Namen, Ereignisse, Geschlecht (für die Online-Suche)
})

const identifiers = defineModel({ type: Array, required: true })
const links       = defineModel('links', { type: Array, default: () => [] })

const CUSTOM = '__custom'
const LINK   = '__link'
const providerOptions = computed(() => [
  ...PROVIDERS.map(p => ({ value: p.key, label: p.label })),
  { value: CUSTOM, label: t('person.identifiers.custom') },
  { value: LINK,   label: t('person.identifiers.link') },
])
const providerKey = row => providerOf(row.event_descriptor)?.key ?? CUSTOM
const valuePlaceholder = row => t('person.identifiers.placeholders.' + (providerOf(row.event_descriptor)?.key ?? 'custom'))

// Anbieter wechseln – „Link“ macht aus der Kennung einen Link und umgekehrt (die Zeile wandert in die andere Liste)
function setProvider(i, key) {
  const row = identifiers.value[i]
  if (key === LINK) {
    identifiers.value.splice(i, 1)
    const v = String(row.event_value ?? '').trim()
    links.value.push({ id: null, label: providerOf(row.event_descriptor)?.label ?? row.event_descriptor ?? '', url: isLinkUrl(v) ? v : '' })
    focusLast(rootEl, '.pid-row')
    return
  }
  const p = PROVIDERS.find(x => x.key === key)
  if (p) row.event_descriptor = p.type
  else if (providerOf(row.event_descriptor)) row.event_descriptor = ''
}
function linkToIdentifier(i, key) {
  if (key === LINK) return
  const [link] = links.value.splice(i, 1)
  const p = PROVIDERS.find(x => x.key === key)
  identifiers.value.push(blankIdentifier(p ? p.type : link.label))
  focusLast(rootEl, '.pid-row-id')
}

const rootEl = ref(null)
function add() {
  identifiers.value.push(blankIdentifier(PROVIDERS[0].type))
  focusLast(rootEl, '.pid-row-id')
}

// ── Online suchen: Suchseiten der Anbieter mit den Angaben der Person, gefundenes Profil übernehmen ──
const searching  = ref(false)
const facts      = computed(() => searching.value ? lookupFacts(props.person) : null)
const lookups    = computed(() => !facts.value ? [] : LOOKUPS.filter(l => !l.needs || facts.value[l.needs]).map(l => ({
  key: l.key, label: l.label + (l.note ? ` (${t('person.identifiers.search.' + l.note)})` : ''), url: l.url(facts.value),
})))
const profileUrl = ref('')
const profileMsg = ref('')   // 'invalid' | 'exists' | ''
function takeProfile() {
  const p = parseProfileUrl(profileUrl.value)
  profileMsg.value = ''
  if (!p) { profileMsg.value = 'invalid'; return }
  const exists = p.type
    ? identifiers.value.some(r => providerOf(r.event_descriptor)?.type === p.type && r.event_value?.trim() === p.value)
    : links.value.some(l => l.url === p.url)
  if (exists) { profileMsg.value = 'exists'; return }
  if (p.type) identifiers.value.push({ ...blankIdentifier(p.type), event_value: p.value })
  else links.value.push({ id: null, label: p.label, url: p.url })
  profileUrl.value = ''
}
// ganze Profiladresse statt der Nummer in eine Zeile eingefügt: Anbieter und Nummer daraus nehmen
function adoptUrl(row) {
  const p = parseProfileUrl(row.event_value)
  if (p?.type) Object.assign(row, { event_descriptor: p.type, event_value: p.value })
}

const remove     = i => identifiers.value.splice(i, 1)
const removeLink = i => links.value.splice(i, 1)
const linkTitle  = l => l.label || (() => { try { return new URL(l.url).hostname.replace(/^www\./, '') } catch { return l.url } })()
const shown      = computed(() => canEdit.value || identifiers.value.length || links.value.length)
</script>

<template>
  <fieldset ref="rootEl" v-if="shown">
    <legend>{{ t('person.identifiers.title') }}</legend>

    <!-- bearbeiten -->
    <template v-if="canEdit">
      <div v-for="(row, i) in identifiers" :key="row.id ?? 'n' + i" class="pid-row pid-row-id">
        <Select :model-value="providerKey(row)" :options="providerOptions" option-label="label" option-value="value" size="small"
          :input-id="'pid_prov' + i" :aria-label="t('person.identifiers.provider')" @update:model-value="v => setProvider(i, v)" />
        <InputText v-if="providerKey(row) === CUSTOM" v-model.trim="row.event_descriptor" size="small"
          :placeholder="t('person.identifiers.typePlaceholder')" :aria-label="t('person.identifiers.type')" />
        <InputText v-model.trim="row.event_value" size="small" :id="'pid_val' + i" :placeholder="valuePlaceholder(row)"
          :aria-label="t('person.identifiers.value')" :class="{ 'pid-span-2': providerKey(row) !== CUSTOM }" @change="adoptUrl(row)" />
        <a v-if="identifierUrl(row.event_descriptor, row.event_value)" :href="identifierUrl(row.event_descriptor, row.event_value)"
          target="_blank" rel="noopener" class="pid-open" :title="t('person.identifiers.open')" :aria-label="t('person.identifiers.open')">
          <i class="pi pi-external-link" /></a>
        <span v-else />
        <Button type="button" icon="pi pi-trash" text rounded severity="danger" size="small"
          :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="remove(i)" />
      </div>
      <div v-for="(l, i) in links" :key="l.id ?? 'l' + i" class="pid-row pid-row-link">
        <Select :model-value="LINK" :options="providerOptions" option-label="label" option-value="value" size="small"
          :input-id="'pid_lprov' + i" :aria-label="t('person.identifiers.provider')" @update:model-value="v => linkToIdentifier(i, v)" />
        <InputText v-model.trim="l.label" size="small" maxlength="120" :placeholder="t('person.identifiers.linkLabel')"
          :aria-label="t('person.identifiers.linkLabel')" />
        <InputText v-model.trim="l.url" size="small" type="url" :id="'pid_url' + i" :placeholder="t('person.identifiers.linkUrl')"
          :aria-label="t('person.identifiers.linkUrl')" :invalid="!!l.url && !isLinkUrl(l.url)" />
        <a v-if="isLinkUrl(l.url)" :href="l.url" target="_blank" rel="noopener" class="pid-open"
          :title="t('person.identifiers.open')" :aria-label="t('person.identifiers.open')"><i class="pi pi-external-link" /></a>
        <span v-else />
        <Button type="button" icon="pi pi-trash" text rounded severity="danger" size="small"
          :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="removeLink(i)" />
      </div>
      <p v-if="!identifiers.length && !links.length" class="field-hint">{{ t('person.identifiers.hint') }}</p>
      <p v-else-if="links.length" class="field-hint">{{ t('person.identifiers.linkHint') }}</p>
      <Button type="button" :label="t('person.identifiers.add')" icon="pi pi-id-card" text size="small" class="slot-add" @click="add" />
      <Button type="button" :label="t('person.identifiers.search.button')" icon="pi pi-search" text size="small" class="slot-add"
        :aria-expanded="searching" aria-controls="pid-search" @click="searching = !searching" />

      <div v-if="searching" id="pid-search" class="pid-search">
        <p v-if="!facts" class="field-hint">{{ t('person.identifiers.search.noName') }}</p>
        <template v-else>
          <div class="pid-search-links">
            <a v-for="l in lookups" :key="l.key" :href="l.url" target="_blank" rel="noopener noreferrer">{{ l.label }}
              <i class="pi pi-external-link pid-icon" /></a>
          </div>
          <p class="field-hint">{{ t('person.identifiers.search.hint') }}</p>
        </template>
        <div class="pid-take">
          <InputText v-model.trim="profileUrl" type="url" size="small" :placeholder="t('person.identifiers.search.urlPlaceholder')"
            :aria-label="t('person.identifiers.search.urlPlaceholder')" :invalid="profileMsg === 'invalid'"
            @update:model-value="profileMsg = ''" @keydown.enter.prevent="takeProfile" />
          <Button type="button" :label="t('person.identifiers.search.take')" icon="pi pi-check" size="small" outlined
            :disabled="!profileUrl" @click="takeProfile" />
        </div>
        <small v-if="profileMsg" :class="profileMsg === 'invalid' ? 'error-msg' : 'field-hint'" role="status">
          {{ t('person.identifiers.search.' + profileMsg) }}</small>
      </div>
    </template>

    <!-- nur lesen -->
    <dl v-else class="view-fields">
      <template v-for="(row, i) in identifiers" :key="'i' + i">
        <dt>{{ identifierLabel(row.event_descriptor) }}</dt>
        <dd>
          <a v-if="identifierUrl(row.event_descriptor, row.event_value)" :href="identifierUrl(row.event_descriptor, row.event_value)"
            target="_blank" rel="noopener">{{ row.event_value }} <i class="pi pi-external-link pid-icon" /></a>
          <template v-else>{{ row.event_value }}</template>
        </dd>
      </template>
      <template v-for="(l, i) in links" :key="'l' + i">
        <dt>{{ linkTitle(l) }}</dt>
        <dd><a :href="l.url" target="_blank" rel="noopener">{{ l.url }} <i class="pi pi-external-link pid-icon" /></a></dd>
      </template>
    </dl>
  </fieldset>
</template>

<style scoped>
.pid-row { display: grid; grid-template-columns: minmax(0, 11rem) minmax(0, 1fr) minmax(0, 1fr) 2rem auto; gap: .4rem; align-items: center; }
.pid-row + .pid-row { margin-top: .35rem; }
.pid-span-2 { grid-column: span 2; }
.pid-open { display: inline-flex; justify-content: center; color: var(--color-primary); }
.pid-icon { font-size: .7rem; }
.pid-search { margin-top: .4rem; padding: .6rem .75rem; border: 1px solid var(--color-border); border-radius: 6px; }
.pid-search-links { display: flex; flex-wrap: wrap; gap: .35rem 1rem; }
.pid-search-links a { white-space: nowrap; color: var(--color-primary); text-decoration: none; }
.pid-search-links a:hover { text-decoration: underline; }
.pid-search .field-hint { margin-top: .35rem; }
.pid-take { display: flex; gap: .4rem; margin-top: .5rem; }
.pid-take > :first-child { flex: 1; min-width: 0; }
.view-fields a { word-break: break-all; }
@media (max-width: 600px) {
  .pid-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 2rem auto; }
  .pid-row > :first-child { grid-column: 1 / -1; }
}
</style>
