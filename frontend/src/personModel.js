// Personenformular: Konstanten, leere Einträge und Umwandlung zwischen API-Daten und Formularzustand
import { t } from './i18n/index.js'
import { normalizeGedcomDate, isValidGedcomDate, toGedcomDate, dateKey } from './gedcom.js'
import { displayDate } from './format.js'
import { tasksFromApi, tasksToApi, filledTasks } from './tasks.js'

/** Suchtext als Name: „Huber, Maria“ → Nachname, Vorname; „Maria Huber“ → letztes Wort als Nachname; ein Wort → Nachname */
export function splitNameQuery(q) {
  if (q.includes(',')) {
    const [sur, ...rest] = q.split(',')
    return { surname: sur.trim(), given_name: rest.join(',').trim() }
  }
  const words = q.split(/\s+/).filter(Boolean)
  return { surname: words.pop() ?? '', given_name: words.join(' ') }
}

export const NAME_TYPE_VALUES  = ['BIRTH','MAIDEN','MARRIED','AKA','IMMIGRANT','FORMAL','PROFESSIONAL','RELIGIOUS','OTHER']
/** Ereignisse mit Familie (FAMC): Eltern bei Geburt und Taufe, Adoptiveltern, Siegelung an die Eltern */
export const FAMC_EVENT_TYPES  = ['BIRT', 'CHR', 'ADOP', 'SLGC']
/** Wer adoptiert hat (ADOP.FAMC.ADOP) */
export const ADOPTER_VALUES    = ['HUSB', 'WIFE', 'BOTH']
/** Art eines Namens zum Anzeigen; eigene Arten (OTHER) mit ihrem Text, sonst mit Zusatz in Klammern */
export const nameTypeLabel = n => n?.name_type === 'OTHER'
  ? (n.name_type_phrase || t('person.nameTypes.OTHER'))
  : t('person.nameTypes.' + (n?.name_type || 'BIRTH')) + (n?.name_type_phrase ? ` (${n.name_type_phrase})` : '')
// muss zu GedcomTags (Backend) passen
export const EVENT_TYPE_VALUES = ['BIRT','CHR','BAPM','CHRA','FCOM','CONF','BARM','BASM','BLES','ADOP',
                                  'GRAD','ORDN','CENS','RESI','EMIG','IMMI','NATU','RETI',
                                  'DEAT','BURI','CREM','PROB','WILL','EVEN']
export const ATTRIBUTE_VALUES  = ['OCCU','EDUC','RELI','TITL','NATI','DSCR','PROP','IDNO','SSN','CAST','NCHI','NMR','FACT']
export const FAMILY_EVENT_VALUES = ['MARR', 'MARB', 'MARC', 'MARL', 'MARS', 'ENGA', 'DIV', 'DIVF', 'ANUL', 'CENS', 'RESI', 'NCHI', 'EVEN', 'SLGS']
// LDS-Verordnungen (GedcomTags::LDS_PERSON bzw. SLGS bei Familien) mit Tempel, Status und Statusdatum
export const LDS_VALUES       = ['BAPL', 'CONL', 'ENDL', 'INIL', 'SLGC']
export const LDS_STATUSES     = ['BIC', 'CANCELED', 'CHILD', 'COMPLETED', 'DNS', 'DNS_CAN', 'EXCLUDED', 'INFANT', 'PRE_1970',
                                 'STILLBORN', 'SUBMITTED', 'UNCLEARED']
export const LDS_FIELDS       = ['temple', 'ordinance_status', 'status_date']
export const isOrdinance      = type => LDS_VALUES.includes(type) || type === 'SLGS'
export const RESTRICTION_VALUES = ['CONFIDENTIAL', 'LOCKED', 'PRIVACY']
export const ROLE_VALUES       = ['WITN','GODP','CLERGY','OFFICIATOR','HUSB','WIFE','SPOU',
                                  'FATH','MOTH','PARENT','CHIL','FRIEND','NGHBR','MULTIPLE','OTHER']
