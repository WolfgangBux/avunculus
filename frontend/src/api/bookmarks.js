import { request } from './http.js'

/** Lesezeichen des angemeldeten Benutzers im aktuellen Stammbaum: { items: [{ type, id, label, detail, sex }] } */
export const fetchBookmarks = ()            => request('GET',  '/bookmarks')
/** Lesezeichen setzen (on = true) oder entfernen; Antwort wie fetchBookmarks */
export const setBookmark    = (type, id, on) => request('POST', '/bookmarks', { type, id, on })
