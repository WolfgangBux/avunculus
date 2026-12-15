<script setup>
// Regel-Baukasten der erweiterten Suche: eine Gruppe „alle / mindestens eine / keine der folgenden Bedingungen“,
// darin Regeln und weitere Gruppen (rekursiv). Bearbeitet das übergebene Objekt { match, rules } direkt.
// Aufbau der Regeln: backend/lib/PersonFilter.php.
import { computed } from 'vue'
import InputText from 'openvue/inputtext'
import InputNumber from 'openvue/inputnumber'
import Select from 'openvue/select'
import SelectButton from 'openvue/selectbutton'
import Button from 'openvue/button'
import Checkbox from 'openvue/checkbox'
import PlacePicker from './PlacePicker.vue'
import PersonPicker from './PersonPicker.vue'
import SavedSearchSelect from './SavedSearchSelect.vue'
import SourcePicker from './SourcePicker.vue'
import RuleGroup from './RuleGroup.vue'
import { t, locale } from '../i18n/index.js'
import { EVENT_TYPE_VALUES, ATTRIBUTE_VALUES, LDS_VALUES, isAttribute } from '../personModel.js'
import { blankRule, ANY, RULES, FAMILY_EVENT_TYPES } from '../ruleModel.js'

const props = defineProps({
  group:  { type: Object, required: true },   // { match, rules }
  depth:  { type: Number, default: 0 },
  selfId: { type: Number, default: null },    // die gerade bearbeitete gespeicherte Suche (nicht als Regel wählbar)
  kind:   { type: String, default: 'person' }, // Suche nach Personen oder Familien
})
const emit = defineEmits(['remove'])
const MAX_DEPTH = 3

const matchOptions = computed(() => ['all', 'any', 'none'].map(v => ({ value: v, label: t('advSearch.match.' + v) })))
const isFamily = computed(() => props.kind === 'family')
const ruleOptions = computed(() => RULES[props.kind].map(v => ({ value: v, label: t((isFamily.value ? 'advSearch.familyRules.' : 'advSearch.rules.') + v) })))
const familyRoleOptions = computed(() => ['any', 'partner', 'child'].map(v => ({ value: v, label: t('advSearch.familyRole.' + v) })))
const partnersOptions = computed(() => ['two', 'one', 'none'].map(v => ({ value: v, label: t('advSearch.partners.' + v) })))
const sexOptions = computed(() => ['M', 'F', 'X', 'U'].map(v => ({ value: v, label: t('sex.' + v) })))
const parentOptions = computed(() => [{ value: true, label: t('advSearch.parents.yes') }, { value: false, label: t('advSearch.parents.no') }])
const hasOptions = computed(() => [{ value: true, label: t('advSearch.has') }, { value: false, label: t('advSearch.hasNot') }])
const citedOptions = computed(() => [ANY, 'yes', 'no'].map(v => ({ value: v, label: t('advSearch.cited.' + v) })))
const typeOptions = computed(() => {
  const sorted = list => list.map(v => ({ value: v, label: t((isFamily.value ? 'family' : 'person') + '.eventTypes.' + v) })).sort((a, b) => a.label.localeCompare(b.label, locale.value))
  if (isFamily.value) return [{ value: ANY, label: t('advSearch.anyEvent') }, ...sorted(FAMILY_EVENT_TYPES)]
  return [
    { value: ANY, label: t('advSearch.anyEvent') },
    { value: '__events', label: t('person.eventGroups.events'), header: true }, ...sorted(EVENT_TYPE_VALUES),
    { value: '__attributes', label: t('person.eventGroups.attributes'), header: true }, ...sorted(ATTRIBUTE_VALUES),
    { value: '__lds', label: t('person.eventGroups.lds'), header: true }, ...sorted(LDS_VALUES),
  ]
})
const showValue = r => !isFamily.value && (r.type === ANY || r.type === 'EVEN' || isAttribute(r.type))

function changeType(i, rule) {
  props.group.rules.splice(i, 1, blankRule(rule))
}
const add      = () => props.group.rules.push(blankRule(RULES[props.kind][0]))
const addGroup = () => props.group.rules.push({ rule: 'group', match: 'all', rules: [blankRule(RULES[props.kind][0])] })
const remove   = i => props.group.rules.splice(i, 1)
</script>

