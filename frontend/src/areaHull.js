// Ungefährer Umriss eines Gebiets aus Ortspunkten (Karte der Ortsansicht, PlaceAreaMap.vue):
// konkave Hülle (konvexe Hülle, deren lange Kanten zu inneren Punkten eingedrückt werden), um einen schmalen Rand
// nach außen versetzt und mit Chaikin geglättet. Gerechnet wird in einer örtlichen Ebene in km.

const dist  = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1])
const cross = (o, a, b) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0])

/** konvexe Hülle (Andrew's monotone chain), gegen den Uhrzeigersinn; behält die Punkt-Objekte */
export function convexHull(pts) {
  const p = [...pts].sort((a, b) => a[0] - b[0] || a[1] - b[1])
  if (p.length < 3) return p
  const lower = [], upper = []
  for (const q of p) { while (lower.length >= 2 && cross(lower.at(-2), lower.at(-1), q) <= 0) lower.pop(); lower.push(q) }
  for (const q of p.reverse()) { while (upper.length >= 2 && cross(upper.at(-2), upper.at(-1), q) <= 0) upper.pop(); upper.push(q) }
  return [...lower.slice(0, -1), ...upper.slice(0, -1)]
}

// schneiden sich die Strecken ab und cd (echt, ohne gemeinsame Endpunkte)?
function crosses(a, b, c, d) {
  if (a === c || a === d || b === c || b === d) return false
  const d1 = cross(c, d, a), d2 = cross(c, d, b), d3 = cross(a, b, c), d4 = cross(a, b, d)
  return d1 * d2 < 0 && d3 * d4 < 0
}
function inTriangle(p, a, b, c) {
  const s1 = cross(a, b, p), s2 = cross(b, c, p), s3 = cross(c, a, p)
  return (s1 >= 0 && s2 >= 0 && s3 >= 0) || (s1 <= 0 && s2 <= 0 && s3 <= 0)
}
function segmentDistance(p, a, b) {
  const dx = b[0] - a[0], dy = b[1] - a[1], len2 = dx * dx + dy * dy
  const t = len2 ? ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / len2 : 0
  return { t, d: dist(p, [a[0] + t * dx, a[1] + t * dy]) }
}

/**
 * Konkave Hülle: eine Kante a–b wird zu einem inneren Punkt p eingedrückt, wenn sie deutlich länger ist als der Weg über p
 * (Länge / max(|ap|, |pb|) > concavity), kein anderer Punkt dabei herausfiele und keine Kanten sich kreuzten. Versucht
 * werden die Punkte mit dem kürzesten Umweg zuerst. Kleinere concavity = enger anliegend.
 * Ab maxPoints Punkten bleibt es (aus Zeitgründen) bei der konvexen Hülle.
 */
export function concaveHull(pts, { concavity = 1.3, maxPoints = 2000 } = {}) {
  const ring = convexHull(pts)
  if (ring.length < 3 || pts.length > maxPoints) return ring
  const used = new Set(ring)
  for (let changed = true; changed; ) {
    changed = false
    for (let i = 0; i < ring.length; i++) {
      const a = ring[i], b = ring[(i + 1) % ring.length]
      const len = dist(a, b)
      const candidates = []
      for (const p of pts) {
        if (used.has(p)) continue
        const { t } = segmentDistance(p, a, b)
        const detour = Math.max(dist(a, p), dist(p, b))
        if (t > 0 && t < 1 && len / detour > concavity && cross(a, b, p) > 0) candidates.push([detour, p])   // innen: links der Kante
      }
      candidates.sort((x, y) => x[0] - y[0])
      const best = candidates.find(([, p]) =>
        !pts.some(q => q !== p && !used.has(q) && inTriangle(q, a, p, b)) &&
        !ring.some((c, j) => { const d = ring[(j + 1) % ring.length]; return crosses(a, p, c, d) || crosses(p, b, c, d) }))?.[1]
      if (!best) continue
      ring.splice(i + 1, 0, best)
      used.add(best)
      changed = true
    }
  }
  return ring
}

