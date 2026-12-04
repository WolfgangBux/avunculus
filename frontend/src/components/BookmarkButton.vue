<script setup>
// Stern neben dem Titel eines Datensatzes: Lesezeichen setzen bzw. entfernen (nur für Angemeldete)
import { computed } from 'vue'
import Button from 'openvue/button'
import { user } from '../auth.js'
import { isBookmarked, toggleBookmark } from '../composables/bookmarks.js'
import { useNotify } from '../composables/feedback.js'
import { t } from '../i18n/index.js'

const props = defineProps({
  type: { type: String, required: true },          // person, family, source, repository, place, media
  id:   { type: [Number, String], default: null },
})
const notify = useNotify()
const on = computed(() => props.id != null && isBookmarked(props.type, props.id))
const label = computed(() => t(on.value ? 'bookmarks.remove' : 'bookmarks.add'))

async function toggle() {
  try { await toggleBookmark(props.type, props.id) }
  catch { notify.error(t('action.saveError')) }
}
</script>

<template>
  <Button v-if="user && id != null" type="button" :icon="on ? 'pi pi-star-fill' : 'pi pi-star'" text rounded size="small"
    :class="['bookmark-btn', { 'bookmark-on': on }]" :aria-label="label" :aria-pressed="on" v-tooltip.bottom="label" @click="toggle" />
</template>

<style scoped>
.bookmark-btn { align-self: center; color: var(--color-faint); }
.bookmark-btn:hover { color: var(--color-primary); }
.bookmark-on { color: #e0a800; }
</style>
