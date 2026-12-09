<script setup lang="ts">
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useWorkspaceStore } from '@/stores/workspace'
import { useUiStore } from '@/stores/ui'
import { initials } from '@/lib/format'
import { messageOf } from '@/lib/api'
import AppIcon from '@/components/AppIcon.vue'
const auth = useAuthStore()
const workspace = useWorkspaceStore()
const ui = useUiStore()
const route = useRoute()
const router = useRouter()
const menu = ref(false)
const signingOut = ref(false)
const publicPage = computed(() => route.meta.public)
const today = new Intl.DateTimeFormat(undefined, {
  weekday: 'short',
  month: 'short',
  day: 'numeric',
}).format(new Date())
watch(
  () => auth.user?.id,
  (id) => {
    workspace.reset()
    if (id) workspace.loadCourses().catch(() => {})
  },
)
watch(
  () => route.path,
  () => {
    menu.value = false
  },
)
async function logout() {
  signingOut.value = true
  try {
    await auth.logout()
    workspace.reset()
    await router.push('/login')
  } catch (error) {
    ui.notify(messageOf(error), 'error')
  } finally {
    signingOut.value = false
  }
}
function expired() {
  if (!auth.ready || !auth.user) return
  auth.user = null
  workspace.reset()
  if (!route.meta.public) {
    ui.notify('Your session has ended. Please sign in again.', 'error')
    router.replace({ name: 'login', query: { redirect: route.fullPath } })
  }
}
function escape(event: KeyboardEvent) {
  if (event.key === 'Escape') menu.value = false
}
onMounted(() => {
  window.addEventListener('api:unauthorized', expired)
  window.addEventListener('keydown', escape)
})
onBeforeUnmount(() => {
  window.removeEventListener('api:unauthorized', expired)
  window.removeEventListener('keydown', escape)
})
</script>
<template>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <div v-if="!auth.ready" class="boot-screen">
    <span class="brand-mark"><AppIcon name="code" /></span><span>Opening your workspace…</span>
  </div>
  <RouterView v-else-if="publicPage" />
  <div v-else-if="auth.user" class="app-shell">
    <button
      v-if="menu"
      class="sidebar-backdrop"
      aria-label="Close navigation"
      @click="menu = false"
    />
    <aside class="sidebar" :class="{ 'sidebar-open': menu }">
      <RouterLink to="/" class="brand"
        ><span class="brand-mark"><AppIcon name="code" :size="23" /></span
        ><span
          >Course<span class="brand-light">CI</span><small>A SPACE TO GROW</small></span
        ></RouterLink
      >
      <div class="workspace-label">
        <span class="workspace-dot" />{{
          auth.isTeacher ? 'Teaching workspace' : 'Student workspace'
        }}
      </div>
      <nav aria-label="Main navigation" class="main-nav">
        <RouterLink to="/" :class="{ active: route.name === 'overview' }"
          ><AppIcon name="grid" />Overview</RouterLink
        ><RouterLink to="/courses" :class="{ active: route.name === 'courses' }"
          ><AppIcon name="book" />My courses<span class="nav-count">{{
            workspace.active.length
          }}</span></RouterLink
        >
      </nav>
      <div class="sidebar-section">
        <span class="eyebrow">{{ auth.isTeacher ? 'YOUR CLASSROOMS' : 'YOUR COURSES' }}</span
        ><RouterLink
          v-for="course in workspace.active.slice(0, 6)"
          :key="course.id"
          :to="`/courses/${course.id}`"
          class="course-nav"
          :class="{ active: Number(route.params.courseId) === course.id }"
          ><span class="course-dot" :class="`palette-${course.id % 4}`" /><span>{{
            course.title
          }}</span></RouterLink
        ><span v-if="workspace.loaded && !workspace.active.length" class="sidebar-empty"
          >Your courses will appear here.</span
        >
      </div>
      <div class="sidebar-bottom">
        <div class="sidebar-note">
          <AppIcon name="code" :size="18" />
          <p>A little focus.<br /><strong>A little further.</strong></p>
          <span class="note-leaf" />
        </div>
        <div class="profile">
          <RouterLink to="/account" class="profile-link"
            ><span class="avatar">{{ initials(auth.user.name) }}</span
            ><span
              ><strong>{{ auth.user.name }}</strong
              ><small>{{ auth.isTeacher ? 'Teacher' : 'Student' }}</small></span
            ></RouterLink
          ><button
            class="icon-button"
            aria-label="Sign out"
            title="Sign out"
            :disabled="signingOut"
            @click="logout"
          >
            <AppIcon name="logout" :size="18" />
          </button>
        </div>
      </div>
    </aside>
    <div class="main-shell">
      <header class="topbar">
        <div class="inline">
          <button
            class="icon-button mobile-menu"
            :aria-expanded="menu"
            aria-label="Open navigation"
            @click="menu = !menu"
          >
            <AppIcon name="menu" /></button
          ><span class="topbar-workspace">Workspace</span><AppIcon name="chevron" :size="13" /><span
            class="topbar-current"
            >{{ route.meta.title }}</span
          >
        </div>
        <div class="inline topbar-right">
          <span>{{ today }}</span
          ><span class="role-label">{{ auth.isTeacher ? 'Teacher' : 'Student' }}</span>
        </div>
      </header>
      <main id="main-content" class="main-content">
        <RouterView v-slot="{ Component }"
          ><Transition name="page" mode="out-in"
            ><component :is="Component" :key="route.path" /></Transition
        ></RouterView>
        <footer class="page-footer">
          <span>CourseCI</span><span>Built for the next step.</span>
        </footer>
      </main>
    </div>
  </div>
  <Transition name="toast"
    ><div v-if="ui.notice" class="toast-notice" :class="ui.tone" role="status" aria-live="polite">
      <span class="toast-symbol"
        ><AppIcon :name="ui.tone === 'success' ? 'check' : 'alert'" :size="17" /></span
      ><span>{{ ui.notice }}</span
      ><button class="icon-button" aria-label="Dismiss notification" @click="ui.notice = ''">
        <AppIcon name="close" :size="16" />
      </button></div
  ></Transition>
</template>
