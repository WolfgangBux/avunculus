// Kennungen einer Person bei anderen Anbietern und in anderen Programmen. Gespeichert als Kennnummer (IDNO) mit der Art
// als Text: bei Online-Anbietern eine URI (GEDCOM 7 EXID.TYPE), sonst z. B. „Referenznummer (Kartei)“, AFN, RFN, UID.
import { t } from './i18n/index.js'

/**
 * Anbieter mit festen Profiladressen. type: Art, wie sie gespeichert wird (bei FamilySearch die Art aus der
 * GEDCOM-Registry, sonst der Anfang der Profiladresse); also: weitere Schreibweisen derselben Art; url: Profil.
 */
export const PROVIDERS = [
  { key: 'familysearch', label: 'FamilySearch', type: 'https://gedcom.io/exid-type/FamilySearch-PersonId',
    url: id => `https://www.familysearch.org/tree/person/details/${encodeURIComponent(id)}` },
  { key: 'wikitree', label: 'WikiTree', type: 'https://www.wikitree.com/wiki/' },
  { key: 'findagrave', label: 'Find a Grave', type: 'https://www.findagrave.com/memorial/' },
  { key: 'wikidata', label: 'Wikidata', type: 'http://www.wikidata.org/entity/', also: ['https://www.wikidata.org/entity/', 'https://www.wikidata.org/wiki/'],
    url: id => `https://www.wikidata.org/wiki/${encodeURIComponent(id)}` },
]

const isUri = s => /^https?:\/\/\S+$/i.test(String(s ?? '').trim())

export function providerOf(descriptor) {
  const d = String(descriptor ?? '').trim()
  return PROVIDERS.find(p => p.type === d || p.also?.includes(d)) ?? null
}

/** Bezeichnung der Art: Anbieter, sonst die Art selbst – eine fremde URI als ihr Rechnername */
export function identifierLabel(descriptor) {
  const p = providerOf(descriptor)
  if (p) return p.label
  const d = String(descriptor ?? '').trim()
  if (!d) return t('person.eventTypes.IDNO')
  if (isUri(d)) { try { return new URL(d).hostname.replace(/^www\./, '') } catch { return d } }
  return d
}

/** Adresse des Profils oder null: Anbieter, Art als Adressanfang („https://…/“ + Nummer) oder die Nummer ist selbst eine Adresse */
export function identifierUrl(descriptor, value) {
  const v = String(value ?? '').trim()
  if (!v) return null
  if (isUri(v)) return v
  const p = providerOf(descriptor)
  if (p) return p.url ? p.url(v) : p.type + encodeURIComponent(v)
  const d = String(descriptor ?? '').trim()
  // Registry-Arten (gedcom.io/exid-type/…) sind keine Adressen
  if (isUri(d) && /[/=#]$/.test(d) && !/^https?:\/\/gedcom\.io\//i.test(d)) return d + encodeURIComponent(v)
  return null
}
