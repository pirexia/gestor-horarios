<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { LANGUAGES } from '@/i18n/languages'
import { setLocale } from '@/i18n'

const { t, locale } = useI18n()
</script>

<template>
  <label class="flex items-center gap-2 text-sm">
    <span>{{ t('common.language') }}</span>
    <select
      :value="locale"
      class="min-h-9 rounded-md border border-border bg-background px-2"
      @change="setLocale(($event.target as HTMLSelectElement).value)"
    >
      <option v-for="l in LANGUAGES" :key="l.code" :value="l.code" :lang="l.code">{{ l.name }}</option>
    </select>
  </label>
</template>