<template>
  <div :class="['rule-group', { 'rule-group-nested': depth > 0 }]">
    <div class="rule-group-head">
      <Select v-model="group.match" :options="matchOptions" option-label="label" option-value="value" size="small" :aria-label="t('advSearch.matchLabel')" />
      <span class="muted">{{ t('advSearch.matchSuffix') }}</span>
      <Button v-if="depth > 0" icon="pi pi-times" text rounded size="small" severity="secondary" class="rule-group-remove"
        :aria-label="t('advSearch.removeGroup')" v-tooltip.top="t('advSearch.removeGroup')" @click="emit('remove')" />
    </div>

    <div v-for="(r, i) in group.rules" :key="i" :class="['rule-row', { 'rule-row-group': r.rule === 'group' }]">
      <RuleGroup v-if="r.rule === 'group'" :group="r" :depth="depth + 1" :self-id="selfId" :kind="kind" @remove="remove(i)" />
      <template v-else>
        <Select :model-value="r.rule" :options="ruleOptions" option-label="label" option-value="value" size="small" class="rule-type"
          :aria-label="t('advSearch.ruleLabel')" @update:model-value="v => changeType(i, v)" />

        <!-- Name -->
        <template v-if="r.rule === 'name'">
          <InputText v-model="r.given" size="small" :placeholder="t('advSearch.given')" :aria-label="t('advSearch.given')" />
          <InputText v-model="r.surname" size="small" :placeholder="t('advSearch.surname')" :aria-label="t('advSearch.surname')" />
        </template>

        <Select v-else-if="r.rule === 'sex'" v-model="r.value" :options="sexOptions" option-label="label" option-value="value" size="small" />

        <SelectButton v-else-if="r.rule === 'parents'" v-model="r.has" :options="parentOptions" option-label="label" option-value="value"
          :allow-empty="false" size="small" />

        <!-- Ereignis -->
        <template v-else-if="r.rule === 'event'">
          <SelectButton v-model="r.has" :options="hasOptions" option-label="label" option-value="value" :allow-empty="false" size="small" />
          <Select v-model="r.type" :options="typeOptions" option-label="label" option-value="value" option-disabled="header"
            filter size="small" class="rule-event-type" :aria-label="t('advSearch.eventType')">
            <template #option="{ option }"><span :class="{ 'select-group-header': option.header }">{{ option.label }}</span></template>
          </Select>
          <span class="rule-years">
            <InputNumber v-model="r.from" :use-grouping="false" :min="1" :max="9999" size="small" input-class="rule-year" :placeholder="t('advSearch.from')" :aria-label="t('advSearch.from')" />
            <span class="muted">–</span>
            <InputNumber v-model="r.to" :use-grouping="false" :min="1" :max="9999" size="small" input-class="rule-year" :placeholder="t('advSearch.to')" :aria-label="t('advSearch.to')" />
          </span>
          <div class="rule-place">
            <PlacePicker v-model:place-id="r.place" v-model:place-name="r.place_label" :allow-new="false" size="small" :placeholder="t('advSearch.place')" />
          </div>
          <InputText v-if="showValue(r)" v-model="r.value" size="small" class="rule-value" :placeholder="t('advSearch.value')" :aria-label="t('advSearch.value')" />
          <Select v-model="r.cited" :options="citedOptions" option-label="label" option-value="value" size="small" :aria-label="t('advSearch.cited.label')" />
        </template>

        <!-- Vorfahren, Nachkommen, Blutsverwandte von … -->
        <template v-else-if="['ancestors', 'descendants', 'relatives'].includes(r.rule)">
          <PersonPicker v-model="r.person" v-model:label="r.person_label" class="rule-person" :placeholder="t('advSearch.person')" />
          <template v-if="r.rule !== 'relatives'">
            <InputNumber v-model="r.generations" :use-grouping="false" :min="1" :max="50" size="small" input-class="rule-year"
              :placeholder="t('advSearch.allGenerations')" :aria-label="t('advSearch.generations')" v-tooltip.top="t('advSearch.generations')" />
            <label class="rule-check"><Checkbox v-model="r.self" binary /> {{ t('advSearch.self') }}</label>
          </template>
          <label v-else class="rule-check"><Checkbox v-model="r.partners" binary /> {{ t('advSearch.withPartners') }}</label>
        </template>

        <!-- belegt durch Quelle -->
        <template v-else-if="r.rule === 'source'">
          <div class="rule-source">
            <SourcePicker v-model:source-id="r.source" v-model:label="r.source_label" v-model:text="r.title" text-option size="small" :placeholder="t('advSearch.source')" />
          </div>
          <InputText v-model="r.page" size="small" class="rule-value" :placeholder="t('advSearch.page')" :aria-label="t('advSearch.page')" />
        </template>

        <!-- Familien: Kinder, Partner -->
        <span v-else-if="r.rule === 'children'" class="rule-years">
          <InputNumber v-model="r.min" :use-grouping="false" :min="0" :max="99" size="small" input-class="rule-year" :placeholder="t('advSearch.min')" :aria-label="t('advSearch.min')" />
          <span class="muted">–</span>
          <InputNumber v-model="r.max" :use-grouping="false" :min="0" :max="99" size="small" input-class="rule-year" :placeholder="t('advSearch.max')" :aria-label="t('advSearch.max')" />
          <span class="muted">{{ t('advSearch.childrenUnit') }}</span>
        </span>
        <Select v-else-if="r.rule === 'partners'" v-model="r.value" :options="partnersOptions" option-label="label" option-value="value" size="small" />
        <template v-else-if="r.rule === 'partner'">
          <SavedSearchSelect v-model="r.search" kind="person" class="rule-saved" />
          <label class="rule-check"><Checkbox v-model="r.both" binary /> {{ t('advSearch.bothPartners') }}</label>
        </template>

        <!-- Personen: Mitglied einer Familie aus einer Familiensuche -->
        <template v-else-if="r.rule === 'family'">
          <SavedSearchSelect v-model="r.search" kind="family" class="rule-saved" />
          <Select v-model="r.role" :options="familyRoleOptions" option-label="label" option-value="value" size="small" />
        </template>

        <SavedSearchSelect v-else-if="r.rule === 'saved'" v-model="r.id" :kind="kind" :exclude="selfId" class="rule-saved" />

        <Button icon="pi pi-times" text rounded size="small" severity="secondary" class="rule-remove" :aria-label="t('action.remove')" @click="remove(i)" />
      </template>
    </div>

    <div class="rule-group-add">
      <Button :label="t('advSearch.addRule')" icon="pi pi-plus" text size="small" @click="add" />
      <Button v-if="depth < MAX_DEPTH" :label="t('advSearch.addGroup')" icon="pi pi-sitemap" text size="small" @click="addGroup" />
    </div>
  </div>
