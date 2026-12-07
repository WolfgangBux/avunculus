// Beziehungsgraph: Personen und Familien als Graphviz-Graph (DOT), Layout per Graphviz (WebAssembly, erst bei
// Bedarf geladen) und Auswertung der Positionen für die eigene SVG-Darstellung. Dieselbe DOT-Beschreibung dient
// auch dem Export (DOT-Datei bzw. SVG von Graphviz), daher stehen Beschriftung und Farben mit darin.
import { nameParts, lifeSpan } from './format.js'
import { extractYear } from './gedcom.js'

// Maße in Punkt (Graphviz rechnet in Zoll, 1 Zoll = 72 pt)
export const PERSON_W = 140
export const PERSON_H = 46
export const FAMILY_W = 44
export const FAMILY_H = 18
export const FAMILY_DOT = 10   // Familie ohne Heiratsjahr: nur ein Punkt

const SEX_COLORS = {
  M: ['#d6ecf8', '#4f9cc7'],
  F: ['#f9dcec', '#d277a8'],
  X: ['#e7e2f6', '#8f7dcc'],
  U: ['#e9ecef', '#98a1ac'],
}
const PRIMARY = '#e8641b'

/** Personen-ID → Familienzeilen, in denen sie Kind bzw. Partner ist (nur Personen, die im Graphen stehen) */
function relations(persons, families) {
  const childIn   = new Map()
  const partnerIn = new Map()
  for (const f of families) {
    for (const m of f.members) {
      if (!persons.has(m.person_id)) continue
      const map = m.role === 'CHIL' ? childIn : partnerIn
      if (!map.has(m.person_id)) map.set(m.person_id, [])
      map.get(m.person_id).push(f)
    }
  }
  return { childIn, partnerIn }
}

/**
 * Ahnenschwund: Anzahl der Wege von der Hauptperson nach oben zu jedem Vorfahren.
 * Mehr als ein Weg = derselbe Vorfahr steht mehrfach in der Ahnentafel.
 * @returns {Map<number, number>}
 */
export function ancestorPaths(rootId, persons, families) {
  const { childIn } = relations(persons, families)
  const paths = new Map([[rootId, 1]])
  // Breitensuche nach oben; jede Person wird erst weitergereicht, wenn alle ihre Kinder-Wege gezählt sind.
  // Dafür zuerst die Vorfahren-Menge und je Vorfahr die Zahl der Kinder darin bestimmen.
  const parentsOf = id => (childIn.get(id) ?? []).flatMap(f => f.members.filter(m => m.role !== 'CHIL' && persons.has(m.person_id)).map(m => m.person_id))
  const pending = new Map()   // Vorfahr → Zahl der Kinder-Kanten aus der Vorfahren-Menge
  const seen = new Set([rootId])
  const queue = [rootId]
  while (queue.length) {
    const id = queue.shift()
    for (const p of new Set(parentsOf(id))) {
      pending.set(p, (pending.get(p) ?? 0) + 1)
      if (!seen.has(p)) { seen.add(p); queue.push(p) }
    }
  }
  const ready = [rootId]
  while (ready.length) {
    const id = ready.shift()
    for (const p of new Set(parentsOf(id))) {
      paths.set(p, (paths.get(p) ?? 0) + paths.get(id))
      const left = pending.get(p) - 1
      pending.set(p, left)
      if (left === 0) ready.push(p)
    }
  }
  paths.delete(rootId)
  return paths
}

/** Heiratsjahr einer Familie (erstes MARR, sonst erstes Ereignis mit Jahr) */
export function marriageYear(f) {
  const marr = f.events?.find(e => e.event_type === 'MARR' && extractYear(e.event_date))
  return marr ? extractYear(marr.event_date) : null
}

export function personLines(p) {
  const n = nameParts(p)
  return [n.given, n.surname, p.private ? '' : lifeSpan(p)]
}

const esc = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\n/g, '\\n')
const inch = pt => (pt / 72).toFixed(3)

/**
 * DOT-Beschreibung
 * @param {{ root: number, persons: object[], families: object[] }} data
 * @param {{ direction: 'TB'|'LR', implex: Map<number, number> }} opts
 */
