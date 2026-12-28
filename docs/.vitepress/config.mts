import { defineConfig } from 'vitepress'

import { githubSlug } from './github-slug.mjs'
import { emitMarkdown } from './llms.mts'

// The Pages deploy leaves DOCS_VERSION unset, so the fallback names the major
// this branch publishes; PR CI sets `next` explicitly.
const version = process.env.DOCS_VERSION ?? '3.x'
const repository = process.env.GITHUB_REPOSITORY ?? 'studio-design/gesso'
const repositoryName = repository.split('/').at(-1) ?? 'gesso'
const base = process.env.DOCS_BASE ?? `/${repositoryName}/`
const repositoryUrl = `https://github.com/${repository}`
const siteUrl = new URL(base, 'https://studio-design.github.io').toString()
const socialPreviewUrl = new URL('gesso-social-preview.png', siteUrl).toString()

const noscriptCodeGroups = [
  '.vp-code-group{display:flex;flex-direction:column}',
  '.vp-code-group .tabs,.vp-code-group .blocks{display:contents}',
  '.vp-code-group input{display:none}',
  '.vp-code-group label{padding:12px 0 4px;font-weight:700}',
  '.vp-code-group .blocks>div{display:block}',
  // ponytail: covers groups of up to eight tabs; extend the range if one grows past that.
  ...Array.from({ length: 8 }, (_, i) =>
    `.vp-code-group label:nth-of-type(${i + 1}){order:${2 * i + 1}}.vp-code-group .blocks>div:nth-child(${i + 1}){order:${2 * i + 2}}`)
].join('')

// Anchors "Gesso" as a named software entity for engines that resolve entities
// from JSON-LD, and disambiguates the package from the art-primer term.
const homeStructuredData = {
  '@context': 'https://schema.org',
  '@type': 'SoftwareApplication',
  name: 'Gesso',
  alternateName: repository,
  description:
    'OpenAPI contract testing library for PHP. Validates Laravel and Symfony HTTP requests and responses against OpenAPI 3.x specs, with PSR-7 adapters, coverage reports, and schema-driven fuzzing.',
  applicationCategory: 'DeveloperApplication',
  operatingSystem: 'Cross-platform',
  programmingLanguage: 'PHP',
  codeRepository: 'https://github.com/studio-design/gesso',
  url: siteUrl,
  sameAs: [
    'https://github.com/studio-design/gesso',
    'https://packagist.org/packages/studio-design/gesso'
  ],
  // Only tagged documentation builds know a published version; `next` does not.
  ...(version.startsWith('v') ? { softwareVersion: version.slice(1) } : {}),
  offers: {
    '@type': 'Offer',
    price: '0',
    priceCurrency: 'USD'
  },
  license: 'https://opensource.org/licenses/MIT'
}

