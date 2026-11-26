import { ref, shallowRef, computed } from 'vue'
import { request } from './api/http.js'

/**
 * Module (Ordner modules/ neben Avunculus, siehe modules/README.md).
 * Der Server nennt die Module, die die aktuelle Rolle sehen darf; ihre fertig gebauten Bundles werden
 * per <script> nachgeladen und melden sich mit window.Avunculus.register({ … }) an. Vue, OpenVue und
 * Avunculus-Bausteine bekommen sie über window.Avunculus (moduleHost.js, erst bei Bedarf geladen).
 */

const registered = shallowRef({})   // name → Definition aus register()
const allowed    = ref([])          // Namen, die der Server für die aktuelle Rolle nennt
const loading    = {}               // name → Promise des Ladevorgangs

/** Ansichten (Tabs) aller geladenen Module: { key, icon, label(), component, module } */
export const moduleViews = computed(() => allowed.value.flatMap(name =>
  (registered.value[name]?.views ?? []).map(v => ({ ...v, module: name }))))

function loadScript(src) {
  return new Promise((resolve, reject) => {
    const el = document.createElement('script')
    el.src = src
    el.onload = resolve
    el.onerror = () => reject(new Error('Modul nicht ladbar: ' + src))
    document.head.appendChild(el)
  })
}

function loadStyle(href) {
  const el = document.createElement('link')
  el.rel = 'stylesheet'
  el.href = href
  document.head.appendChild(el)
}

async function loadModule(m, host) {
  if (m.style) loadStyle(m.style)
  host.expect(m.name)
  await loadScript(m.script)
  const def = host.take(m.name)
  if (!def) throw new Error(`Modul ${m.name} hat sich nicht angemeldet (Avunculus.register)`)
  registered.value = { ...registered.value, [m.name]: def }
}

/** Module für die aktuelle Rolle laden (nach dem Start und nach An-/Abmelden). Fehler nur in die Konsole. */
export async function loadModules() {
  let list = []
  try { list = await request('GET', '/modules') } catch { list = [] }
  list = list.filter(m => m.script)
  if (list.length) {
    const { installHost } = await import('./moduleHost.js')
    const host = installHost()
    for (const m of list) {
      // Adressen sind relativ (modules/<name>/…) – läuft auch in einem Unterordner
      loading[m.name] ??= loadModule(m, host)
        .catch(e => { delete loading[m.name]; console.error(e) })
      await loading[m.name]
    }
  }
  allowed.value = list.map(m => m.name).filter(n => registered.value[n])
}
