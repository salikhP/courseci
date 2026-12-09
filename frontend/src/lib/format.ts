export const initials = (name: string) =>
  name
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0])
    .join('')
    .toUpperCase()
export const date = (value: string | null | undefined, withTime = false) =>
  value
    ? new Intl.DateTimeFormat(undefined, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        ...(withTime ? ({ hour: 'numeric', minute: '2-digit' } as const) : {}),
      }).format(new Date(value))
    : 'No deadline'
export const points = (value: string | number) =>
  new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 }).format(Number(value))
export const localInput = (value: string | null) =>
  value
    ? new Date(new Date(value).getTime() - new Date(value).getTimezoneOffset() * 60000)
        .toISOString()
        .slice(0, 16)
    : ''
export const isoInput = (value: string) => (value ? new Date(value).toISOString() : null)
export const pending = (status: string) => status === 'queued' || status === 'running'
export const labels: Record<string, string> = {
  passed: 'Checks passed',
  failed: 'Checks failed',
  timed_out: 'Timed out',
  system_error: 'Check error',
  queued: 'Queued',
  running: 'Running checks',
  graded: 'Graded',
  archived: 'Archived',
  ungraded: 'Not graded',
  grading: 'Checking',
  awaiting_review: 'Awaiting review',
  upcoming: 'Opens soon',
  missing: 'Missing',
  due_soon: 'Due soon',
  open: 'Open',
  active: 'Active',
  closed: 'Closed',
}

export function submissionKey(): string {
  if (crypto.randomUUID) return crypto.randomUUID()
  const bytes = crypto.getRandomValues(new Uint8Array(16))
  bytes[6] = ((bytes[6] ?? 0) & 15) | 64
  bytes[8] = ((bytes[8] ?? 0) & 63) | 128
  const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}
