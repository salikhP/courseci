<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useWorkspaceStore } from '@/stores/workspace'
import { useUiStore } from '@/stores/ui'
import { api } from '@/lib/api'
import { date, points } from '@/lib/format'
import type { Course } from '@/lib/types'
import AppIcon from '@/components/AppIcon.vue'
import EmptyState from '@/components/EmptyState.vue'
import FormErrors from '@/components/FormErrors.vue'
import ModalDialog from '@/components/ModalDialog.vue'
import StatusBadge from '@/components/StatusBadge.vue'
const auth = useAuthStore()
const workspace = useWorkspaceStore()
const ui = useUiStore()
const route = useRoute()
const loading = ref(true)
const error = ref<unknown>(null)
const search = ref('')
const status = ref('active')
const creating = ref(false)
const busy = ref(false)
const formError = ref<unknown>(null)
const title = ref('')
const description = ref('')
const overview = computed(() => route.name === 'overview')
const visible = computed(() =>
  workspace.courses.filter(
    (course) =>
      (status.value === 'all' ||
        (status.value === 'archived' ? !!course.archived_at : !course.archived_at)) &&
      `${course.title} ${course.description || ''}`
        .toLowerCase()
        .includes(search.value.toLowerCase()),
  ),
)
const displayed = computed(() => (overview.value ? visible.value.slice(0, 6) : visible.value))
const totals = computed(() =>
  workspace.active.reduce(
    (sum, course) => {
      const value = workspace.summaries[course.id]
      return {
        assignments: sum.assignments + (value?.assignmentCount || 0),
        students: sum.students + (value?.students || 0),
        graded: sum.graded + (value?.progress?.progress.graded_count || 0),
        earned: sum.earned + Number(value?.progress?.progress.earned_score || 0),
      }
    },
    { assignments: 0, students: 0, graded: 0, earned: 0 },
  ),
)
const upcoming = computed(() =>
  workspace.active
    .flatMap((course) =>
      (workspace.summaries[course.id]?.assignments || [])
        .filter(
          (assignment) => assignment.due_at && new Date(assignment.due_at).getTime() >= Date.now(),
        )
        .map((assignment) => ({ ...assignment, courseTitle: course.title })),
    )
    .sort((a, b) => (a.due_at || '').localeCompare(b.due_at || ''))
    .slice(0, 4),
)
async function load() {
  loading.value = true
  error.value = null
  try {
    await workspace.loadCourses(true)
    const results = await Promise.allSettled(
      workspace.active.map((course) => workspace.summary(course.id, true)),
    )
    if (results.some((r) => r.status === 'rejected'))
      error.value = new Error(
        'Some course details couldn’t be loaded. Please refresh to try again.',
      )
  } catch (cause) {
    error.value = cause
  } finally {
    loading.value = false
  }
}
function newCourse() {
  title.value = ''
  description.value = ''
  formError.value = null
  creating.value = true
}
async function create() {
  busy.value = true
  formError.value = null
  try {
    await api.post<Course>('/courses', {
      title: title.value.trim(),
      description: description.value.trim() || null,
    })
    creating.value = false
    ui.notify('Your new course is ready.')
    await load()
  } catch (cause) {
    formError.value = cause
  } finally {
    busy.value = false
  }
}
onMounted(load)
</script>
<template>
  <div>
    <div class="page-heading">
      <div>
        <span class="eyebrow">{{
          overview
            ? 'YOUR WORKSPACE, IN FOCUS'
            : auth.isTeacher
              ? 'A SPACE FOR EVERY CLASS'
              : 'YOUR LEARNING SPACE'
        }}</span>
        <h1 class="display">
          {{ overview ? `Welcome back, ${auth.user?.name.split(' ')[0]}.` : 'My courses' }}
        </h1>
        <p class="page-description">
          {{
            overview
              ? auth.isTeacher
                ? 'A clear view of your courses, your students, and what’s next.'
                : 'Your work, your feedback, and the next step forward.'
              : auth.isTeacher
                ? 'Bring your teaching together. One course at a time.'
                : 'Everything you’re learning, thoughtfully organized.'
          }}
        </p>
      </div>
      <button v-if="auth.isTeacher" class="button primary" @click="newCourse">
        <AppIcon name="plus" :size="17" />New course
      </button>
    </div>
    <div v-if="overview" class="stats-grid">
      <div class="stat-card">
        <span class="stat-icon"><AppIcon name="book" /></span>
        <div>
          <strong>{{ workspace.loaded ? workspace.active.length : '—' }}</strong
          ><small>Active courses</small>
        </div>
      </div>
      <div class="stat-card">
        <span class="stat-icon"><AppIcon :name="auth.isTeacher ? 'list' : 'check'" /></span>
        <div>
          <strong>{{ loading ? '—' : auth.isTeacher ? totals.assignments : totals.graded }}</strong
          ><small>{{ auth.isTeacher ? 'Assignments' : 'Graded assessments' }}</small>
        </div>
      </div>
      <div class="stat-card">
        <span class="stat-icon"><AppIcon :name="auth.isTeacher ? 'users' : 'chart'" /></span>
        <div>
          <strong>{{
            loading ? '—' : auth.isTeacher ? totals.students : points(totals.earned)
          }}</strong
          ><small>{{ auth.isTeacher ? 'Student enrollments' : 'Points earned' }}</small>
        </div>
      </div>
    </div>
    <FormErrors :error="error" />
    <div v-if="error" class="inline" style="margin: 10px 0 20px">
      <button class="text-button" @click="load">
        Try again<AppIcon name="arrow" :size="14" />
      </button>
    </div>
    <div v-if="overview" class="section-heading">
      <h2>
        {{ auth.isTeacher ? 'Your classrooms' : 'Your courses'
        }}<span>{{ workspace.active.length }}</span>
      </h2>
      <RouterLink to="/courses" class="text-button"
        >View all courses<AppIcon name="arrow" :size="15"
      /></RouterLink>
    </div>
    <div v-else class="toolbar">
      <label class="search-input"
        ><span class="visually-hidden">Search courses</span
        ><AppIcon name="search" :size="17" /><input
          v-model="search"
          type="search"
          placeholder="Find a course…"
      /></label>
      <div class="segmented" aria-label="Filter courses">
        <button
          v-for="filter in ['active', 'archived', 'all']"
          :key="filter"
          :class="{ selected: status === filter }"
          :aria-pressed="status === filter"
          @click="status = filter"
        >
          {{ filter[0]?.toUpperCase() }}{{ filter.slice(1) }}
        </button>
      </div>
    </div>
    <div
      v-if="loading && !workspace.loaded"
      class="course-grid"
      aria-label="Loading courses"
      aria-busy="true"
    >
      <div v-for="n in 3" :key="n" class="skeleton" style="height: 240px" />
    </div>
    <div v-else-if="displayed.length" class="course-grid">
      <RouterLink
        v-for="course in displayed"
        :key="course.id"
        :to="`/courses/${course.id}`"
        class="course-card"
        ><div class="course-card-top">
          <span class="course-icon" :class="`palette-${course.id % 4}`"
            ><AppIcon name="book" :size="21" /></span
          ><StatusBadge v-if="course.archived_at" status="archived" /><span
            v-else
            class="course-code"
            >COURSE {{ String(course.id).padStart(2, '0') }}</span
          >
        </div>
        <h3>{{ course.title }}</h3>
        <p class="course-desc">
          {{
            course.description ||
            (auth.isTeacher
              ? 'A shared space for your assignments and student progress.'
              : `Learning with ${course.teacher.name}.`)
          }}
        </p>
        <div
          v-if="!auth.isTeacher && workspace.summaries[course.id]?.progress"
          class="course-student-progress"
        >
          <div class="progress-label">
            <span>Semester progress</span
            ><strong
              >{{
                points(workspace.summaries[course.id]?.progress?.progress.semester_percent || 0)
              }}%</strong
            >
          </div>
          <div class="progress-track">
            <span
              :style="{
                width: `${Math.min(100, workspace.summaries[course.id]?.progress?.progress.semester_percent || 0)}%`,
              }"
            />
          </div>
        </div>
        <div class="course-card-bottom">
          <div class="inline">
            <AppIcon :name="auth.isTeacher ? 'users' : 'user'" :size="13" /><span>{{
              auth.isTeacher
                ? `${workspace.summaries[course.id]?.students ?? '—'} students`
                : course.teacher.name
            }}</span>
          </div>
          <div v-if="auth.isTeacher" class="inline">
            <AppIcon name="list" :size="13" />{{
              workspace.summaries[course.id]?.assignmentCount ?? '—'
            }}
            assignments
          </div>
          <AppIcon v-else name="arrow" :size="15" /></div
      ></RouterLink>
    </div>
    <EmptyState
      v-else
      :title="
        search
          ? 'No courses found'
          : status === 'archived'
            ? 'No archived courses'
            : auth.isTeacher
              ? 'Your next chapter starts here'
              : 'You’re in the right place'
      "
      :description="
        search
          ? 'Try a different name or clear your search.'
          : auth.isTeacher
            ? 'Create a course, invite your students, and make space for progress.'
            : 'Once your teacher enrolls you, your courses will appear here.'
      "
      ><button
        v-if="auth.isTeacher && !search && status !== 'archived'"
        class="button primary"
        @click="newCourse"
      >
        <AppIcon name="plus" :size="16" />Create your first course
      </button></EmptyState
    >
    <div v-if="overview" class="overview-bottom">
      <section class="panel">
        <header class="panel-heading">
          <h2>Coming up</h2>
          <AppIcon name="clock" :size="16" style="color: #9ba88b" />
        </header>
        <RouterLink
          v-for="assignment in upcoming"
          :key="assignment.id"
          :to="`/courses/${assignment.course_id}/assignments/${assignment.id}`"
          class="simple-row"
          ><div class="inline">
            <span class="row-icon"><AppIcon name="code" :size="16" /></span>
            <div>
              <h3>{{ assignment.title }}</h3>
              <p>{{ assignment.courseTitle }}</p>
            </div>
          </div>
          <span class="small muted">{{ date(assignment.due_at) }}</span></RouterLink
        ><EmptyState
          v-if="!upcoming.length"
          compact
          icon="clock"
          title="A little breathing room"
          description="No upcoming deadlines. Your assignments are always a click away."
        />
      </section>
      <aside class="focus-card">
        <AppIcon name="code" :size="25" />
        <h3>Good work takes<br />a little focus.</h3>
        <p>
          {{
            auth.isTeacher
              ? 'Create the space. Guide the process. Celebrate the progress.'
              : 'Take the next small step. Every attempt is a chance to learn.'
          }}
        </p>
        <RouterLink to="/courses" class="text-button"
          >Explore your courses<AppIcon name="arrow" :size="14"
        /></RouterLink>
      </aside>
    </div>
    <ModalDialog
      :open="creating"
      title="A new classroom"
      subtitle="Give your course a name and a little context."
      :busy="busy"
      @close="creating = false"
      ><form class="form" @submit.prevent="create">
        <FormErrors :error="formError" /><label class="field"
          >Course name<input
            v-model="title"
            placeholder="e.g. Go Programming Fundamentals"
            required
            maxlength="255"
            autofocus
            :disabled="busy" /></label
        ><label class="field"
          >Description<span class="optional">Optional</span
          ><textarea
            v-model="description"
            rows="4"
            maxlength="10000"
            placeholder="What will your students discover here?"
            :disabled="busy"
          />
        </label>
        <div class="form-actions">
          <button class="button secondary" type="button" :disabled="busy" @click="creating = false">
            Cancel</button
          ><button class="button primary" :disabled="busy">
            <AppIcon v-if="busy" class="spin" name="spinner" :size="16" />{{
              busy ? 'Creating…' : 'Create course'
            }}
          </button>
        </div>
      </form></ModalDialog
    >
  </div>
</template>