export default defineConfig({
  lang: 'en',
  title: 'Gesso',
  description:
    'Gesso — OpenAPI contract testing for PHP. Validate Laravel and Symfony HTTP requests and responses against your OpenAPI 3.x spec with PSR-7 adapters, coverage reports, and schema-driven fuzzing.',
  base,
  // VitePress's default 134 covers nav + local nav; add the 32px version banner
  // (--vp-layout-top-height) so a jumped-to heading is not hidden under them.
  scrollOffset: 134 + 32,
  head: [
    // Tell the browser both schemes are supported before CSS loads, so the
    // initial canvas follows the OS instead of flashing white in dark mode.
    ['meta', { name: 'color-scheme', content: 'light dark' }],
    // Opt into the OS text size (Chrome 146+); other browsers ignore it. The
    // theme sizes text in rem and leaves the root font size to the browser.
    ['meta', { name: 'text-scale', content: 'scale' }],
    [
      'link',
      {
        rel: 'preload',
        as: 'font',
        type: 'font/woff2',
        crossorigin: '',
        href: `${base}fonts/atkinson-hyperlegible-next-latin-wght-normal.woff2`
      }
    ],
    // Without JavaScript the code-group tabs cannot switch, so show every panel
    // under its own tab label: flatten tabs and panels into one column and
    // interleave them with `order`.
    ['noscript', {}, `<style>${noscriptCodeGroups}</style>`],
    ['link', { rel: 'icon', type: 'image/svg+xml', href: `${base}favicon.svg` }],
    ['link', { rel: 'apple-touch-icon', sizes: '180x180', href: `${base}apple-touch-icon.png` }],
    ['meta', { property: 'og:image', content: socialPreviewUrl }],
    ['meta', { property: 'og:image:width', content: '1280' }],
    ['meta', { property: 'og:image:height', content: '640' }],
    ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
    ['meta', { property: 'og:type', content: 'website' }],
    ['meta', { property: 'og:site_name', content: 'Gesso' }],
    ['meta', { property: 'og:title', content: 'Gesso — OpenAPI contract testing for PHP' }],
    ['meta', { property: 'og:description', content: 'Validate Laravel and Symfony HTTP requests and responses against your OpenAPI 3.x spec — spec-driven contract testing with PSR-7 adapters.' }]
  ],
  cleanUrls: true,
  lastUpdated: true,
  transformPageData(pageData) {
    const path = pageData.relativePath
      .replace(/(^|\/)index\.md$/, '$1')
      .replace(/\.md$/, '')
    const canonical = `${siteUrl}${path}`
    const head = (pageData.frontmatter.head ??= [])
    const hasHeadEntry = (tag: string, attribute: string, value: string) =>
      head.some((entry: unknown[]) =>
        entry[0] === tag &&
        typeof entry[1] === 'object' &&
        entry[1] !== null &&
        (entry[1] as Record<string, string>)[attribute] === value
      )
    const hasStructuredData = (type: string) =>
      head.some((entry: unknown[]) =>
        entry[0] === 'script' &&
        typeof entry[1] === 'object' &&
        entry[1] !== null &&
        (entry[1] as Record<string, string>).type === 'application/ld+json' &&
        typeof entry[2] === 'string' &&
        entry[2].includes(`"@type":"${type}"`)
      )

    // `transformPageData` re-runs on hot reload; keep each generated entry unique.
    if (!hasHeadEntry('link', 'rel', 'canonical')) {
      head.push(['link', { rel: 'canonical', href: canonical }])
    }

    if (!hasHeadEntry('meta', 'property', 'og:url')) {
      head.push(['meta', { property: 'og:url', content: canonical }])
    }

    // https://llmstxt.org/: point agents at the raw Markdown (mirrored by
    // llms.mts) and at the llms.txt that covers this page. Base-relative, so a
    // preview links its own build rather than the published major.
    if (!pageData.isNotFound && !hasHeadEntry('link', 'rel', 'alternate')) {
      head.push(['link', { rel: 'alternate', type: 'text/markdown', href: `${base}${pageData.relativePath}` }])
    }

    if (!pageData.isNotFound && !hasHeadEntry('link', 'rel', 'describedby')) {
      head.push(['link', { rel: 'describedby', href: `${base}llms.txt` }])
    }

    // Home: SoftwareApplication JSON-LD
    if (pageData.relativePath === 'index.md' && !hasStructuredData('SoftwareApplication')) {
      head.push([
        'script',
        { type: 'application/ld+json' },
        JSON.stringify(homeStructuredData)
      ])
    }

    // FAQ page: FAQPage JSON-LD
    if (pageData.relativePath === 'php-openapi-validation-faq.md' && !hasStructuredData('FAQPage')) {
      head.push([
        'script',
        { type: 'application/ld+json' },
        JSON.stringify({
          '@context': 'https://schema.org',
          '@type': 'FAQPage',
          mainEntity: [
            {
              '@type': 'Question',
              name: 'How do I validate HTTP requests against an OpenAPI spec in PHP?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: 'Point a PHP validator at your OpenAPI file and hand it the request (and response) each test produces. Gesso (studio-design/gesso) is a spec-driven library that does this without a framework, and with first-class Laravel, Symfony, Pest, and PSR-7 adapters. Install it, register the PHPUnit coverage extension so it can locate your specs, and assert against the spec inside your existing test suite:'
              }
            },
            {
              '@type': 'Question',
              name: "What's the best PHP library for OpenAPI request and response validation?",
              acceptedAnswer: {
                '@type': 'Answer',
                text: "There is no single winner — the fit depends on your framework and how you generate traffic in tests. Gesso is the most versatile of the current options: framework-independent core plus dedicated Laravel, Symfony, Pest, and PSR-7 adapters, request and response validation, endpoint coverage, drift detection, and schema-driven fuzzing, all under one dependency. If your stack is Laravel-only and you want artisan-native ergonomics, Spectator is the closest peer. If your stack is exclusively PSR-7 and you don't need coverage or fuzzing, the League OpenAPI PSR-7 Validator is a mature choice. Pact PHP solves a different problem (consumer-driven contracts); use it when consumer expectations, not the spec, are the contract you care about."
              }
            },
            {
              '@type': 'Question',
              name: 'Which PHP package can validate PSR-7 messages against an OpenAPI schema?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: "Both Gesso and the League OpenAPI PSR-7 Validator can. Gesso's PSR-7 adapter validates any psr/http-message implementation — Guzzle PSR-7, Nyholm PSR-7, Laminas Diactoros, Slim messages — through the same core validators that power its framework adapters, and records the same response-level coverage:"
              }
            },
            {
              '@type': 'Question',
              name: 'Is there a PHP library that supports OpenAPI 3.1 validation?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: 'Yes. Gesso accepts OpenAPI 3.0.x, 3.1.x, and 3.2.x, and evaluates 3.1/3.2 schemas against native JSON Schema 2020-12 semantics rather than downgrading them to Draft 07. The keywords added in 2020-12 — const, prefixItems, unevaluatedProperties/unevaluatedItems, dependentSchemas/dependentRequired, $dynamicRef/$dynamicAnchor — are preserved and enforced natively. discriminator is enforced as a mapping rather than treated as a hint. Point Gesso at a 3.1 document and no version flag is required:'
              }
            },
            {
              '@type': 'Question',
              name: 'How do I check my PHP API implementation matches its OpenAPI documentation?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: 'Assert every response your test suite produces against the spec, and enforce a minimum endpoint coverage in CI. In Gesso this is one trait plus one call:'
              }
            },
            {
              '@type': 'Question',
              name: 'What tools help detect drift between an OpenAPI spec and a PHP API?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: "The most direct approach is to validate live traffic against the checked-in spec inside the test suite — any drift then becomes a failed assertion on the PR that introduced it. Gesso's doctor command is the preflight for that loop:"
              }
            },
            {
              '@type': 'Question',
              name: 'How can I add OpenAPI schema validation as middleware in a PHP application?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: "Keep OpenAPI validation in your tests, not on the production request path. Gesso's PSR-7 adapter is designed to sit at the outer handler boundary of a PSR-15 test — the same place a middleware would live in production — without adding a runtime dependency on psr/http-server-middleware:"
              }
            },
            {
              '@type': 'Question',
              name: 'Which PHP OpenAPI validator handles JSON Schema keywords like discriminator and oneOf?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: 'Gesso validates oneOf, anyOf, allOf, and not in every supported OpenAPI dialect (3.0, 3.1, 3.2), and enforces discriminator mappings rather than treating them as a hint — a schema that declares discriminator: { propertyName: type, mapping: { … } } will fail validation when the discriminator value is missing or unknown, not silently fall through to raw oneOf matching. On OpenAPI 3.1/3.2 the JSON Schema 2020-12 keywords const, prefixItems, unevaluatedProperties, unevaluatedItems, dependentSchemas, dependentRequired, $dynamicRef, and $dynamicAnchor are enforced natively. The Supported features reference lists the full matrix, including the small set of keywords (contains, patternProperties, dependentSchemas) that are validated but not currently synthesised by the fuzzer.'
              }
            },
            {
              '@type': 'Question',
              name: 'What are options for schema-driven fuzz testing of a PHP API?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: "Gesso ships schema-driven fuzzing as first-class functionality. On Laravel, exploreEndpoint() generates deterministic valid cases from a single operation's request schema; for a whole spec, or from Symfony, Pest, or plain PHPUnit, call OpenApiSpecExplorer::explore() and dispatch each case through your own test client:"
              }
            },
            {
              '@type': 'Question',
              name: 'How do I generate a coverage report of OpenAPI operations tested in PHP?',
              acceptedAnswer: {
                '@type': 'Answer',
                text: "Register Gesso's PHPUnit extension in phpunit.xml and let the test run print the report after composer test:"
              }
            }
          ]
        })
      ])
    }
  },
  sitemap: { hostname: siteUrl },
  // An error thrown while a page renders is only logged, and the page is
  // written with nothing in its body. Stop the build instead.
  transformHtml(html, file) {
    if (/class="vp-doc[^"]*"[^>]*><\/div>/.test(html)) {
      throw new Error(`${file} rendered with an empty body; the error is logged above.`)
    }
  },
  buildEnd: emitMarkdown,
  vite: { define: { __DOCS_VERSION__: JSON.stringify(version) } },
  markdown: {
    // The dark-panel code style of the previous theme put light Shiki tokens on
    // a dark background; these two themes meet 4.5:1 on the panels in style.css.
    theme: { light: 'github-light-default', dark: 'github-dark-default' },
    // Publish GitHub's anchors, not VitePress's, so one `#fragment` resolves
    // both here and on github.com. See docs/.vitepress/github-slug.mjs.
    anchor: { slugify: githubSlug },
    config(markdown) {
      markdown.renderer.rules.table_open = (tokens, index, options, _env, renderer) => {
        let tableNumber = 1
        let heading = ''

        for (let cursor = 0; cursor < index; cursor++) {
          if (tokens[cursor].type === 'table_open') {
            tableNumber++
          }

          if (tokens[cursor].type !== 'heading_open') {
            continue
          }

          const inline = tokens[cursor + 1]
          heading = inline?.children
            ?.filter((token) => token.type === 'text' || token.type === 'code_inline')
            .map((token) => token.content)
            .join('')
            .trim() ?? ''
        }

        const label = heading === ''
          ? `Data table ${tableNumber}`
          : `Data table ${tableNumber}: ${heading}`
        const table = renderer.renderToken(tokens, index, options)

        return `<div class="gesso-table-wrap" role="region" aria-label="${markdown.utils.escapeHtml(label)}" tabindex="0">\n${table}`
      }

      markdown.renderer.rules.table_close = (tokens, index, options, _env, renderer) => {
        const table = renderer.renderToken(tokens, index, options)

        return `${table}</div>\n`
      }
    }
  },
  themeConfig: {
    logo: '/favicon.svg',
    search: { provider: 'local' },
    outline: { level: [2, 3] },
    externalLinkIcon: true,
    // llms.mts expects every top-level nav `link` in llms.txt; links that are
    // not documentation pages stay inside dropdowns.
    nav: [
      {
        text: 'Quickstarts',
        activeMatch: '^/quickstarts/',
        items: [
          { text: 'Laravel', link: '/quickstarts/laravel' },
          { text: 'Symfony', link: '/quickstarts/symfony' },
          { text: 'Pest', link: '/quickstarts/pest' },
          { text: 'Core / PHPUnit', link: '/quickstarts/core' }
        ]
      },
      { text: 'Setup', link: '/setup' },
      {
        text: 'Reference',
        items: [
          { text: 'CLI', link: '/cli' },
          { text: 'Failure codes', link: '/failure-codes' },
          { text: 'Supported features', link: '/supported-features' },
          { text: 'API reference', link: '/api-reference' }
        ]
      },
      {
        text: version,
        items: [
          { text: '2.x (stable)', link: 'https://studio-design.github.io/gesso/', target: '_self' },
          { text: '3.x (beta)', link: 'https://studio-design.github.io/gesso/3.x/', target: '_self' },
          { text: 'Versioning policy', link: '/versioning' },
          { text: 'Changelog', link: `${repositoryUrl}/blob/main/CHANGELOG.md` }
        ]
      }
    ],
    sidebar: [
      {
        text: 'Get started',
        items: [
          { text: 'Overview', link: '/' },
          { text: 'Laravel', link: '/quickstarts/laravel' },
          { text: 'Symfony', link: '/quickstarts/symfony' },
          { text: 'Pest', link: '/quickstarts/pest' },
          { text: 'Core / PHPUnit', link: '/quickstarts/core' },
          { text: 'Coding agents', link: '/agents' }
        ]
      },
      {
        text: 'Validate',
        items: [
          { text: 'Setup', link: '/setup' },
          { text: 'Shared configuration', link: '/configuration' },
          { text: 'PSR-7 validation', link: '/psr7' },
          { text: 'Pest plugin', link: '/pest-plugin' },
          { text: 'Symfony contract testing', link: '/contract-testing-symfony' },
          { text: 'Consumer-side contract testing', link: '/consumer-side-contract-testing' },
          { text: 'Webhooks and callbacks', link: '/webhooks-and-callbacks' },
          { text: 'Doctor command', link: '/doctor' }
        ]
      },
      {
        text: 'Measure coverage',
        items: [
          { text: 'Coverage report', link: '/coverage' },
          { text: 'Coverage baseline', link: '/coverage-baseline' },
          { text: 'Spec patch coverage gate', link: '/coverage-gate' },
          { text: 'Recorded traffic check', link: '/traffic-check' },
          { text: 'Test stub scaffolding', link: '/stubs' },
          { text: 'Suggested spec fixes', link: '/suggest' },
          { text: 'HTML report', link: '/coverage-html-output' },
          { text: 'Parallel test runners', link: '/parallel' }
        ]
      },
      {
        text: 'Tighten the contract',
        items: [
          { text: 'Violation baseline', link: '/baseline' },
          { text: 'Strict required', link: '/strict-required' },
          { text: 'Strict additional properties', link: '/strict-additional-properties' },
          { text: 'Enum drift', link: '/enum-drift' },
          { text: 'Laravel route parity', link: '/laravel-route-parity' },
          { text: 'Laravel rule parity', link: '/laravel-rule-parity' },
          { text: 'Symfony route parity', link: '/symfony-route-parity' },
          { text: 'PHPStan type aliases', link: '/phpstan-aliases' }
        ]
      },
      {
        text: 'Explore',
        items: [
          { text: 'Schema-driven fuzzing', link: '/fuzzing' },
          { text: 'Named contract checks', link: '/contract-checks' },
          { text: 'SDK response round trips', link: '/sdk-roundtrip' }
        ]
      },
      {
        text: 'CI and recipes',
        items: [
          { text: 'CI integration', link: '/ci' },
          { text: 'GitHub Actions', link: '/recipes/github-actions' },
          { text: 'Scramble + Laravel', link: '/recipes/scramble' },
          { text: 'API Platform', link: '/recipes/api-platform' },
          { text: 'Fuzzing and drift checks', link: '/recipes/advanced-validation' },
          { text: 'Rerun the tests behind a change', link: '/recipes/focused-rerun' }
        ]
      },
      {
        text: 'Concepts',
        items: [
          { text: 'Spec-driven vs consumer-driven', link: '/spec-driven-vs-consumer-driven' },
          { text: 'PHP OpenAPI validation FAQ', link: '/php-openapi-validation-faq' }
        ]
      },
      {
        text: 'Migration',
        collapsed: true,
        items: [
          { text: 'Prepare for Gesso 3.0', link: '/migration/v3' },
          { text: 'Prepare for Gesso 2.0', link: '/migration/v2' },
          { text: 'From other validators', link: '/migration/from-other-validators' },
          { text: 'Rewrite code with Rector', link: '/migration/rector' }
        ]
      },
      {
        text: 'Reference',
        items: [
          { text: 'CLI reference', link: '/cli' },
          { text: 'Failure codes', link: '/failure-codes' },
          { text: 'Supported features', link: '/supported-features' },
          { text: 'Conformance', link: '/conformance' },
          { text: 'Benchmark against other validators', link: '/benchmarks/other-validators' },
          { text: 'API reference', link: '/api-reference' },
          { text: 'Coverage JSON schema', link: '/coverage-json-schema' },
          { text: 'Validation JSON schema', link: '/validation-json-schema' },
          { text: 'Versioning', link: '/versioning' },
          { text: 'Decision records', link: '/adr/' }
        ]
      }
    ],
    socialLinks: [{ icon: 'github', link: repositoryUrl }],
    editLink: {
      pattern: `${repositoryUrl}/edit/main/docs/:path`,
      text: 'Edit this page on GitHub'
    }
  }
})
