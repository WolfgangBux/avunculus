<script setup>
import { computed } from 'vue'
import { recordHref } from '../links.js'

/**
 * Echter Link auf einen Datensatz (#/<Baum>/<Ansicht>/<ID>): mittlere Maustaste, Strg+Klick und Kontextmenü
 * („Link in neuem Tab öffnen“) machen, was der Browser bei Links macht. Ein einfacher Linksklick bleibt in der App –
 * der Link verhindert nur den Seitenwechsel, @click am Link bzw. an der umgebenden Zeile übernimmt die Navigation.
 *   wrap: umschließt nur den Inhalt einer Zeile (display: contents), ohne das Layout zu ändern
 */
const props = defineProps({
  type: { type: String, required: true },   // person, family, source, repository, place, media – oder eine Ansicht
  id:   { type: [Number, String], default: null },
  wrap: Boolean,
})
const href = computed(() => recordHref(props.type, props.id))

function onClick(e) {
  if (e.button !== 0) return
  // mit Strg/⌘/Umschalt öffnet der Browser einen neuen Tab bzw. ein Fenster – dann hier nichts tun
  if (e.ctrlKey || e.metaKey || e.shiftKey) { e.stopImmediatePropagation(); e.stopPropagation(); return }
  e.preventDefault()
}
</script>

<template>
  <!-- wrap: die Zeile ist schon fokussierbar (Enter) – der Link soll keinen zweiten Tab-Stopp bilden -->
  <a :href="href" :class="['record-link', { 'record-link-wrap': wrap }]" :tabindex="wrap ? -1 : undefined" draggable="false"
    @click="onClick"><slot /></a>
</template>
