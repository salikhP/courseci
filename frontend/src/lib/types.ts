export type Role = 'teacher' | 'student'
export interface Person {
  id: number
  name: string
  email?: string
}
export interface User extends Person {
  email: string
  role: Role
}
export interface Course {
  id: number
  title: string
  description: string | null
  archived_at: string | null
  teacher: Person
  created_at: string
}
export interface Assignment {
  id: number
  course_id: number
  grade_item_id: number
  title: string
  description: string | null
  max_score: string
  opens_at: string | null
  due_at: string | null
  archived_at: string | null
  is_open: boolean
  grading_requirements: { language: string; checks: string[] }
}
export interface GradeItem {
  id: number
  course_id: number
  assignment_id: number | null
  title: string
  description: string | null
  max_score: string
  archived_at: string | null
}
export interface Grade {
  id: number
  grade_item_id: number
  student_id: number
  submission_id: number | null
  score: string
  feedback: string | null
  grader_id: number
  graded_at: string
}
export type RunStatus = 'queued' | 'running' | 'passed' | 'failed' | 'timed_out' | 'system_error'
export interface Check {
  name: string
  status: string
  exit_code?: number | null
  error_code?: string
}
export interface GradingRun {
  id: number
  run_number: number
  status: RunStatus
  checks: Check[] | null
  stdout: string | null
  stderr: string | null
  exit_code: number | null
  error_code: string | null
  started_at: string | null
  finished_at: string | null
}
export interface Submission {
  id: number
  assignment_id: number
  student: Person
  repository_url: string
  commit_sha: string | null
  attempt_number: number
  status: RunStatus
  submitted_at: string
  grading_result: GradingRun | null
  grading_runs?: GradingRun[]
  grade: Grade | null
}
export interface Enrollment {
  id: number
  student: Person
  enrolled_at: string
}
export interface Progress {
  earned_score: string
  graded_max_score: string
  total_max_score: string
  graded_count: number
  total_count: number
  average_percent: number | null
  semester_percent: number
}
export interface GradeEntry {
  grade_item: GradeItem
  grade: Grade | null
  state: string
  latest_submission_id: number | null
  technical_status: RunStatus | null
  is_late: boolean
}
export interface GradebookRow {
  student: Person
  items: GradeEntry[]
  progress: Progress
}
export interface Pagination {
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}
export interface Page<T> {
  data: T[]
  meta: Pagination
}
export interface GradeTarget {
  student: Person
  item: GradeItem
  grade: Grade | null
  submissionId?: number
}
export const emptyMeta = (): Pagination => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
  from: null,
  to: null,
})