export const SEX_SYMBOLS       = { M: '♂', F: '♀', X: '⚧', U: '?' }
// Typen, bei denen GEDCOM eine genauere Art (TYPE) vorsieht
const DESCRIPTOR_TYPES = ['EVEN', 'FACT', 'IDNO']
// Anschrift und Kontakt eines Ereignisses (GEDCOM ADDR, PHON, EMAIL, FAX, WWW; mehrere je Zeile) und Datenschutz (RESN)
export const ADDRESS_FIELDS = ['address', 'postal_code', 'city', 'state', 'country', 'phone', 'email', 'fax', 'website']
export const EVENT_EXTRA_FIELDS = [...ADDRESS_FIELDS, 'restriction', ...LDS_FIELDS]
export const eventExtras = e => Object.fromEntries(EVENT_EXTRA_FIELDS.map(k => [k, e?.[k] ?? '']))
/** Anschrift in einer Zeile: „Hauptstr. 1, 12345 Ort, Bayern, Deutschland“ */
export const addressLine = e => [String(e.address ?? '').replace(/\s*\n\s*/g, ', '),
  [e.postal_code, e.city].filter(Boolean).join(' '), e.state, e.country]
  .filter(v => v && !String(e.address ?? '').includes(v)).join(', ')
  || String(e.address ?? '').replace(/\s*\n\s*/g, ', ')
export const hasAddress = e => ADDRESS_FIELDS.some(k => String(e?.[k] ?? '').trim())
const DETAIL_FIELDS    = ['event_time', 'age', 'cause', 'agency', 'religion', 'notes', 'restriction']

// Genealogische Zeichen für die wichtigsten Ereignisse, sonst ein Symbol
const EVENT_SYMBOLS = { BIRT: '*', BAPM: '~', CHR: '~', CHRA: '~', DEAT: '†', BURI: '▭', CREM: '▭' }
const EVENT_ICONS   = { OCCU: 'pi-briefcase', EDUC: 'pi-graduation-cap', RELI: 'pi-book', TITL: 'pi-id-card',
                        NATI: 'pi-flag', PROP: 'pi-home', RESI: 'pi-home', IDNO: 'pi-id-card', SSN: 'pi-id-card',
                        EMIG: 'pi-globe', IMMI: 'pi-globe', NATU: 'pi-flag', FCOM: 'pi-sun', CONF: 'pi-sun',
                        ...Object.fromEntries(['BAPL', 'CONL', 'ENDL', 'INIL', 'SLGC'].map(k => [k, 'pi-building-columns'])) }

// ── Leere Einträge ─────────────────────────────────────────────
export const blankName = () => ({
  name_type: 'BIRTH', name_type_phrase: '', name_prefix: '', given_name: '', call_name: '',
  nickname: '', surname_prefix: '', surname: '', name_suffix: '',
  notes: '', citations: [], variants: [],
})
// Umschrift eines Namens: ROMN (lateinische Umschrift), FONE (Lautschrift), TRAN (GEDCOM 7, mit Sprache)
export const VARIANT_KINDS  = ['ROMN', 'FONE', 'TRAN']
export const blankVariant   = () => ({ kind: 'ROMN', method: '', name_prefix: '', given_name: '', nickname: '',
                                       surname_prefix: '', surname: '', name_suffix: '' })
const VARIANT_PARTS = ['name_prefix', 'given_name', 'nickname', 'surname_prefix', 'surname', 'name_suffix']
export const isFilledVariant = v => VARIANT_PARTS.some(k => String(v[k] ?? '').trim())
// Weitere Angaben einer Quellenangabe (GEDCOM DATA.DATE, EVEN, EVEN.ROLE, NOTE), im Formular als Text ('' = leer)
export const CITATION_DETAILS = ['entry_date', 'cited_event', 'cited_role', 'notes']
export const citationDetails  = c => Object.fromEntries(CITATION_DETAILS.map(k => [k, c?.[k] ?? '']))
/** Zitiertes Ereignis (GEDCOM-Kürzel oder Freitext) zum Anzeigen; „BIRT, CHR“ wird Stück für Stück übersetzt */
export const citedEventLabel = v => String(v ?? '').split(/\s*,\s*/).filter(Boolean).map(k =>
  [...EVENT_TYPE_VALUES, ...ATTRIBUTE_VALUES].includes(k) ? t('person.eventTypes.' + k)
    : FAMILY_EVENT_VALUES.includes(k) ? t('family.eventTypes.' + k) : k).join(', ')