/** Polygon (gegen den Uhrzeigersinn) um r nach außen versetzen – je Ecke entlang der Winkelhalbierenden */
function offset(ring, r) {
  const area = ring.reduce((s, p, i) => { const q = ring[(i + 1) % ring.length]; return s + p[0] * q[1] - q[0] * p[1] }, 0)
  const sign = area > 0 ? 1 : -1   // gegen den Uhrzeigersinn: außen liegt rechts der Kante
  return ring.map((p, i) => {
    const prev = ring[(i - 1 + ring.length) % ring.length], next = ring[(i + 1) % ring.length]
    const n1 = normal(prev, p, sign), n2 = normal(p, next, sign)
    let nx = n1[0] + n2[0], ny = n1[1] + n2[1]
    const l = Math.hypot(nx, ny) || 1
    nx /= l; ny /= l
    // spitze Ecken nicht übermäßig weit hinausschieben
    const k = Math.min(2, 1 / Math.max(.5, nx * n1[0] + ny * n1[1]))
    return [p[0] + nx * r * k, p[1] + ny * r * k]
  })
}
function normal(a, b, sign) {
  const dx = b[0] - a[0], dy = b[1] - a[1], l = Math.hypot(dx, dy) || 1
  return [sign * dy / l, -sign * dx / l]
}

function inside(p, poly) {
  let c = false
  for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
    const [xi, yi] = poly[i], [xj, yj] = poly[j]
    if ((yi > p[1]) !== (yj > p[1]) && p[0] < (xj - xi) * (p[1] - yi) / (yj - yi) + xi) c = !c
  }
  return c
}

/** Chaikin: Ecken abrunden */
function smooth(ring, rounds = 2) {
  for (let k = 0; k < rounds; k++) {
    ring = ring.flatMap((p, i) => {
      const q = ring[(i + 1) % ring.length]
      return [[.75 * p[0] + .25 * q[0], .75 * p[1] + .25 * q[1]], [.25 * p[0] + .75 * q[0], .25 * p[1] + .75 * q[1]]]
    })
  }
  return ring
}

/**
 * Umriss um Punkte [lat, lon] als Liste [lat, lon]; null bei weniger als zwei verschiedenen Punkten.
 * Rand: 1,5 % der Ausdehnung, mindestens 0,3 km.
 */
export function areaOutline(latLons, options = {}) {
  if (latLons.length < 2) return null
  const lat0 = latLons.reduce((s, p) => s + p[0], 0) / latLons.length
  const kx = 111.32 * Math.cos(lat0 * Math.PI / 180), ky = 110.57
  const xy = latLons.map(([lat, lon]) => [lon * kx, lat * ky])
  const xs = xy.map(p => p[0]), ys = xy.map(p => p[1])
  const diag = Math.hypot(Math.max(...xs) - Math.min(...xs), Math.max(...ys) - Math.min(...ys))
  if (diag < 0.05) return null   // alle an derselben Stelle
  const r = Math.max(0.3, diag * 0.015)
  // gleiche Koordinaten nur einmal (ein doppelter Punkt auf einer Ecke verhinderte sonst das Eindrücken)
  const unique = [...new Map(xy.map(p => [p[0].toFixed(4) + ',' + p[1].toFixed(4), p])).values()]
  const hullRing = concaveHull(unique, options)
  let ring
  if (hullRing.length < 3) {
    // zwei Punkte bzw. alle auf einer Linie: schmale Kapsel aus Kreisen um die Enden
    ring = convexHull(hullRing.flatMap(([x, y]) => Array.from({ length: 24 }, (_, a) => [x + r * Math.cos(a * Math.PI / 12), y + r * Math.sin(a * Math.PI / 12)])))
  } else {
    // Glätten zieht spitze Ecken nach innen – liegt danach ein Ort draußen, mit breiterem Rand noch einmal
    for (let k = 1; k <= 4; k *= 1.5) {
      ring = smooth(offset(hullRing, r * k))
      if (unique.every(p => inside(p, ring))) break
    }
  }
  return ring.map(([x, y]) => [y / ky, x / kx])
}
