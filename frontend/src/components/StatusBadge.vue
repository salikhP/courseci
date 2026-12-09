<script setup lang="ts">
import { labels } from '@/lib/format'
defineProps<{ status: string }>()
</script>
<template>
  <span class="badge" :class="`badge-${status}`"
    ><span class="status-dot" />{{ labels[status] || status }}</span
  >
</template>
