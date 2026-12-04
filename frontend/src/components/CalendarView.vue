<script setup>
// Kalender: Tag, Monat und Jahr getrennt wählbar, jeder Teil auch offen („alle“) –
//   nur Tag → alles an einem 4.; nur Monat → alles im August; Monat + Jahr → August 1723;
//   Tag + Monat + Jahr → 2. August 1723; Tag + Monat → 2. August aus allen Jahren; nur Jahr → 1723.
// Dazu Filter (Geschlecht, Ereignisse) wie in webtrees. Ergebnis: Personen und Familien nebeneinander.
// Daten: GET /calendar. Auswahl in der Adresse: routeId = (JJJJMMTT)·10 + 4 (0 = Teil offen).
import { ref, computed, watch } from 'vue'
import Select from 'openvue/select'
import InputNumber from 'openvue/inputnumber'
import RecordLink from './RecordLink.vue'
import PlacePicker from './PlacePicker.vue'
import { fetchCalendar } from '../api/calendar.js'
import { currentTreeId } from '../trees.js'
import { GEDCOM_MONTHS } from '../gedcom.js'
import { t } from '../i18n/index.js'
import { displayDate, nameParts, sexClass } from '../format.js'

const routeId = defineModel('routeId', { default: null })
const emit = defineEmits(['open-person', 'open-family'])

// ── Auswahl (0 = alle) ────────────────────────────────────
const now   = new Date()
const today = { year: now.getFullYear(), month: now.getMonth() + 1, day: now.getDate() }
const MARK  = 4   // Kennung der Adressform (frühere Formen fallen auf die Vorgabe zurück)

function decode(id) {
  const n = Number(id)
  if (!n || n % 10 !== MARK) return { day: today.day, month: today.month, year: 0 }   // Vorgabe: heute, alle Jahre
  const date = Math.floor(n / 10)
  const s = { year: Math.floor(date / 10000), month: Math.floor(date / 100) % 100, day: date % 100 }
  return s.month <= 12 && s.day <= 31 ? s : { day: today.day, month: today.month, year: 0 }
}
const encode = s => (s.year * 10000 + s.month * 100 + s.day) * 10 + MARK

const sel = ref(decode(routeId.value))
watch(routeId, id => { if (id !== encode(sel.value)) sel.value = decode(id) })
watch(sel, s => { routeId.value = encode(s) }, { deep: true, immediate: true })

const set = patch => { sel.value = { ...sel.value, ...patch } }
const daysIn = (y, m) => { const d = new Date(Date.UTC(2000, 0, 1)); d.setUTCFullYear(y || 2000, m, 0); return d.getUTCDate() }
// Tage: ohne Monat alle 31, sonst so viele, wie der Monat hat (Februar ohne Jahr: 29)
const days = computed(() => Array.from({ length: sel.value.month ? daysIn(sel.value.year, sel.value.month) : 31 }, (_, i) => i + 1))
watch(days, list => { if (sel.value.day > list.length) set({ day: list.length }) })
const monthNames = computed(() => t('date.months').split(',').map(s => s.trim()))

// Überschrift aus den gewählten Teilen
const dateTitle = computed(() => {
  const { day, month, year } = sel.value
  if (!day && !month && !year) return ''
  if (day && month && year) return displayDate(`${day} ${GEDCOM_MONTHS[month - 1]} ${year}`)
  const parts = []
  if (day)   parts.push(month ? `${day}.` : t('calendar.everyDay', { day }))
  if (month) parts.push(monthNames.value[month - 1])
  if (year)  parts.push(String(year))
  else       parts.push(t('calendar.allYears'))
  return parts.join(' ')
})
const title = computed(() => {
  const place = placeId.value ? (placeName.value || '').split(',')[0].trim() : ''
  if (!place) return dateTitle.value || t('calendar.title')
  return dateTitle.value ? t('calendar.titlePlace', { date: dateTitle.value, place }) : place
})

// Ort: nur Ereignisse dort oder in einem Unterort (bleibt beim Blättern gewählt, steht nicht in der Adresse)
const placeId   = ref(null)
const placeName = ref('')

