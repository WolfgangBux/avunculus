import { request } from './http.js'

/** Kalender: { day?, month?, year? } (jeweils optional) → { events, persons } */
export const fetchCalendar = query => request('GET', '/calendar?' + new URLSearchParams(query))