export function buildDot(data, { direction = 'TB', implex = new Map() } = {}) {
  const persons = new Map(data.persons.map(p => [Number(p.id), p]))
  const out = [
    'digraph Avunculus {',
    `  graph [rankdir=${direction}, nodesep=0.18, ranksep=0.32, bgcolor="white", fontname="Helvetica"];`,
    `  node [shape=box, style="rounded,filled", fixedsize=true, width=${inch(PERSON_W)}, height=${inch(PERSON_H)}, fontname="Helvetica", fontsize=9, penwidth=1];`,
    '  edge [dir=none, color="#8a8f98", penwidth=1];',
  ]
  for (const p of persons.values()) {
    const [fill, line] = SEX_COLORS[['M', 'F', 'X'].includes(p.sex) ? p.sex : 'U']
    const lines = personLines(p).filter(Boolean)
    const isRoot = Number(p.id) === Number(data.root)
    const twice  = implex.get(Number(p.id)) > 1
    const attrs = [`label="${esc(lines.join('\n'))}"`, `fillcolor="${fill}"`,
      `color="${twice || isRoot ? PRIMARY : line}"`]
    if (isRoot) attrs.push('penwidth=2.5')
    else if (twice) attrs.push('penwidth=2', 'style="rounded,filled,dashed"')
    out.push(`  p${p.id} [${attrs.join(', ')}];`)
  }
  for (const f of data.families) {
    const members = f.members.filter(m => persons.has(m.person_id))
    const partners = members.filter(m => m.role !== 'CHIL')
    const kids     = members.filter(m => m.role === 'CHIL')
    if (!partners.length && !kids.length) continue
    const year = marriageYear(f)
    out.push(year
      ? `  f${f.id} [shape=ellipse, style=filled, fillcolor="#fdebd9", color="${PRIMARY}", width=${inch(FAMILY_W)}, height=${inch(FAMILY_H)}, fontsize=8, label="⚭ ${year}"];`
      : `  f${f.id} [shape=circle, style=filled, fillcolor="${PRIMARY}", color="${PRIMARY}", width=${inch(FAMILY_DOT)}, height=${inch(FAMILY_DOT)}, label=""];`)
    // Partner nebeneinander: Reihenfolge Mann, Frau; Kinder nach Geburt (kommt so vom Server)
    for (const m of partners) out.push(`  p${m.person_id} -> f${f.id};`)
    for (const m of kids) {
      const other = m.pedigree && m.pedigree !== 'BIRTH'
      out.push(`  f${f.id} -> p${m.person_id}${other ? ' [style=dashed]' : ''};`)
    }
  }
  out.push('}')
  return out.join('\n')
}

let graphviz = null
/** Graphviz (WebAssembly) einmalig laden */
export function loadGraphviz() {
  graphviz ??= import('@hpcc-js/wasm-graphviz').then(m => m.Graphviz.load())
    .catch(e => { graphviz = null; throw e })
  return graphviz
}

/** Bézier-Kurve aus dem pos-Attribut einer Kante („[e,x,y ][s,x,y ]x,y x,y …“), y bereits gespiegelt */
function splinePath(pos, flip) {
  const pts = pos.split(/\s+/).filter(s => !/^[es],/.test(s)).map(s => s.split(',').map(Number)).map(([x, y]) => [x, flip(y)])
  if (pts.length < 2) return ''
  let d = `M${pts[0][0]},${pts[0][1]}`
  for (let i = 1; i + 2 < pts.length; i += 3) d += ` C${pts[i]} ${pts[i + 1]} ${pts[i + 2]}`
  return d
}

/**
 * Layout berechnen: { width, height, nodes: Map<'p12'|'f5', { x, y, w, h }>, edges: [{ tail, head, d, dashed }] }
 * Koordinaten in pt, Ursprung oben links.
 */
export async function layoutGraph(dot) {
  const gv   = await loadGraphviz()
  const json = JSON.parse(gv.layout(dot, 'json0', 'dot'))
  const [, , width, height] = (json.bb ?? '0,0,0,0').split(',').map(Number)
  const flip = y => height - y
  const nodes = new Map()
  const names = []
  for (const o of json.objects ?? []) {
    if (!o.pos) continue
    const [x, y] = o.pos.split(',').map(Number)
    nodes.set(o.name, { x, y: flip(y), w: Number(o.width) * 72, h: Number(o.height) * 72 })
    names[o._gvid] = o.name
  }
  const edges = (json.edges ?? []).map(e => ({
    tail: names[e.tail], head: names[e.head], d: splinePath(e.pos ?? '', flip), dashed: e.style === 'dashed',
  }))
  return { width, height, nodes, edges }
}

/** SVG-Datei von Graphviz selbst (für den Export) */
export async function renderSvg(dot) {
  const gv = await loadGraphviz()
  return gv.layout(dot, 'svg', 'dot')
}
