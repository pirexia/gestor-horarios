import { createApp } from 'vue'
import App from './App.vue'
import { i18n, resolveLocale, setLocale } from './i18n'
import { router } from './router'
import './assets/main.css'

async function bootstrap(): Promise<void> {
  await setLocale(resolveLocale(navigator.languages))
  createApp(App).use(i18n).use(router).mount('#app')
}

void bootstrap()
