<script setup>
import RecordLink from './RecordLink.vue'
// Ereignisse einer Person: eine Zeile je Ereignis, Klick klappt die Leseansicht auf, der Stift den Editor.
// Auf Wunsch dazwischen Ereignisse der Familie (Heirat, Kinder, Tod von Partner/Eltern).
import { ref, computed, watch, nextTick } from 'vue'
import Button from 'openvue/button'
import ToggleSwitch from 'openvue/toggleswitch'
import MediaStrip from './MediaStrip.vue'
import CitationView from './CitationView.vue'
import PersonEventEditor from './PersonEventEditor.vue'
import { t } from '../i18n/index.js'
import { canEdit } from '../auth.js'
import { focusFirst, focusAt, escapeCloses } from '../focusFirst.js'
import { removeWithUndo } from '../composables/undo.js'
import { displayDate, assoRole } from '../format.js'
import { useRelativeEvents } from '../composables/relativeEvents.js'
import { blankEvent, eventSymbol, eventIcon, eventTitle, viewFields, filledCitations, sortEventsByDate } from '../personModel.js'

const events   = defineModel({ type: Array, required: true })
const open     = defineModel('open', { default: null })            // Index des Ereignisses im Editor
const expanded = defineModel('expanded', { type: Object, default: () => ({}) })   // Leseansicht je Index
const props = defineProps({
  personId: { type: Number, default: null },   // null = neue Person
  errors:   { type: Array, default: () => [] }, // je Ereignis { event_date? }
  refresh:  Number,                             // Beziehungen anderswo geändert
  associatedIn: { type: Array, default: () => [] },   // Rückverweise: wo die Person bei anderen beteiligt ist
})
const emit = defineEmits(['go-person', 'go-family', 'transfer'])

// Je Ereignis: Details bzw. Medienbereich ausdrücklich aufgeklappt
const detailsOpen = ref({})
const mediaOpen   = ref({})

const { showRelativeEvents, relativeEventCount, showInvolvedEvents, involvedEventCount, eventRows } =
  useRelativeEvents(() => props.personId, events, () => props.refresh, () => props.associatedIn)

const excludeIds  = computed(() => props.personId ? [props.personId] : [])
const assoLabel   = a => assoRole(a) ?? t('person.associations.roleNone')
const citationCount = evt => filledCitations(evt.citations).length
const toggle = ei => { expanded.value = { ...expanded.value, [ei]: !expanded.value[ei] } }

// Nach Datum ordnen (beim Verlassen eines Ereignisses und beim Hinzufügen); was je Ereignis aufgeklappt ist,
// wandert mit. Liefert, wo das Ereignis `keep` danach steht.
function reorder(keep = null) {
  const list   = events.value
  const before = [...list]
  if (!sortEventsByDate(list)) return keep ? list.indexOf(keep) : null
  const remap = state => Object.fromEntries(Object.entries(state)
    .map(([i, v]) => [list.indexOf(before[i]), v]).filter(([i]) => i >= 0))
  expanded.value    = remap(expanded.value)
  detailsOpen.value = remap(detailsOpen.value)
  mediaOpen.value   = remap(mediaOpen.value)
  return keep ? list.indexOf(keep) : null
}
// Ereignis verlassen (Editor zu oder ein anderes geöffnet): einordnen, das geöffnete bleibt offen.
// Nicht beim Laden einer Person (neue Liste, open wird zurückgesetzt) – Ansehen ordnet nichts um.
watch([open, events], ([now, list], [prev, prevList]) => {
  if (list !== prevList || prev == null || prev === now) return
  const target = now != null ? events.value[now] : null
  const at = reorder(target)
  if (target && at !== now) open.value = at
})

const listEl = ref(null)
function addEvent(type = 'EVEN') {
  const evt = blankEvent(type)
  events.value.push(evt)
  open.value = reorder(evt) ?? events.value.length - 1
  focusFirst(() => listEl.value?.querySelector('.event-item.open .event-editor'))
}
// Knöpfe für die Grundereignisse, solange sie fehlen (Taufe auch als CHR, Begräbnis auch als Einäscherung)
const QUICK = [['BIRT'], ['BAPM', 'CHR'], ['DEAT'], ['BURI', 'CREM']]
const quickTypes = computed(() => QUICK.filter(types => !events.value.some(e => types.includes(e.event_type))).map(([type]) => type))
function removeEvent(ei) {
  removeWithUndo(events.value, ei, t('undo.event', { name: eventTitle(events.value[ei]) }), () => {
    open.value = null
    expanded.value = {}   // Indizes haben sich verschoben
  })
  focusAt(listEl, LINES, ei, '.event-add-row button')   // nicht auf dem Papierkorb des nächsten Ereignisses bleiben
}