/** Rolle im zitierten Ereignis (Kürzel oder Freitext) zum Anzeigen */
export const citedRoleLabel  = v => ROLE_VALUES.includes(v) ? t('person.associations.roles.' + v) : (v ?? '')
export const hasCitationDetails = c => CITATION_DETAILS.some(k => String(c?.[k] ?? '').trim())
export const blankCitation    = () => ({ source_id: '', source_label: '', page: '', transcription: '', url: '', quality: null, ...citationDetails(), media: [] })
export const blankAssociation = () => ({ person_id: '', person_label: '', name: '', role: '', role_phrase: '', notes: '' })
export const blankEvent       = (type = 'BIRT') => ({
  event_type: type, event_date: '', place_id: null, event_place: '',
  event_value: '', event_descriptor: '', age: '', cause: '', agency: '', religion: '', event_time: '', notes: '',
  ...eventExtras(), famc_id: null, adopted_by: null, citations: [], associations: [], media: [],
})

// ── Ereignistypen ──────────────────────────────────────────────
export const isAttribute   = type => ATTRIBUTE_VALUES.includes(type)
// Bei Merkmalen und Wohnort ist „1960-1970“ ein Zeitraum (FROM/TO), sonst eine unsichere Angabe (BET/AND)
export const isPeriodType  = type => isAttribute(type) || type === 'RESI'
export const hasValueField = type => isAttribute(type) || type === 'EVEN'
export const hasDescriptor = type => DESCRIPTOR_TYPES.includes(type)
// Art (TYPE) und Wert gibt GEDCOM bei jedem Ereignis her; wo das Formular sie nicht in der ersten Zeile zeigt, stehen sie bei den Details
export const hasDetails    = evt => DETAIL_FIELDS.some(f => evt[f])
  || (!!evt.famc_id && FAMC_EVENT_TYPES.includes(evt.event_type) && evt.event_type !== 'SLGC')
  || (!hasDescriptor(evt.event_type) && !!evt.event_descriptor) || (!hasValueField(evt.event_type) && !!evt.event_value)
export const eventSymbol   = type => EVENT_SYMBOLS[type] ?? ''
export const eventIcon     = type => EVENT_ICONS[type] ?? (isAttribute(type) ? 'pi-tag' : 'pi-calendar')
export const eventTitle    = evt => (hasDescriptor(evt.event_type) && evt.event_descriptor) || t('person.eventTypes.' + evt.event_type)

/** Datum eines Ereignisses in GEDCOM-Form bringen (beim Verlassen des Feldes und vor dem Speichern) */
export function normalizeEventDate(evt) {
  evt.event_date = toGedcomDate(evt.event_date, { period: isPeriodType(evt.event_type) })
}

/** Vorschau beim Tippen: was wird aus der Eingabe? ('' wenn nichts umzuwandeln ist) */
export function datePreview(evt) {
  if (!evt.event_date?.trim()) return ''
  const out = toGedcomDate(evt.event_date, { period: isPeriodType(evt.event_type) })
  return out !== normalizeGedcomDate(evt.event_date) && isValidGedcomDate(out) ? out : ''
}

export const isFilledCitation = c => c.source_id || c.page || c.transcription || c.url || hasCitationDetails(c) || c.media?.length
export const filledCitations  = list => list.filter(isFilledCitation)

