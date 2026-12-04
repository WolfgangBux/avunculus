<script setup>
// Lesezeichen in der Kopfzeile: Knopf mit Anzahl, darunter die gemerkten Datensätze nach Art gruppiert.
// Ein Klick öffnet den Datensatz (echte Links: mittlere Maustaste öffnet einen neuen Tab), × entfernt das Lesezeichen.
import { ref, computed } from 'vue'
import Popover from 'openvue/popover'
import RecordLink from './RecordLink.vue'
import { bookmarks, toggleBookmark } from '../composables/bookmarks.js'
import { currentTreeId } from '../trees.js'
import { useNotify } from '../composables/feedback.js'
import { t } from '../i18n/index.js'

const emit = defineEmits(['open'])
const notify = useNotify()
const panel = ref(null)

const ICONS = { person: 'pi-user', family: 'pi-users', source: 'pi-book', repository: 'pi-building-columns', place: 'pi-map-marker', media: 'pi-image' }
const groups = computed(() => {
  const out = []
  for (const b of bookmarks.value) {
    const last = out[out.length - 1]
    if (last?.type === b.type) last.items.push(b)
    else out.push({ type: b.type, items: [b] })
  }
  return out
})

function open(b) {
  panel.value?.hide()
  emit('open', { type: b.type, id: b.id })
}
async function remove(b) {
  try { await toggleBookmark(b.type, b.id) }
  catch { notify.error(t('action.saveError')) }
}
</script>

<template>
  <button class="search-btn bookmarks-btn" type="button" :disabled="!currentTreeId" :aria-label="t('bookmarks.title')"
    :title="t('bookmarks.title')" aria-haspopup="true" @click="panel.toggle($event)">
    <i class="pi pi-bookmark" />
    <span v-if="bookmarks.length" class="bookmarks-count">{{ bookmarks.length }}</span>
  </button>
  <Popover ref="panel" class="bookmarks-panel">
    <div class="bookmarks-head">{{ t('bookmarks.title') }}</div>
    <p v-if="!bookmarks.length" class="bookmarks-empty">{{ t('bookmarks.empty') }}</p>
    <div v-for="g in groups" :key="g.type" class="bookmarks-group">
      <div class="bookmarks-group-title"><i :class="['pi', ICONS[g.type]]" /> {{ t('bookmarks.types.' + g.type) }}</div>
      <ul>
        <li v-for="b in g.items" :key="b.type + b.id" :class="['bookmarks-item', b.sex && 'sex-' + b.sex]">
          <RecordLink :type="b.type" :id="b.id" class="bookmarks-link" @click="open(b)">
            <span class="bookmarks-label">{{ b.label }}</span>
            <span v-if="b.detail" class="bookmarks-detail">{{ b.detail }}</span>
          </RecordLink>
          <button type="button" class="bookmarks-remove" :aria-label="t('bookmarks.remove')" :title="t('bookmarks.remove')" @click="remove(b)">
            <i class="pi pi-times" />
          </button>
        </li>
      </ul>
    </div>
  </Popover>
</template>

<style scoped>
.bookmarks-btn { padding: .35rem .65rem; position: relative; }
.bookmarks-count { font-size: .72rem; font-weight: 600; font-variant-numeric: tabular-nums; }
</style>

<style>
/* Popover hängt am body – daher nicht scoped */
.bookmarks-panel { width: min(24rem, 92vw); }
.bookmarks-panel .p-popover-content { padding: .6rem .3rem .5rem; max-height: min(70vh, 34rem); overflow-y: auto; }
.bookmarks-head { font-weight: 600; font-size: .9rem; padding: 0 .6rem .4rem; }
.bookmarks-empty { font-size: .82rem; color: var(--color-muted); padding: 0 .6rem; margin: 0; }
.bookmarks-group + .bookmarks-group { margin-top: .5rem; }
.bookmarks-group-title { font-size: .72rem; font-weight: 600; color: var(--color-muted); text-transform: uppercase; letter-spacing: .03em; padding: .2rem .6rem; }
.bookmarks-group ul { list-style: none; margin: 0; padding: 0; }
.bookmarks-item { display: flex; align-items: center; border-radius: var(--radius-sm); }
.bookmarks-item:hover { background: var(--color-surface-alt); }
.bookmarks-item.sex-M .bookmarks-label, .bookmarks-item.sex-F .bookmarks-label { border-left: 3px solid var(--sex-fg); padding-left: .4rem; }
.bookmarks-link { flex: 1; min-width: 0; display: flex; align-items: baseline; gap: .5rem; padding: .3rem .6rem; color: var(--color-text); text-decoration: none; font-size: .85rem; }
.bookmarks-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex-shrink: 0; max-width: 75%; }
.bookmarks-detail { flex: 1; min-width: 0; font-size: .75rem; color: var(--color-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.bookmarks-remove { border: 0; background: none; color: var(--color-faint); cursor: pointer; padding: .3rem .5rem; border-radius: var(--radius-sm); visibility: hidden; }
.bookmarks-item:hover .bookmarks-remove, .bookmarks-remove:focus-visible { visibility: visible; }
.bookmarks-remove:hover { color: var(--color-error); }
</style>
