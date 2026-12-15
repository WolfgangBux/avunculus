import { request, apiUrl } from './http.js'
import { currentTreeId } from '../trees.js'
import { recordHref } from '../links.js'

/** Mediathek: { total, items } */
export function searchMedia(q = '', { limit = 60, offset = 0, type = '', unlinked = false, missing = false } = {}) {
  const params = new URLSearchParams({ q, limit: String(limit), offset: String(offset) })
  if (type)     params.set('type', type)
  if (unlinked) params.set('unlinked', '1')
  if (missing)  params.set('missing', '1')
  return request('GET', `/media/search?${params}`)
}
export const fetchMedia  = (id)       => request('GET',    `/media/${id}`)
export const updateMedia = (id, data) => request('PUT',    `/media/${id}`, data)
export const deleteMedia = (id)       => request('DELETE', `/media/${id}`)
/** Dateien für Medien ohne Datei aus dem Ordner data/import zuordnen: { attached, missing, duplicates } */
export const attachMissingMedia = () => request('POST', '/media/attach-missing')

// <img src> / Links können keinen Header setzen – Baum als Parameter
// file: ID einer weiteren Datei des Mediums (media.files)
export const mediaFileUrl  = (id, { download = false, file = null } = {}) =>
  apiUrl(`/media/${id}/file?tree=${currentTreeId.value}`) + (download ? '&download=1' : '') + (file ? `&f=${file}` : '')
/**
 * Vorschaubild; crop = Ausschnitt einer Person auf dem Bild – als Objekt { left, top, width, height }
 * (Medien einer Person) oder schon als Text „l,t,w,h“ (photo_crop der schlanken Personendaten)
 */
export function mediaThumbUrl(id, crop = null, file = null) {
  const c = typeof crop === 'string' ? crop
          : crop ? [crop.left, crop.top, crop.width, crop.height].map(v => Math.round(v * 10000) / 10000).join(',') : ''
  return apiUrl(`/media/${id}/thumb?tree=${currentTreeId.value}`) + (c ? `&crop=${c}` : '') + (file ? `&f=${file}` : '')
}

/**
 * Ausschnitt einer Person auf dem Bild setzen (crop null = entfernen); link: Person erst verknüpfen
 * (Vorschlag aus der Bilddatei). Liefert das Medium, dazu file_written (in die Datei geschrieben?).
 */
export const saveMediaRegion = (id, personId, crop, { link = false } = {}) =>
  request('PUT', `/media/${id}/region`, { person_id: personId, crop, ...(link ? { link: true } : {}) })

/** Bild mit Datei (Medien ohne Datei – missing – und reine Links – url – haben kein Bild zum Zeigen) */
export const isImage = m => (m?.mime_type ?? '').startsWith('image/') && !hasNoFile(m)
export const hasNoFile = m => !!(m?.missing || m?.url)

/** Ziel eines Klicks auf ein Medium: die Datei, beim Link die URL, ohne Datei das Medium in der Mediathek */
export const mediaHref = m => m?.url || (m?.missing ? recordHref('media', m.id) : mediaFileUrl(m.id))

/** Symbol für Dateien ohne Vorschaubild */
export function mediaIcon(m) {
  const mime = m?.mime_type ?? ''
  if (mime.startsWith('image/'))  return 'pi-image'
  if (mime === 'application/pdf') return 'pi-file-pdf'
  if (mime.startsWith('video/'))  return 'pi-video'
  if (mime.startsWith('audio/'))  return 'pi-volume-up'
  if (mime.includes('word') || mime.includes('opendocument.text')) return 'pi-file-word'
  if (mime.includes('excel') || mime.includes('spreadsheet'))      return 'pi-file-excel'
  return 'pi-file'
}

const CHUNK = 2 * 1024 * 1024   // bleibt sicher unter den PHP-Limits

function randomToken() {
  const bytes = new Uint8Array(16)
  crypto.getRandomValues(bytes)
  return [...bytes].map(b => b.toString(16).padStart(2, '0')).join('')
}

/**
 * Datei stückweise hochladen und als Medium anlegen – mit mediaId als Datei eines Mediums ohne Datei,
 * mit mediaId und add als weitere Datei des Mediums, mit mediaId und fileId für eine fehlende weitere Datei.
 * Liefert das Medium; duplicate = true, wenn die Datei schon in der Mediathek war.
 * signal (AbortSignal): Abbrechen; wirft dann einen Fehler mit name = 'AbortError'.
 */
export async function uploadMedia(file, onProgress = () => {}, signal = undefined, { mediaId = null, add = false, fileId = null } = {}) {
  const token  = randomToken()
  const chunks = Math.max(1, Math.ceil(file.size / CHUNK))
  for (let i = 0; i < chunks; i++) {
    const last   = i === chunks - 1
    const params = new URLSearchParams({ upload: token, chunk: String(i) })
    if (last) { params.set('final', '1'); params.set('name', file.name); if (mediaId) params.set('media', String(mediaId)); if (add) params.set('add', '1'); if (fileId) params.set('file', String(fileId)) }
    onProgress(i / chunks)
    const res = await fetch(apiUrl(`/media/upload?${params}`), {
      method:  'POST',
      signal,
      headers: { 'Content-Type': 'application/octet-stream', 'X-Tree-Id': String(currentTreeId.value) },
      body:    file.slice(i * CHUNK, (i + 1) * CHUNK),
    })
    const json = await res.json().catch(() => ({ error: `HTTP ${res.status}` }))
    if (!res.ok) throw json
    if (last) { onProgress(1); return json }
  }
}