// ── Quellenangabe von einem anderen Ereignis übernehmen ────────
// Ereignisse, die meist auf demselben Eintrag beruhen (Taufbuch: Geburt und Taufe, Sterbebuch: Tod und Beerdigung,
// Heiratsbuch: Aufgebot und Trauung) – ihre Quellenangaben stehen beim Übernehmen oben
const CITATION_GROUPS = [['BIRT', 'CHR', 'BAPM'], ['DEAT', 'BURI', 'CREM'], ['MARR', 'MARB', 'MARC', 'MARL', 'MARS', 'ENGA']]
const sameRecord = (a, b) => a !== b && CITATION_GROUPS.some(g => g.includes(a) && g.includes(b))

/** Kopie einer Quellenangabe als neue Zeile (ohne ID); Originale werden nur verknüpft, mit ihrem markierten Bereich */
export const copyCitation = c => ({
  source_id: c.source_id ?? '', source_label: c.source_label ?? '', page: c.page ?? '', transcription: c.transcription ?? '',
  url: c.url ?? '', quality: c.quality ?? null, ...citationDetails(c), media: (c.media ?? []).map(m => ({ ...m })),
})

/**
 * Was sich in das Ereignis `target` übernehmen lässt: die ausgefüllten Quellenangaben der anderen Ereignisse,
 * die verwandten Ereignisse zuerst; ohne solche, die dort schon genauso stehen.
 * `others`: [{ event_type, title, citations }] (Quellenangaben in Formularform)
 */
export function citationChoices(target, others) {
  const key  = c => [c.source_id ?? '', c.page ?? '', c.transcription ?? ''].join('|')
  const have = new Set(filledCitations(target.citations).map(key))
  const seen = new Set()
  return others
    .map((e, i) => ({ e, i, near: sameRecord(target.event_type, e.event_type) }))
    .sort((a, b) => (b.near - a.near) || (a.i - b.i))
    .flatMap(({ e }) => filledCitations(e.citations ?? []).map(c => ({ event: e.title, citation: c })))
    .filter(({ citation }) => {
      const k = key(citation)
      if (have.has(k) || seen.has(k)) return false
      seen.add(k)
      return true
    })
}

/** Felder der Leseansicht eines Ereignisses – nur ausgefüllte */
/** Anschrift, Kontakt und Datenschutz eines Ereignisses für die Leseansicht (Personen- und Familienereignisse) */
export function eventExtraView(evt) {
  const f = (key, label, value) => value ? [{ key, label, value }] : []
  return [
    ...f('address', t('person.eventFields.address'), addressLine(evt)),
    ...['phone', 'email', 'fax', 'website'].flatMap(k => f(k, t('repository.fields.' + k), String(evt[k] ?? '').replace(/\n/g, ', '))),
    ...f('restriction', t('person.restriction.label'),
      String(evt.restriction ?? '').split(',').map(x => x.trim()).filter(Boolean).map(x => t('person.restriction.' + x)).join(', ')),
    ...f('temple', t('lds.temple'), evt.temple),
    ...f('ordinance_status', t('lds.status'), ldsStatusLabel(evt.ordinance_status)
      + (evt.status_date ? ` (${t('lds.since', { date: displayDate(evt.status_date) })})` : '')),
    // Familie des Ereignisses (Eltern, Adoptiveltern, Siegelung) und wer adoptiert hat
    ...f('famc', t(evt.event_type === 'SLGC' ? 'lds.family' : evt.event_type === 'ADOP' ? 'person.eventFields.adoptiveFamily' : 'person.eventFields.parentFamily'),
      evt.famc_id ? (evt.famc_label || t('lds.familyNo', { id: evt.famc_id }))
        + (evt.event_type === 'ADOP' && evt.adopted_by ? ` – ${t('person.eventFields.adoptedBy')} ${t('person.eventFields.adopters.' + evt.adopted_by)}` : '') : ''),
  ]
}

export const ldsStatusLabel = v => !v ? '' : LDS_STATUSES.includes(v) ? t('lds.statuses.' + v) : v

