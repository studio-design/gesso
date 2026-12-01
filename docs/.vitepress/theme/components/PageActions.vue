<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useData, withBase } from 'vitepress'

const { page } = useData()
// llms.mts mirrors every source page into the build, so the Markdown sits
// beside the HTML at the same relative path.
const markdownUrl = computed(() => withBase(`/${page.value.relativePath}`))
const canCopy = ref(false)
const status = ref('')

onMounted(() => {
  canCopy.value = typeof navigator !== 'undefined' && 'clipboard' in navigator
})

async function copy(): Promise<void> {
  try {
    const response = await fetch(markdownUrl.value)

    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`)
    }

    await navigator.clipboard.writeText(await response.text())
    status.value = 'Copied'
  } catch {
    status.value = 'Could not copy. Open the Markdown link instead.'
  }

  setTimeout(() => {
    status.value = ''
  }, 2000)
}
</script>

<template>
  <div class="page-actions">
    <a :href="markdownUrl" target="_self" type="text/markdown">View as Markdown</a>
    <button v-if="canCopy" type="button" @click="copy">
      {{ status === 'Copied' ? 'Copied' : 'Copy page' }}
    </button>
    <span class="visually-hidden" role="status" aria-live="polite">{{ status }}</span>
  </div>
</template>
