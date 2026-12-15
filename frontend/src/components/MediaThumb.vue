<script setup>
import { ref, watch } from 'vue'
import { mediaThumbUrl, mediaIcon } from '../api/media.js'
import { t } from '../i18n/index.js'

/**
 * Vorschaubild eines Mediums; ohne Vorschau (PDF, Video …) ein Symbol.
 * Bringt das Medium einen Ausschnitt mit (crop – Medien einer Person), zeigt es nur diesen.
 */
const props = defineProps({
  media: { type: Object, required: true },   // { id, mime_type, title, crop?, missing?, url?, file_id? (weitere Datei) }
  size:  { type: String, default: 'md' },    // xs | sm | md | lg
})
const failed = ref(false)
watch(() => props.media.id, () => { failed.value = false })
const canThumb = m => !m.missing && !m.url && /^image\/(jpeg|png|gif|webp|bmp)$/.test(m.mime_type ?? '')
</script>

<template>
  <span :class="['media-thumb', 'media-thumb-' + size, { 'media-thumb-missing': media.missing }]"
    :title="media.missing ? t('media.missingFile') : media.url ? media.url : undefined">
    <img v-if="canThumb(media) && !failed" :src="mediaThumbUrl(media.id, media.crop, media.file_id)" :alt="media.title || ''" loading="lazy"
      @error="failed = true" />
    <i v-else :class="['pi', media.url ? 'pi-link' : mediaIcon(media)]" aria-hidden="true" />
    <i v-if="media.missing" class="pi pi-exclamation-triangle media-thumb-badge" aria-hidden="true" />
  </span>
</template>
