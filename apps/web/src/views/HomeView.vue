<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, getHealth, NetworkError } from '@/api'
import { Button } from '@/components/ui/button'

const { t } = useI18n()
const state = ref<'checking' | 'ok' | 'down'>('checking')
const detail = ref('')

async function check(): Promise<void> {
  state.value = 'checking'
  detail.value = ''
  try {
    await getHealth()
    state.value = 'ok'
  } catch (e) {
    state.value = 'down'
    if (e instanceof NetworkError) detail.value = t('errors.network')
    else if (e instanceof ApiError && e.isRateLimited) detail.value = t('errors.rateLimited', { seconds: e.retryAfter ?? 0 })
    else detail.value = t('errors.unknown')
  }
}
onMounted(check)
</script>

<template>
  <section aria-labelledby="health-title" class="space-y-4">
    <h2 id="health-title" class="text-lg font-semibold">{{ t('health.title') }}</h2>
    <p role="status" data-testid="health-status">
      <template v-if="state === 'checking'">{{ t('health.checking') }}</template>
      <template v-else-if="state === 'ok'">{{ t('health.ok') }}</template>
      <template v-else>{{ t('health.down') }} {{ detail }}</template>
    </p>
    <Button variant="outline" :disabled="state === 'checking'" @click="check">{{ t('health.check') }}</Button>
  </section>
</template>
