import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { api } from '@/lib/api'
import type { Assignment, Course, Enrollment, GradebookRow } from '@/lib/types'
import { useAuthStore } from './auth'
export interface CourseSummary {
  assignments: Assignment[]
  assignmentCount: number
  students: number
  progress?: GradebookRow
}
export const useWorkspaceStore = defineStore('workspace', () => {
  const courses = ref<Course[]>([])
  const summaries = ref<Record<number, CourseSummary>>({})
  const loaded = ref(false)
  const active = computed(() => courses.value.filter((course) => !course.archived_at))
  let loading: Promise<void> | undefined
  let epoch = 0
  async function loadCourses(force = false) {
    if (loaded.value && !force) return
    const current = epoch
    if (!loading)
      loading = api
        .all<Course>('/courses?status=all')
        .then((data) => {
          if (current === epoch) {
            courses.value = data
            loaded.value = true
          }
        })
        .finally(() => {
          if (current === epoch) loading = undefined
        })
    await loading
  }
  async function course(id: number) {
    const current = epoch
    const value = await api.get<Course>(`/courses/${id}`)
    const index = courses.value.findIndex((item) => item.id === id)
    if (current === epoch && index >= 0) courses.value[index] = value
    return value
  }
  async function summary(id: number, force = false) {
    if (summaries.value[id] && !force) return summaries.value[id]!
    const current = epoch
    const [assignments, extra] = await Promise.all([
      api.all<Assignment>(`/courses/${id}/assignments`),
      useAuthStore().isTeacher
        ? api.page<Enrollment>(`/courses/${id}/enrollments`)
        : api.get<GradebookRow>(`/courses/${id}/progress`),
    ])
    const value: CourseSummary = {
      assignments,
      assignmentCount: assignments.length,
      students: 'meta' in extra ? extra.meta.total : 0,
      ...('progress' in extra ? { progress: extra } : {}),
    }
    if (current === epoch) summaries.value[id] = value
    return value
  }
  function reset() {
    epoch++
    courses.value = []
    summaries.value = {}
    loaded.value = false
    loading = undefined
  }
  return { courses, summaries, active, loaded, loadCourses, course, summary, reset }
})
