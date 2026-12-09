<script setup lang="ts">
import { useAuthStore } from '@/stores/auth'
import { initials } from '@/lib/format'
import AppIcon from '@/components/AppIcon.vue'
const auth = useAuthStore()
</script>
<template>
  <div>
    <div class="page-heading">
      <div>
        <span class="eyebrow">YOUR PLACE IN THE PICTURE</span>
        <h1 class="display">Your account</h1>
        <p class="page-description">The person behind the progress.</p>
      </div>
    </div>
    <section v-if="auth.user" class="panel account-panel">
      <div class="panel-body" style="padding: 32px">
        <span class="avatar account-avatar">{{ initials(auth.user.name) }}</span>
        <h2>{{ auth.user.name }}</h2>
        <p class="muted" style="margin-top: 8px">
          {{ auth.isTeacher ? 'Making space for others to learn.' : 'One step closer, every day.' }}
        </p>
        <dl class="account-fields">
          <div>
            <dt>EMAIL ADDRESS</dt>
            <dd>{{ auth.user.email }}</dd>
          </div>
          <div>
            <dt>ACCOUNT TYPE</dt>
            <dd>{{ auth.isTeacher ? 'Teacher' : 'Student' }}</dd>
          </div>
        </dl>
        <div class="callout" style="margin-top: 30px">
          <strong>Need to update your details?</strong>
          <p>Contact your institution’s administrator for help with your account.</p>
        </div>
      </div>
    </section>
    <RouterLink to="/" class="text-button" style="margin-top: 25px"
      ><AppIcon name="back" :size="15" />Back to your workspace</RouterLink
    >
  </div>
</template>
