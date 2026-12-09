<script setup lang="ts">
import { ref, watch, onBeforeUnmount, nextTick } from 'vue'
import AppIcon from './AppIcon.vue'
const props = withDefaults(
  defineProps<{
    open: boolean
    title: string
    subtitle?: string
    wide?: boolean
    busy?: boolean
  }>(),
  { wide: false, busy: false },
)
const emit = defineEmits<{ close: [] }>()
const dialog = ref<HTMLDialogElement>()
const titleId = `dialog-${Math.random().toString(36).slice(2)}`
watch(
  () => props.open,
  async (open) => {
    await nextTick()
    if (open && !dialog.value?.open) {
      dialog.value?.showModal()
      document.body.style.overflow = 'hidden'
    } else if (!open) {
      dialog.value?.close()
      document.body.style.overflow = ''
    }
  },
  { immediate: true },
)
function close() {
  if (!props.busy) emit('close')
}
onBeforeUnmount(() => {
  document.body.style.overflow = ''
})
</script>
<template>
  <dialog
    ref="dialog"
    class="dialog"
    :class="{ 'dialog-wide': wide }"
    :aria-labelledby="titleId"
    @cancel.prevent="close"
    @click="$event.target === dialog && close()"
  >
    <div class="dialog-content">
      <header class="dialog-head">
        <div>
          <h2 :id="titleId">{{ title }}</h2>
          <p v-if="subtitle" class="muted">{{ subtitle }}</p>
        </div>
        <button
          class="icon-button"
          type="button"
          aria-label="Close dialog"
          :disabled="busy"
          @click="close"
        >
          <AppIcon name="close" />
        </button>
      </header>
      <slot />
    </div>
  </dialog>
</template>