// Tastatur: Bearbeiten setzt den Fokus ins erste Feld, Fertig/Escape zurück auf die Zeile (die nach dem
// Einordnen an anderer Stelle stehen kann)
const LINES = '.event-item:not(.event-rel) > .event-line'
function editEvent(ei) {
  open.value = ei
  focusFirst(() => listEl.value?.querySelector('.event-item.open .event-editor'))
}
async function closeEvent() {
  const evt = events.value[open.value]
  open.value = null
  await nextTick()
  focusAt(listEl, LINES, Math.max(0, events.value.indexOf(evt)))
}
const onEditorKey = () => { if (escapeCloses()) closeEvent() }
const goRel = rel => rel.family ? emit('go-family', rel.familyId) : emit('go-person', rel.personId)
</script>

<template>
  <fieldset>
    <legend>{{ t('person.sections.events') }}</legend>

    <div v-if="personId" class="rel-events-toggles">
      <label v-if="involvedEventCount" class="rel-events-toggle" v-tooltip.left="t('relEvents.involvedHint')">
        <ToggleSwitch v-model="showInvolvedEvents" />
        {{ t('relEvents.involved') }}
        <span class="muted">({{ involvedEventCount }})</span>
      </label>
      <label class="rel-events-toggle" v-tooltip.left="t('relEvents.toggleHint')">
        <ToggleSwitch v-model="showRelativeEvents" />
        {{ t('relEvents.toggle') }}
        <span v-if="showRelativeEvents && relativeEventCount" class="muted">({{ relativeEventCount }})</span>
      </label>
    </div>

    <ul ref="listEl" class="event-list">
      <template v-for="{ evt, ei, rel } in eventRows" :key="rel ? 'rel' + (rel.involved ? 'i' : '') + rel.type + rel.date + (rel.personId ?? rel.familyId) : ei">
      <!-- Ereignis aus der Familie bzw. Beteiligung bei anderen (nur lesen; Klick öffnet Person bzw. Familie) -->
      <li v-if="rel" :class="['event-item', 'event-rel', { 'event-involved': rel.involved }]">
        <div class="event-line" role="button" tabindex="0" @click="goRel(rel)" @keydown.enter.self="goRel(rel)"
          @keydown.space.self.prevent="goRel(rel)">
          <RecordLink :type="rel.family ? 'family' : 'person'" :id="rel.family ? rel.familyId : rel.personId" wrap>
          <span class="event-icon">
            <template v-if="rel.symbol">{{ rel.symbol }}</template>
            <i v-else :class="['pi', rel.involved ? 'pi-users' : rel.family ? 'pi-heart' : 'pi-calendar']" />
          </span>
          <span class="event-type-label" :title="rel.label">{{ rel.label }}</span>
          <span :class="['event-date', 'gedcom-date', { muted: !rel.date }]">{{ rel.date ? displayDate(rel.date) : t('person.eventFields.noDate') }}</span>
          <span class="event-place">
            <strong v-if="rel.name" class="event-value">{{ rel.family && !rel.involved ? t('relEvents.with', { name: rel.name }) : rel.name }}</strong>
            <template v-if="rel.name && rel.place"> · </template>{{ rel.place }}
          </span>
          <span class="event-badges">
            <span v-if="rel.age !== null" class="event-badge" :title="t('relEvents.ageHint')">{{ t('relEvents.age', { age: rel.age }) }}</span>
          </span>
          <span class="name-line-actions">
            <i :class="['pi', rel.family ? 'pi-sitemap' : 'pi-user', 'event-chevron']" />
          </span>
          </RecordLink>
        </div>
      </li>

      <li v-else :class="['event-item', { open: open === ei, viewing: open !== ei && expanded[ei], invalid: errors[ei]?.event_date }]">
        <!-- Zeile -->
        <div v-if="open !== ei" class="event-line" role="button" tabindex="0" :aria-expanded="!!expanded[ei]"
          @click="toggle(ei)" @keydown.enter.self="toggle(ei)" @keydown.space.self.prevent="toggle(ei)">
          <span class="event-icon">
            <template v-if="eventSymbol(evt.event_type)">{{ eventSymbol(evt.event_type) }}</template>
            <i v-else :class="['pi', eventIcon(evt.event_type)]" />
          </span>
          <span class="event-type-label" :title="t('person.eventTypes.' + evt.event_type)">{{ eventTitle(evt) }}</span>
          <span :class="['event-date', 'gedcom-date', { muted: !evt.event_date }]">{{ evt.event_date ? displayDate(evt.event_date) : t('person.eventFields.noDate') }}<template v-if="evt.event_date && evt.event_time">, {{ evt.event_time }}</template></span>
          <span class="event-place">
            <strong v-if="evt.event_value" class="event-value">{{ evt.event_value }}</strong>
            <template v-if="evt.event_value && evt.event_place"> · </template>{{ evt.event_place }}
            <template v-if="evt.cause"> · {{ evt.cause }}</template>
          </span>
          <span class="event-badges">
            <span v-if="citationCount(evt)" class="event-badge" :title="t('person.citations.title')"><i class="pi pi-book" />{{ citationCount(evt) }}</span>
            <span v-if="evt.associations.length" class="event-badge" :title="t('person.associations.title')"><i class="pi pi-users" />{{ evt.associations.length }}</span>
            <span v-if="evt.media.length" class="event-badge" :title="t('media.title')"><i class="pi pi-image" />{{ evt.media.length }}</span>
            <span v-if="evt.notes" class="event-badge" :title="evt.notes"><i class="pi pi-comment" /></span>
          </span>
          <span class="name-line-actions" @click.stop>
            <Button v-if="canEdit" icon="pi pi-pencil" text rounded size="small" :aria-label="t('action.edit')" v-tooltip.top="t('action.edit')" @click="editEvent(ei)" />
            <Button v-if="canEdit" icon="pi pi-trash" text rounded size="small" severity="danger" :aria-label="t('action.remove')" v-tooltip.top="t('action.remove')" @click="removeEvent(ei)" />
            <i :class="['pi', expanded[ei] ? 'pi-chevron-up' : 'pi-chevron-down', 'event-chevron']" />
          </span>
        </div>

        <!-- Leseansicht: alles zum Ereignis, ohne Eingabefelder -->
        <div v-if="open !== ei && expanded[ei]" class="event-view">
          <dl v-if="viewFields(evt).length" class="view-fields">
            <template v-for="f in viewFields(evt)" :key="f.key">
              <dt>{{ f.label }}</dt><dd :class="{ 'gedcom-date': f.key === 'dateLabel', 'view-notes': f.key === 'notes' }">{{ f.value }}</dd>
            </template>
          </dl>
          <div v-if="filledCitations(evt.citations).length" class="event-sub">
            <div class="event-sub-title">{{ t('person.citations.title') }}</div>
            <CitationView v-for="(cit, ci) in filledCitations(evt.citations)" :key="ci" :citation="cit" />
          </div>
          <div v-if="evt.associations.length" class="event-sub">
            <div class="event-sub-title">{{ t('person.associations.title') }}</div>
            <div class="relations-chips">
              <button v-for="(a, ai) in evt.associations" :key="ai" type="button" class="rel-chip rel-chip-sm"
                :disabled="!a.person_id" @click="$emit('go-person', a.person_id)">
                <span class="rel-name">{{ a.person_label || a.name || '–' }}</span>
                <span v-if="assoLabel(a)" class="rel-years">{{ assoLabel(a) }}</span>
                <i v-if="a.notes" class="pi pi-comment rel-note" v-tooltip.top="a.notes" />
              </button>
            </div>
          </div>
          <div v-if="evt.media.length" class="event-sub">
            <div class="event-sub-title">{{ t('media.title') }}</div>
            <MediaStrip :model-value="evt.media" readonly />
          </div>
          <p v-if="!viewFields(evt).length && !filledCitations(evt.citations).length && !evt.associations.length && !evt.media.length"
            class="field-hint">{{ t('person.eventFields.noDetails') }}</p>
        </div>

        <PersonEventEditor v-if="open === ei" :event="evt" :index="ei" :date-error="errors[ei]?.event_date ?? ''"
          :exclude-ids="excludeIds" :other-events="events.filter(e => e !== evt)" v-model:details-open="detailsOpen[ei]" v-model:media-open="mediaOpen[ei]"
          :can-transfer="!!personId" :person-id="personId" @transfer="emit('transfer', evt)"
          @remove="removeEvent(ei)" @done="closeEvent" @keydown.esc.capture="onEditorKey" />
      </li>
      </template>
    </ul>

    <div v-if="canEdit" class="event-add-row">
      <Button v-for="type in quickTypes" :key="type" :label="t('person.eventTypes.' + type)" icon="pi pi-plus" text size="small"
        @click="addEvent(type)" />
      <Button :label="quickTypes.length ? t('person.eventFields.addOther') : t('person.eventFields.addBtn')" icon="pi pi-plus"
        text size="small" severity="secondary" @click="addEvent()" />
    </div>
  </fieldset>
</template>
