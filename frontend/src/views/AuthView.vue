<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import AppIcon from '@/components/AppIcon.vue'
import FormErrors from '@/components/FormErrors.vue'
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const registering = computed(() => route.name === 'register')
const name = ref('')
const email = ref('')
const password = ref('')
const confirmation = ref('')
const visible = ref(false)
const busy = ref(false)
const error = ref<unknown>(null)
watch(registering, () => {
  error.value = null
  password.value = ''
  confirmation.value = ''
})
async function submit() {
  error.value = null
  busy.value = true
  try {
    if (registering.value)
      await auth.register(name.value.trim(), email.value.trim(), password.value, confirmation.value)
    else await auth.login(email.value.trim(), password.value)
    const redirect =
      typeof route.query.redirect === 'string' &&
      route.query.redirect.startsWith('/') &&
      !route.query.redirect.startsWith('//')
        ? route.query.redirect
        : '/'
    await router.push(redirect)
  } catch (cause) {
    error.value = cause
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <div class="auth-page">
    <section class="auth-form-side">
      <RouterLink to="/login" class="brand"
        ><span class="brand-mark"><AppIcon name="code" :size="23" /></span
        ><span>Course<span class="brand-light">CI</span></span></RouterLink
      >
      <div class="auth-form-wrap">
        <span class="eyebrow">YOUR NEXT CHAPTER</span>
        <h1 class="display">{{ registering ? 'A fresh start.' : 'Welcome back.' }}</h1>
        <p class="page-description">
          {{
            registering
              ? 'Create your student account. Let’s make progress together.'
              : 'Sign in to pick up where you left off.'
          }}
        </p>
        <div v-if="auth.connectionError" class="info-banner">{{ auth.connectionError }}</div>
        <form class="form" @submit.prevent="submit">
          <FormErrors :error="error" /><label v-if="registering" class="field"
            >Full name<input
              v-model="name"
              autocomplete="name"
              placeholder="Alex Morgan"
              maxlength="255"
              required
              :disabled="busy" /></label
          ><label class="field"
            >Email address<input
              v-model="email"
              type="email"
              autocomplete="username"
              placeholder="you@university.edu"
              maxlength="255"
              required
              :disabled="busy" /></label
          ><label class="field"
            >Password
            <div class="password-input">
              <input
                v-model="password"
                :type="visible ? 'text' : 'password'"
                :autocomplete="registering ? 'new-password' : 'current-password'"
                :placeholder="registering ? 'At least 8 characters' : 'Your password'"
                :minlength="registering ? 8 : undefined"
                required
                :disabled="busy"
              /><button
                class="icon-button"
                type="button"
                :aria-label="visible ? 'Hide password' : 'Show password'"
                :aria-pressed="visible"
                @click="visible = !visible"
              >
                <AppIcon name="eye" :size="18" />
              </button></div></label
          ><label v-if="registering" class="field"
            >Confirm password<input
              v-model="confirmation"
              :type="visible ? 'text' : 'password'"
              autocomplete="new-password"
              placeholder="One more time"
              required
              :disabled="busy" /></label
          ><button class="button primary auth-submit" :disabled="busy">
            <AppIcon v-if="busy" name="spinner" class="spin" :size="17" />{{
              busy ? 'Just a moment…' : registering ? 'Create account' : 'Sign in'
            }}<AppIcon v-if="!busy" name="arrow" :size="18" />
          </button>
        </form>
        <p class="auth-switch">
          {{ registering ? 'Already have an account?' : 'New to CourseCI?' }}
          <RouterLink :to="registering ? '/login' : '/register'"
            >{{ registering ? 'Sign in' : 'Create a student account'
            }}<AppIcon name="arrow" :size="14"
          /></RouterLink>
        </p>
        <p v-if="registering" class="form-note">
          Teacher accounts are created by your institution.
        </p>
      </div>
      <div class="auth-foot">A considered space for teaching and learning.</div>
    </section>
    <aside class="auth-art" aria-hidden="true">
      <span class="art-label"><span class="workspace-dot" />LESS NOISE. MORE POSSIBILITY.</span>
      <div class="orbit-graphic">
        <div class="orbit orbit-one" />
        <div class="orbit orbit-two" />
        <div class="orbit-center"><AppIcon name="code" :size="64" /></div>
        <span class="orbit-node node-one"><AppIcon name="check" :size="20" /></span
        ><span class="orbit-node node-two"><AppIcon name="book" :size="22" /></span
        ><span class="orbit-node node-three"><AppIcon name="chart" :size="20" /></span>
      </div>
      <div class="art-copy">
        <h2>Small steps.<br />Meaningful progress.</h2>
        <p>From the first commit to the final grade.<br />One shared space to move forward.</p>
      </div>
      <div class="art-checks">
        <span><AppIcon name="check" :size="14" />Build</span
        ><span><AppIcon name="check" :size="14" />Vet</span
        ><span><AppIcon name="check" :size="14" />Test</span
        ><span class="art-human">& a human touch.</span>
      </div>
    </aside>
  </div>
</template>
