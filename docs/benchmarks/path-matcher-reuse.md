# Path matcher reuse benchmark

Measured on 2026-11-11 with PHP 8.5.5 (ARM64, `pcre.jit` off, no opcache). Each
result is the median of five rounds with 2,000 iterations per round.

The benchmark times one operation lookup for one request, the way the Laravel
trait's credential injection performs it. "Before" compiles an
`OpenApiPathMatcher` and derives the spec's server base paths on every
request; "after" reuses both for as long as the spec stays cached.

| Paths | Spec | Before (µs) | After (µs) |
|---:|---|---:|---:|
| 276 | no `servers` | 587.9 | 10.3 |
| 276 | root `servers` base path | 915.4 | 21.7 |
| 86 | no `servers` | 173.5 | 3.5 |
| 86 | root `servers` base path | 237.3 | 7.3 |
| 20 | no `servers` | 38.5 | 1.2 |
| 20 | root `servers` base path | 48.9 | 2.7 |

Deriving the server base paths alone accounts for 144.9 µs (no `servers`) and
467.3 µs (root base path) of the 276-path "before" figures; the rest is
compiling the templates. What remains "after" is building the memo key from
the spec's path list and the match itself; the Laravel trait no longer builds it
(see below).

The request and response validators pay the same "before" cost once per test
case and spec rather than once per request, because they are rebuilt for every
test case; they now share the same compiled matcher.

## Laravel trait lookups (#1010)

Measured on 2026-12-16 with PHP 8.5.12 (ARM64, `pcre.jit` off, no opcache):
medians of five alternating runs per side of 300 iterations, "main" being
75489923. The trait now asks the spec for its compiled matcher by name instead
of listing every path to build the memo key. "Credential lookup" is the
operation lookup before `actingAs()` credentials are applied; "attribute skip"
the one for `#[SkipOpenApi]`.

| Paths | Spec | Credential lookup, main (µs) | after (µs) | Attribute skip, main (µs) | after (µs) |
|---:|---|---:|---:|---:|---:|
| 20 | no `servers` | 5.6 | 4.6 | 4.2 | 3.3 |
| 20 | root `servers` base path | 6.8 | 5.4 | 5.3 | 4.0 |
| 100 | no `servers` | 8.6 | 4.8 | 7.2 | 3.2 |
| 100 | root `servers` base path | 12.6 | 5.8 | 11.1 | 4.3 |
| 1,000 | no `servers` | 44.3 | 4.8 | 43.6 | 3.3 |
| 1,000 | root `servers` base path | 78.7 | 10.4 | 77.9 | 9.2 |
| 4,000 | no `servers` | 161.9 | 4.7 | 162.8 | 3.2 |
| 4,000 | root `servers` base path | 295.6 | 24.0 | 295.3 | 22.6 |

With a root base path the match itself still grows with the number of paths.

Reproduce locally:

```bash
php benchmarks/path-matcher-reuse.php 276 2000
```

The generated spec mixes literal, one-parameter, and two-parameter templates
with one or two operations each. This is a focused microbenchmark of the
lookup, not an HTTP adapter benchmark.
