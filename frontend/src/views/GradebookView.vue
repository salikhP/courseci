<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '@/lib/api'
import { date, initials, points } from '@/lib/format'
import type { Course, Enrollment, GradebookRow, GradeItem, GradeTarget } from '@/lib/types'
import { emptyMeta } from '@/lib/types'
import { useAuthStore } from '@/stores/auth'
import { useWorkspaceStore } from '@/stores/workspace'
import { useUiStore } from '@/stores/ui'
import CourseHeader from '@/components/CourseHeader.vue'
import AppIcon from '@/components/AppIcon.vue'
import FormErrors from '@/components/FormErrors.vue'
import EmptyState from '@/components/EmptyState.vue'
import ModalDialog from '@/components/ModalDialog.vue'
import PaginationNav from '@/components/PaginationNav.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import GradeEditor from '@/components/GradeEditor.vue'
const route = useRoute()
const id = Number(route.params.courseId)
const auth = useAuthStore()
const workspace = useWorkspaceStore()
const ui = useUiStore()
const course = ref<Course>()
const rows = ref<GradebookRow[]>([])
const progress = ref<GradebookRow>()
const items = ref<GradeItem[]>([])
const students = ref<Enrollment[]>([])
const selectedStudent = ref(Number(route.query.student) || 0)
const meta = ref(emptyMeta())
const loading = ref(true)
const error = ref<unknown>(null)
const history = ref(false)
const target = ref<GradeTarget | null>(null)
const manualForm = ref<'create' | 'edit' | 'archive' | null>(null)
const manualItem = ref<GradeItem | null>(null)
const title = ref('')
const description = ref('')
const maximum = ref('30')
const busy = ref(false)
const formError = ref<unknown>(null)
const columns = computed(() => items.value.filter((item) => history.value || !item.archived_at))
const entries = computed(
  () => progress.value?.items.filter((item) => history.value || !item.grade_item.archived_at) || [],
)
function entry(row: GradebookRow, item: GradeItem) {
  return row.items.find((value) => value.grade_item.id === item.id)
}
async function page(number = 1) {
  loading.value = true
  error.value = null
  try {
    if (selectedStudent.value) {
      rows.value = [
        await api.get<GradebookRow>(`/courses/${id}/gradebook/${selectedStudent.value}`),
      ]
      meta.value = emptyMeta()
    } else {
      const value = await api.page<GradebookRow>(`/courses/${id}/gradebook`, number)
      rows.value = value.data
      meta.value = value.meta
    }
  } catch (cause) {
    error.value = cause
    rows.value = []
  } finally {
    loading.value = false
  }
}
async function load() {
  loading.value = true
  error.value = null
  try {
    course.value = await workspace.course(id)
    if (auth.isTeacher) {
      const [assessments, enrollments] = await Promise.all([
        api.all<GradeItem>(`/courses/${id}/grade-items?status=all`),
        api.all<Enrollment>(`/courses/${id}/enrollments`),
      ])
      items.value = assessments.reverse()
      students.value = enrollments
      await page(meta.value.current_page)
    } else progress.value = await api.get<GradebookRow>(`/courses/${id}/progress`)
  } catch (cause) {
    error.value = cause
  } finally {
    loading.value = false
  }
}
function openGrade(row: GradebookRow, item: GradeItem) {
  if (course.value?.archived_at || item.archived_at) return
  target.value = { student: row.student, item, grade: entry(row, item)?.grade || null }
}
function openManual(item?: GradeItem) {
  manualItem.value = item || null
  manualForm.value = item ? 'edit' : 'create'
  title.value = item?.title || ''
  description.value = item?.description || ''
  maximum.value = item?.max_score || '30'
  formError.value = null
}
function archiveManual() {
  manualForm.value = 'archive'
  formError.value = null
}
async function saveManual() {
  busy.value = true
  formError.value = null
  try {
    const url = `/courses/${id}/grade-items`
    const body = {
      title: title.value.trim(),
      description: description.value.trim() || null,
      max_score: maximum.value,
    }
    if (manualForm.value === 'archive' && manualItem.value) {
      await api.delete(`${url}/${manualItem.value.id}`)
      ui.notify('Assessment archived. Grades are preserved.')
    } else if (manualItem.value) {
      await api.patch(`${url}/${manualItem.value.id}`, body)
      ui.notify('Assessment updated.')
    } else {
      await api.post(url, body)
      ui.notify('Assessment added to your gradebook.')
    }
    manualForm.value = null
    delete workspace.summaries[id]
    await load()
  } catch (cause) {
    formError.value = cause
  } finally {
    busy.value = false
  }
}
function saved() {
  delete workspace.summaries[id]
  page(meta.value.current_page)
}
onMounted(load)
</script>
<template>
  <div>
    <div
      v-if="loading && !course"
      class="loading-stack"
      aria-busy="true"
      aria-label="Loading gradebook"
    >
      <div class="skeleton" />
      <div class="skeleton" />
    </div>
    <template v-else-if="course"
      ><CourseHeader :course="course" tab="gradebook" /><FormErrors :error="error" /><template
        v-if="auth.isTeacher"
        ><div class="section-heading">
          <div>
            <h2>A clearer picture of progress</h2>
            <p class="muted small" style="margin-top: 8px">
              Select a score to assign or adjust a final grade.
            </p>
          </div>
          <button v-if="!course.archived_at" class="button primary" @click="openManual()">
            <AppIcon name="plus" :size="16" />Add assessment
          </button>
        </div>
        <div class="toolbar">
          <label class="field" style="max-width: 260px; width: 100%"
            ><span class="visually-hidden">Filter by student</span
            ><select v-model="selectedStudent" style="margin: 0; font-size: 1rem" @change="page(1)">
              <option :value="0">All students</option>
              <option v-for="student in students" :key="student.id" :value="student.student.id">
                {{ student.student.name }}
              </option>
            </select></label
          ><label class="checkbox-label"
            ><input v-model="history" type="checkbox" />Include archived assessments</label
          >
        </div>
        <div v-if="loading" class="skeleton" aria-label="Loading grades" aria-busy="true" />
        <div v-else-if="rows.length" class="table-wrap">
          <table class="gradebook-table">
            <thead>
              <tr>
                <th>STUDENT</th>
                <th v-for="item in columns" :key="item.id">
                  <div class="inline">
                    <RouterLink
                      v-if="item.assignment_id"
                      class="column-title"
                      :to="`/courses/${id}/assignments/${item.assignment_id}`"
                      >{{ item.title }}</RouterLink
                    ><span v-else class="column-title">{{ item.title }}</span
                    ><button
                      v-if="!item.assignment_id && !item.archived_at && !course.archived_at"
                      class="icon-button"
                      :aria-label="`Edit ${item.title}`"
                      @click="openManual(item)"
                    >
                      <AppIcon name="edit" :size="12" />
                    </button>
                  </div>
                  <small
                    >{{ points(item.max_score) }} points ·
                    {{
                      item.archived_at ? 'Archived' : item.assignment_id ? 'Assignment' : 'Manual'
                    }}</small
                  >
                </th>
                <th>PROGRESS<small>Active assessments</small></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in rows" :key="row.student.id">
                <td>
                  <div class="student-cell">
                    <span class="avatar">{{ initials(row.student.name) }}</span>
                    <div>
                      <strong>{{ row.student.name }}</strong
                      ><small>{{ row.student.email }}</small>
                    </div>
                  </div>
                </td>
                <td v-for="item in columns" :key="item.id">
                  <button
                    class="grade-cell"
                    :class="{ graded: entry(row, item)?.grade }"
                    :aria-label="`${entry(row, item)?.grade ? 'Adjust' : 'Assign'} grade for ${row.student.name}, ${item.title}`"
                    :disabled="!!course.archived_at || !!item.archived_at"
                    @click="openGrade(row, item)"
                  >
                    <strong>{{
                      entry(row, item)?.grade ? points(entry(row, item)!.grade!.score) : '—'
                    }}</strong
                    ><small>{{
                      entry(row, item)?.grade
                        ? 'Final grade'
                        : entry(row, item)?.technical_status === 'passed'
                          ? 'Ready to review'
                          : entry(row, item)?.latest_submission_id
                            ? 'View attempt'
                            : 'Not graded'
                    }}</small>
                  </button>
                </td>
                <td>
                  <span class="gradebook-total">{{ points(row.progress.semester_percent) }}%</span>
                  <p class="muted small" style="margin-top: 7px">
                    {{ points(row.progress.earned_score) }} /
                    {{ points(row.progress.total_max_score) }} pts
                  </p>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <EmptyState
          v-else
          icon="users"
          :title="error ? 'We couldn’t load these grades' : 'An open book, ready for progress'"
          :description="
            error
              ? 'Try a different student or reload your gradebook.'
              : 'Add students to your course to start assigning grades.'
          "
          ><RouterLink
            v-if="!error && !course.archived_at"
            :to="`/courses/${id}/students`"
            class="button secondary"
            >Manage students<AppIcon name="arrow" :size="15" /></RouterLink
          ><button v-if="error" class="button secondary" @click="load">
            Try again
          </button></EmptyState
        ><PaginationNav v-if="!selectedStudent" :meta="meta" :busy="loading" @change="page" />
        <p class="form-note" style="margin-top: 15px">
          Final grades are teacher-assigned. Automated checks provide feedback and never change a
          score on their own.
        </p></template
      >
      <template v-else-if="progress"
        ><div class="progress-detail">
          <div class="progress-summary-card">
            <span>Semester progress</span
            ><strong>{{ points(progress.progress.semester_percent) }}%</strong>
            <div class="progress-track">
              <span :style="{ width: `${Math.min(100, progress.progress.semester_percent)}%` }" />
            </div>
            <p style="margin-top: 12px">Points earned across all active assessments.</p>
          </div>
          <div class="progress-summary-card neutral">
            <span>Graded average</span
            ><strong>{{
              progress.progress.average_percent === null
                ? '—'
                : `${points(progress.progress.average_percent)}%`
            }}</strong>
            <p>
              {{ progress.progress.graded_count }} of
              {{ progress.progress.total_count }} assessments graded.
            </p>
          </div>
          <div class="progress-summary-card neutral">
            <span>Points earned</span><strong>{{ points(progress.progress.earned_score) }}</strong>
            <p>Out of {{ points(progress.progress.total_max_score) }} available points.</p>
          </div>
        </div>
        <div class="section-heading">
          <h2>Your work, in perspective</h2>
          <label class="checkbox-label"
            ><input v-model="history" type="checkbox" />Include archived</label
          >
        </div>
        <div v-if="entries.length" class="progress-items">
          <div v-for="item in entries" :key="item.grade_item.id" class="progress-item">
            <div>
              <div class="inline" style="flex-wrap: wrap">
                <RouterLink
                  v-if="item.grade_item.assignment_id"
                  :to="`/courses/${id}/assignments/${item.grade_item.assignment_id}`"
                  ><h3>{{ item.grade_item.title }}</h3></RouterLink
                >
                <h3 v-else>{{ item.grade_item.title }}</h3>
                <StatusBadge :status="item.grade_item.archived_at ? 'archived' : item.state" />
              </div>
              <p>
                {{
                  item.grade
                    ? `Reviewed ${date(item.grade.graded_at)}${item.grade_item.archived_at ? ' · Excluded from progress' : ''}`
                    : item.grade_item.assignment_id
                      ? 'Your teacher will assign the final grade after reviewing your work.'
                      : 'A teacher-assessed item.'
                }}
              </p>
              <div v-if="item.grade?.feedback" class="feedback">{{ item.grade.feedback }}</div>
            </div>
            <div class="score">
              {{ item.grade ? points(item.grade.score) : '—'
              }}<small> / {{ points(item.grade_item.max_score) }}</small>
            </div>
          </div>
        </div>
        <EmptyState
          v-else
          icon="chart"
          title="Progress starts with the first step"
          description="Your assessments and feedback will appear here as your course gets underway." /></template></template
    ><template v-else
      ><FormErrors :error="error" /><EmptyState
        title="Your gradebook couldn’t be opened"
        description="Please try again, or check that you’re still enrolled in the course."
        ><button class="button secondary" @click="load">Try again</button></EmptyState
      ></template
    >
    <GradeEditor
      :target="target"
      :course-id="id"
      @close="target = null"
      @saved="saved"
    /><ModalDialog
      :open="!!manualForm"
      :title="
        manualForm === 'archive'
          ? 'Archive this assessment?'
          : manualItem
            ? 'Edit assessment'
            : 'Beyond the code'
      "
      :subtitle="
        manualForm === 'create'
          ? 'Add an exam, presentation, or other manually graded work.'
          : manualItem?.title
      "
      :busy="busy"
      @close="manualForm = null"
      ><form class="form" @submit.prevent="saveManual">
        <FormErrors :error="formError" />
        <p v-if="manualForm === 'archive'" class="muted">
          Existing grades stay in history. This assessment will no longer count toward semester
          progress.
        </p>
        <template v-else
          ><label class="field"
            >Assessment title<input
              v-model="title"
              maxlength="255"
              required
              autofocus
              :disabled="busy"
              placeholder="e.g. Midterm exam" /></label
          ><label class="field"
            >Maximum score<input
              v-model="maximum"
              type="number"
              min="0.01"
              max="999999.99"
              step="0.01"
              required
              :disabled="busy"
            /><small v-if="manualItem"
              >The maximum score cannot change once any grade exists.</small
            ></label
          ><label class="field"
            >Description<span class="optional">Optional</span
            ><textarea v-model="description" rows="3" maxlength="10000" :disabled="busy" /></label
        ></template>
        <div class="form-actions">
          <button
            v-if="manualItem && manualForm === 'edit'"
            class="text-button"
            type="button"
            style="margin-right: auto; color: var(--danger)"
            :disabled="busy"
            @click="archiveManual"
          >
            Archive</button
          ><button
            class="button secondary"
            type="button"
            :disabled="busy"
            @click="manualForm = null"
          >
            Cancel</button
          ><button
            class="button"
            :class="manualForm === 'archive' ? 'danger' : 'primary'"
            :disabled="busy"
          >
            <AppIcon v-if="busy" class="spin" name="spinner" :size="16" />{{
              busy ? 'Saving…' : manualForm === 'archive' ? 'Archive assessment' : 'Save assessment'
            }}
          </button>
        </div>
      </form></ModalDialog
    >
  </div>
</template>
