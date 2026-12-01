<script setup lang="ts">
import { withBase } from 'vitepress'
import DefaultTheme, { useSidebar } from 'vitepress/theme-without-fonts'
import PageActions from './components/PageActions.vue'

declare const __DOCS_VERSION__: string

const { Layout } = DefaultTheme
const { hasSidebar } = useSidebar()
const docsVersion = __DOCS_VERSION__
const repositoryUrl = 'https://github.com/studio-design/gesso'
</script>

<template>
  <Layout>
    <template #layout-top>
      <div
        class="version-banner"
        :class="{ 'is-next': docsVersion === 'next' }"
        role="note"
        aria-label="Documentation version"
      >
        <span>Documentation version: <strong>{{ docsVersion }}</strong></span>
        <span v-if="docsVersion === 'next'" class="version-banner-note">development documentation</span>
      </div>
    </template>
    <template #doc-before>
      <PageActions />
    </template>
    <template #layout-bottom>
      <div class="gesso-site-footer-frame" :class="{ 'has-sidebar': hasSidebar }">
        <footer class="gesso-site-footer" aria-label="Site information">
          <p>
            Gesso is MIT licensed.
            <a :href="repositoryUrl">Source on GitHub</a> ·
            <a href="https://packagist.org/packages/studio-design/gesso">Packagist</a>
          </p>
          <p>
            For AI agents:
            <a :href="withBase('/llms.txt')" target="_self">llms.txt</a> ·
            <a :href="withBase('/llms-full.txt')" target="_self">llms-full.txt</a> ·
            every page is also served as Markdown at its URL plus <code>.md</code>
            (<code>index.md</code> for a URL ending in <code>/</code>).
          </p>
        </footer>
      </div>
    </template>
  </Layout>
</template>