// ── Filter (wie webtrees) ─────────────────────────────────
// Ereignisse: Schlüssel → GEDCOM-Typen; „all“ ohne Volkszählung und Wohnort (webtrees SKIP_FACTS)
const EVENT_FILTERS = {
  all:        null,
  vital:      ['BIRT', 'MARR', 'DEAT'],
  births:     ['BIRT'],
  baptisms:   ['BAPM', 'CHR', 'CHRA'],
  marriages:  ['MARR'],
  divorces:   ['DIV'],
  deaths:     ['DEAT'],
  burials:    ['BURI'],
  emigration: ['IMMI', 'EMIG'],
  custom:     ['EVEN'],
}
const SKIP = ['CENS', 'RESI']
const filterev = ref('all')
const filtersx = ref('')
const eventOptions  = computed(() => Object.keys(EVENT_FILTERS).map(v => ({ value: v, label: t('calendar.events.' + v) })))
const SEX_FILTERS = [{ value: '', sexes: ['M', 'F'] }, { value: 'M', sexes: ['M'] }, { value: 'F', sexes: ['F'] }]

// ── Daten ─────────────────────────────────────────────────
const data    = ref({ events: [], persons: {} })
const loading = ref(false)
const error   = ref('')
const query = computed(() => {
  const q = {}
  for (const k of ['day', 'month', 'year']) if (sel.value[k]) q[k] = sel.value[k]
  if (placeId.value) q.place = placeId.value
  return q
})
let seq = 0
async function load() {
  const mine = ++seq
  if (!currentTreeId.value || !Object.keys(query.value).length) { data.value = { events: [], persons: {} }; return }
  loading.value = true
  error.value   = ''
  try {
    const res = await fetchCalendar(query.value)
    if (mine === seq) data.value = res
  } catch (e) {
    if (mine === seq) error.value = e?.error || t('calendar.loadError')
  } finally {
    if (mine === seq) loading.value = false
  }
}
watch([() => JSON.stringify(query.value), currentTreeId], load, { immediate: true })

const person = id => data.value.persons[id] ?? {}
const isFamily = e => e.scope === 'family'
const events = computed(() => {
  const types  = EVENT_FILTERS[filterev.value]
  return data.value.events.filter(e => {
    if (types ? !types.includes(e.type) : SKIP.includes(e.type)) return false
    if (filtersx.value && (isFamily(e) || person(e.persons[0]).sex !== filtersx.value)) return false   // Geschlecht: ohne Familien
    return true
  })
})

// ── Anzeige ───────────────────────────────────────────────
const fullName = p => { const n = nameParts(p); return [n.given, n.surname].filter(Boolean).join(' ') || '–' }
const recordName = e => isFamily(e) ? e.persons.map(id => fullName(person(id))).join(' + ') || t('calendar.family') : fullName(person(e.owner_id))
const typeLabel  = e => (e.type === 'EVEN' && e.descriptor) || t((isFamily(e) ? 'family' : 'person') + '.eventTypes.' + e.type)
// ohne gewähltes Jahr: vor wie vielen Jahren (Jahrestag)
const yearsAgo = e => !sel.value.year && e.year && e.year < today.year ? today.year - e.year : 0
function open(e) {
  if (isFamily(e)) emit('open-family', e.owner_id)
  else emit('open-person', e.owner_id)
}

/** Einträge je Datensatz zusammenfassen (wie webtrees: Name, darunter die Ereignisse) */
function byRecord(list) {
  const out = new Map()
  for (const e of list) {
    const key = e.scope + e.owner_id
    if (!out.has(key)) out.set(key, { key, first: e, events: [] })
    out.get(key).events.push(e)
  }
  return [...out.values()]
}
const individuals = computed(() => events.value.filter(e => !isFamily(e)))
const families    = computed(() => events.value.filter(isFamily))
const individualCount = computed(() => new Set(individuals.value.map(e => e.owner_id)).size)
const familyCount     = computed(() => new Set(families.value.map(e => e.owner_id)).size)
const nothingChosen   = computed(() => !Object.keys(query.value).length)
</script>

