<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError, messageOf } from '@/lib/api'
import type { Assignment, Course, GradebookRow, GradeTarget, Submission } from '@/lib/types'
import { emptyMeta } from '@/lib/types'
import { date, initials, isoInput, localInput, pending, points, submissionKey } from '@/lib/format'
import { useAuthStore } from '@/stores/auth'
import { useWorkspaceStore } from '@/stores/workspace'
import { useUiStore } from '@/stores/ui'
import AppIcon from '@/components/AppIcon.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import EmptyState from '@/components/EmptyState.vue'
import FormErrors from '@/components/FormErrors.vue'
import ModalDialog from '@/components/ModalDialog.vue'
import PaginationNav from '@/components/PaginationNav.vue'
import GradeEditor from '@/components/GradeEditor.vue'
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const workspace = useWorkspaceStore()
const ui = useUiStore()
const courseId = Number(route.params.courseId)
const assignmentId = Number(route.params.assignmentId)
const base = `/courses/${courseId}/assignments/${assignmentId}`
const course = ref<Course>()
const assignment = ref<Assignment>()
const history = ref<Submission[]>([])
const latest = ref<Submission>()
const progress = ref<GradebookRow>()
const meta = ref(emptyMeta())
const totalSubmissions = ref(0)
const restricted = ref(false)
const loading = ref(true)
const historyLoading = ref(false)
const error = ref<unknown>(null)
const historyError = ref<unknown>(null)
const pollError = ref('')
const filter = ref('')
const repository = ref('')
const submitting = ref(false)
const submitError = ref<unknown>(null)
const retryAt = ref(0)
const now = ref(Date.now())
let requestKey = ''
let requestedUrl = ''
let timer: ReturnType<typeof setTimeout> | undefined
let ticker: ReturnType<typeof setInterval> | undefined
let alive = true
let historyRequest = 0
let detailRequest = 0
let pollFailures = 0
const reviewing = ref(false)
const selected = ref<Submission>()
const detailLoading = ref(false)
const detailError = ref<unknown>(null)
const gradeTarget = ref<GradeTarget | null>(null)
const preparingGrade = ref(false)
const editor = ref<'edit' | 'archive' | null>(null)
const title = ref('')
const brief = ref('')
const maximum = ref('')
const opening = ref('')
const deadline = ref('')
const saving = ref(false)
const formError = ref<unknown>(null)
const archived = computed(() => !!course.value?.archived_at || !!assignment.value?.archived_at)
const finalGrade = computed(
  () =>
    progress.value?.items.find((item) => item.grade_item.id === assignment.value?.grade_item_id)
      ?.grade ||
    history.value.find((submission) => submission.grade)?.grade ||
    null,
)
const assignmentState = computed(() =>
  archived.value
    ? 'archived'
    : assignment.value?.opens_at && new Date(assignment.value.opens_at).getTime() > now.value
      ? 'upcoming'
      : assignment.value?.due_at && new Date(assignment.value.due_at).getTime() < now.value
        ? 'closed'
        : 'open',
)
const canSubmit = computed(
  () =>
    !!assignment.value &&
    !restricted.value &&
    !archived.value &&
    assignmentState.value === 'open' &&
    (!latest.value || !pending(latest.value.status)),
)
const cooldown = computed(() => Math.max(0, Math.ceil((retryAt.value - now.value) / 1000)))
const hasSubmissions = computed(() => totalSubmissions.value > 0)
const hasPending = computed(
  () =>
    history.value.some((item) => pending(item.status)) ||
    (latest.value && pending(latest.value.status)) ||
    (reviewing.value && selected.value && pending(selected.value.status)),
)
async function loadHistory(number = 1) {
  const sequence = ++historyRequest
  historyLoading.value = true
  try {
    const result = await api.page<Submission>(
      `${base}/submissions${filter.value ? `?status=${filter.value}` : ''}`,
      number,
    )
    if (!alive || sequence !== historyRequest) return
    history.value = result.data
    meta.value = result.meta
    if (!filter.value) totalSubmissions.value = result.meta.total
    historyError.value = null
    if (!auth.isTeacher && number === 1 && !filter.value) latest.value = result.data[0]
  } catch (cause) {
    if (alive && sequence === historyRequest) historyError.value = cause
  } finally {
    if (alive && sequence === historyRequest) historyLoading.value = false
  }
}
async function load() {
  loading.value = true
  error.value = null
  try {
    const [value, task] = await Promise.all([workspace.course(courseId), api.get<Assignment>(base)])
    if (!alive) return
    course.value = value
    assignment.value = task
    await Promise.all([
      loadHistory(),
      !auth.isTeacher
        ? api.get<GradebookRow>(`/courses/${courseId}/progress`).then((row) => {
            progress.value = row
          })
        : Promise.resolve(),
    ])
  } catch (cause) {
    if (!auth.isTeacher && cause instanceof ApiError && cause.status === 403) {
      try {
        const records = await api.page<Submission>(`${base}/submissions`)
        if (records.data.length) {
          restricted.value = true
          history.value = records.data
          meta.value = records.meta
          return
        }
      } catch {
        /* Own history is unavailable to outsiders. */
      }
    }
    error.value = cause
  } finally {
    if (alive) {
      loading.value = false
      schedule()
      if (route.query.submission) loadDetails(Number(route.query.submission))
    }
  }
}
function schedule() {
  clearTimeout(timer)
  if (!alive || !hasPending.value || pollFailures >= 3) return
  timer = setTimeout(
    async () => {
      if (!alive) return
      const sequence = historyRequest
      try {
        const result = await api.page<Submission>(
          `${base}/submissions${filter.value ? `?status=${filter.value}` : ''}`,
          meta.value.current_page,
        )
        if (!alive || sequence !== historyRequest) return
        history.value = result.data
        meta.value = result.meta
        if (!filter.value) totalSubmissions.value = result.meta.total
        if (!auth.isTeacher && meta.value.current_page === 1 && !filter.value)
          latest.value = result.data[0]
        else if (!auth.isTeacher && latest.value && pending(latest.value.status))
          latest.value = await api.get<Submission>(`${base}/submissions/${latest.value.id}`)
        if (reviewing.value && selected.value && pending(selected.value.status)) {
          const id = selected.value.id
          const result = await api.get<Submission>(`${base}/submissions/${id}`)
          if (alive && reviewing.value && selected.value?.id === id) selected.value = result
        }
        if (!auth.isTeacher && !restricted.value && !hasPending.value) {
          progress.value = await api.get<GradebookRow>(`/courses/${courseId}/progress`)
          delete workspace.summaries[courseId]
        }
        pollError.value = ''
        pollFailures = 0
      } catch (cause) {
        pollFailures++
        pollError.value =
          'Live updates paused. Your submission is safe; refresh to check its progress.'
        if (cause instanceof ApiError && cause.status === 401) return
      }
      schedule()
    },
    document.hidden ? 8000 : 2000,
  )
}
async function refresh() {
  pollFailures = 0
  pollError.value = ''
  await loadHistory(meta.value.current_page)
  if (!auth.isTeacher && !restricted.value) {
    try {
      progress.value = await api.get<GradebookRow>(`/courses/${courseId}/progress`)
    } catch (cause) {
      historyError.value = cause
    }
  }
  if (reviewing.value && selected.value) await loadDetails(selected.value.id)
  schedule()
}
async function page(number: number) {
  clearTimeout(timer)
  await loadHistory(number)
  schedule()
}
async function submit() {
  if (!canSubmit.value || submitting.value || cooldown.value) return
  submitting.value = true
  submitError.value = null
  const url = repository.value.trim()
  if (!requestKey || requestedUrl !== url) {
    requestKey = submissionKey()
    requestedUrl = url
  }
  try {
    const result = await api.post<Submission>(
      `${base}/submissions`,
      { repository_url: url },
      { 'Idempotency-Key': requestKey },
    )
    requestKey = ''
    latest.value = result
    filter.value = ''
    pollFailures = 0
    pollError.value = ''
    await loadHistory(1)
    schedule()
    ui.notify(`Attempt ${result.attempt_number} submitted. We’ll keep you posted.`)
  } catch (cause) {
    submitError.value = cause
    if (cause instanceof ApiError && cause.retryAfter)
      retryAt.value = Date.now() + cause.retryAfter * 1000
  } finally {
    submitting.value = false
  }
}
function openDetails(submission: Submission) {
  router.replace({ query: { ...route.query, submission: String(submission.id) } })
}
async function loadDetails(id: number) {
  const sequence = ++detailRequest
  reviewing.value = true
  detailLoading.value = true
  detailError.value = null
  selected.value = undefined
  try {
    const data = await api.get<Submission>(`${base}/submissions/${id}`)
    if (alive && sequence === detailRequest) {
      selected.value = data
      schedule()
    }
  } catch (cause) {
    if (alive && sequence === detailRequest) detailError.value = cause
  } finally {
    if (alive && sequence === detailRequest) detailLoading.value = false
  }
}
function closeDetails() {
  reviewing.value = false
  selected.value = undefined
  detailRequest++
  const query = { ...route.query }
  delete query.submission
  router.replace({ query })
}
watch(
  () => route.query.submission,
  (value) => {
    if (value && Number(value) > 0) loadDetails(Number(value))
    else {
      reviewing.value = false
      selected.value = undefined
    }
  },
)
async function prepareGrade() {
  if (!selected.value || !assignment.value) return
  preparingGrade.value = true
  try {
    const row = await api.get<GradebookRow>(
      `/courses/${courseId}/gradebook/${selected.value.student.id}`,
    )
    const entry = row.items.find((item) => item.grade_item.id === assignment.value?.grade_item_id)
    if (!entry) throw new Error('This assessment is not available for grading.')
    const target: GradeTarget = {
      student: row.student,
      item: entry.grade_item,
      grade: entry.grade,
      submissionId: selected.value.id,
    }
    reviewing.value = false
    await nextTick()
    gradeTarget.value = target
  } catch (cause) {
    ui.notify(
      cause instanceof ApiError && cause.status === 404
        ? 'The student must be enrolled in this course before you can grade their work.'
        : messageOf(cause),
      'error',
    )
  } finally {
    preparingGrade.value = false
  }
}
function closeGrade() {
  gradeTarget.value = null
  closeDetails()
}
async function gradeSaved() {
  await loadHistory(meta.value.current_page)
  delete workspace.summaries[courseId]
}
function edit(kind: 'edit' | 'archive') {
  if (!assignment.value) return
  editor.value = kind
  formError.value = null
  title.value = assignment.value.title
  brief.value = assignment.value.description || ''
  maximum.value = assignment.value.max_score
  opening.value = localInput(assignment.value.opens_at)
  deadline.value = localInput(assignment.value.due_at)
}
async function saveAssignment() {
  saving.value = true
  formError.value = null
  try {
    if (editor.value === 'archive') {
      await api.delete(base)
      assignment.value = await api.get<Assignment>(base)
      ui.notify('Assignment archived. Its history is preserved.')
    } else {
      assignment.value = await api.patch<Assignment>(base, {
        title: title.value.trim(),
        description: brief.value.trim() || null,
        due_at: isoInput(deadline.value),
        ...(!hasSubmissions.value
          ? { max_score: maximum.value, opens_at: isoInput(opening.value) }
          : {}),
      })
      ui.notify('Assignment updated.')
    }
    editor.value = null
    delete workspace.summaries[courseId]
  } catch (cause) {
    formError.value = cause
  } finally {
    saving.value = false
  }
}
onMounted(() => {
  load()
  ticker = setInterval(() => {
    now.value = Date.now()
  }, 1000)
})
onBeforeUnmount(() => {
  alive = false
  historyRequest++
  detailRequest++
  clearTimeout(timer)
  clearInterval(ticker)
})
</script>
<template>
  <div>
    <RouterLink :to="`/courses/${courseId}`" class="back-link"
      ><AppIcon name="back" :size="16" />{{ course?.title || 'Back to course' }}</RouterLink
    >
    <div v-if="loading" class="loading-stack" aria-label="Loading assignment" aria-busy="true">
      <div class="skeleton" />
      <div class="skeleton" />
    </div>
    <template v-else-if="assignment || restricted"
      ><div class="page-heading course-heading">
        <div>
          <span class="eyebrow"
            >{{ restricted ? 'YOUR HISTORY, PRESERVED' : 'THE NEXT CHALLENGE'
            }}<StatusBadge v-if="assignment" :status="assignmentState"
          /></span>
          <h1 class="display">{{ assignment?.title || 'Your submission history' }}</h1>
          <p class="page-description">
            {{
              restricted
                ? 'Your course access has ended. Your own attempts and grades remain available here.'
                : auth.isTeacher
                  ? 'A brief, a little exploration, and room for progress.'
                  : 'Read the brief, make it your own, and submit when you’re ready.'
            }}
          </p>
        </div>
        <div v-if="auth.isTeacher && !archived" class="inline">
          <button class="button secondary" @click="edit('edit')">
            <AppIcon name="edit" :size="15" />Edit assignment</button
          ><button
            class="icon-button"
            aria-label="Archive assignment"
            title="Archive assignment"
            @click="edit('archive')"
          >
            <AppIcon name="archive" :size="18" />
          </button>
        </div>
      </div>
      <div v-if="archived" class="info-banner">
        <AppIcon name="archive" :size="18" />This assignment is read-only. Submissions and feedback
        are preserved.
      </div>
      <div class="detail-grid">
        <div class="detail-body">
          <section v-if="assignment" class="panel">
            <header class="panel-heading">
              <h2>The brief</h2>
              <span class="small muted">Go assignment</span>
            </header>
            <div class="panel-body">
              <p class="description-text">
                {{
                  assignment.description ||
                  'Your teacher hasn’t added a written brief. Reach out if you need more context before getting started.'
                }}
              </p>
            </div>
          </section>
          <section v-if="!auth.isTeacher && assignment && !restricted" class="panel">
            <header class="panel-heading">
              <h2>{{ latest ? 'Your next attempt' : 'Make your first submission' }}</h2>
              <AppIcon name="link" :size="17" style="color: #8da179" />
            </header>
            <div class="panel-body">
              <FormErrors :error="submitError" />
              <form v-if="canSubmit" class="submission-form" @submit.prevent="submit">
                <label class="field"
                  >Public repository URL<input
                    v-model="repository"
                    type="url"
                    placeholder="https://github.com/you/your-project"
                    maxlength="2048"
                    autocomplete="off"
                    required
                    :disabled="submitting"
                /></label>
                <p class="form-note">
                  GitHub, GitLab, or Bitbucket. Your module needs a root <code>go.mod</code> and
                  standard-library or vendored dependencies.
                </p>
                <button class="button primary" :disabled="submitting || !!cooldown">
                  <AppIcon
                    :name="submitting ? 'spinner' : 'arrow'"
                    :class="{ spin: submitting }"
                    :size="16"
                  />{{
                    submitting
                      ? 'Submitting…'
                      : cooldown
                        ? `Try again in ${cooldown}s`
                        : latest
                          ? 'Submit another attempt'
                          : 'Submit repository'
                  }}
                </button>
                <p v-if="finalGrade" class="form-note">
                  Your current final grade stays in place until your teacher adjusts it.
                </p>
              </form>
              <div v-else class="callout">
                <strong>{{
                  latest && pending(latest.status)
                    ? 'Your work is in motion.'
                    : assignmentState === 'upcoming'
                      ? 'A little time before the start.'
                      : 'The submission window is closed.'
                }}</strong>
                <p>
                  {{
                    latest && pending(latest.status)
                      ? 'Checks are running. Follow the attempt below; results update automatically.'
                      : assignmentState === 'upcoming'
                        ? `Submissions open ${date(assignment.opens_at, true)}.`
                        : 'You can still explore your attempts and feedback below.'
                  }}
                </p>
              </div>
            </div>
          </section>
          <section>
            <div class="section-heading">
              <h2>
                {{ auth.isTeacher ? 'Student submissions' : 'Your attempts'
                }}<span>{{ meta.total }}</span>
              </h2>
              <button
                class="icon-button"
                aria-label="Refresh submissions"
                title="Refresh submissions"
                :disabled="historyLoading"
                @click="refresh"
              >
                <AppIcon name="spinner" :class="{ spin: historyLoading }" :size="17" />
              </button>
            </div>
            <div v-if="auth.isTeacher" class="toolbar">
              <label class="field" style="max-width: 220px; width: 100%"
                ><span class="visually-hidden">Filter submissions by status</span
                ><select v-model="filter" style="margin: 0; font-size: 1rem" @change="page(1)">
                  <option value="">All results</option>
                  <option
                    v-for="value in [
                      'queued',
                      'running',
                      'passed',
                      'failed',
                      'timed_out',
                      'system_error',
                    ]"
                    :key="value"
                    :value="value"
                  >
                    {{ value.replaceAll('_', ' ') }}
                  </option>
                </select></label
              ><span class="small muted">Latest attempts first</span>
            </div>
            <FormErrors :error="historyError" />
            <div v-if="pollError" class="info-banner">
              {{ pollError }}<button class="text-button" @click="refresh">Refresh</button>
            </div>
            <div v-if="history.length" class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>{{ auth.isTeacher ? 'STUDENT / ATTEMPT' : 'ATTEMPT' }}</th>
                    <th>CHECKS</th>
                    <th>SUBMITTED</th>
                    <th><span class="visually-hidden">View</span></th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="submission in history"
                    :key="submission.id"
                    class="submission-row"
                    tabindex="0"
                    role="button"
                    :aria-label="`View ${auth.isTeacher ? submission.student.name + ', ' : ''}attempt ${submission.attempt_number}`"
                    @click="openDetails(submission)"
                    @keydown.enter="openDetails(submission)"
                    @keydown.space.prevent="openDetails(submission)"
                  >
                    <td>
                      <div v-if="auth.isTeacher" class="student-cell">
                        <span class="avatar">{{ initials(submission.student.name) }}</span>
                        <div>
                          <strong>{{ submission.student.name }}</strong
                          ><small>Attempt {{ submission.attempt_number }}</small>
                        </div>
                      </div>
                      <div v-else>
                        <strong class="attempt-label"
                          >Attempt {{ submission.attempt_number }}</strong
                        >
                        <p v-if="submission.grade" class="small muted" style="margin-top: 5px">
                          Grade: {{ points(submission.grade.score) }}
                        </p>
                      </div>
                    </td>
                    <td><StatusBadge :status="submission.status" /></td>
                    <td class="small muted">{{ date(submission.submitted_at, true) }}</td>
                    <td><AppIcon name="chevron" :size="15" style="color: #9cac88" /></td>
                  </tr>
                </tbody>
              </table>
            </div>
            <EmptyState
              v-else
              compact
              icon="code"
              :title="
                filter
                  ? 'No attempts with this result'
                  : auth.isTeacher
                    ? 'The first commit is still to come'
                    : 'Every journey has a first attempt'
              "
              :description="
                filter
                  ? 'Choose another result or view all attempts.'
                  : auth.isTeacher
                    ? 'Student submissions will appear here, ready for your review.'
                    : 'Submit your public repository above. Your attempt history and feedback will stay here.'
              "
            /><PaginationNav :meta="meta" :busy="historyLoading" @change="page" />
            <p v-if="hasPending && !pollError" class="form-note">
              <span class="workspace-dot" style="margin-right: 5px" />Checking for updates
              automatically.
            </p>
          </section>
        </div>
        <aside class="detail-sidebar">
          <div v-if="!auth.isTeacher && finalGrade" class="grade-card">
            <span class="eyebrow">YOUR FINAL GRADE</span>
            <div class="grade-number">
              {{ points(finalGrade.score)
              }}<small v-if="assignment"> / {{ points(assignment.max_score) }}</small>
            </div>
            <p>Reviewed {{ date(finalGrade.graded_at) }}</p>
            <div v-if="finalGrade.feedback" class="feedback">{{ finalGrade.feedback }}</div>
          </div>
          <section v-if="assignment" class="panel">
            <header class="panel-heading"><h2>At a glance</h2></header>
            <div class="panel-body detail-facts">
              <div>
                <span>Maximum score</span><strong>{{ points(assignment.max_score) }} points</strong>
              </div>
              <div>
                <span>Opens</span
                ><strong>{{
                  assignment.opens_at ? date(assignment.opens_at, true) : 'Anytime'
                }}</strong>
              </div>
              <div>
                <span>Deadline</span><strong>{{ date(assignment.due_at, true) }}</strong>
              </div>
              <div><span>Language</span><strong>Go</strong></div>
            </div>
          </section>
          <section v-if="assignment" class="panel">
            <header class="panel-heading"><h2>A little quality check</h2></header>
            <div class="panel-body">
              <div class="check-list">
                <div
                  v-for="check in assignment.grading_requirements.checks"
                  :key="check"
                  class="check-row"
                >
                  <AppIcon name="check" :size="15" /><code>{{ check }}</code>
                </div>
              </div>
              <p class="form-note" style="margin-top: 20px">
                Checks run in isolation. They provide feedback; your teacher decides the final
                score.
              </p>
            </div>
          </section>
        </aside>
      </div></template
    ><template v-else
      ><FormErrors :error="error" /><EmptyState
        title="We couldn’t open this assignment"
        description="Check your course access, or try again."
        ><button class="button secondary" @click="load">Try again</button></EmptyState
      ></template
    >
    <ModalDialog
      :open="reviewing"
      :title="selected ? `Attempt ${selected.attempt_number}` : 'Submission details'"
      :subtitle="
        selected ? `${selected.student.name} · ${date(selected.submitted_at, true)}` : undefined
      "
      wide
      :busy="preparingGrade"
      @close="closeDetails"
      ><div
        v-if="detailLoading"
        class="skeleton"
        aria-busy="true"
        aria-label="Loading submission"
      />
      <FormErrors :error="detailError" /><template v-if="selected"
        ><div class="section-heading" style="align-items: flex-start">
          <StatusBadge :status="selected.status" /><a
            :href="selected.repository_url"
            target="_blank"
            rel="noopener noreferrer"
            class="repo-link"
            >Repository<AppIcon name="external" :size="13"
          /></a>
        </div>
        <div class="result-meta">
          <span v-if="selected.commit_sha">Commit {{ selected.commit_sha.slice(0, 10) }}</span
          ><span
            >{{ selected.grading_runs?.length || 1 }} grading run{{
              selected.grading_runs?.length === 1 ? '' : 's'
            }}</span
          >
        </div>
        <div v-if="pending(selected.status)" class="info-banner" style="margin-top: 18px">
          <AppIcon name="spinner" class="spin" :size="16" />{{
            selected.status === 'queued'
              ? 'Your attempt is in the queue. Checks will start shortly.'
              : 'Build, vet, and test checks are running. This view updates automatically.'
          }}
        </div>
        <div v-if="selected.grading_result?.error_code" class="callout" style="margin-top: 17px">
          <strong>{{
            selected.status === 'system_error'
              ? 'The checks couldn’t complete.'
              : 'Something to work on.'
          }}</strong>
          <p>
            {{
              selected.grading_result.error_code === 'repository_unavailable'
                ? 'Make sure the repository is public, exists at this exact URL, and does not require a redirect.'
                : selected.grading_result.error_code === 'execution_timeout'
                  ? 'The code exceeded the execution time limit. Check for long-running tests or loops.'
                  : selected.grading_result.error_code === 'output_limit_exceeded'
                    ? 'The program produced too much output. Reduce logging and try again.'
                    : selected.grading_result.error_code === 'check_failed'
                      ? 'One of the Go checks failed. The output below can help you find the next step.'
                      : `Result: ${selected.grading_result.error_code.replaceAll('_', ' ')}. Review the output or check with your teacher.`
            }}
          </p>
        </div>
        <div v-if="selected.grading_result?.checks?.length" class="result-checks">
          <div
            v-for="check in selected.grading_result.checks"
            :key="check.name"
            class="result-check"
          >
            <code>{{ check.name }}</code
            ><StatusBadge :status="check.status" />
          </div>
        </div>
        <details v-if="selected.grading_result?.stdout" class="log-section" open>
          <summary>Standard output</summary>
          <pre>{{ selected.grading_result.stdout }}</pre>
        </details>
        <details v-if="selected.grading_result?.stderr" class="log-section" open>
          <summary>Error output</summary>
          <pre>{{ selected.grading_result.stderr }}</pre>
        </details>
        <details v-if="(selected.grading_runs?.length || 0) > 1" class="log-section">
          <summary>Grading history</summary>
          <div v-for="run in selected.grading_runs" :key="run.id" class="simple-row">
            <span class="small"
              >Run {{ run.run_number
              }}<small v-if="run.error_code" class="muted">
                · {{ run.error_code.replaceAll('_', ' ') }}</small
              ></span
            ><StatusBadge :status="run.status" />
          </div>
        </details>
        <div v-if="selected.grade" class="grade-card" style="margin-top: 20px">
          <span class="eyebrow">FINAL GRADE FOR THIS ATTEMPT</span>
          <div class="grade-number">
            {{ points(selected.grade.score)
            }}<small v-if="assignment"> / {{ points(assignment.max_score) }}</small>
          </div>
          <div v-if="selected.grade.feedback" class="feedback">{{ selected.grade.feedback }}</div>
        </div>
        <div class="form-actions">
          <button class="button secondary" type="button" @click="closeDetails">Close</button
          ><button
            v-if="auth.isTeacher && !archived && !pending(selected.status)"
            class="button primary"
            :disabled="preparingGrade"
            @click="prepareGrade"
          >
            <AppIcon v-if="preparingGrade" name="spinner" class="spin" :size="16" />{{
              preparingGrade ? 'Opening…' : 'Review & grade'
            }}
          </button>
        </div></template
      ></ModalDialog
    >
    <GradeEditor
      :target="gradeTarget"
      :course-id="courseId"
      @close="closeGrade"
      @saved="gradeSaved"
    /><ModalDialog
      :open="!!editor"
      :title="editor === 'archive' ? 'Archive this assignment?' : 'Refine the brief'"
      :busy="saving"
      @close="editor = null"
      ><form class="form" @submit.prevent="saveAssignment">
        <FormErrors :error="formError" />
        <p v-if="editor === 'archive'" class="muted">
          New submissions will close. Existing attempts, feedback, and grades will stay available in
          history.
        </p>
        <template v-else
          ><label class="field"
            >Assignment title<input
              v-model="title"
              required
              maxlength="255"
              autofocus
              :disabled="saving" /></label
          ><label class="field"
            >The brief<textarea
              v-model="brief"
              rows="4"
              maxlength="10000"
              :disabled="saving"
            /></label
          ><label class="field"
            >Maximum score<input
              v-model="maximum"
              type="number"
              min="0.01"
              max="999999.99"
              step="0.01"
              required
              :disabled="saving || hasSubmissions"
          /></label>
          <div class="form-row">
            <label class="field"
              >Opens at<input
                v-model="opening"
                type="datetime-local"
                :disabled="saving || hasSubmissions" /></label
            ><label class="field"
              >Due at<input v-model="deadline" type="datetime-local" :disabled="saving"
            /></label>
          </div>
          <p v-if="hasSubmissions" class="form-note">
            Submissions exist, so the opening date and maximum score are locked. You can still
            change the brief and deadline.
          </p>
          <p class="form-note">
            Times are shown in your local timezone. Clear a date to remove that restriction.
          </p></template
        >
        <div class="form-actions">
          <button class="button secondary" type="button" :disabled="saving" @click="editor = null">
            Cancel</button
          ><button
            class="button"
            :class="editor === 'archive' ? 'danger' : 'primary'"
            :disabled="saving"
          >
            <AppIcon v-if="saving" name="spinner" class="spin" :size="16" />{{
              saving ? 'Saving…' : editor === 'archive' ? 'Archive assignment' : 'Save changes'
            }}
          </button>
        </div>
      </form></ModalDialog
    >
  </div>
</template>
