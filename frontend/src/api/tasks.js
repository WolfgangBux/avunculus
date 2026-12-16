import { request } from './http.js'

/** Aufgaben des Stammbaums: offene (done = false) oder erledigte – { items: [{ …Aufgabe, owner: { type, id, label, detail, sex } }], total } */
export const fetchTasks = (done = false) => request('GET', '/tasks' + (done ? '?done=1' : ''))