export function viewFields(evt) {
  const f = (key, value) => value ? [{ key, label: t('person.eventFields.' + key), value }] : []
  return [
    ...f('descriptor', evt.event_descriptor),
    ...f(evt.event_type === 'EVEN' ? 'description' : 'value', evt.event_value),
    ...f('dateLabel', evt.event_date && displayDate(evt.event_date) + (evt.event_time ? ', ' + evt.event_time : '')),
    ...f('placeLabel', evt.event_place),
    ...f('age', evt.age), ...f('cause', evt.cause), ...f('agency', evt.agency),
    ...(evt.event_type !== 'RELI' ? f('religion', evt.religion) : []),
    ...eventExtraView(evt),
    ...f('notes', evt.notes),
  ]
}

// ── Namen ──────────────────────────────────────────────────────
export function fullName(n) {
  return [n.name_prefix, n.given_name, n.nickname ? `„${n.nickname}“` : null,
          n.surname_prefix, n.surname, n.name_suffix].filter(Boolean).join(' ')
}

/** „Nachname, Vorname“ für Meldungen */
export function listName(person) {
  const n = person.names?.length ? person.names[0] : person
  return [[n.surname_prefix, n.surname].filter(Boolean).join(' '), n.given_name]
    .filter(Boolean).join(', ') || '(Unbekannt)'
}

// ── API → Formular ─────────────────────────────────────────────
// Ereignisse, Namen, Quellenangaben und Verknüpfungen tragen ihre ID (neue: keine bzw. null).
// Das Backend gleicht damit ab: vorhandene Zeilen behalten ihre ID (Verweise, Änderungshistorie).
const str      = v => v ?? ''
// crop: Ausschnitt der Person auf dem Bild (nur Anzeige; gesetzt wird er über media/{id}/region, nicht mit der Person)
const mediaItem = m => ({ id: m.id, title: m.title ?? '', mime_type: m.mime_type, is_primary: !!m.is_primary, crop: m.crop ?? null })
/** Medien einer Quellenangabe (Scan des zitierten Eintrags) – für alle Formulare mit Quellenangaben */
// crop: Bereich, den die Transkription wiedergibt (gespeichert mit der Quellenangabe)
export const citationMediaFromApi = c => (c.media ?? []).map(m => ({ id: m.id, title: m.title ?? '', mime_type: m.mime_type, crop: m.crop ?? null }))
const citationMediaToApi = list => (list ?? []).map(m => ({ id: m.id, crop: m.crop ?? null }))
/** Quellenangabe zum Speichern: Medien nur mit ID und markiertem Bereich */
export const citationToApi = c => ({ ...c, media: citationMediaToApi(c.media) })
export const citationFromApi = c => ({
  id: c.id ?? null,
  source_id: str(c.source_id), source_label: c.source_abbreviation || c.source_title || '', page: str(c.page), transcription: str(c.transcription), url: str(c.url),
  quality: c.quality ?? null,
  ...citationDetails(c),
  media: citationMediaFromApi(c),
})

