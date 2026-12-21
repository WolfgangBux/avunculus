// Person bei Online-Anbietern nachschlagen: Adressen der Suchseiten, ausgefüllt mit Name, Lebensdaten und Ort, und der
// Rückweg von einer Profiladresse zur Kennung. Bewusst nur Links: Ancestry, MyHeritage, Geneanet und FamilySearch
// haben keine Schnittstelle ohne Zugangsschlüssel, und so gehen Daten erst hinaus, wenn jemand einen Link öffnet.
import { dateKey, normalizeGedcomDate } from './gedcom.js'
import { locale } from './i18n/index.js'
import { PROVIDERS } from './personIds.js'

// Platzhalter für unbekannte Namen – danach zu suchen führt nur in die Irre
const known = s => String(s ?? '').trim().split(/\s+/).filter(w => !/^(n\.?n\.?|[?_.…-]+|unbekannt|unknown)$/i.test(w)).join(' ')

/** Zeitraum in Jahren { from, to, year } aus einem GEDCOM-Datum; year: Mitte, für Anbieter, die nur ein Jahr nehmen */
function yearRange(raw) {
  if (dateKey(raw) === null) return null
  const lo = Math.floor(dateKey(raw) / 10000), hi = Math.floor(dateKey(raw, { upper: true }) / 10000)
  const date   = normalizeGedcomDate(raw)
  const spread = /\b(ABT|EST|CAL)\b/.test(date) ? 5 : 1
  // „vor“ und „nach“ sind nach einer Seite offen
  const before = /^(BEF|TO)\b/.test(date), after = /^(AFT|FROM)\b/.test(date) && !/\bTO\b/.test(date)
  return { from: lo - (before ? 20 : spread), to: hi + (after ? 20 : spread), year: Math.round((lo + hi) / 2) }
}

/** Suchangaben aus dem Personenformular oder null, wenn kein Nachname oder Vorname bekannt ist */
export function lookupFacts({ names = [], events = [], sex = '' }) {
  // unter dem Geburtsnamen stehen Personen in Stammbäumen und Kirchenbüchern
  const n = names.find(x => ['BIRTH', 'MAIDEN'].includes(x.name_type) && known(x.surname)) ?? names[0] ?? {}
  const surname = known(n.surname)
  const given   = known(n.given_name)
  if (!surname && !given) return null
  const find = (types, field) => types.map(ty => events.find(e => e.event_type === ty && e[field])?.[field]).find(Boolean) ?? ''
  const BIRTH = ['BIRT', 'CHR', 'BAPM'], DEATH = ['DEAT', 'BURI', 'CREM']
  const place = types => find(types, 'event_place').split(',')[0].trim()
  return {
    given, sex,
    first:      known(n.call_name) || given.split(' ')[0],   // ein Vorname: viele Suchen verlangen sonst alle
    surname:    surname && [n.surname_prefix, surname].filter(Boolean).join(' ').trim(),
    birth:      yearRange(find(BIRTH, 'event_date')),
    death:      yearRange(find(DEATH, 'event_date')),
    birthPlace: place(BIRTH),
    deathPlace: place(DEATH),
  }
}

/** Adresse mit den nicht leeren Angaben */
function withParams(base, params) {
  const q = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '' && v !== null && v !== undefined))
  return base + '?' + q
}

const familySearch = path => f => withParams('https://www.familysearch.org/search/' + path + '/results', {
  'q.givenName': f.given, 'q.surname': f.surname, 'q.sex': { M: 'Male', F: 'Female' }[f.sex],
  'q.birthLikeDate.from': f.birth?.from, 'q.birthLikeDate.to': f.birth?.to, 'q.birthLikePlace': f.birthPlace,
  'q.deathLikeDate.from': f.death?.from, 'q.deathLikeDate.to': f.death?.to, 'q.deathLikePlace': f.deathPlace,
})

// MyHeritage packt mehrere Angaben in einen Wert („Name fn.Anna ln.Huber“); Leerzeichen darin schreibt es als „/3“
const mhValue = s => encodeURIComponent(s.replace(/[./]/g, ' ').trim().replace(/\s+/g, '/3'))
function myHeritage(f) {
  const name = ['Name', f.given && 'fn.' + mhValue(f.given), f.surname && 'ln.' + mhValue(f.surname)].filter(Boolean).join('+')
  const place = f.birthPlace || f.deathPlace
  return `https://www.myheritage.${locale.value === 'de' ? 'de' : 'com'}/research?s=1&formId=master&formMode=1&action=query&qname=${name}`
    + (f.birth ? `&qevents-event1=Event+et.birth+ey.${f.birth.year}+me.true+mer.${f.birth.to - f.birth.from > 4 ? 10 : 2}` : '')
    + (place ? `&qevents-any%2F1event_1=Event+et.any+ep.${mhValue(place)}+epmo.similar` : '')
    + '&qevents=List'
}

const yearPlace = (range, place) => range || place ? [range?.year ?? '', place].filter((v, i) => i === 0 || v).join('_') : ''