<template>
  <div class="stats-page calendar-page">
    <div class="stats-head">
      <h1 class="stats-title">{{ title }}</h1>
      <i v-if="loading" class="pi pi-spin pi-spinner muted" />
    </div>

    <!-- Tag, Monat, Jahr – jeweils „alle“ oder ein Wert -->
    <div class="card cal-options">
      <div class="cal-opt-label">{{ t('calendar.day') }}</div>
      <div class="cal-opt-value cal-links">
        <button type="button" :class="['cal-link', { 'cal-current': !sel.day }]" @click="set({ day: 0 })">{{ t('calendar.all') }}</button>
        <template v-for="d in days" :key="d">
          <span class="cal-sep">|</span>
          <button type="button" :class="['cal-link', { 'cal-current': d === sel.day }]" @click="set({ day: d })">{{ d }}</button>
        </template>
      </div>

      <div class="cal-opt-label">{{ t('calendar.month') }}</div>
      <div class="cal-opt-value cal-links">
        <button type="button" :class="['cal-link', { 'cal-current': !sel.month }]" @click="set({ month: 0 })">{{ t('calendar.all') }}</button>
        <template v-for="(name, i) in monthNames" :key="name">
          <span class="cal-sep">|</span>
          <button type="button" :class="['cal-link', { 'cal-current': i + 1 === sel.month }]" @click="set({ month: i + 1 })">{{ name }}</button>
        </template>
      </div>

      <div class="cal-opt-label"><label for="cal-year">{{ t('calendar.year') }}</label></div>
      <div class="cal-opt-value cal-links">
        <button type="button" :class="['cal-link', { 'cal-current': !sel.year }]" @click="set({ year: 0 })">{{ t('calendar.all') }}</button>
        <span class="cal-sep">|</span>
        <button type="button" class="cal-link" :disabled="!sel.year" @click="set({ year: Math.max(1, sel.year - 1) })">−1</button>
        <InputNumber input-id="cal-year" :model-value="sel.year || null" :use-grouping="false" :min="1" :max="9999" size="small"
          input-class="cal-year" :placeholder="t('calendar.all')" @update:model-value="y => set({ year: y || 0 })" />
        <button type="button" class="cal-link" :disabled="!sel.year" @click="set({ year: Math.min(9999, sel.year + 1) })">+1</button>
      </div>

      <div class="cal-opt-label"><label for="cal-place">{{ t('calendar.place') }}</label></div>
      <div class="cal-opt-value cal-links">
        <button type="button" :class="['cal-link', { 'cal-current': !placeId }]" @click="placeId = null; placeName = ''">{{ t('calendar.all') }}</button>
        <span class="cal-sep">|</span>
        <div class="cal-place">
          <PlacePicker input-id="cal-place" v-model:place-id="placeId" v-model:place-name="placeName" :allow-new="false" size="small"
            :placeholder="t('calendar.placePlaceholder')" />
        </div>
      </div>

      <div class="cal-opt-label">{{ t('calendar.show') }}</div>
      <div class="cal-opt-value cal-show">
        <span class="cal-links">
          <template v-for="(f, i) in SEX_FILTERS" :key="f.value">
            <span v-if="i" class="cal-sep">|</span>
            <button type="button" :class="['cal-link', 'cal-sex', { 'cal-sex-off': filtersx !== f.value }]"
              :aria-pressed="filtersx === f.value" :title="t('calendar.sex.' + (f.value || 'all'))" @click="filtersx = f.value">
              <i v-for="s in f.sexes" :key="s" :class="['pi', s === 'M' ? 'pi-mars' : 'pi-venus', 'sex-' + s]" />
            </button>
          </template>
        </span>
        <Select v-model="filterev" :options="eventOptions" option-label="label" option-value="value" size="small" :aria-label="t('calendar.events.label')" />
      </div>
    </div>

    <p v-if="error" class="card alert">{{ error }}</p>
    <p v-else-if="nothingChosen" class="card field-hint">{{ t('calendar.chooseHint') }}</p>

    <!-- Personen und Familien nebeneinander -->
    <div v-else class="card cal-columns">
      <section>
        <h2 class="cal-col-head"><i class="pi pi-user" /> {{ t(individualCount === 1 ? 'calendar.individual' : 'calendar.individuals', { n: individualCount }) }}</h2>
        <ul class="cal-list">
          <li v-for="r in byRecord(individuals)" :key="r.key">
            <RecordLink type="person" :id="r.first.owner_id" :class="['cal-name', sexClass(person(r.first.owner_id))]" @click="open(r.first)">{{ recordName(r.first) }}</RecordLink>
            <div v-for="e in r.events" :key="e.id" class="cal-indent">
              {{ typeLabel(e) }} — {{ e.date ? displayDate(e.date) : t('calendar.noDate') }}<template v-if="e.place"> — {{ e.place }}</template>
              <span v-if="yearsAgo(e)" class="cal-ago">{{ t('calendar.yearsAgo', { n: yearsAgo(e) }) }}</span>
            </div>
          </li>
        </ul>
      </section>
      <section>
        <h2 class="cal-col-head"><i class="pi pi-users" /> {{ t(familyCount === 1 ? 'calendar.family1' : 'calendar.families', { n: familyCount }) }}</h2>
        <ul class="cal-list">
          <li v-for="r in byRecord(families)" :key="r.key">
            <RecordLink type="family" :id="r.first.owner_id" class="cal-name" @click="open(r.first)">{{ recordName(r.first) }}</RecordLink>
            <div v-for="e in r.events" :key="e.id" class="cal-indent">
              {{ typeLabel(e) }} — {{ e.date ? displayDate(e.date) : t('calendar.noDate') }}<template v-if="e.place"> — {{ e.place }}</template>
              <span v-if="yearsAgo(e)" class="cal-ago">{{ t('calendar.yearsAgo', { n: yearsAgo(e) }) }}</span>
            </div>
          </li>
        </ul>
      </section>
    </div>
  </div>
