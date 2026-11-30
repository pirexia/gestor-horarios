<script setup lang="ts">
import { useI18n } from 'vue-i18n'

const { t } = useI18n()
</script>

<template>
  <section class="space-y-4">
    <h2 class="text-lg font-semibold">{{ t('notFound.title') }}</h2>
    <RouterLink to="/" class="underline">{{ t('notFound.back') }}</RouterLink>
  </section>
</template>
