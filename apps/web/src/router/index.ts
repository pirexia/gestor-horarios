import { createRouter, createWebHistory } from 'vue-router'
import { moduleShells } from '@/navigation/modules'
import { i18n } from '@/i18n'

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', name: 'home', component: () => import('@/views/HomeView.vue') },
    ...moduleShells.flatMap((m) => m.routes),
    { path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('@/views/NotFoundView.vue') },
  ],
})

// `document.title` por idioma (INV-009): nunca datos de personas.
router.afterEach(() => {
  document.title = i18n.global.t('app.title')
})
