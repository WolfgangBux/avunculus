import { request } from './http.js'
import { citationDetails, hasCitationDetails } from '../personModel.js'

export const fetchPlaces  = ()               => request('GET',    '/places')
export const fetchPlace   = (id)             => request('GET',    `/places/${id}`)
/** Ereignisse an Ort und Unterorten nach Datum: { events, total, types } – type: nur diese Art, offset: weitere Seite */
export const fetchPlaceEvents = (id, { type = '', q = '', offset = 0 } = {}) =>
  request('GET', `/places/${id}/events?type=${encodeURIComponent(type)}&q=${encodeURIComponent(q)}&offset=${offset}`)
export const createPlace  = (data)           => request('POST',   '/places', data)
export const updatePlace  = (id, data)       => request('PUT',    `/places/${id}`, data)
export const mergePlace   = (id, targetId)   => request('POST',   `/places/${id}/merge`, { target_id: targetId })
/** Schreibweise als anderen Namen ergänzen (falls neu) samt Quellenangabe – { name, language?, citation? } */
export const addPlaceName = (id, data)       => request('POST',   `/places/${id}/names`, data)
export const deletePlace  = (id)             => request('DELETE', `/places/${id}`)
export const deleteUnusedPlaces = ()          => request('POST',   '/places/delete-unused')
export const applyWikidataMatches = (items) => request('POST', '/places/wikidata', { items })
/** Orte mit diesen Wikidata-Kennungen: [{ id, full_name, wikidata_id }] */
export const placesByWikidata = (ids) => request('GET', `/places/by-wikidata?ids=${encodeURIComponent(ids.join(','))}`)
/** parish: true = religiöse Einheiten zuerst (Pfarreien vorn), 'upper' = übergeordnete (Dekanat, Bistum …) vorn */
export const searchPlaces = (q, limit = 20, { parish = false } = {}) =>
  request('GET', `/places/search?q=${encodeURIComponent(q)}&limit=${limit}` + (parish ? `&parish=${parish === 'upper' ? 2 : 1}` : ''))

const LOCAL_UNIT = 'pfarrei|pfarrgemeinde|pfarrverband|pfarrkuratie|kuratie|expositur|kirchspiel|kirchengemeinde|kultusgemeinde|synagogengemeinde|parish|parafia|farnost|plébánia'
const UPPER_UNIT = 'bistum|diözese|diozese|dekanat|landeskirche|kirchenkreis|kirchenprovinz|superintendentur|rabbinat|diocese|deanery|eparchie'
/** Bezeichnet der Ortstyp eine religiöse Verwaltungseinheit? („Pfarrei“, „Bistum“ … – nicht „Pfarrdorf“); wie Parishes::TYPE_REGEXP */
export const isParishType = type => new RegExp(`${LOCAL_UNIT}|${UPPER_UNIT}`, 'i').test(type ?? '')

// ── Wikidata (die API erlaubt Abrufe aus dem Browser mit origin=*) ──────────

const WD_API = 'https://www.wikidata.org/w/api.php?format=json&origin=*&'
/** Sprachen, deren Bezeichnungen als andere Namen angeboten werden */
const WD_LANGS = ['de', 'en', 'cs', 'pl', 'la', 'sk', 'hu', 'sl', 'it', 'fr', 'nl']

async function wd(params) {
  const res = await fetch(WD_API + new URLSearchParams(params))
  if (!res.ok) throw new Error('wikidata')
  return res.json()
}

/** Objekte suchen: [{ id, label, description }] */
export async function searchWikidata(query, lang = 'de') {
  const data = await wd({ action: 'wbsearchentities', search: query, language: lang, uselang: lang, type: 'item', limit: 20 })
  return (data.search ?? []).map(r => ({ id: r.id, label: r.label ?? r.id, description: r.description ?? '' }))
}

