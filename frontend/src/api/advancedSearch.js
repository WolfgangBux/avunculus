import { request } from './http.js'

/** Erweiterte Suche: definition = { match, rules } → { total, offset, items } (schlanke Personen) */
export const runAdvancedSearch = (definition, offset = 0, limit = 100, kind = 'person') =>
  request('POST', '/search/advanced', { kind, definition, offset, limit })

/** Gespeicherte Suchen des Baums (eigene und für alle freigegebene): { items } */
export const fetchSavedSearches = ()                => request('GET',    '/saved-searches')
export const createSavedSearch  = data              => request('POST',   '/saved-searches', data)
export const updateSavedSearch  = (id, data)        => request('PUT',    `/saved-searches/${id}`, data)
export const deleteSavedSearch  = id                => request('DELETE', `/saved-searches/${id}`)
