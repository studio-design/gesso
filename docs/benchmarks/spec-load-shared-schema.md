# Shared schema spec load benchmark

Measured on 2026-12-16 with PHP 8.5.12 (ARM64, no opcache). "Before" is `main`
at 75489923, "after" is the change for issue #1019; both ran the same script.

The benchmark generates an OpenAPI 3.0.3 spec in which every operation returns
a list of the same `Pet` schema, and loads it cold, once as one bundled file
and once with the schema in a file of its own. The `{}` rows add one
unconstrained property (`"extension": {}`) to `Pet`. Two specs have nothing to
gain: in `distinct` every operation has an inline schema of its own with eight
properties, and `small` uses a schema of two properties five times. Each run
takes the median of five loads; the table shows the median of nine runs per
revision, interleaved.

| Uses × properties | Spec | Time before (ms) | after | Peak before (MiB) | after | Retained before (MiB) | after |
|---:|---|---:|---:|---:|---:|---:|---:|
| 1,000 × 128 | bundled | 28.90 | 15.27 | 8.92 | 8.92 | 3.21 | 3.21 |
| 1,000 × 128 | split | 25.74 | 12.73 | 8.78 | 8.78 | 3.14 | 3.14 |
| 1,000 × 128 | bundled, `{}` | 33.33 | 18.01 | 21.43 | 9.66 | 15.27 | 3.44 |
| 1,000 × 128 | split, `{}` | 31.68 | 15.53 | 21.27 | 9.52 | 15.20 | 3.44 |
| 100 × 128 | bundled | 2.93 | 1.61 | 1.10 | 1.10 | 0.46 | 0.46 |
| 100 × 128 | split | 2.54 | 1.24 | 0.97 | 0.97 | 0.39 | 0.39 |
| 100 × 128 | bundled, `{}` | 3.18 | 1.81 | 2.37 | 1.19 | 1.65 | 0.42 |
| 100 × 128 | split, `{}` | 2.94 | 1.50 | 2.22 | 1.06 | 1.59 | 0.42 |
| 1,000 × 2 | bundled | 14.83 | 15.37 | 8.72 | 8.72 | 3.07 | 3.07 |
| 1,000 × 2 | split | 12.32 | 12.16 | 8.70 | 8.70 | 3.06 | 3.06 |
| 1,000 × 2 | bundled, `{}` | 16.16 | 16.22 | 9.80 | 9.80 | 3.72 | 3.72 |
| 1,000 × 2 | split, `{}` | 13.06 | 13.17 | 9.78 | 9.78 | 3.72 | 3.72 |
| 1,000 × 8 | distinct | 23.83 | 22.38 | 18.24 | 18.49 | 8.92 | 8.92 |
| 5 × 2 | small | 0.10 | 0.10 | 0.08 | 0.08 | 0.02 | 0.02 |

After resolving references, the loader walks the document once more to settle
which empty objects stay objects. It walked a schema again at every use, and a
`{}` among the properties left a property table of its own at each. A property
map (or another map of names) with at least four entries is now walked once
and shared by its uses. Smaller maps are walked as before, because looking one
up costs about as much.

The rows at 1,000 × 2, `distinct` and `small` take the path with nothing to
reuse, and their differences, from -6% to +4%, are noise. In a separate run of
60 to 80 interleaved processes per revision, `distinct` differed from `main` by
1.9% where `main` differed from itself by 1.8%, and the petstore fixtures by at
most 0.2%. The 0.25 MiB that `distinct` adds to the peak are the maps
remembered during the load; they are released when it ends.

The worst case is a spec whose schemas all have the same property names and
differ only in the last one, so that every comparison runs to the end and
fails. The second walk then takes about 20% longer, and the load 3% (1,000
schemas of 8 properties) to 5% (200 of 64).

The script prints a digest of the resolved `paths`. It was the same for the
bundled and the split layout and on both revisions.

Reproduce locally:

```bash
php benchmarks/spec-load-shared-schema.php 1000 128
php benchmarks/spec-load-shared-schema.php 1000 2
php benchmarks/spec-load-shared-schema.php 100 128
```

The arguments are the number of operations and the number of properties. This
is a focused benchmark of the loader, not of a test run.