/**
 * Angaben eines Objekts: Bezeichnung, Koordinaten (P625), GOV-Kennung (P2503),
 * Art (P31, z. B. „Stadt in Deutschland“), Bezeichnungen in anderen Sprachen, politischer Oberort (P131, nur
 * Kennung) und religiöse Verwaltungseinheiten: „liegt in der kirchlichen Verwaltungseinheit“ (P5607, mit Start-/
 * Endzeit P580/P582) und „Diözese“ (P708) – units: [{ qid, label, year_from, year_to, diocese }].
 */
export async function fetchWikidataPlace(qid) {
  const data   = await wd({ action: 'wbgetentities', ids: qid, props: 'claims|labels', languages: WD_LANGS.join('|') })
  const entity = data.entities?.[qid]
  if (!entity || entity.missing !== undefined) throw new Error('missing')
  const claim = p => entity.claims?.[p]?.find(c => c.rank === 'preferred') ?? entity.claims?.[p]?.[0]
  const coord = claim('P625')?.mainsnak?.datavalue?.value
  const all   = p => (entity.claims?.[p] ?? []).filter(c => c.rank !== 'deprecated' && c.mainsnak?.datavalue?.value?.id)
  const year  = (c, p) => { const m = c.qualifiers?.[p]?.[0]?.datavalue?.value?.time?.match(/^\+?(\d{1,4})-/); return m ? +m[1] || null : null }
  const units = []
  for (const [p, diocese] of [['P5607', false], ['P708', true]]) {
    for (const c of all(p)) {
      const qid = c.mainsnak.datavalue.value.id
      if (!units.some(u => u.qid === qid)) units.push({ qid, label: qid, year_from: year(c, 'P580'), year_to: year(c, 'P582'), diocese })
    }
  }

  // Bezeichnungen von Art und Einheiten in einer Abfrage
  let type = null
  const typeId = claim('P31')?.mainsnak?.datavalue?.value?.id
  const ids    = [...new Set([typeId, ...units.map(u => u.qid)].filter(Boolean))].slice(0, 50)
  if (ids.length) {
    try {
      const ld  = await wd({ action: 'wbgetentities', ids: ids.join('|'), props: 'labels', languages: 'de|en' })
      const lab = id => ld.entities?.[id]?.labels?.de?.value ?? ld.entities?.[id]?.labels?.en?.value ?? null
      if (typeId) type = lab(typeId)
      for (const u of units) u.label = lab(u.qid) ?? u.qid
    } catch { /* Bezeichnungen sind entbehrlich */ }
  }

  return {
    id:        qid,
    label:     entity.labels?.de?.value ?? entity.labels?.en?.value ?? qid,
    latitude:  coord?.latitude  ?? null,
    longitude: coord?.longitude ?? null,
    gov_id:    claim('P2503')?.mainsnak?.datavalue?.value ?? null,
    type,
    labels:    WD_LANGS.filter(l => entity.labels?.[l]).map(l => ({ language: l, name: entity.labels[l].value })),
    parent:    claim('P131')?.mainsnak?.datavalue?.value?.id ?? null,
    units,
  }
}

// ── Quellenangaben zu Ortsdaten (Namen, Ort, Art, weitere Angaben, Zugehörigkeiten) ──
export const blankPlaceCitation = () => ({ id: null, source_id: null, source_label: '', page: '', url: '', transcription: '',
  quality: null, ...citationDetails(), media: [] })
/** Vom Server ins Formular */
export const placeCitationIn = c => ({ id: c.id ?? null, source_id: c.source_id, source_label: c.source_abbreviation || c.source_title || '',
  page: c.page ?? '', url: c.url ?? '', transcription: c.transcription ?? '', quality: c.quality ?? null, ...citationDetails(c), media: [],
  ...(c.part ? { part: c.part } : {}) })
/** Vom Formular zum Server */
export const placeCitationOut = c => ({ id: c.id ?? null, source_id: c.source_id || null, page: c.page, url: c.url,
  transcription: c.transcription, ...citationDetails(c), quality: c.quality ?? null, ...(c.part ? { part: c.part } : {}) })
export const filledPlaceCitation = c => !!(c.source_id || c.page?.trim() || c.transcription?.trim() || c.url?.trim() || hasCitationDetails(c))
