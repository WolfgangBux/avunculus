import { request } from './http.js'

// Notizblock (Seitenleiste): Notizen des Benutzers im Stammbaum und für alle freigegebene anderer.
// Notiz: { id, title, body (HTML), shared, mine, owner, updated_at }
export const fetchNotes = ()                 => request('GET', '/notepad')
export const createNote = (note)             => request('POST', '/notepad', note)
export const updateNote = (id, data, treeId) => request('PUT', `/notepad/${id}`, data, treeId)
export const deleteNote = (id)               => request('DELETE', `/notepad/${id}`)
