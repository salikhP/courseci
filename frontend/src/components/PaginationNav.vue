<script setup lang="ts">
import type { Pagination } from '@/lib/types'
import AppIcon from './AppIcon.vue'
defineProps<{ meta: Pagination; busy?: boolean }>()
defineEmits<{ change: [number] }>()
</script>
<template>
  <div v-if="meta.total > 0" class="pagination">
    <span>{{ meta.from }}–{{ meta.to }} of {{ meta.total }}</span>
    <div class="inline">
      <button
        class="icon-button"
        type="button"
        aria-label="Previous page"
        :disabled="busy || meta.current_page === 1"
        @click="$emit('change', meta.current_page - 1)"
      >
        <AppIcon name="back" :size="16" /></button
      ><span>Page {{ meta.current_page }} of {{ meta.last_page }}</span
      ><button
        class="icon-button"
        type="button"
        aria-label="Next page"
        :disabled="busy || meta.current_page === meta.last_page"
        @click="$emit('change', meta.current_page + 1)"
      >
        <AppIcon name="arrow" :size="16" />
      </button>
    </div>
  </div>
</template>