/** Formularzustand aus einer Person der API (null = neue, leere Person) */
export function personFromApi(person) {
  if (!person) {
    return { sex: '', restriction: [], notes: '', names: [blankName()], events: [blankEvent()],
             citations: [], associations: [], media: [], tasks: [], identifiers: [], links: [] }
  }
  const events = (person.events ?? []).map(eventFromApi)
  return {
    sex:         person.sex ?? 'U',
    restriction: (person.restriction ?? '').split(',').map(x => x.trim()).filter(Boolean),
    notes:       str(person.notes),
    media:       (person.media ?? []).map(mediaItem),
    citations:   (person.citations ?? []).map(citationFromApi),
    associations: (person.associations ?? []).map(a => ({
      id: a.id ?? null, person_id: str(a.person_id), person_label: str(a.display_name), role: str(a.role),
      role_phrase: str(a.role_phrase), notes: str(a.notes),
    })),
    tasks:       tasksFromApi(person.tasks),
    links:       (person.links ?? []).map(l => ({ id: l.id ?? null, label: str(l.label), url: str(l.url) })),
    names: (person.names ?? []).length
      ? person.names.map(n => ({
          id: n.id ?? null,
          name_type: n.name_type ?? 'BIRTH', name_type_phrase: str(n.name_type_phrase),
          name_prefix: str(n.name_prefix), given_name: str(n.given_name), call_name: str(n.call_name),
          nickname: str(n.nickname), surname_prefix: str(n.surname_prefix), surname: str(n.surname),
          name_suffix: str(n.name_suffix), notes: str(n.notes),
          citations: (n.citations ?? []).map(citationFromApi),
          variants: (n.variants ?? []).map(v => ({
            id: v.id ?? null, kind: v.kind ?? 'ROMN', method: str(v.method),
            ...Object.fromEntries(VARIANT_PARTS.map(k => [k, str(v[k])])),
          })),
        }))
      : [blankName()],
    // Kennnummern ohne weitere Angaben stehen im Abschnitt „Kennungen“ (PersonIdentifiers), die übrigen bei den Ereignissen
    identifiers: events.filter(isPlainIdentifier),
    events: events.some(e => !isPlainIdentifier(e)) ? events.filter(e => !isPlainIdentifier(e)) : (person.events ?? []).length ? [] : [blankEvent()],
  }
}

function eventFromApi(e) {
  return {
          id: e.id ?? null,
          event_type: e.event_type ?? 'EVEN', event_date: str(e.event_date), place_id: e.place_id ?? null,
          event_place: str(e.event_place), event_value: str(e.event_value), event_descriptor: str(e.event_descriptor),
          age: str(e.age), cause: str(e.cause), agency: str(e.agency), religion: str(e.religion),
          event_time: str(e.event_time), notes: str(e.notes), ...eventExtras(e),
          famc_id: e.famc_id ?? null, famc_label: e.famc_label ?? '', adopted_by: e.adopted_by ?? null,
          citations: (e.citations ?? []).map(citationFromApi),
          media: (e.media ?? []).map(mediaItem),
          associations: (e.associations ?? []).map(a => ({
            id: a.id ?? null, person_id: str(a.person_id), person_label: a.person_id ? str(a.display_name) : '',
            name: str(a.name), role: str(a.role), role_phrase: str(a.role_phrase), notes: str(a.notes),
          })),
  }
}

// ── Kennungen (Kennnummern ohne Datum, Ort, Quellen …) ─────────
const PLAIN_ID_EMPTY = ['event_date', 'event_place', 'age', 'cause', 'agency', 'religion', 'event_time', 'notes', ...EVENT_EXTRA_FIELDS]
/** Kennnummer, die nichts als Nummer und Art hat – wie GedcomExporter::isPlainId, ohne die Bedingung an die Nummer */
export const isPlainIdentifier = e => e.event_type === 'IDNO' && !String(e.event_value ?? '').includes('\n')
  && PLAIN_ID_EMPTY.every(k => !String(e[k] ?? '').trim()) && !e.place_id && !e.famc_id
  && !e.citations?.length && !e.media?.length && !e.associations?.length
export const blankIdentifier = (descriptor = '') => ({ ...blankEvent('IDNO'), id: null, event_descriptor: descriptor })
/** Kennungen, die gespeichert werden (ohne Nummer entfallen sie) */
export const filledIdentifiers = list => (list ?? []).filter(i => String(i.event_value ?? '').trim())
/** Links (nicht exportiert), die gespeichert werden: nur mit http(s)-Adresse */
export const isLinkUrl   = url => /^https?:\/\/\S+$/i.test(String(url ?? '').trim())
export const filledLinks = list => (list ?? []).filter(l => isLinkUrl(l.url))
/** Ereignisse samt Kennungen – so werden sie gesendet, Kennungen am Ende */
const allEvents = s => [...s.events, ...filledIdentifiers(s.identifiers)]

