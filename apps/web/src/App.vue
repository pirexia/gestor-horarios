<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import LanguageSwitcher from '@/components/LanguageSwitcher.vue'

const { t } = useI18n()
</script>

<template>
  <div class="mx-auto flex min-h-screen max-w-5xl flex-col gap-6 p-4">
    <header class="flex items-center justify-between gap-4">
      <h1 class="text-xl font-bold">{{ t('app.title') }}</h1>
      <LanguageSwitcher />
    </header>
    <main><RouterView /></main>
  </div>
</template>
