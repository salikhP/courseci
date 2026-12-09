import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  scrollBehavior: () => ({ top: 0 }),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: () => import('@/views/AuthView.vue'),
      meta: { public: true, title: 'Sign in' },
    },
    {
      path: '/register',
      name: 'register',
      component: () => import('@/views/AuthView.vue'),
      meta: { public: true, title: 'Create an account' },
    },
    {
      path: '/',
      name: 'overview',
      component: () => import('@/views/DashboardView.vue'),
      meta: { title: 'Overview' },
    },
    {
      path: '/courses',
      name: 'courses',
      component: () => import('@/views/DashboardView.vue'),
      meta: { title: 'Courses' },
    },
    {
      path: '/courses/:courseId',
      name: 'course',
      component: () => import('@/views/CourseView.vue'),
      meta: { title: 'Course' },
    },
    {
      path: '/courses/:courseId/assignments/:assignmentId',
      name: 'assignment',
      component: () => import('@/views/AssignmentView.vue'),
      meta: { title: 'Assignment' },
    },
    {
      path: '/courses/:courseId/gradebook',
      name: 'gradebook',
      component: () => import('@/views/GradebookView.vue'),
      meta: { title: 'Gradebook' },
    },
    {
      path: '/courses/:courseId/students',
      name: 'students',
      component: () => import('@/views/StudentsView.vue'),
      meta: { title: 'Students', teacher: true },
    },
    {
      path: '/account',
      name: 'account',
      component: () => import('@/views/AccountView.vue'),
      meta: { title: 'Your account' },
    },
    {
      path: '/:pathMatch(.*)*',
      name: 'not-found',
      component: () => import('@/views/NotFoundView.vue'),
      meta: { public: true, title: 'Page not found' },
    },
  ],
})
router.beforeEach(async (to) => {
  const auth = useAuthStore()
  await auth.initialize()
  if (!to.meta.public && !auth.user) return { name: 'login', query: { redirect: to.fullPath } }
  if (auth.user && ['login', 'register'].includes(String(to.name))) return { name: 'overview' }
  if (to.meta.teacher && !auth.isTeacher) return { name: 'overview' }
  document.title = `${String(to.meta.title || 'Workspace')} · CourseCI`
})
export default router
