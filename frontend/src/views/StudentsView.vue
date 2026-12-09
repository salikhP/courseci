<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '@/lib/api'
import { date, initials } from '@/lib/format'
import type { Course, Enrollment, Pagination } from '@/lib/types'
import { useWorkspaceStore } from '@/stores/workspace'
import { useUiStore } from '@/stores/ui'
import CourseHeader from '@/components/CourseHeader.vue'
import AppIcon from '@/components/AppIcon.vue'
import ModalDialog from '@/components/ModalDialog.vue'
import FormErrors from '@/components/FormErrors.vue'
import EmptyState from '@/components/EmptyState.vue'
import PaginationNav from '@/components/PaginationNav.vue'
const id = Number(useRoute().params.courseId)
const workspace = useWorkspaceStore()
const ui = useUiStore()
const course = ref<Course>()
const students = ref<Enrollment[]>([])
const loading = ref(true)
const error = ref<unknown>(null)
const search = ref('')
const page = ref(1)
const enrolling = ref(false)
const removing = ref<Enrollment | null>(null)
const email = ref('')
const busy = ref(false)
const formError = ref<unknown>(null)
const filtered = computed(() =>
  students.value.filter((row) =>
    `${row.student.name} ${row.student.email}`.toLowerCase().includes(search.value.toLowerCase()),
  ),
)
const visible = computed(() => filtered.value.slice((page.value - 1) * 15, page.value * 15))
const meta = computed<Pagination>(() => ({
  current_page: page.value,
  last_page: Math.max(1, Math.ceil(filtered.value.length / 15)),
  per_page: 15,
  total: filtered.value.length,
  from: filtered.value.length ? (page.value - 1) * 15 + 1 : null,
  to: Math.min(page.value * 15, filtered.value.length),
}))
watch(search, () => {
  page.value = 1
})
async function load() {
  loading.value = true
  error.value = null
  try {
    const [value, rows] = await Promise.all([
      workspace.course(id),
      api.all<Enrollment>(`/courses/${id}/enrollments`),
    ])
    course.value = value
    students.value = rows
    page.value = Math.min(page.value, Math.max(1, Math.ceil(rows.length / 15)))
  } catch (cause) {
    error.value = cause
  } finally {
    loading.value = false
  }
}
function openEnroll() {
  email.value = ''
  formError.value = null
  enrolling.value = true
}
function openRemove(enrollment: Enrollment) {
  formError.value = null
  removing.value = enrollment
}
function closeForm() {
  enrolling.value = false
  removing.value = null
}
async function save() {
  busy.value = true
  formError.value = null
  try {
    if (removing.value) {
      await api.delete(`/courses/${id}/enrollments/${removing.value.id}`)
      ui.notify('Enrollment removed. Their work is preserved.')
      removing.value = null
    } else {
      await api.post(`/courses/${id}/enrollments`, { email: email.value.trim() })
      ui.notify('Student added to your course.')
      enrolling.value = false
    }
    delete workspace.summaries[id]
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
    <div
      v-if="loading && !course"
      class="loading-stack"
      aria-label="Loading students"
      aria-busy="true"
    >
      <div class="skeleton" />
      <div class="skeleton" />
    </div>
    <template v-else-if="course"
      ><CourseHeader :course="course" tab="students" />
      <div class="section-heading">
        <h2>
          The people in your classroom<span>{{ students.length }}</span>
        </h2>
        <button v-if="!course.archived_at" class="button primary" @click="openEnroll">
          <AppIcon name="plus" :size="16" />Add student
        </button>
      </div>
      <div class="toolbar">
        <label class="search-input"
          ><span class="visually-hidden">Search students by name or email</span
          ><AppIcon name="search" :size="17" /><input
            v-model="search"
            type="search"
            placeholder="Find a student…" /></label
        ><span class="small muted"
          >{{ filtered.length }} {{ filtered.length === 1 ? 'student' : 'students' }}</span
        >
      </div>
      <FormErrors :error="error" />
      <div v-if="visible.length" class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>STUDENT</th>
              <th>ENROLLED</th>
              <th><span class="visually-hidden">Actions</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="enrollment in visible" :key="enrollment.id">
              <td>
                <div class="student-cell">
                  <span class="avatar">{{ initials(enrollment.student.name) }}</span>
                  <div>
                    <strong>{{ enrollment.student.name }}</strong
                    ><small>{{ enrollment.student.email }}</small>
                  </div>
                </div>
              </td>
              <td class="muted small">{{ date(enrollment.enrolled_at) }}</td>
              <td>
                <div class="inline" style="justify-content: flex-end">
                  <RouterLink
                    :to="`/courses/${id}/gradebook?student=${enrollment.student.id}`"
                    class="text-button"
                    >Grades<AppIcon name="arrow" :size="13" /></RouterLink
                  ><button
                    v-if="!course.archived_at"
                    class="icon-button danger"
                    :aria-label="`Remove ${enrollment.student.name} from course`"
                    title="Remove enrollment"
                    @click="openRemove(enrollment)"
                  >
                    <AppIcon name="close" :size="15" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <EmptyState
        v-else
        icon="users"
        :title="search ? 'No matching students' : 'Every classroom starts with a person'"
        :description="
          search
            ? 'Try searching for a different name or email.'
            : 'Add an existing student account by email. Their learning journey starts here.'
        "
        ><button v-if="!search && !course.archived_at" class="button secondary" @click="openEnroll">
          Add your first student<AppIcon name="arrow" :size="15" /></button></EmptyState
      ><PaginationNav :meta="meta" @change="page = $event" /></template
    ><template v-else
      ><FormErrors :error="error" /><EmptyState
        title="We couldn’t load your classroom"
        description="Please try again, or return to your courses."
        ><button class="button secondary" @click="load">Try again</button></EmptyState
      ></template
    ><ModalDialog
      :open="enrolling || !!removing"
      :title="removing ? 'Remove this enrollment?' : 'Make room for one more'"
      :subtitle="
        removing ? removing.student.name : 'Add a student using their CourseCI account email.'
      "
      :busy="busy"
      @close="closeForm"
      ><form class="form" @submit.prevent="save">
        <FormErrors :error="formError" />
        <p v-if="removing" class="muted">
          They’ll lose access to this course, but their submissions, grades, and feedback will be
          preserved. You can enroll them again later.
        </p>
        <template v-else
          ><label class="field"
            >Student email<input
              v-model="email"
              type="email"
              autocomplete="email"
              placeholder="student@university.edu"
              required
              autofocus
              :disabled="busy"
          /></label>
          <p class="form-note">
            The student needs an existing account. They can create one from the sign-in page.
          </p></template
        >
        <div class="form-actions">
          <button class="button secondary" type="button" :disabled="busy" @click="closeForm">
            Cancel</button
          ><button class="button" :class="removing ? 'danger' : 'primary'" :disabled="busy">
            <AppIcon v-if="busy" name="spinner" class="spin" :size="16" />{{
              busy ? 'Saving…' : removing ? 'Remove enrollment' : 'Add student'
            }}
          </button>
        </div>
      </form></ModalDialog
    >
  </div>
</template>
