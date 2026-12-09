<script setup lang="ts">
import { computed } from 'vue'
import { ApiError, messageOf } from '@/lib/api'
import AppIcon from './AppIcon.vue'
const props = defineProps<{ error: unknown }>()
const messages = computed(() =>
  props.error instanceof ApiError && Object.keys(props.error.errors).length
    ? Object.values(props.error.errors).flat()
    : [messageOf(props.error)],
)
</script>
<template>
  <div v-if="error" class="error-banner" role="alert">
    <AppIcon name="alert" :size="18" />
    <div>
      <p v-for="message in messages" :key="message">{{ message }}</p>
    </div>
  </div>
</template>