// ── Formular → API ─────────────────────────────────────────────
const hasPerson = a => a.person_id !== '' && a.person_id !== null
// Beteiligte an Ereignissen auch nur mit Namen (ohne Person im Stammbaum)
const hasEntry  = a => hasPerson(a) || !!String(a.name ?? '').trim()
const associationsToApi = (list, withName) => list
  .filter(withName ? hasEntry : hasPerson)
  .map(a => ({
    id:          a.id ?? null,
    person_id:   hasPerson(a) ? Number(a.person_id) : null,
    ...(withName ? { name: hasPerson(a) ? null : String(a.name ?? '').trim() } : {}),
    role:        a.role || null,
    role_phrase: a.role === 'OTHER' ? (String(a.role_phrase ?? '').trim() || null) : null,
    notes:       String(a.notes ?? '').trim() || null,
  }))

/** Daten zum Speichern (POST/PUT /persons); Daten in GEDCOM-Form, auch wenn das Feld noch nicht verlassen wurde */
export function personToApi(s) {
  return {
    sex:          s.sex,
    restriction:  s.restriction.join(', '),
    citations:    filledCitations(s.citations).map(citationToApi),
    media:        s.media.map(m => ({ id: m.id, is_primary: m.is_primary })),
    associations: associationsToApi(s.associations, false),
    tasks:        tasksToApi(s.tasks),
    links:        filledLinks(s.links).map(l => ({ id: l.id ?? null, label: l.label.trim() || null, url: l.url.trim() })),
    notes:        s.notes,
    names:        s.names.map(n => ({
      ...n,
      citations: filledCitations(n.citations ?? []).map(citationToApi),
      variants:  (n.variants ?? []).filter(isFilledVariant).map(v => ({ ...v })),
    })),
    events: allEvents(s).map(e => ({
      id:               e.id ?? null,
      event_type:       e.event_type,
      event_date:       toGedcomDate(e.event_date, { period: isPeriodType(e.event_type) }),
      place_id:         e.place_id ?? null,
      event_place:      e.event_place,
      event_value:      e.event_value,
      event_descriptor: e.event_descriptor,
      age:        e.age,
      cause:      e.cause,
      agency:     e.agency,
      religion:   e.event_type === 'RELI' ? '' : e.religion,
      event_time: e.event_date ? e.event_time : '',
      notes:      e.notes,
      ...eventExtras(e),
      famc_id:    FAMC_EVENT_TYPES.includes(e.event_type) ? (e.famc_id ?? null) : null,
      adopted_by: e.event_type === 'ADOP' && e.famc_id ? (e.adopted_by ?? null) : null,
      citations: filledCitations(e.citations).map(c => ({
        id:            c.id ?? null,
        source_id:     c.source_id !== '' ? c.source_id : null,
        page:          c.page.trim()          || null,
        transcription: c.transcription.trim() || null,
        url:           c.url.trim()           || null,
        ...Object.fromEntries(CITATION_DETAILS.map(k => [k, String(c[k] ?? '').trim() || null])),
        quality:       c.quality ?? null,
        media:         citationMediaToApi(c.media),
      })),
      media:        e.media.map(m => ({ id: m.id })),
      associations: associationsToApi(e.associations, true),
    })),
  }
}

// ── IDs neuer Zeilen nach dem Speichern übernehmen ─────────────
/** Die Zeilen des Formulars, die personToApi() sendet – in derselben Reihenfolge */
export function sentRows(s) {
  return {
    names:        [...s.names],
    nameParts:    s.names.map(n => ({ citations: filledCitations(n.citations ?? []), variants: (n.variants ?? []).filter(isFilledVariant) })),
    citations:    filledCitations(s.citations),
    associations: s.associations.filter(hasPerson),
    tasks:        filledTasks(s.tasks),
    links:        filledLinks(s.links),
    events: allEvents(s).map(e => ({
      row: e, citations: filledCitations(e.citations), associations: e.associations.filter(hasEntry),
    })),
  }
}

/**
 * IDs aus der gespeicherten Person (Antwort des Servers) in die gesendeten Formularzeilen und in die
 * gesendeten Daten übernehmen, damit die nächste Speicherung dieselben Zeilen aktualisiert statt neue
 * anzulegen. false, wenn der Server Zeilen übergangen hat (dann passt die Zuordnung nicht).
 */
