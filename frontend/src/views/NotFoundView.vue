<script setup lang="ts">
import AppIcon from '@/components/AppIcon.vue'
</script>
<template>
  <main id="main-content" class="not-found">
    <RouterLink to="/" class="brand"
      ><span class="brand-mark"><AppIcon name="code" /></span>CourseCI</RouterLink
    >
    <div>
      <span class="eyebrow">A SMALL DETOUR · 404</span>
      <h1 class="display">Let’s find your way back.</h1>
      <p class="page-description">
        This page isn’t here. Your next step is still waiting in your workspace.
      </p>
      <RouterLink to="/" class="button primary" style="margin-top: 25px"
        ><AppIcon name="back" :size="16" />Back to workspace</RouterLink
      >
    </div>
  </main>
</template>
<style scoped>
.not-found {
  min-height: 100vh;
  padding: 40px;
  display: flex;
  flex-direction: column;
  gap: 100px;
}
.not-found > div {
  max-width: 550px;
  margin: 8vh auto;
}
.not-found .eyebrow {
  margin-bottom: 16px;
}
</style>
