import { ref } from 'vue'
import { defineStore } from 'pinia'
export const useUiStore = defineStore('ui', () => {
  const notice = ref('')
  const tone = ref<'success' | 'error'>('success')
  let timer: ReturnType<typeof setTimeout>
  function notify(message: string, kind: 'success' | 'error' = 'success') {
    notice.value = message
    tone.value = kind
    clearTimeout(timer)
    timer = setTimeout(() => {
      notice.value = ''
    }, 5000)
  }
  return { notice, tone, notify }
})
