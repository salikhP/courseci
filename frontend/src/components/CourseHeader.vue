<script setup lang="ts">
import type { Course } from '@/lib/types'
import { useAuthStore } from '@/stores/auth'
import AppIcon from './AppIcon.vue'
import StatusBadge from './StatusBadge.vue'
defineProps<{ course: Course; tab: 'assignments' | 'gradebook' | 'students' }>()
const auth = useAuthStore()
</script>
<template>
  <RouterLink to="/courses" class="back-link"
    ><AppIcon name="back" :size="16" /> All courses</RouterLink
  >
  <div class="page-heading course-heading">
    <div>
      <div class="eyebrow">
        COURSE {{ String(course.id).padStart(2, '0') }}
        <StatusBadge v-if="course.archived_at" status="archived" />
      </div>
      <h1 class="display">{{ course.title }}</h1>
      <p class="page-description">
        {{ course.description || `A shared space for assignments, feedback, and progress.` }}
      </p>
    </div>
    <slot />
  </div>
  <div v-if="course.archived_at" class="info-banner">
    <AppIcon name="archive" :size="18" /> This course is archived. You can still explore its
    history.
  </div>
  <nav class="tabs" aria-label="Course sections">
    <RouterLink :to="`/courses/${course.id}`" :class="{ selected: tab === 'assignments' }"
      >Assignments</RouterLink
    ><RouterLink
      :to="`/courses/${course.id}/gradebook`"
      :class="{ selected: tab === 'gradebook' }"
      >{{ auth.isTeacher ? 'Gradebook' : 'My progress' }}</RouterLink
    ><RouterLink
      v-if="auth.isTeacher"
      :to="`/courses/${course.id}/students`"
      :class="{ selected: tab === 'students' }"
      >Students</RouterLink
    >
  </nav>
</template>
