import { h, resolveComponent } from 'vue'
import { createRouter, createWebHashHistory } from 'vue-router'
import PublicLayout from '@/layouts/PublicLayout'
import DefaultLayout from '@/layouts/DefaultLayout'

const routes = [
  {
    path: '/',
    name: 'PublicHome',
    component: PublicLayout,
    children: [
      {
        path: '',
        name: 'PublicDashboard',
        component: () => import('@/views/dashboard/Dashboard.vue'),
      },
    ],
  },
  {
    path: '/admin',
    name: 'Home',
    component: DefaultLayout,
    redirect: '/dashboard',
    children: [
      {
        path: '/dashboard',
        name: 'Dashboard',
        alias: '/admin-dashboard',
        component: () => import('@/views/dashboard/AdminDashboard.vue'),
      },
      {
        path: '/reports',
        name: 'Reports',
        component: () => import('@/views/reports/Reports.vue'),
      },
      {
        path: '/sms-management',
        name: 'SmsManagement',
        component: () => import('@/views/sms/SmsManagement.vue'),
      },
      {
        path: '/sms-duplicates',
        name: 'SmsDuplicates',
        component: () => import('@/views/sms/SmsDuplicates.vue'),
      },
      {
        path: '/charts',
        name: 'Charts',
        component: () => import('@/views/charts/Charts.vue'),
      },
    ],
  },
  // Public TV displays (no login, no layout)
  {
    path: '/tv',
    name: 'TvDisplay',
    component: () => import('@/views/tv/TvRotator.vue'),
    props: { mode: 'all' },
  },
  {
    path: '/tv/clinics',
    name: 'TvClinics',
    component: () => import('@/views/tv/TvRotator.vue'),
    props: { mode: 'clinics' },
  },
  {
    path: '/tv/doctors',
    name: 'TvDoctors',
    component: () => import('@/views/tv/TvRotator.vue'),
    props: { mode: 'doctors' },
  },
  // Accountant controls for the TV displays: shows its own login form and never opens without it
  {
    path: '/tv/control',
    name: 'TvControl',
    component: () => import('@/views/tv/TvControl.vue'),
  },
  {
    path: '/login',
    name: 'Login',
    component: () => import('@/views/pages/Login.vue'),
  },
  {
    path: '/profile',
    name: 'Profile',
    component: () => import('@/views/pages/Profile.vue'),
  },
  {
    path: '/logout',
    name: 'Logout',
    beforeEnter: (to, from, next) => {
      // Clear auth data
      localStorage.removeItem('mnh_token')
      localStorage.removeItem('mnh_user')
      // Redirect to login
      next({ name: 'Login' })
    },
  },
]

const router = createRouter({
  history: createWebHashHistory(import.meta.env.BASE_URL),
  routes,
  scrollBehavior() {
    // always scroll to top
    return { top: 0 }
  },
})

router.beforeEach((to, from, next) => {
  const token = localStorage.getItem('mnh_token')
  const user = JSON.parse(localStorage.getItem('mnh_user') || 'null')
  // TvControl is listed because it asks for its own login (separate from the dashboard session)
  const publicRoutes = ['Login', 'PublicDashboard', 'TvDisplay', 'TvClinics', 'TvDoctors', 'TvControl']
  const adminRoles = ['ED', 'DED', 'DICT']

  // Check if route requires authentication
  const authRequired = !publicRoutes.includes(to.name)

  if (authRequired && !token) {
    return next({ name: 'Login' })
  }

  // Protect secure admin views
  if (['Dashboard', 'Reports'].includes(to.name)) {
    if (!token || !user || !adminRoles.includes(user.role)) {
      return next({ name: 'PublicDashboard' })
    }
  }

  // Redirect authenticated users away from login
  if (to.name === 'Login' && token) {
    if (user && adminRoles.includes(user.role)) {
      return next({ name: 'Dashboard' })
    }
    return next({ name: 'PublicDashboard' })
  }

  next()
})

export default router