export function assignIds(rows, data, person) {
  // Ereignisse kommen chronologisch sortiert zurück – sort_order ist die gesendete Reihenfolge
  const events = [...(person.events ?? [])].sort((a, b) => a.sort_order - b.sort_order || a.id - b.id)
  const lists = [
    [rows.names, data.names, person.names],
    [rows.citations, data.citations, person.citations],
    [rows.associations, data.associations, person.associations],
    [rows.tasks, data.tasks, person.tasks],
    [rows.links, data.links, person.links],
    [rows.events.map(e => e.row), data.events, events],
  ]
  rows.nameParts.forEach((n, i) => {
    const saved = person.names?.[i]
    lists.push([n.citations, data.names[i].citations, saved?.citations],
               [n.variants, data.names[i].variants, saved?.variants])
  })
  rows.events.forEach((e, i) => {
    const saved = events[i]
    lists.push([e.citations, data.events[i].citations, saved?.citations],
               [e.associations, data.events[i].associations, saved?.associations])
  })
  if (!lists.every(([form, , saved]) => form.length === (saved ?? []).length)) return false
  for (const [form, sent, saved] of lists) {
    form.forEach((row, i) => { row.id = sent[i].id = saved[i].id })
  }
  return true
}

// ── Ereignisse nach Datum ordnen ───────────────────────────────
// Dieselben Regeln wie GedcomDate::sortEvents() im Backend – sonst ordnet der Server beim nächsten Laden anders.
// Rangfolge bei gleichem oder fehlendem Datum: Geburt vor Taufe … Tod vor Begräbnis
const LIFE_ORDER = {
  BIRT: 1, CHR: 2, BAPM: 2, ENGA: 3, MARB: 3, MARC: 3, MARL: 3, MARS: 3, MARR: 4,
  DIVF: 6, DIV: 7, ANUL: 7,
  DEAT: 10, CREM: 11, BURI: 11, PROB: 12,
}
const BEFORE_ALL = ['BIRT', 'CHR', 'BAPM']
export const AFTER_ALL = ['DEAT', 'CREM', 'BURI', 'PROB']

/**
 * Ereignisse an Ort und Stelle chronologisch ordnen. Ohne Datum: Geburt/Taufe neben ihr datiertes Gegenstück
 * (undatierte Taufe hinter die Geburt), ohne eines an den Anfang; Tod/Begräbnis ebenso bzw. ans Ende; alle
 * übrigen bleiben hinter ihrem bisherigen Vorgänger. Liefert true, wenn sich die Reihenfolge ändert.
 */
export function sortEventsByDate(events) {
  const keys = events.map(e => {
    const date = e.event_date ? toGedcomDate(e.event_date, { period: isPeriodType(e.event_type) }) : ''
    return date && isValidGedcomDate(date) ? dateKey(date) : null
  })
  const datedOf = types => events.flatMap((e, i) => keys[i] !== null && types.includes(e.event_type) ? [keys[i]] : [])
  const start = datedOf(BEFORE_ALL), end = datedOf(AFTER_ALL)
  let prev = -Infinity
  const rows = events.map((e, i) => {
    let key = keys[i]
    if (key === null) {
      key = BEFORE_ALL.includes(e.event_type) ? (start.length ? Math.min(...start) : -Infinity)
        : AFTER_ALL.includes(e.event_type) ? (end.length ? Math.max(...end) : Infinity) : prev
    } else {
      prev = key
    }
    return { e, i, key, rank: LIFE_ORDER[e.event_type] ?? 5 }
  })
  rows.sort((a, b) => (a.key === b.key ? 0 : a.key < b.key ? -1 : 1) || (a.rank - b.rank) || (a.i - b.i))
  if (rows.every((r, i) => r.i === i)) return false
  events.splice(0, events.length, ...rows.map(r => r.e))
  return true
}
