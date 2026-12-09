<script setup lang="ts">
import { ref, watch, computed } from 'vue'
import { api } from '@/lib/api'
import type { Grade, GradeTarget, Submission } from '@/lib/types'
import { date, pending, points } from '@/lib/format'
import { useUiStore } from '@/stores/ui'
import ModalDialog from './ModalDialog.vue'
import FormErrors from './FormErrors.vue'
import AppIcon from './AppIcon.vue'
const props = defineProps<{ target: GradeTarget | null; courseId: number }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const ui = useUiStore()
const score = ref('')
const feedback = ref('')
const submissionId = ref<number | null>(null)
const attempts = ref<Submission[]>([])
const loading = ref(false)
const busy = ref(false)
const error = ref<unknown>(null)
let generation = 0
watch(
  () => props.target,
  async (target) => {
    const current = ++generation
    error.value = null
    attempts.value = []
    loading.value = false
    if (!target) return
    score.value = target.grade?.score || ''
    feedback.value = target.grade?.feedback || ''
    submissionId.value = target.submissionId || target.grade?.submission_id || null
    if (target.item.assignment_id) {
      loading.value = true
      try {
        const data = await api.all<Submission>(
          `/courses/${props.courseId}/assignments/${target.item.assignment_id}/submissions`,
        )
        if (current !== generation) return
        attempts.value = data.filter(
          (attempt) => attempt.student.id === target.student.id && !pending(attempt.status),
        )
        if (!submissionId.value && attempts.value[0]) submissionId.value = attempts.value[0].id
      } catch (cause) {
        if (current === generation) error.value = cause
      } finally {
        if (current === generation) loading.value = false
      }
    }
  },
)
const canSave = computed(
  () =>
    !busy.value &&
    !loading.value &&
    score.value !== '' &&
    (!props.target?.item.assignment_id || attempts.value.some((a) => a.id === submissionId.value)),
)
async function save() {
  const target = props.target
  if (!target || !canSave.value) return
  busy.value = true
  error.value = null
  try {
    const url = `/courses/${props.courseId}/grade-items/${target.item.id}/grades`
    const values = {
      score: score.value,
      feedback: feedback.value.trim() || null,
      submission_id: target.item.assignment_id ? submissionId.value : null,
    }
    if (target.grade) await api.patch<Grade>(`${url}/${target.grade.id}`, values)
    else await api.post<Grade>(url, { ...values, student_id: target.student.id })
    ui.notify(target.grade ? 'Grade updated.' : 'Grade saved.')
    emit('saved')
    emit('close')
  } catch (cause) {
    error.value = cause
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <ModalDialog
    :open="!!target"
    :title="target?.grade ? 'Adjust grade' : 'Assign a grade'"
    :subtitle="target ? `${target.student.name} · ${target.item.title}` : ''"
    :busy="busy"
    @close="$emit('close')"
    ><form v-if="target" class="form" @submit.prevent="save">
      <FormErrors :error="error" />
      <div class="grade-summary">
        <span>Available points</span><strong>{{ points(target.item.max_score) }}</strong>
      </div>
      <label v-if="target.item.assignment_id" class="field"
        >Submission<select v-model="submissionId" :disabled="loading || busy" required>
          <option :value="null" disabled>
            {{ loading ? 'Loading attempts…' : 'Select a finished attempt' }}
          </option>
          <option v-for="attempt in attempts" :key="attempt.id" :value="attempt.id">
            Attempt {{ attempt.attempt_number }} · {{ attempt.status.replaceAll('_', ' ') }} ·
            {{ date(attempt.submitted_at) }}
          </option></select
        ><small v-if="!loading && !attempts.length"
          >No finished attempts yet. Wait for the checks to finish before grading.</small
        ></label
      ><label class="field"
        >Score
        <div class="score-input">
          <input
            v-model="score"
            inputmode="decimal"
            type="number"
            min="0"
            :max="target.item.max_score"
            step="0.01"
            required
            autofocus
            :disabled="busy"
          /><span>/ {{ points(target.item.max_score) }}</span>
        </div></label
      ><label class="field"
        >Feedback <span class="optional">Optional</span
        ><textarea
          v-model="feedback"
          rows="4"
          maxlength="10000"
          placeholder="Share what went well and what to work on next."
          :disabled="busy"
        />
      </label>
      <p class="form-note">Check results inform your review. The final score is your decision.</p>
      <div class="form-actions">
        <button class="button secondary" type="button" :disabled="busy" @click="$emit('close')">
          Cancel</button
        ><button class="button primary" :disabled="!canSave">
          <AppIcon v-if="busy" name="spinner" class="spin" :size="16" />{{
            busy ? 'Saving…' : 'Save grade'
          }}
        </button>
      </div>
    </form></ModalDialog
  >
</template>
