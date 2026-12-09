<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useWorkspaceStore } from '@/stores/workspace'
import { useUiStore } from '@/stores/ui'
import { api } from '@/lib/api'
import type { Assignment, Course, GradebookRow } from '@/lib/types'
import { date, isoInput, points } from '@/lib/format'
import CourseHeader from '@/components/CourseHeader.vue'
import AppIcon from '@/components/AppIcon.vue'
import EmptyState from '@/components/EmptyState.vue'
import FormErrors from '@/components/FormErrors.vue'
import ModalDialog from '@/components/ModalDialog.vue'
import StatusBadge from '@/components/StatusBadge.vue'
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const workspace = useWorkspaceStore()
const ui = useUiStore()
const id = Number(route.params.courseId)
const course = ref<Course>()
const assignments = ref<Assignment[]>([])
const progress = ref<GradebookRow>()
const loading = ref(true)
const error = ref<unknown>(null)
const search = ref('')
const filter = ref('active')
const form = ref<'assignment' | 'course' | 'archive' | null>(null)
const busy = ref(false)
const formError = ref<unknown>(null)
const title = ref('')
const description = ref('')
const maxScore = ref('100')
const opensAt = ref('')
const dueAt = ref('')
const visible = computed(() =>
  assignments.value.filter(
    (a) =>
      (filter.value === 'all' ||
        (filter.value === 'archived' ? !!a.archived_at : !a.archived_at)) &&
      `${a.title} ${a.description || ''}`.toLowerCase().includes(search.value.toLowerCase()),
  ),
)
function state(assignment: Assignment) {
  if (assignment.archived_at) return 'archived'
  const entry = progress.value?.items.find(
    (item) => item.grade_item.id === assignment.grade_item_id,
  )
  return (
    entry?.state ||
    (assignment.is_open && !course.value?.archived_at
      ? 'open'
      : assignment.opens_at && new Date(assignment.opens_at).getTime() > Date.now()
        ? 'upcoming'
        : 'closed')
  )
}
function grade(assignment: Assignment) {
  return progress.value?.items.find((entry) => entry.grade_item.id === assignment.grade_item_id)
    ?.grade
}
async function load() {
  loading.value = true
  error.value = null
  try {
    const [value, items, row] = await Promise.all([
      workspace.course(id),
      api.all<Assignment>(`/courses/${id}/assignments?status=all`),
      !auth.isTeacher
        ? api.get<GradebookRow>(`/courses/${id}/progress`)
        : Promise.resolve(undefined),
    ])
    course.value = value
    assignments.value = items
    progress.value = row
  } catch (cause) {
    error.value = cause
  } finally {
    loading.value = false
  }
}
function open(kind: 'assignment' | 'course' | 'archive') {
  formError.value = null
  form.value = kind
  title.value = kind === 'course' ? course.value?.title || '' : ''
  description.value = kind === 'course' ? course.value?.description || '' : ''
  maxScore.value = '100'
  opensAt.value = ''
  dueAt.value = ''
}
async function save() {
  busy.value = true
  formError.value = null
  try {
    if (form.value === 'assignment') {
      const assignment = await api.post<Assignment>(`/courses/${id}/assignments`, {
        title: title.value.trim(),
        description: description.value.trim() || null,
        max_score: maxScore.value,
        opens_at: isoInput(opensAt.value),
        due_at: isoInput(dueAt.value),
      })
      form.value = null
      delete workspace.summaries[id]
      ui.notify('Assignment created.')
      await router.push(`/courses/${id}/assignments/${assignment.id}`)
    } else if (form.value === 'course') {
      await api.patch<Course>(`/courses/${id}`, {
        title: title.value.trim(),
        description: description.value.trim() || null,
      })
      form.value = null
      await workspace.loadCourses(true)
      await load()
      ui.notify('Course updated.')
    } else if (form.value === 'archive') {
      await api.delete(`/courses/${id}`)
      form.value = null
      await workspace.loadCourses(true)
      await load()
      ui.notify('Course archived. Its history is preserved.')
    }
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
    <div
      v-if="loading && !course"
      class="loading-stack"
      aria-busy="true"
      aria-label="Loading course"
    >
      <div class="skeleton" />
      <div v-for="n in 3" :key="n" class="skeleton skeleton-line" />
    </div>
    <template v-else-if="course"
      ><CourseHeader :course="course" tab="assignments"
        ><div v-if="auth.isTeacher && !course.archived_at" class="inline">
          <button
            class="icon-button"
            aria-label="Edit course"
            title="Edit course"
            @click="open('course')"
          >
            <AppIcon name="edit" :size="18" /></button
          ><button
            class="icon-button"
            aria-label="Archive course"
            title="Archive course"
            @click="open('archive')"
          >
            <AppIcon name="archive" :size="18" />
          </button></div></CourseHeader
      ><FormErrors :error="error" />
      <div class="section-heading">
        <div>
          <h2>
            Assignments<span>{{ assignments.filter((a) => !a.archived_at).length }}</span>
          </h2>
        </div>
        <button
          v-if="auth.isTeacher && !course.archived_at"
          class="button primary"
          @click="open('assignment')"
        >
          <AppIcon name="plus" :size="16" />New assignment
        </button>
      </div>
      <div class="toolbar">
        <label class="search-input"
          ><span class="visually-hidden">Search assignments</span
          ><AppIcon name="search" :size="17" /><input
            v-model="search"
            type="search"
            placeholder="Find an assignment…"
        /></label>
        <div class="segmented" aria-label="Filter assignments">
          <button
            v-for="value in ['active', 'archived', 'all']"
            :key="value"
            :class="{ selected: filter === value }"
            :aria-pressed="filter === value"
            @click="filter = value"
          >
            {{ value[0]?.toUpperCase() }}{{ value.slice(1) }}
          </button>
        </div>
      </div>
      <div v-if="visible.length" class="assignment-list">
        <RouterLink
          v-for="assignment in visible"
          :key="assignment.id"
          :to="`/courses/${id}/assignments/${assignment.id}`"
          class="assignment-card"
          ><div class="assignment-card-main">
            <span class="row-icon"><AppIcon name="code" :size="20" /></span>
            <div>
              <h3>{{ assignment.title }}</h3>
              <div class="assignment-meta">
                <span><AppIcon name="clock" :size="12" />{{ date(assignment.due_at) }}</span
                ><span>{{ points(assignment.max_score) }} points</span
                ><span
                  v-if="assignment.opens_at && new Date(assignment.opens_at).getTime() > Date.now()"
                  >Opens {{ date(assignment.opens_at) }}</span
                >
              </div>
            </div>
          </div>
          <div class="assignment-card-end">
            <span v-if="grade(assignment)" class="assignment-score"
              >{{ points(grade(assignment)!.score) }} / {{ points(assignment.max_score) }}</span
            ><StatusBadge :status="state(assignment)" /><AppIcon name="chevron" :size="17" /></div
        ></RouterLink>
      </div>
      <EmptyState
        v-else
        :title="
          search
            ? 'Nothing matches just yet'
            : filter === 'archived'
              ? 'No archived assignments'
              : 'Room for something new'
        "
        :description="
          search
            ? 'Try a different search.'
            : auth.isTeacher
              ? 'Create an assignment to give your students their next challenge.'
              : 'Your teacher will post assignments here. Check back soon.'
        "
        icon="code"
        ><button
          v-if="auth.isTeacher && !course.archived_at && !search && filter !== 'archived'"
          class="button secondary"
          @click="open('assignment')"
        >
          Create an assignment<AppIcon name="arrow" :size="15" /></button></EmptyState></template
    ><template v-else
      ><FormErrors :error="error" /><EmptyState
        title="We couldn’t open this course"
        description="It may be unavailable, or you may no longer have access."
        ><button class="button secondary" @click="load">Try again</button
        ><RouterLink to="/courses" class="text-button">Back to courses</RouterLink></EmptyState
      ></template
    >
    <ModalDialog
      :open="!!form"
      :title="
        form === 'assignment'
          ? 'A new challenge'
          : form === 'course'
            ? 'Edit course'
            : 'Archive this course?'
      "
      :subtitle="
        form === 'assignment'
          ? 'Set the brief. Give your students room to figure it out.'
          : undefined
      "
      :busy="busy"
      @close="form = null"
      ><form class="form" @submit.prevent="save">
        <FormErrors :error="formError" /><template v-if="form !== 'archive'"
          ><label class="field"
            >{{ form === 'assignment' ? 'Assignment title' : 'Course name'
            }}<input
              v-model="title"
              required
              maxlength="255"
              autofocus
              :disabled="busy"
              placeholder="A name that sets the direction" /></label
          ><label class="field"
            >{{ form === 'assignment' ? 'The brief' : 'Description'
            }}<span class="optional">Optional</span
            ><textarea
              v-model="description"
              rows="4"
              maxlength="10000"
              :disabled="busy"
              placeholder="Add a little context…"
            /></label
          ><template v-if="form === 'assignment'"
            ><label class="field"
              >Maximum score<input
                v-model="maxScore"
                type="number"
                min="0.01"
                max="999999.99"
                step="0.01"
                required
                :disabled="busy"
            /></label>
            <div class="form-row">
              <label class="field"
                >Opens at<span class="optional">Optional</span
                ><input v-model="opensAt" type="datetime-local" :disabled="busy" /></label
              ><label class="field"
                >Due at<span class="optional">Optional</span
                ><input v-model="dueAt" type="datetime-local" :disabled="busy"
              /></label>
            </div>
            <p class="form-note">
              Times use your local timezone. Leave dates empty for an unrestricted window. Go build,
              vet, and test checks are included.
            </p></template
          ></template
        >
        <p v-else class="muted">
          Students will no longer be able to submit work. Assignments, grades, and feedback stay
          available in the course history.
        </p>
        <div class="form-actions">
          <button class="button secondary" type="button" :disabled="busy" @click="form = null">
            Cancel</button
          ><button
            class="button"
            :class="form === 'archive' ? 'danger' : 'primary'"
            :disabled="busy"
          >
            <AppIcon v-if="busy" class="spin" name="spinner" :size="16" />{{
              busy
                ? 'Saving…'
                : form === 'assignment'
                  ? 'Create assignment'
                  : form === 'course'
                    ? 'Save changes'
                    : 'Archive course'
            }}
          </button>
        </div>
      </form></ModalDialog
    >
  </div>
</template>
