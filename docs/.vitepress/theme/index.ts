import type { Theme } from 'vitepress'
// The theme sets its own self-hosted fonts in style.css, so skip Inter.
import DefaultTheme from 'vitepress/theme-without-fonts'
import Layout from './Layout.vue'
import './style.css'

export default {
  extends: DefaultTheme,
  Layout
} satisfies Theme