</template>

<style scoped>
.rule-group { display: flex; flex-direction: column; gap: .4rem; }
.rule-group-nested { border: 1px dashed var(--color-border-strong); border-radius: var(--radius-sm); padding: .5rem .6rem; background: var(--color-surface); flex: 1; }
.rule-group-head { display: flex; align-items: center; gap: .5rem; font-size: .85rem; }
.rule-group-remove { margin-left: auto; }
.rule-row { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem .5rem; padding: .4rem .5rem; border: 1px solid var(--color-border);
            border-radius: var(--radius-sm); background: var(--color-surface-alt); }
.rule-row-group { padding: 0; border: 0; background: none; }
.rule-type { width: 13.5rem; }
.rule-event-type { width: 12rem; }
.rule-years { display: inline-flex; align-items: center; gap: .3rem; }
:deep(.rule-year) { width: 4.6rem; text-align: center; }
.rule-place { flex: 1; min-width: 11rem; }
.rule-value { width: 8.5rem; }
.rule-source { flex: 1; min-width: 16rem; max-width: 30rem; }
.rule-person { flex: 1; min-width: 14rem; max-width: 24rem; }
.rule-saved { min-width: 16rem; }
.rule-check { display: inline-flex; align-items: center; gap: .35rem; font-size: .85rem; cursor: pointer; }
.rule-remove { margin-left: auto; }
.rule-group-add { display: flex; gap: .3rem; }
</style>
