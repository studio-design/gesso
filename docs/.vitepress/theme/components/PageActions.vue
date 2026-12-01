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
  const text = fetch(markdownUrl.value).then((response) => {
    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`)
    }

    return response.text()
  })

  try {
    // Safari only allows a clipboard write that starts inside the click, so
    // hand it the pending text instead of awaiting the fetch first.
    if (typeof ClipboardItem !== 'undefined') {
      await navigator.clipboard.write([
        new ClipboardItem({ 'text/plain': text.then((body) => new Blob([body], { type: 'text/plain' })) })
      ])
    } else {
      await navigator.clipboard.writeText(await text)
    }

    status.value = 'Copied'
  } catch {
    status.value = 'Could not copy. Open the Markdown link instead.'
  }

  setTimeout(() => {
    status.value = ''
  }, 4000)
}
</script>

<template>
  <div class="page-actions">
    <a :href="markdownUrl" target="_self" type="text/markdown">View as Markdown</a>
    <button v-if="canCopy" type="button" @click="copy">Copy page</button>
    <span class="page-actions-status" role="status">{{ status }}</span>
  </div>
</template>