/** Suchseiten der Anbieter; label gleich dem Anbieter in PROVIDERS bzw. mit i18n-Zusatz (note); needs: Angabe, ohne die es nicht geht */
export const LOOKUPS = [
  { key: 'familysearch', label: 'FamilySearch', note: 'tree', url: familySearch('tree') },
  { key: 'familysearch-records', label: 'FamilySearch', note: 'records', url: familySearch('record') },
  { key: 'ancestry', label: 'Ancestry', url: f => withParams(`https://www.ancestry.${locale.value === 'de' ? 'de' : 'com'}/search/`, {
    name: `${f.given}_${f.surname}`, birth: yearPlace(f.birth, f.birthPlace), death: yearPlace(f.death, f.deathPlace),
    gender: { M: 'm', F: 'f' }[f.sex] }) },
  { key: 'myheritage', label: 'MyHeritage', url: myHeritage },
  { key: 'geneanet', label: 'Geneanet', url: f => withParams(`https://${locale.value === 'de' ? 'de' : 'en'}.geneanet.org/fonds/individus/`, {
    go: 1, nom: f.surname, prenom: f.given, prenom_operateur: 'or',
    ...(f.birth && f.death ? { type_periode: 'between', from: f.birth.from, to: f.death.to } : {}) }) },
  // Metasuche des Vereins für Computergenealogie (GEDBAS, Ortsfamilienbücher, Grabsteine …): kennt nur Nachname und Ort
  { key: 'compgen', label: 'genealogy.net', note: 'meta', needs: 'surname', url: f => withParams('https://meta.genealogy.net/search', {
    lastname: f.surname, placename: f.birthPlace || f.deathPlace }) },
  { key: 'geni', label: 'Geni', url: f => withParams('https://www.geni.com/search', {
    search_type: 'people', names: [f.first, f.surname].filter(Boolean).join(' ') }) },
  { key: 'wikitree', label: 'WikiTree', url: f => withParams('https://www.wikitree.com/index.php', {
    title: 'Special:SearchPerson', wpSearch: 1, wpFirst: f.first, wpLast: f.surname,
    wpBirthDate: f.birth?.year, wpDeathDate: f.death?.year, date_spread: 12 }) },
  { key: 'findagrave', label: 'Find a Grave', url: f => withParams('https://www.findagrave.com/memorial/search', {
    firstname: f.first, lastname: f.surname,
    ...(f.birth ? { birthyear: f.birth.year, birthyearfilter: 5 } : {}),
    ...(f.death ? { deathyear: f.death.year, deathyearfilter: 5 } : {}) }) },
  { key: 'wikidata', label: 'Wikidata', url: f => withParams('https://www.wikidata.org/w/index.php', {
    search: [f.first, f.surname, 'haswbstatement:P31=Q5'].filter(Boolean).join(' '), ns0: 1 }) },
]

// ── Profiladresse → Kennung ────────────────────────────────────
const PROFILE_PATTERNS = {
  familysearch: [/(^|\.)familysearch\.org$/, /(?:\/tree\/person\/(?:[a-z-]+\/)?|\/ark:\/61903\/4:1:|^\/[a-z]{2}\/)([A-Z0-9]{4}-[A-Z0-9]{2,4})(?![A-Z0-9-])/i, id => id.toUpperCase()],
  wikitree:     [/(^|\.)wikitree\.com$/, /^\/(?:wiki|genealogy)\/([^/:]+-\d+)\/?$/],
  findagrave:   [/(^|\.)findagrave\.com$/, /\/memorial\/(\d+)/],
  wikidata:     [/(^|\.)wikidata\.org$/, /^\/(?:wiki|entity)\/(Q\d+)\/?$/i, id => id.toUpperCase()],
}
const LINK_SITES = [['Ancestry', /(^|\.)ancestry\.[a-z.]+$/], ['MyHeritage', /(^|\.)myheritage\.[a-z.]+$/],
                    ['Geneanet', /(^|\.)geneanet\.org$/], ['Geni', /(^|\.)geni\.com$/]]

/**
 * Was eine Adresse bezeichnet: { type, value } (Kennung bei einem Anbieter mit festen Profiladressen),
 * { label, url } (jede andere Seite, wird ein Link) oder null, wenn es keine http(s)-Adresse ist.
 */
export function parseProfileUrl(text) {
  const raw = String(text ?? '').trim()
  let u, path
  if (!/^https?:\/\/\S+$/i.test(raw)) return null
  try { u = new URL(raw) } catch { return null }
  try { path = decodeURIComponent(u.pathname) } catch { path = u.pathname }
  for (const p of PROVIDERS) {
    const [host, re, norm = id => id] = PROFILE_PATTERNS[p.key] ?? []
    const m = host?.test(u.hostname) && path.match(re)
    if (m) return { type: p.type, value: norm(m[1]) }
  }
  return { label: LINK_SITES.find(([, re]) => re.test(u.hostname))?.[0] ?? u.hostname.replace(/^www\./, ''), url: raw }
}
