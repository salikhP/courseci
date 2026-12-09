import { ref, computed } from 'vue'
import { defineStore } from 'pinia'
import { api, ApiError } from '@/lib/api'
import type { User } from '@/lib/types'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const ready = ref(false)
  const connectionError = ref('')
  let bootstrap: Promise<void> | undefined
  const isTeacher = computed(() => user.value?.role === 'teacher')
  async function initialize() {
    if (ready.value) return
    if (!bootstrap)
      bootstrap = api
        .get<User>('/user')
        .then((value) => {
          user.value = value
        })
        .catch((error) => {
          if (!(error instanceof ApiError && error.status === 401))
            connectionError.value =
              'The server is currently unavailable. Please try signing in again.'
        })
        .finally(() => {
          ready.value = true
          bootstrap = undefined
        })
    await bootstrap
  }
  async function login(email: string, password: string) {
    user.value = await api.post<User>('/auth/session', { email, password })
    connectionError.value = ''
    ready.value = true
  }
  async function register(name: string, email: string, password: string, confirmation: string) {
    await api.post('/auth/register', { name, email, password, password_confirmation: confirmation })
    await login(email, password)
  }
  async function logout() {
    await api.delete('/auth/session')
    user.value = null
  }
  return { user, ready, connectionError, isTeacher, initialize, login, register, logout }
})