</template>

<style scoped>
.cal-options { display: grid; grid-template-columns: max-content 1fr; gap: 0; margin: 0; padding: 0; overflow: hidden; }
.cal-opt-label { background: var(--color-surface-alt); padding: .45rem .8rem; font-size: .8rem; font-weight: 600; color: var(--color-muted);
                 border-bottom: 1px solid var(--color-border); display: flex; align-items: center; }
.cal-opt-value { padding: .45rem .8rem; border-bottom: 1px solid var(--color-border); font-size: .85rem; }
.cal-options > :nth-last-child(-n+2) { border-bottom: 0; }
.cal-links { display: flex; flex-wrap: wrap; align-items: center; gap: .15rem .3rem; }
.cal-link { border: 0; background: none; padding: 0; font: inherit; color: var(--color-primary-dark); cursor: pointer; }
.cal-link:hover:not(:disabled), .cal-link:focus-visible { text-decoration: underline; outline: none; }
.cal-link:disabled { color: var(--color-faint); cursor: default; }
.cal-current { color: var(--color-error); font-weight: 600; }
.cal-sep { color: var(--color-faint); }
.cal-links :deep(.cal-year) { width: 4.5rem; text-align: center; }
.cal-place { flex: 1; max-width: 28rem; min-width: 14rem; }
.cal-show { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; }
.cal-sex .pi { font-size: .9rem; color: var(--sex-fg); }
.cal-sex-off .pi { font-size: .7rem; opacity: .7; }

.cal-columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr)); gap: 1.5rem; margin: 0; }
.cal-col-head { font-size: .9rem; font-weight: 600; text-align: center; background: var(--color-surface-alt);
                border-radius: var(--radius-sm); padding: .4rem; margin: 0 0 .6rem; }
.cal-list { list-style: none; margin: 0; padding: 0; font-size: .85rem; }
.cal-list li + li { margin-top: .5rem; }
.cal-name { font-weight: 600; }
.cal-indent { padding-left: 1.2rem; color: var(--color-text); }
.cal-ago { margin-left: .4rem; font-size: .75rem; color: var(--color-muted); }
.calendar-page :deep(.record-link) { color: var(--color-primary-dark); text-decoration: none; }
.calendar-page :deep(.record-link:hover) { text-decoration: underline; }
</style>
