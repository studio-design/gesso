# Changelog

All notable changes to this project will be documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

This project follows [Semantic Versioning 2.0](https://semver.org/). Anything
not marked `@internal` is covered by SemVer for the entire v1.x line; see the
[Versioning and support policy](README.md#versioning-and-support-policy) in
the README for the full surface contract.

## Unreleased

## [3.0.0-beta.9](https://github.com/studio-design/gesso/compare/v3.0.0-beta.8...v3.0.0-beta.9) (2027-01-02)


### ⚠ BREAKING CHANGES

* **coverage:** explore and count sdk responses declared only with */* ([#1243](https://github.com/studio-design/gesso/issues/1243))
* **validation:** fail a json content type that the document does not declare ([#1231](https://github.com/studio-design/gesso/issues/1231))
* **validation:** match media type keys that carry parameters ([#1229](https://github.com/studio-design/gesso/issues/1229))
* **symfony:** validate every exchange by default ([#1225](https://github.com/studio-design/gesso/issues/1225))
* **laravel:** validate every request and response by default ([#1221](https://github.com/studio-design/gesso/issues/1221))

### Features

* **config:** use the openapi document in the project root when none is set ([#1242](https://github.com/studio-design/gesso/issues/1242)) ([40949f2](https://github.com/studio-design/gesso/commit/40949f2af31cee7b16ae75e0768cb6048b27f6bb))
* **coverage:** explore and count sdk responses declared only with */* ([#1243](https://github.com/studio-design/gesso/issues/1243)) ([26e52ce](https://github.com/studio-design/gesso/commit/26e52cedc56d75cf339253b07eb8a6b606b425fc))
* **coverage:** report operations that cannot be validated ([#1236](https://github.com/studio-design/gesso/issues/1236)) ([f00953a](https://github.com/studio-design/gesso/commit/f00953a26bca23fdc0de3fdd06aa412861d0f039))
* **laravel:** configure the spec loader from gesso.php without the phpunit extension ([#1217](https://github.com/studio-design/gesso/issues/1217)) ([84e0a53](https://github.com/studio-design/gesso/commit/84e0a53e8b97e07b5d1ea2c7dd2e018499da7730))
* **laravel:** ship an agent skill that laravel boost installs ([#1195](https://github.com/studio-design/gesso/issues/1195)) ([fd13359](https://github.com/studio-design/gesso/commit/fd133593ae0233aa0b26d8b6115cddc22c0e916a))
* **laravel:** validate every request and response by default ([#1221](https://github.com/studio-design/gesso/issues/1221)) ([096ff6c](https://github.com/studio-design/gesso/commit/096ff6c2784e7d87b4e89829f63b613ccf5660f7))
* **spec:** confine an unresolvable $ref to the operations that reach it ([#1235](https://github.com/studio-design/gesso/issues/1235)) ([8a619f8](https://github.com/studio-design/gesso/commit/8a619f873f2678b3a69a10a293ed8173bbe4ac77))
* **symfony:** validate every exchange by default ([#1225](https://github.com/studio-design/gesso/issues/1225)) ([fff3a04](https://github.com/studio-design/gesso/commit/fff3a04dddc93eeec5fbc39730dfe0a7b8886cc9))
* **validation:** fail a json content type that the document does not declare ([#1231](https://github.com/studio-design/gesso/issues/1231)) ([7258722](https://github.com/studio-design/gesso/commit/725872230375214783af1afc71f4b31ea955679b))


### Bug Fixes

* **cli:** keep doctor within the default memory limit on large specs ([#1222](https://github.com/studio-design/gesso/issues/1222)) ([6e0c22a](https://github.com/studio-design/gesso/commit/6e0c22a6196d2d6466db67add0adb66e2bb6f832))
* **config:** name the 3.0 settings in messages and docs ([#1200](https://github.com/studio-design/gesso/issues/1200)) ([1ae0076](https://github.com/studio-design/gesso/commit/1ae007613247f490c2225cbab2d628488417a649))
* **contract:** let contract checks run with automatic validation on ([#1219](https://github.com/studio-design/gesso/issues/1219)) ([a36a9d7](https://github.com/studio-design/gesso/commit/a36a9d73bb4e23c63b31354e5720290bb55aa4d1))
* **coverage:** let a threshold of 100 fail when one row is missing ([#1199](https://github.com/studio-design/gesso/issues/1199)) ([f2a6b28](https://github.com/studio-design/gesso/commit/f2a6b28180fdcd097d136cdbe13fa6d519ff14f9))
* **coverage:** say when a parallel run leaves the gates unevaluated ([#1228](https://github.com/studio-design/gesso/issues/1228)) ([4910bd6](https://github.com/studio-design/gesso/commit/4910bd6001ee935ec669a2fbc597548538b44738))
* **diagnostics:** redact sensitive JSON fields in curl reproductions ([#1224](https://github.com/studio-design/gesso/issues/1224)) ([9bb76b3](https://github.com/studio-design/gesso/commit/9bb76b3d9f2287524e438c9305346282655c1b0b))
* **examples:** verify Scramble failures with single-line agent JSON ([#1223](https://github.com/studio-design/gesso/issues/1223)) ([288b698](https://github.com/studio-design/gesso/commit/288b6989f1eb3f98b3d382aee5779196614b80d2))
* **laravel:** report advisory warnings instead of throwing them ([#1186](https://github.com/studio-design/gesso/issues/1186)) ([441684e](https://github.com/studio-design/gesso/commit/441684e817c2db087b535696ba171a9ef9df775f))
* **spec:** confine an invalid path template to its own requests ([#1232](https://github.com/studio-design/gesso/issues/1232)) ([0b48ef1](https://github.com/studio-design/gesso/commit/0b48ef1a326a8c2bcf5667c07b10f3925a527fb7))
* **spec:** name $schema when a schema's own dialect is unsupported ([#1198](https://github.com/studio-design/gesso/issues/1198)) ([7ff32eb](https://github.com/studio-design/gesso/commit/7ff32ebb4fa181eaf17bdd13f150963dd408bad1))
* **spec:** name the phpunit extension when no base path is configured ([#1184](https://github.com/studio-design/gesso/issues/1184)) ([e59cc8c](https://github.com/studio-design/gesso/commit/e59cc8c2ae874381d566851b340052d171ad1e50))
* **spec:** treat the value of a specification extension as data ([#1233](https://github.com/studio-design/gesso/issues/1233)) ([94ae527](https://github.com/studio-design/gesso/commit/94ae527dbf0e520c114885f3c3b2f36e22875d53))
* **validation:** accept the names of the openapi format registry ([#1185](https://github.com/studio-design/gesso/issues/1185)) ([6c5d5dd](https://github.com/studio-design/gesso/commit/6c5d5ddbd0b4a4a53c6d146cea7f72e08e27be4e))
* **validation:** find the operation when two paths differ only in a parameter name ([#1193](https://github.com/studio-design/gesso/issues/1193)) ([a84efca](https://github.com/studio-design/gesso/commit/a84efca5e0e6193d59932e9059b32ec21b2618bb))
* **validation:** match media type keys that carry parameters ([#1229](https://github.com/studio-design/gesso/issues/1229)) ([f9471d3](https://github.com/studio-design/gesso/commit/f9471d325cb7181d8838583c41e6ca5da9f1f9f1))


### Performance Improvements

* **spec:** do not load the case generator to configure the loader ([#1203](https://github.com/studio-design/gesso/issues/1203)) ([6c50d4c](https://github.com/studio-design/gesso/commit/6c50d4c8543fb2bacfc74dc4af35365f936593bd))
* **spec:** keep decoded yaml documents between processes ([#1237](https://github.com/studio-design/gesso/issues/1237)) ([b249af0](https://github.com/studio-design/gesso/commit/b249af0aad4c6923dbf24c4759b668d3e89b76ee))
* **spec:** load large documents faster and with less memory ([#1194](https://github.com/studio-design/gesso/issues/1194)) ([31d2f63](https://github.com/studio-design/gesso/commit/31d2f636c3d492bbc7ac259470f566eee33f4922))

## [3.0.0-beta.8](https://github.com/studio-design/gesso/compare/v3.0.0-beta.7...v3.0.0-beta.8) (2026-12-28)


### Bug Fixes

* **cli:** move the nested keys of config/gesso.php in config:migrate ([#1172](https://github.com/studio-design/gesso/issues/1172)) ([c2b987d](https://github.com/studio-design/gesso/commit/c2b987d771bd89c89d4d7c6acf1534ff53365016))
* **doctor:** recognise enum components copied into a dereferenced document ([#1174](https://github.com/studio-design/gesso/issues/1174)) ([4c5a49f](https://github.com/studio-design/gesso/commit/4c5a49fb08a098dc3490ead751232894c2f25141))

## [3.0.0-beta.7](https://github.com/studio-design/gesso/compare/v3.0.0-beta.6...v3.0.0-beta.7) (2026-12-25)


### ⚠ BREAKING CHANGES

* **config:** derive spec names from spec.default and drop the front fallback ([#1154](https://github.com/studio-design/gesso/issues/1154))
* **coverage:** fail the run on a missed min_coverage by default ([#1153](https://github.com/studio-design/gesso/issues/1153))
* **validation:** validate 5xx responses by default ([#1152](https://github.com/studio-design/gesso/issues/1152))
* **versioning:** promise sidecar reads only to the version that wrote them ([#1151](https://github.com/studio-design/gesso/issues/1151))
* **versioning:** stop covering constructors of objects gesso creates ([#1150](https://github.com/studio-design/gesso/issues/1150))
* **versioning:** mark surfaces no stable release shipped as experimental ([#1149](https://github.com/studio-design/gesso/issues/1149))
* **coverage:** report a response that only violated its schema as violated ([#1147](https://github.com/studio-design/gesso/issues/1147))
* **psr7:** read the configured skip lists in the psr-7 validator ([#1146](https://github.com/studio-design/gesso/issues/1146))

### Features

* **cli:** give configuration, file and baseline failures a failure code ([#1127](https://github.com/studio-design/gesso/issues/1127)) ([e358319](https://github.com/studio-design/gesso/commit/e3583194ec03572e65acdf7c921bba6ee83dbd39))
* **cli:** give enum drift, traffic and parity findings a failure code ([#1129](https://github.com/studio-design/gesso/issues/1129)) ([24b135c](https://github.com/studio-design/gesso/commit/24b135c0124092554d4091bd55ce96841ac184dd))
* **cli:** name the failing target and constraint in fuzz export diagnostics ([#1124](https://github.com/studio-design/gesso/issues/1124)) ([c4eb631](https://github.com/studio-design/gesso/commit/c4eb6315744f7ddcf77d3cd441f024e45e69bdb8))
* **config:** derive spec names from spec.default and drop the front fallback ([#1154](https://github.com/studio-design/gesso/issues/1154)) ([3a29294](https://github.com/studio-design/gesso/commit/3a29294261b48ab2b1b9aaf038dae5c999f607d7))
* **coverage:** fail the run on a missed min_coverage by default ([#1153](https://github.com/studio-design/gesso/issues/1153)) ([7b7fced](https://github.com/studio-design/gesso/commit/7b7fceda3f94f794d155f6b33796094fcc9c6b71))
* **coverage:** report a response that only violated its schema as violated ([#1147](https://github.com/studio-design/gesso/issues/1147)) ([1b64d44](https://github.com/studio-design/gesso/commit/1b64d44644adc64593dac0a4a1a51dbe12fdb2cb))
* **diagnostics:** give unmet invalid expectations and framework command errors a failure code ([#1131](https://github.com/studio-design/gesso/issues/1131)) ([426e756](https://github.com/studio-design/gesso/commit/426e7564630dbe8f61adfb8653f318c32a437675))
* **diagnostics:** name missing and unexpected properties in the validation json ([#1119](https://github.com/studio-design/gesso/issues/1119)) ([1586407](https://github.com/studio-design/gesso/commit/1586407a0cf637e62a675357dd19e5135ad92d37))
* **fuzz:** export the wire values of generated request headers ([#1117](https://github.com/studio-design/gesso/issues/1117)) ([9bbd051](https://github.com/studio-design/gesso/commit/9bbd051f618a88c33ed14451d8a0e889b5187ef1))
* **fuzz:** generate cases for recursive schemas ([#1162](https://github.com/studio-design/gesso/issues/1162)) ([255e69d](https://github.com/studio-design/gesso/commit/255e69d9b75d4b2a5709171c3b348ad0407ade08))
* **fuzz:** name the broken input and constraint in exported negative cases ([#1126](https://github.com/studio-design/gesso/issues/1126)) ([dc24076](https://github.com/studio-design/gesso/commit/dc24076ddc0b49c6c2b4f54d4f9fc61caf2d4bba))
* **spec:** support recursive schemas ([#1158](https://github.com/studio-design/gesso/issues/1158)) ([fc91976](https://github.com/studio-design/gesso/commit/fc9197668c318817f5c12ee7fbc0cc0b49f90d6f))
* **validation:** put code, location and reason first in the agent failure text ([#1115](https://github.com/studio-design/gesso/issues/1115)) ([c26e353](https://github.com/studio-design/gesso/commit/c26e35330f66c13290b28f5c02ac96969944f33c))
* **validation:** validate 5xx responses by default ([#1152](https://github.com/studio-design/gesso/issues/1152)) ([48182f6](https://github.com/studio-design/gesso/commit/48182f6d88b090c3433fa35410cf9c89d42a4ed9))


### Bug Fixes

* **adapters:** give laravel and symfony json parse failures a failure code ([#1116](https://github.com/studio-design/gesso/issues/1116)) ([39661aa](https://github.com/studio-design/gesso/commit/39661aa623f9f6b895f2576a33ac6717dbc03539))
* **cli:** do not report a renamed oneOf alternative as a change in coverage:gate ([#1161](https://github.com/studio-design/gesso/issues/1161)) ([6ca0f3e](https://github.com/studio-design/gesso/commit/6ca0f3ea0ebae308a5a6d92059f3a25a49d36078))
* **cli:** report a change beside binary example data in coverage:gate ([#1157](https://github.com/studio-design/gesso/issues/1157)) ([33cde99](https://github.com/studio-design/gesso/commit/33cde9961bf78f971aa1a1c53cc1e193c448ec0d))
* **fuzz:** escape property names in negative case pointers ([#1123](https://github.com/studio-design/gesso/issues/1123)) ([4f2b2b8](https://github.com/studio-design/gesso/commit/4f2b2b8a7adc2eda40bdbc84b6c1708fe05ef675))
* **fuzz:** keep a form body negative case only when it breaks its target constraint ([#1125](https://github.com/studio-design/gesso/issues/1125)) ([83b7e97](https://github.com/studio-design/gesso/commit/83b7e976d304cc206fc2e0dab6b9ee9f5d38739b))
* **psr7:** read the configured skip lists in the psr-7 validator ([#1146](https://github.com/studio-design/gesso/issues/1146)) ([68af003](https://github.com/studio-design/gesso/commit/68af0035a9b056e008463b6b5d2d9d056ead2c53))
* **validation:** report instance and schema pointers as rfc 6901 without percent-encoding ([#1128](https://github.com/studio-design/gesso/issues/1128)) ([4bc80c3](https://github.com/studio-design/gesso/commit/4bc80c3e0644db0b36e438b7d0e9c06f01facae3))


### Documentation

* **versioning:** mark surfaces no stable release shipped as experimental ([#1149](https://github.com/studio-design/gesso/issues/1149)) ([3e4e924](https://github.com/studio-design/gesso/commit/3e4e924c69bdebcc33a8886f1da296e9950dbd35))
* **versioning:** promise sidecar reads only to the version that wrote them ([#1151](https://github.com/studio-design/gesso/issues/1151)) ([9eb0604](https://github.com/studio-design/gesso/commit/9eb06043277c7d04c03eab3c157d6712e79c1f77))
* **versioning:** stop covering constructors of objects gesso creates ([#1150](https://github.com/studio-design/gesso/issues/1150)) ([39050bc](https://github.com/studio-design/gesso/commit/39050bc8c33416ee3879dba98ca854cd2b8a2310))

## [3.0.0-beta.6](https://github.com/studio-design/gesso/compare/v3.0.0-beta.5...v3.0.0-beta.6) (2026-12-22)


### Features

* **baseline:** apply the violation baseline and coverage inside process-isolated tests on phpunit 13.4+ ([#1097](https://github.com/studio-design/gesso/issues/1097)) ([bdbd8e0](https://github.com/studio-design/gesso/commit/bdbd8e06790d682e7ad93bf592d0ed40aa9f88ce))
* **cli:** add gesso suggest to write spec fixes as an openapi overlay ([#1108](https://github.com/studio-design/gesso/issues/1108)) ([57c036f](https://github.com/studio-design/gesso/commit/57c036f2b903d14859408bbd135ad5f79127ddfd))
* **cli:** add phpstan:aliases to write phpstan type aliases from schemas ([#1092](https://github.com/studio-design/gesso/issues/1092)) ([3c17f22](https://github.com/studio-design/gesso/commit/3c17f2227e270da14636200c8082f5f91c198232))
* **cli:** add traffic:check against the base-branch spec ([#1096](https://github.com/studio-design/gesso/issues/1096)) ([c4a4625](https://github.com/studio-design/gesso/commit/c4a46254e578e2e0da97bafa0e2cbe2770b19083))
* **cli:** export a subset of fuzz cases by operation id ([#1073](https://github.com/studio-design/gesso/issues/1073)) ([2846197](https://github.com/studio-design/gesso/commit/2846197af9c46d0a2fa8175c95f12a81eac32c8c))
* **cli:** fall back to schema examples for gesso stubs request data ([#1072](https://github.com/studio-design/gesso/issues/1072)) ([2787441](https://github.com/studio-design/gesso/commit/278744169a5f9a21673e7434bc6fe61076b2fae2))
* **cli:** merge open-object allof branches and union anyof in phpstan aliases ([#1094](https://github.com/studio-design/gesso/issues/1094)) ([f47dd1c](https://github.com/studio-design/gesso/commit/f47dd1c6dc37630b08f089a68f6055e24d8e56ae))
* **cli:** say why coverage:gate puts a response in scope ([#1070](https://github.com/studio-design/gesso/issues/1070)) ([b25fce0](https://github.com/studio-design/gesso/commit/b25fce0b7cfe5ac62fc198808809914cde32ce1a))
* **contract:** add an object-level authorization check ([#1088](https://github.com/studio-design/gesso/issues/1088)) ([b47a0c0](https://github.com/studio-design/gesso/commit/b47a0c015fa7d3783736cd48eff0e0bfbf3e1e5a))
* **coverage:** budget array and property proofs and try format samples ([#1102](https://github.com/studio-design/gesso/issues/1102)) ([24a5986](https://github.com/studio-design/gesso/commit/24a5986737f9647efa1c60daf16ca72348f4dc2e))
* **coverage:** detect reports collected against a different spec in coverage:gate ([#1085](https://github.com/studio-design/gesso/issues/1085)) ([da0642d](https://github.com/studio-design/gesso/commit/da0642d8ca3100cd2756d2839ba0ee66dfea3dad))
* **coverage:** gate on unconstrained responses ([#1075](https://github.com/studio-design/gesso/issues/1075)) ([9e5d1b6](https://github.com/studio-design/gesso/commit/9e5d1b6e0ccf14f833b1df695db8b70a522b9f40))
* **coverage:** let coverage:gate require direct validation of changed responses ([#1083](https://github.com/studio-design/gesso/issues/1083)) ([4de8f30](https://github.com/studio-design/gesso/commit/4de8f3062c4718a152e3c552c0d5bcb13b627857))
* **coverage:** list strict findings in the coverage json report ([#1091](https://github.com/studio-design/gesso/issues/1091)) ([416b16a](https://github.com/studio-design/gesso/commit/416b16adb3c7a0e611d3ffaca9517a2ead0668e1))
* **coverage:** record enum values as a schema-branch kind ([#1099](https://github.com/studio-design/gesso/issues/1099)) ([17b99b7](https://github.com/studio-design/gesso/commit/17b99b7d385db499ef2f46e754947074bcf6f072))
* **coverage:** record oneof and anyof branches as schema-branch kinds ([#1101](https://github.com/studio-design/gesso/issues/1101)) ([0a55f8a](https://github.com/studio-design/gesso/commit/0a55f8aafc136cb495d2c6642282d7eea112b723))
* **coverage:** record validated exchanges to a traffic directory ([#1093](https://github.com/studio-design/gesso/issues/1093)) ([9b19813](https://github.com/studio-design/gesso/commit/9b19813b85faa4227d54f7d347f2f1d0a2ee3810))
* **coverage:** retry a property proof on a later object with other keys ([#1103](https://github.com/studio-design/gesso/issues/1103)) ([b55d1fc](https://github.com/studio-design/gesso/commit/b55d1fc623ed61f47b0a2fed8e17299ee7fb5469))
* **fuzz:** generate anchored sequences of fixed-width character classes ([#1076](https://github.com/studio-design/gesso/issues/1076)) ([a8fa826](https://github.com/studio-design/gesso/commit/a8fa8269ea1e11d8b33f1cca55589aeb4a1ec812))
* **fuzz:** write a reduced failing case out as a regression test ([#1090](https://github.com/studio-design/gesso/issues/1090)) ([653606a](https://github.com/studio-design/gesso/commit/653606a57b035f5b14e073601e1e42758d64f384))
* **laravel:** add --fail-on-ambiguous to gesso:routes ([#1069](https://github.com/studio-design/gesso/issues/1069)) ([57e6adf](https://github.com/studio-design/gesso/commit/57e6adf709b18c38ca4f1701a42183cf2c561a3e))
* **laravel:** add gesso:rules to compare formrequest rules with request schemas ([#1109](https://github.com/studio-design/gesso/issues/1109)) ([11c0f7c](https://github.com/studio-design/gesso/commit/11c0f7c54c5f85a7514aadd5fec53009caa0ebf2))
* **laravel:** add the core comparison for formrequest rule parity ([#1084](https://github.com/studio-design/gesso/issues/1084)) ([0890650](https://github.com/studio-design/gesso/commit/089065033920cd1a37b95707f7c6ff1d902d0e1e))
* **laravel:** baseline known gesso:rules mismatches ([#1110](https://github.com/studio-design/gesso/issues/1110)) ([fe0c729](https://github.com/studio-design/gesso/commit/fe0c72995237b47dfce5249f3c2ac73797415b90))
* **laravel:** flag spec-valid requests that a structural validation rule rejects ([#1087](https://github.com/studio-design/gesso/issues/1087)) ([0cd8375](https://github.com/studio-design/gesso/commit/0cd837553f3f6e6bbfd776022dbf3c1135d29296))
* **phpunit:** map validated response tuples to focused test reruns ([#1098](https://github.com/studio-design/gesso/issues/1098)) ([4e22396](https://github.com/studio-design/gesso/commit/4e22396f94a553cfec3cec98016498b2002b05e5))
* **symfony:** compare registered routes with spec operations ([#1086](https://github.com/studio-design/gesso/issues/1086)) ([65d9210](https://github.com/studio-design/gesso/commit/65d9210531c62635e9ccabb4e2db5c0a610e3a2e))
* **symfony:** validate every kernel exchange automatically ([#1095](https://github.com/studio-design/gesso/issues/1095)) ([9fdc04c](https://github.com/studio-design/gesso/commit/9fdc04cca8243c20d662057f23ca865df2d9aca5))
* **validation:** add spec, matched method and schema_origin to the validation json ([#1089](https://github.com/studio-design/gesso/issues/1089)) ([d76ba21](https://github.com/studio-design/gesso/commit/d76ba217a27a5c49e4cde4139862a12ae0c3874e))
* **validation:** make the shared parsed-schema cache budget configurable ([#1082](https://github.com/studio-design/gesso/issues/1082)) ([de3905b](https://github.com/studio-design/gesso/commit/de3905b8dcf9ec229b7583c4db33995001964144))
* **validation:** report where a failing schema was declared ([#1100](https://github.com/studio-design/gesso/issues/1100)) ([3ca546b](https://github.com/studio-design/gesso/commit/3ca546bba0a3da9996634e803dda29bf3e879d37))


### Bug Fixes

* **laravel:** compare invokable controllers and required fields in gesso:rules ([#1112](https://github.com/studio-design/gesso/issues/1112)) ([df9dd20](https://github.com/studio-design/gesso/commit/df9dd205620297ae9ca97495b0b80c21c1aa5321))
* **phpunit:** list process-isolated tests in the test index ([#1111](https://github.com/studio-design/gesso/issues/1111)) ([4553a9c](https://github.com/studio-design/gesso/commit/4553a9c39e9f9d193a2f52309a453e4c0e04923c))

## [3.0.0-beta.5](https://github.com/studio-design/gesso/compare/v3.0.0-beta.4...v3.0.0-beta.5) (2026-12-17)


### ⚠ BREAKING CHANGES

* **coverage:** remove the static OpenApiCoverageTracker record and query methods ([#1067](https://github.com/studio-design/gesso/issues/1067))
* **validation:** type the validators' body parameter as DecodedBody ([#1065](https://github.com/studio-design/gesso/issues/1065))
* **pest:** remove toMatchOpenApiResponseSchema and toMatchOpenApiRequestSchema ([#1064](https://github.com/studio-design/gesso/issues/1064))
* **validation:** require issues in OpenApiValidationResult::failure() ([#1063](https://github.com/studio-design/gesso/issues/1063))

### Bug Fixes

* **cli:** leave the suite's spec loader as it was after an in-process CLI or Artisan command ([#1046](https://github.com/studio-design/gesso/issues/1046)) ([08affe6](https://github.com/studio-design/gesso/commit/08affe6f38f53c67e2d703882ee669a635d4e580))
* **coverage:** keep tracker observations and deprecation counts under static backup ([#1068](https://github.com/studio-design/gesso/issues/1068)) ([6368771](https://github.com/studio-design/gesso/commit/63687716b1852b5b99b4234aa948ae52947fab0b))
* **fuzz:** honor an https-only pattern when generating uri values ([#1042](https://github.com/studio-design/gesso/issues/1042)) ([45e6f59](https://github.com/studio-design/gesso/commit/45e6f59936e7c5a0a48ee648c85ecd26a69a28de))
* **stubs:** leave the Laravel trait out when the base test class already uses it ([#1041](https://github.com/studio-design/gesso/issues/1041)) ([f3d6fb2](https://github.com/studio-design/gesso/commit/f3d6fb2dac7742b38c37f03c9b7f7c34e867a680))


### Performance Improvements

* **coverage:** skip branch probes that insert into an object at its maxProperties ([#1045](https://github.com/studio-design/gesso/issues/1045)) ([dc3754a](https://github.com/studio-design/gesso/commit/dc3754adc2ff7ff419f6d2be2a57986b7ce97b06))
* **fuzz:** keep fuzz:export memory bounded by writing cases as they are generated ([#1050](https://github.com/studio-design/gesso/issues/1050)) ([7990793](https://github.com/studio-design/gesso/commit/79907931194d9e7610e372cba6de205c8dc6d787))
* **laravel:** reuse the named matcher without rebuilding its cache key on each lookup ([#1048](https://github.com/studio-design/gesso/issues/1048)) ([0eb8d1f](https://github.com/studio-design/gesso/commit/0eb8d1f4572756bc20a9d9c17acc38c01672f743))
* **spec:** keep shared schemas shared through shape normalization ([#1049](https://github.com/studio-design/gesso/issues/1049)) ([abee9c8](https://github.com/studio-design/gesso/commit/abee9c8d3d62f8e471cd71ab3a282ea9288ce156))
* **validation:** validate a decoded json body without copying it ([#1047](https://github.com/studio-design/gesso/issues/1047)) ([59858e7](https://github.com/studio-design/gesso/commit/59858e778dd5ffa7474660332d2e3b2531e1f9ca))
* **validation:** validate sequential itemSchema bodies one record at a time ([#1043](https://github.com/studio-design/gesso/issues/1043)) ([eba4a0d](https://github.com/studio-design/gesso/commit/eba4a0dc514e2f2c3774d375eb5a62bca573660b))


### Code Refactoring

* **coverage:** remove the static OpenApiCoverageTracker record and query methods ([#1067](https://github.com/studio-design/gesso/issues/1067)) ([92f2edb](https://github.com/studio-design/gesso/commit/92f2edb8f749a631e7d0b28c63104ce570ab2b2e))
* **pest:** remove toMatchOpenApiResponseSchema and toMatchOpenApiRequestSchema ([#1064](https://github.com/studio-design/gesso/issues/1064)) ([21dc0b5](https://github.com/studio-design/gesso/commit/21dc0b5788c50db2081864c1ff6594190e1c4495))
* **validation:** require issues in OpenApiValidationResult::failure() ([#1063](https://github.com/studio-design/gesso/issues/1063)) ([18dc7f0](https://github.com/studio-design/gesso/commit/18dc7f0c819619cd45969ffed7865fc38b11b49e))
* **validation:** type the validators' body parameter as DecodedBody ([#1065](https://github.com/studio-design/gesso/issues/1065)) ([5c84d11](https://github.com/studio-design/gesso/commit/5c84d1102d8db4c84e24b1cedf49102785d56bc1))

## [3.0.0-beta.4](https://github.com/studio-design/gesso/compare/v3.0.0-beta.3...v3.0.0-beta.4) (2026-12-15)


### Features

* **fuzz:** serialize generated parameters by their declared style and explode ([#956](https://github.com/studio-design/gesso/issues/956)) ([733dd65](https://github.com/studio-design/gesso/commit/733dd6544aa491553ac7172bb407b6921bc7f448))
* **phpunit:** keep stdout a single json document under phpunit --json ([#930](https://github.com/studio-design/gesso/issues/930)) ([c8d86d6](https://github.com/studio-design/gesso/commit/c8d86d6a5c9ee8b0a0d485247ba0b8ee2f69c770))
* **validation:** add the parameter style serializer ([#933](https://github.com/studio-design/gesso/issues/933)) ([8fba398](https://github.com/studio-design/gesso/commit/8fba3985022594b107bd2c1c8e73119f3bc82508))
* **validation:** apply the OAS 3.2.1 cookie parameter rules ([#927](https://github.com/studio-design/gesso/issues/927)) ([ebdc467](https://github.com/studio-design/gesso/commit/ebdc467557c5c7e197a8f2a5e7518574cd56fc28))
* **validation:** make OpenApiResponseValidator's tracker argument optional ([#914](https://github.com/studio-design/gesso/issues/914)) ([33098d9](https://github.com/studio-design/gesso/commit/33098d96d0743f3c2ae82adbf08e0229a21ebf2d))


### Bug Fixes

* **assertions:** keep large curl reproductions from masking failures ([#1024](https://github.com/studio-design/gesso/issues/1024)) ([ecef494](https://github.com/studio-design/gesso/commit/ecef4942b79c27424b9cb3cbfe0bddad971c38f7))
* **baseline:** refuse merged baseline generation when a worker ran process-isolated tests ([#919](https://github.com/studio-design/gesso/issues/919)) ([bca85db](https://github.com/studio-design/gesso/commit/bca85db55e3f5c8aa39ad3071a92e195b9925285))
* **coverage:** cast numeric spec names back to strings in renderers, baseline and strict trackers ([#941](https://github.com/studio-design/gesso/issues/941)) ([44fca86](https://github.com/studio-design/gesso/commit/44fca8627afddda550bc9a7c7412434b246b64cd))
* **coverage:** count a response schema of only default, readOnly or writeOnly as unconstrained ([#947](https://github.com/studio-design/gesso/issues/947)) ([1c7dea2](https://github.com/studio-design/gesso/commit/1c7dea2c56db3b0a318c9bb6280c00673a77f5f6))
* **coverage:** encode coverage json specs as an object when spec names are "0", "1", … ([#915](https://github.com/studio-design/gesso/issues/915)) ([e35e00f](https://github.com/studio-design/gesso/commit/e35e00f6282f46495c8bdb1f80c01004c5b26032))
* **coverage:** expose the current tracker to consumers ([#1030](https://github.com/studio-design/gesso/issues/1030)) ([237ab0b](https://github.com/studio-design/gesso/commit/237ab0b89febd9560c881dc58af14f5dee81c851))
* **coverage:** merge sidecars whose spec names are numeric ([#939](https://github.com/studio-design/gesso/issues/939)) ([c3e8a8c](https://github.com/studio-design/gesso/commit/c3e8a8cd21819c34ead932e9c7313f36248fceca))
* **coverage:** print the strict-required unwalkable note in coverage:merge ([#948](https://github.com/studio-design/gesso/issues/948)) ([72e097f](https://github.com/studio-design/gesso/commit/72e097fa97bbc6d7ad48b7c769b16586d09cb4f7))
* **doctor:** report parameter styles not allowed for their location ([#966](https://github.com/studio-design/gesso/issues/966)) ([a75be7f](https://github.com/studio-design/gesso/commit/a75be7f0e19aa30d915c171c684dc0d9907684f7))
* **doctor:** report response header styles other than simple ([#987](https://github.com/studio-design/gesso/issues/987)) ([b2c2177](https://github.com/studio-design/gesso/commit/b2c21774dfe9297fc03032edab6bcd4d91f87ae9))
* **doctor:** report the response header definitions runtime validation rejects ([#992](https://github.com/studio-design/gesso/issues/992)) ([fe5ca46](https://github.com/studio-design/gesso/commit/fe5ca46edd1e4d7cdfb39c4b9fab750a7cf1e3dc))
* **fuzz:** build the empty-object filler from the schema it fills ([#990](https://github.com/studio-design/gesso/issues/990)) ([58fcc8b](https://github.com/studio-design/gesso/commit/58fcc8b3a0c7cd360a4fab46cfe825467d957767))
* **fuzz:** explore a 3.2 deepObject parameter declared with explode false ([#984](https://github.com/studio-design/gesso/issues/984)) ([dab1fcd](https://github.com/studio-design/gesso/commit/dab1fcde9585ec7ce975948bc0bde1f5c269d27b))
* **fuzz:** fill objects with property names their name keywords accept ([#995](https://github.com/studio-design/gesso/issues/995)) ([63992a0](https://github.com/studio-design/gesso/commit/63992a0b3ea477f672a175b81f5202079dde6a1f))
* **fuzz:** generate a discriminated oneOf under uniqueItems, prefixItems or allOf ([#1001](https://github.com/studio-design/gesso/issues/1001)) ([1823b4f](https://github.com/studio-design/gesso/commit/1823b4fd03ff72e5fa7d3af8b01e139a193e7e88))
* **fuzz:** generate a discriminated oneOf whose branches do not pin the property ([#1000](https://github.com/studio-design/gesso/issues/1000)) ([29969af](https://github.com/studio-design/gesso/commit/29969afcd1d092cc2e7d60f755558a0515961926))
* **fuzz:** generate a discriminated oneOf whose branches pin the discriminator ([#996](https://github.com/studio-design/gesso/issues/996)) ([e1a3ef7](https://github.com/studio-design/gesso/commit/e1a3ef7e7650fd4f4043d37483f2632c7cc651e0))
* **fuzz:** keep faker-generated numbers within fractional bounds ([#911](https://github.com/studio-design/gesso/issues/911)) ([7969dcc](https://github.com/studio-design/gesso/commit/7969dccc61a981ccdb69639afa3306ceceb4f83a))
* **fuzz:** redact sensitive keys inside form and json bodies in curl snippets ([#961](https://github.com/studio-design/gesso/issues/961)) ([e3ed518](https://github.com/studio-design/gesso/commit/e3ed518f60744756d74e37f16e1cd813c549a078))
* **fuzz:** respect minItems when sizing an array with prefixItems ([#999](https://github.com/studio-design/gesso/issues/999)) ([d7af1c7](https://github.com/studio-design/gesso/commit/d7af1c7ca182f3d8d33796823e46f580f3c10189))
* **fuzz:** send cookie parameters and their mutations in explored cases ([#979](https://github.com/studio-design/gesso/issues/979)) ([dec92dc](https://github.com/studio-design/gesso/commit/dec92dcf6b354de18496942a36a931ae4cc7a0a1))
* **fuzz:** skip wrong-type parameter mutations that stay valid on the wire ([#922](https://github.com/studio-design/gesso/issues/922)) ([ba1f14b](https://github.com/studio-design/gesso/commit/ba1f14be554dfb4267836854fa59e4a63a2f4259))
* **laravel:** emit numeric spec names as strings in route parity json ([#907](https://github.com/studio-design/gesso/issues/907)) ([f326617](https://github.com/studio-design/gesso/commit/f3266176daa85e7af4e4ee189884105adf8fc301))
* **laravel:** validate HEAD, OPTIONS and TRACE requests instead of passing them silently ([#950](https://github.com/studio-design/gesso/issues/950)) ([7ae3c95](https://github.com/studio-design/gesso/commit/7ae3c95a133e06c716d250898cf70c255e20a039))
* **phpunit:** defer a failing gate's exit to shutdown so phpunit 13.5 exits 1 ([#951](https://github.com/studio-design/gesso/issues/951)) ([b38d90b](https://github.com/studio-design/gesso/commit/b38d90be9f6d0c4599767530cd2ac196201a6a33))
* **phpunit:** keep bootstrap remote-ref loader settings when gesso.php declares spec.base_path ([#917](https://github.com/studio-design/gesso/issues/917)) ([aaf70c5](https://github.com/studio-design/gesso/commit/aaf70c5664b2e76d204f612747fdf8c23de49c68))
* **psr7:** honour validation.max_errors in OpenApiPsr7Validator and the laravel http fake ([#920](https://github.com/studio-design/gesso/issues/920)) ([a6f6e08](https://github.com/studio-design/gesso/commit/a6f6e0896eda9c8e7d5a891957cfe3b089dcff98))
* **spec:** accept whole decimal values in schema count keywords ([#1025](https://github.com/studio-design/gesso/issues/1025)) ([2813232](https://github.com/studio-design/gesso/commit/2813232d3fbddffdb6bb125c93686081442a3cd3))
* **spec:** honour OpenAPI 3.2 dialects in validation and coverage checks ([#1023](https://github.com/studio-design/gesso/issues/1023)) ([a01a3c1](https://github.com/studio-design/gesso/commit/a01a3c150dd5b1e004b45351d9f193d0d2338c5e))
* **spec:** keep {} in declared schema values an object through spec loading ([#912](https://github.com/studio-design/gesso/issues/912)) ([e9a4c59](https://github.com/studio-design/gesso/commit/e9a4c59592d2c0ae79c613396c9ca9b681a31fd1))
* **symfony:** report a malformed JSON body in the HTTP fake as GSO116 ([#908](https://github.com/studio-design/gesso/issues/908)) ([2faa2be](https://github.com/studio-design/gesso/commit/2faa2be79badbb744368a7da1d0fc789da594f1e))
* **validation:** accept boolean media schemas in OpenAPI 3.1 and 3.2 ([#1026](https://github.com/studio-design/gesso/issues/1026)) ([9dec972](https://github.com/studio-design/gesso/commit/9dec972721118b8852a2eb6caa5554158d5bf603))
* **validation:** do not let a property's default satisfy required ([#935](https://github.com/studio-design/gesso/issues/935)) ([bc204d0](https://github.com/studio-design/gesso/commit/bc204d091ca3751d73c76f03db2316def409a958))
* **validation:** keep schema defaults out of the caller's decoded body ([#918](https://github.com/studio-design/gesso/issues/918)) ([14dce00](https://github.com/studio-design/gesso/commit/14dce00cef5c34e4494bc7ec7c9b57c1206b2e80))
* **validation:** match paths with the current loader configuration in a reused validator ([#949](https://github.com/studio-design/gesso/issues/949)) ([536f342](https://github.com/studio-design/gesso/commit/536f342798e393b36a3f80ab7be82aebf774d3d8))
* **validation:** report an empty idn-hostname value as a format failure ([#983](https://github.com/studio-design/gesso/issues/983)) ([0c0795b](https://github.com/studio-design/gesso/commit/0c0795b8e54da4b4c0d941ef90501a8b3626a89b))
* **validation:** scope unevaluated members to their instance location ([#1027](https://github.com/studio-design/gesso/issues/1027)) ([4196767](https://github.com/studio-design/gesso/commit/41967673ca8fd3f630d35ce7c7f8fde18171efd8))
* **validation:** treat an encoding opis cannot decode as an annotation ([#986](https://github.com/studio-design/gesso/issues/986)) ([6380400](https://github.com/studio-design/gesso/commit/6380400de50cde066800372ae805c4ab8fe3631f))
* **validation:** turn off opis extension keywords in the shared schema parser ([#982](https://github.com/studio-design/gesso/issues/982)) ([bed52f6](https://github.com/studio-design/gesso/commit/bed52f634f00e3ff7b7192a505dd99dc62c2b8f5))
* **validation:** validate response headers declared with content ([#997](https://github.com/studio-design/gesso/issues/997)) ([8b3acb7](https://github.com/studio-design/gesso/commit/8b3acb7913c58d998275b4e9fc4be695fcdffff7))

## [3.0.0-beta.3](https://github.com/studio-design/gesso/compare/v3.0.0-beta.2...v3.0.0-beta.3) (2026-12-07)


### Features

* **attribute:** make the #[SkipOpenApi] reason enforceable and visible ([#836](https://github.com/studio-design/gesso/issues/836)) ([1446d83](https://github.com/studio-design/gesso/commit/1446d83fb28083a0e94361d2d1db1e7f232e4dd0))
* **baseline:** evaluate violation-baseline stale entries in coverage:merge ([#861](https://github.com/studio-design/gesso/issues/861)) ([f596b2c](https://github.com/studio-design/gesso/commit/f596b2c143d7c75af29395436c6e075c8fc2140e))
* **baseline:** fail when a baseline gains entries against a base revision ([#835](https://github.com/studio-design/gesso/issues/835)) ([b2f99b4](https://github.com/studio-design/gesso/commit/b2f99b400a5ade6d6cf6d9845b27c71185f091e6))
* **baseline:** warn when a coding agent regenerates a baseline ([#854](https://github.com/studio-design/gesso/issues/854)) ([8e8c718](https://github.com/studio-design/gesso/commit/8e8c718647bbf3c3160653c13ce36a0098370cd3))
* **cli:** publish a JSON Schema for every JSON output document ([#873](https://github.com/studio-design/gesso/issues/873)) ([98427f6](https://github.com/studio-design/gesso/commit/98427f634d9922bb8feb3cd65514470cde530c1f))
* **coverage:** add a one-line coverage summary for coding agents ([#834](https://github.com/studio-design/gesso/issues/834)) ([1c5bdd7](https://github.com/studio-design/gesso/commit/1c5bdd76cd2b101e8d3a4ffd02c0e44d64e3ad94))
* **coverage:** flag responses validated only against an unconstrained schema ([#859](https://github.com/studio-design/gesso/issues/859)) ([bf71f88](https://github.com/studio-design/gesso/commit/bf71f88f64d2b7bc39852b92f06b2e8ff78aedde))
* **coverage:** list webhook and callback operations in coverage reports and the gate ([#855](https://github.com/studio-design/gesso/issues/855)) ([b4c2628](https://github.com/studio-design/gesso/commit/b4c26285af03a7d05eb9cce3bb9e9e2cbcec6bb2))
* **coverage:** report arrays never returned empty and optional properties never returned present or absent ([#870](https://github.com/studio-design/gesso/issues/870)) ([0b4cb68](https://github.com/studio-design/gesso/commit/0b4cb68f5a9ffc1aa7b78d3c072682d8cbb79a9e))
* **coverage:** report nullable properties the validated responses never returned as null ([#862](https://github.com/studio-design/gesso/issues/862)) ([7bb9bc5](https://github.com/studio-design/gesso/commit/7bb9bc5dd6630bb96d9c8aed06c7e95c88b449d2))
* **enum-drift:** gate discovered enum bindings against a committed baseline ([#838](https://github.com/studio-design/gesso/issues/838)) ([00b8c5f](https://github.com/studio-design/gesso/commit/00b8c5f8731ba1cd1f353bea39c154863898b95f))
* **fuzz:** export generated cases as JSON so non-PHP clients can replay them ([#847](https://github.com/studio-design/gesso/issues/847)) ([3daa8d6](https://github.com/studio-design/gesso/commit/3daa8d6844290bc36bef40a0397411b1c4a0b458))


### Bug Fixes

* **baseline:** keep violation-baseline hits under static backup and skip stale evaluation under process isolation ([#866](https://github.com/studio-design/gesso/issues/866)) ([81faf7b](https://github.com/studio-design/gesso/commit/81faf7b0f22847ddd2993d9c07a79c3ce04b10a1))
* **coverage:** hide the SDK exercise line when the suite never used the round-trip harness ([#833](https://github.com/studio-design/gesso/issues/833)) ([9329a31](https://github.com/studio-design/gesso/commit/9329a3106f95ade283fe1495fa6ce337fd600af5))
* **fuzz:** do not generate a type mutation for string parameters outside the body ([#841](https://github.com/studio-design/gesso/issues/841)) ([4d9c247](https://github.com/studio-design/gesso/commit/4d9c2472bc00966198dc78417fc7bed9bf822b05))
* **fuzz:** drop parameter mutations that are valid as the server receives them ([#844](https://github.com/studio-design/gesso/issues/844)) ([07e6959](https://github.com/studio-design/gesso/commit/07e6959c13e943cbb35706b8b166edfb42ce3024))

## [3.0.0-beta.2](https://github.com/studio-design/gesso/compare/v3.0.0-beta.1...v3.0.0-beta.2) (2026-12-01)


### ⚠ BREAKING CHANGES

* **laravel:** drop the unused validator-cache statics and resetValidatorCache() ([#799](https://github.com/studio-design/gesso/issues/799))

### Features

* **cli:** report flat laravel config keys in php code from config:migrate ([#825](https://github.com/studio-design/gesso/issues/825)) ([8b8420d](https://github.com/studio-design/gesso/commit/8b8420da615774cc920bc7303fea23bb5819d3d9))
* **doctor:** warn about enum components that no operation references ([#808](https://github.com/studio-design/gesso/issues/808)) ([e56cfed](https://github.com/studio-design/gesso/commit/e56cfed3c6a58c029e17259bb4f08f2075c60479))
* **validation:** deserialize simple, label, matrix, and object parameter styles ([#810](https://github.com/studio-design/gesso/issues/810)) ([12cd05c](https://github.com/studio-design/gesso/commit/12cd05cd4d4258481dc9a2bc79168c93f55696c8))
* **validation:** mark failures that max_errors may have cut ([#801](https://github.com/studio-design/gesso/issues/801)) ([0fae53d](https://github.com/studio-design/gesso/commit/0fae53d6252b8323960762acadd11e3915ed748d))
* **validation:** validate cookie parameters ([#813](https://github.com/studio-design/gesso/issues/813)) ([7a26f7f](https://github.com/studio-design/gesso/commit/7a26f7f8bdb0b5d47c3f4b03454710831d02e1c8))
* **validation:** validate parameters declared with content ([#814](https://github.com/studio-design/gesso/issues/814)) ([ddf2d09](https://github.com/studio-design/gesso/commit/ddf2d09ae00086c943e4c9f87de905883cf7dda7))
* **validation:** validate streaming itemSchema bodies ([#827](https://github.com/studio-design/gesso/issues/827)) ([cb5db70](https://github.com/studio-design/gesso/commit/cb5db7060ba6c997ba8c5970d67113cc3d391e0d))
* **validation:** validate webhooks and callbacks ([#831](https://github.com/studio-design/gesso/issues/831)) ([f86941c](https://github.com/studio-design/gesso/commit/f86941c2e6a4d25174e3bf60a18547108906889f))


### Bug Fixes

* **cli:** report the installed version in tag form ([#802](https://github.com/studio-design/gesso/issues/802)) ([de1cc84](https://github.com/studio-design/gesso/commit/de1cc849bed4d2e6373ca34b58b6e119653f3f7c))
* **psr7:** restore the body cursor outside finally ([#824](https://github.com/studio-design/gesso/issues/824)) ([84f627b](https://github.com/studio-design/gesso/commit/84f627b7d8de8266418b6a9bf5b95cc4cec3f4fe))
* **rector:** replace the stubbed StaticCallToNewRector in the v3 set ([#823](https://github.com/studio-design/gesso/issues/823)) ([9704c11](https://github.com/studio-design/gesso/commit/9704c1100b30981c97fe1b679e8444ecb523d908))
* **spec:** enforce readOnly/writeOnly through property allOf ([#815](https://github.com/studio-design/gesso/issues/815)) ([947da9c](https://github.com/studio-design/gesso/commit/947da9cce3184e3a34602249c9b9ff3a962ec9a2))
* **spec:** resolve $id-scoped references in place ([#816](https://github.com/studio-design/gesso/issues/816)) ([dd1aa7b](https://github.com/studio-design/gesso/commit/dd1aa7b7d0f8f411eb668f101ecb3418225ab6b8))
* **spec:** resolve $ref under webhooks named like opaque keywords ([#829](https://github.com/studio-design/gesso/issues/829)) ([ef61920](https://github.com/studio-design/gesso/commit/ef61920d98bb7afe8a3e4a02b6b843c6ff153ef7))


### Code Refactoring

* **laravel:** drop the unused validator-cache statics and resetValidatorCache() ([#799](https://github.com/studio-design/gesso/issues/799)) ([d5fcda2](https://github.com/studio-design/gesso/commit/d5fcda2e4a10816cd6f4c231774862fd5fa8226e))

## [3.0.0-beta.1](https://github.com/studio-design/gesso/compare/v2.9.0...v3.0.0-beta.1) (2026-11-14)


### ⚠ BREAKING CHANGES

* **spec:** keep unquoted yaml dates as strings instead of unix timestamps ([#750](https://github.com/studio-design/gesso/issues/750))
* **contract:** add negative_data_rejection and positive_data_acceptance, and require Allow on 405 ([#716](https://github.com/studio-design/gesso/issues/716))
* **strict:** stop recording strict observations in workers whose strict checks are off ([#731](https://github.com/studio-design/gesso/issues/731))
* **spec:** match request paths under the base paths servers declare ([#715](https://github.com/studio-design/gesso/issues/715))
* **adapters:** rename the trait assertions to assertOpenApiResponse/Request/Exchange ([#708](https://github.com/studio-design/gesso/issues/708))
* **cli:** use schema_version in every json document ([#689](https://github.com/studio-design/gesso/issues/689))
* **deps:** move phpunit/phpunit to require-dev ([#685](https://github.com/studio-design/gesso/issues/685))
* **schema:** bind enums by component name only ([#683](https://github.com/studio-design/gesso/issues/683))
* **coverage:** read only sidecar envelope 10 ([#682](https://github.com/studio-design/gesso/issues/682))
* **config:** make gesso.php the only configuration entry point ([#680](https://github.com/studio-design/gesso/issues/680))
* **cli:** unify coverage:merge and stubs flags and exit codes ([#679](https://github.com/studio-design/gesso/issues/679))
* remove deprecated helper methods ([#678](https://github.com/studio-design/gesso/issues/678))
* **contract:** remove the Fuzz contract-check aliases ([#677](https://github.com/studio-design/gesso/issues/677))

### Features

* **adapters:** rename the trait assertions to assertOpenApiResponse/Request/Exchange ([#708](https://github.com/studio-design/gesso/issues/708)) ([14122f9](https://github.com/studio-design/gesso/commit/14122f9afef4832d2ad122b93ddd998c56a48b69))
* **cli:** add config:migrate for legacy and competitor setups ([#686](https://github.com/studio-design/gesso/issues/686)) ([486de3e](https://github.com/studio-design/gesso/commit/486de3e77e42107515b3540c030f6c3fdb3526f2))
* **cli:** unify coverage:merge and stubs flags and exit codes ([#679](https://github.com/studio-design/gesso/issues/679)) ([36b5ced](https://github.com/studio-design/gesso/commit/36b5cedc988122ef37cb013ed2ff0661c78f81b4))
* **cli:** use schema_version in every json document ([#689](https://github.com/studio-design/gesso/issues/689)) ([06ffb18](https://github.com/studio-design/gesso/commit/06ffb180038d1c0fdcebba00430598f1a9633267))
* **config:** make gesso.php the only configuration entry point ([#680](https://github.com/studio-design/gesso/issues/680)) ([d2cc93b](https://github.com/studio-design/gesso/commit/d2cc93bf8212c6ed26cde501105e70bdf5d350ff))
* **contract:** add negative_data_rejection and positive_data_acceptance, and require Allow on 405 ([#716](https://github.com/studio-design/gesso/issues/716)) ([4b159f4](https://github.com/studio-design/gesso/commit/4b159f48e8444a2d35880d78ae7284931f9313a7))
* **diagnostics:** add stable gso failure codes and gesso explain ([#687](https://github.com/studio-design/gesso/issues/687)) ([87a86e3](https://github.com/studio-design/gesso/commit/87a86e31585846f9b310a080f2952d682c684797))
* **doctor:** report examples that do not match their schema ([#697](https://github.com/studio-design/gesso/issues/697)) ([3329949](https://github.com/studio-design/gesso/commit/3329949615d1880409a3f70c9b9ecabaf7193fab))
* **fuzz:** add the fuzz.cache_memory_mb setting ([#735](https://github.com/studio-design/gesso/issues/735)) ([9d1d150](https://github.com/studio-design/gesso/commit/9d1d15040725b7940173939315b9e7fdd8f3c9c4))
* **laravel:** add expectInvalidRequest() and expectInvalidResponse() ([#702](https://github.com/studio-design/gesso/issues/702)) ([f09263d](https://github.com/studio-design/gesso/commit/f09263d0ca881e992b7bcf0abefab98f4c250f5a))
* **rector:** add league migration set ([#714](https://github.com/studio-design/gesso/issues/714)) ([ca76d06](https://github.com/studio-design/gesso/commit/ca76d069e96c725436d3b0e819f615b05817dbdd))
* **rector:** add osteel migration set ([#711](https://github.com/studio-design/gesso/issues/711)) ([25ce687](https://github.com/studio-design/gesso/commit/25ce687667833802d45b7bfca9cbc4b4913438f1))
* **rector:** add spectator migration set ([#701](https://github.com/studio-design/gesso/issues/701)) ([926abf3](https://github.com/studio-design/gesso/commit/926abf38ed7d8296103e0bc7ea72dab110bbcbc8))
* **rector:** add v3 and kirschbaum migration sets ([#700](https://github.com/studio-design/gesso/issues/700)) ([586ae63](https://github.com/studio-design/gesso/commit/586ae6386f9696665b2e24ae6468ea18523f3d37))
* **rector:** rewrite spectator invalid assertions to expectations ([#705](https://github.com/studio-design/gesso/issues/705)) ([ab0767a](https://github.com/studio-design/gesso/commit/ab0767a3933d84baf78fd48cf93fc74fbaac4f81))
* **spec:** match request paths under the base paths servers declare ([#715](https://github.com/studio-design/gesso/issues/715)) ([e502cf5](https://github.com/studio-design/gesso/commit/e502cf5fb0970d08ef0481fc4493912380a3922b))
* **strict-required:** descend into nullable unions ([#759](https://github.com/studio-design/gesso/issues/759)) ([5ba52d2](https://github.com/studio-design/gesso/commit/5ba52d24652e3bbc9b82d18459d56add78a6b561))
* **validation:** add an agent failure format with auto detection ([#690](https://github.com/studio-design/gesso/issues/690)) ([bff432b](https://github.com/studio-design/gesso/commit/bff432bb87e7a6265e14efa0a539e2d3d683da8c))
* **validation:** add schema pointer and value excerpts to schema issues ([#688](https://github.com/studio-design/gesso/issues/688)) ([51c3dab](https://github.com/studio-design/gesso/commit/51c3dabd26f887312a5be3ab1085aaa738000c36))


### Bug Fixes

* **fuzz:** generate rfc 3339 date-time values with faker ([#753](https://github.com/studio-design/gesso/issues/753)) ([839edb0](https://github.com/studio-design/gesso/commit/839edb0260a988c466c845ad06745390452afe8e))
* **fuzz:** keep seeded date and time values independent of the clock and time zone ([#756](https://github.com/studio-design/gesso/issues/756)) ([2bbba4a](https://github.com/studio-design/gesso/commit/2bbba4a55b9b1f8479e365cdeb0177779047dcf5))
* **schema:** read every registered composer loader in the enum scan ([#698](https://github.com/studio-design/gesso/issues/698)) ([c08a7fa](https://github.com/studio-design/gesso/commit/c08a7fa9c72835761077f00c893a6aaf8a69ab49))
* **spec:** keep unquoted yaml dates as strings instead of unix timestamps ([#750](https://github.com/studio-design/gesso/issues/750)) ([b108841](https://github.com/studio-design/gesso/commit/b1088414135d8962c2cdf083d4a37bbdfed3b5d7))


### Performance Improvements

* **fuzz:** keep the schemas of generated-value checks parsed ([#733](https://github.com/studio-design/gesso/issues/733)) ([bac424c](https://github.com/studio-design/gesso/commit/bac424cdf35cd8f2c364096f3adb5e19a4ddfaa5))
* **phpunit:** let the strict-required gate read the cached spec ([#746](https://github.com/studio-design/gesso/issues/746)) ([b3ef880](https://github.com/studio-design/gesso/commit/b3ef880075bb2e9e8581501a57a98703f11a2a8e))
* **spec:** reuse the compiled path matcher and server base paths ([#722](https://github.com/studio-design/gesso/issues/722)) ([0b82e8e](https://github.com/studio-design/gesso/commit/0b82e8e7fe8129f172ce6360b358056afbdfc30a))
* **spec:** walk a whole-file $ref target once ([#747](https://github.com/studio-design/gesso/issues/747)) ([0e1261e](https://github.com/studio-design/gesso/commit/0e1261e0d13c0cf80261db1d4dce8531f9324aca))
* **strict:** stop recording strict observations in workers whose strict checks are off ([#731](https://github.com/studio-design/gesso/issues/731)) ([55716ca](https://github.com/studio-design/gesso/commit/55716ca8aa984bbd7dc21a5b8998eb1d79bd2f7f))
* **validation:** remember converted schemas by their location in the spec ([#730](https://github.com/studio-design/gesso/issues/730)) ([14e8477](https://github.com/studio-design/gesso/commit/14e8477694f9393f9cb59b3e2198fbd3b6ad79c7))
* **validation:** share parsed schemas across validator instances ([#729](https://github.com/studio-design/gesso/issues/729)) ([bf69a99](https://github.com/studio-design/gesso/commit/bf69a99a693c3ed514e984dfd88b62bfcab64492))


### Code Refactoring

* **contract:** remove the Fuzz contract-check aliases ([#677](https://github.com/studio-design/gesso/issues/677)) ([117769b](https://github.com/studio-design/gesso/commit/117769b87307f5d7c34b1e46c89a5154cd140b80))
* **coverage:** read only sidecar envelope 10 ([#682](https://github.com/studio-design/gesso/issues/682)) ([cb43d1d](https://github.com/studio-design/gesso/commit/cb43d1d61a4d54eee9f637fb2acbeb7204cbe2ce))
* remove deprecated helper methods ([#678](https://github.com/studio-design/gesso/issues/678)) ([106bf04](https://github.com/studio-design/gesso/commit/106bf042c1c49e7bd556a51ce86fac26ca79786d))
* **schema:** bind enums by component name only ([#683](https://github.com/studio-design/gesso/issues/683)) ([62b2de2](https://github.com/studio-design/gesso/commit/62b2de2cbcaf9eb28b088ad5182fe63b3d77513d))


### Build System

* **deps:** move phpunit/phpunit to require-dev ([#685](https://github.com/studio-design/gesso/issues/685)) ([2c208e8](https://github.com/studio-design/gesso/commit/2c208e85382656000ef4dd8d19b17d2b54124efc))

## [2.9.0](https://github.com/studio-design/gesso/compare/v2.8.0...v2.9.0) (2026-10-30)


### Features

* **adapters:** deprecate the private assertion helpers and announce phpunit as a dev dependency ([#667](https://github.com/studio-design/gesso/issues/667)) ([32efac4](https://github.com/studio-design/gesso/commit/32efac4a33854f8ef418ff2b5ea6fc6ef9f1d56a))
* **cli:** accept the v3 flag spellings and deprecate the old ones ([#655](https://github.com/studio-design/gesso/issues/655)) ([1f1d4cc](https://github.com/studio-design/gesso/commit/1f1d4cc83e49f32ae8e1c621d8ff9a010c3391ed))
* **config:** deprecate the remaining flat phpunit and laravel configuration keys ([#671](https://github.com/studio-design/gesso/issues/671)) ([cb18658](https://github.com/studio-design/gesso/commit/cb18658eb8a4a68b597acec1c30532b4b5aeb154))
* **coverage:** announce the v3 legacy-sidecar cutoff and merge i/o exit code ([#670](https://github.com/studio-design/gesso/issues/670)) ([f263f0d](https://github.com/studio-design/gesso/commit/f263f0d2d921ac9a2d31f1ea73cf744c32283f47))
* **doctor:** default specs and acknowledged schemes from gesso.php via --config ([#665](https://github.com/studio-design/gesso/issues/665)) ([232727d](https://github.com/studio-design/gesso/commit/232727d876783f9c1148bc5d8fdad2ba83aeaeb0))
* **enum-drift:** deprecate the file-path binding reasons removed in 3.0 ([#664](https://github.com/studio-design/gesso/issues/664)) ([be76d28](https://github.com/studio-design/gesso/commit/be76d28ecbf33faf3d5a2d3521d6f4fb60809f0f))
* **enum-drift:** report the discovered bindings in the run summary ([#668](https://github.com/studio-design/gesso/issues/668)) ([a1ddf87](https://github.com/studio-design/gesso/commit/a1ddf87e82642d6a83dc126b8447d6b62937a942))
* **laravel:** add a raw-json request helper for bodies php arrays cannot express ([#669](https://github.com/studio-design/gesso/issues/669)) ([9fb0f3b](https://github.com/studio-design/gesso/commit/9fb0f3b5eb464458bd45a5bd7db21c306e7b7975))


### Bug Fixes

* **strict:** point the strict-mode footers at gesso.php instead of deprecated phpunit parameters ([#666](https://github.com/studio-design/gesso/issues/666)) ([717f64f](https://github.com/studio-design/gesso/commit/717f64f89837e45b7387fe08111b68d9650d02e2))


### Performance Improvements

* **spec:** share resolved $ref targets instead of copying them per reference ([#651](https://github.com/studio-design/gesso/issues/651)) ([27f5cb4](https://github.com/studio-design/gesso/commit/27f5cb4ed42ad90e5cd30dbc7c0c928110d33395))
* **validation:** skip strict-mode observation when both strict checks are off ([#653](https://github.com/studio-design/gesso/issues/653)) ([2d20d03](https://github.com/studio-design/gesso/commit/2d20d03a91beb0c5c47811a9d66713619892e2c9))

## [2.8.0](https://github.com/studio-design/gesso/compare/v2.7.1...v2.8.0) (2026-10-26)


### Features

* **config:** deprecate the phpunit.xml parameters that gesso.php collapses ([#622](https://github.com/studio-design/gesso/issues/622)) ([e4c9d71](https://github.com/studio-design/gesso/commit/e4c9d7126410fdce51800f789d3ca73b5e716dca))
* **coverage:merge:** scope sidecars to a run id so stale sidecars are ignored instead of fatal ([#624](https://github.com/studio-design/gesso/issues/624)) ([eb155f6](https://github.com/studio-design/gesso/commit/eb155f66a34e93c89f189fc76394fac74fbab86d))
* **enum-drift:** deprecate file-path enum bindings and enum_spec_base_path ([#628](https://github.com/studio-design/gesso/issues/628)) ([60f8245](https://github.com/studio-design/gesso/commit/60f824560d86b6094d3ba2cad3a70943f3b38581))
* **enum-drift:** resolve enum bindings by spec component name ([#623](https://github.com/studio-design/gesso/issues/623)) ([b9e1d6e](https://github.com/studio-design/gesso/commit/b9e1d6ed605dad21a227190a916f6a4c553fa9a0))
* **fuzz:** follow openapi links during whole-spec exploration ([#634](https://github.com/studio-design/gesso/issues/634)) ([bd762d8](https://github.com/studio-design/gesso/commit/bd762d85b68cb90baf423570d0a6171c2bac7d15))
* **fuzz:** synthesize form-encoded request bodies ([#631](https://github.com/studio-design/gesso/issues/631)) ([872a628](https://github.com/studio-design/gesso/commit/872a628f72c038264faefb6b07ca22b6f688d391))
* **runtime:** evaluate http runtime expressions for links ([a4f44a3](https://github.com/studio-design/gesso/commit/a4f44a3657d635dd4a70ff4017be90dd881dbd88))
* **validation:** validate form response bodies against their schemas ([#629](https://github.com/studio-design/gesso/issues/629)) ([495bff6](https://github.com/studio-design/gesso/commit/495bff652f9c7aac0fcf68edfd9fe1778ec2f4df))


### Bug Fixes

* **doctor:** report the operations runtime validation skips ([#650](https://github.com/studio-design/gesso/issues/650)) ([55a0da6](https://github.com/studio-design/gesso/commit/55a0da6d2c7c9d0843082612400448eb43c7ce9b))
* **spec:** accept annotation-only subschemas ([#648](https://github.com/studio-design/gesso/issues/648)) ([73fa17a](https://github.com/studio-design/gesso/commit/73fa17aec0647f01aea3ecbad3a4ccc45c9eeff8))
* **spec:** match path templates that mix literals and parameters in one segment ([#652](https://github.com/studio-design/gesso/issues/652)) ([2115f7a](https://github.com/studio-design/gesso/commit/2115f7a7cbeb14a6e4f5df1fa3265e04be86ac26))
* **validation:** ignore reserved header parameters instead of failing the request ([#649](https://github.com/studio-design/gesso/issues/649)) ([464400a](https://github.com/studio-design/gesso/commit/464400a164d867de6e5753386b2323f45f78e1eb))

## [2.7.1](https://github.com/studio-design/gesso/compare/v2.7.0...v2.7.1) (2026-10-24)


### Bug Fixes

* **cli:** disable redirects for the symfony client in doctor ([#637](https://github.com/studio-design/gesso/issues/637)) ([a8aa59d](https://github.com/studio-design/gesso/commit/a8aa59d2de5cf5ba220754d0cea045b37802584c))
* **coverage:merge:** neutralize control characters in merge output ([#640](https://github.com/studio-design/gesso/issues/640)) ([10b7a7c](https://github.com/studio-design/gesso/commit/10b7a7c1f224a82a089009db33331f6d295d43e2))
* **coverage:** reject sidecar directories and files owned by another user ([#638](https://github.com/studio-design/gesso/issues/638)) ([91c1549](https://github.com/studio-design/gesso/commit/91c154913addd5136b5d95fbda73d9eb9e200be6))
* **internal:** redact php auth headers and url userinfo in curl repros ([#635](https://github.com/studio-design/gesso/issues/635)) ([464cedf](https://github.com/studio-design/gesso/commit/464cedf8f0c94b1b362703ca211346a3f3e28be2))
* **spec:** redact credentials from remote ref diagnostics ([#636](https://github.com/studio-design/gesso/issues/636)) ([6ebe336](https://github.com/studio-design/gesso/commit/6ebe3366968e5ef79ce4b28c3359458ad97525dd))
* **stubs:** keep generated files inside the output directory and comments single-line ([#639](https://github.com/studio-design/gesso/issues/639)) ([6c17649](https://github.com/studio-design/gesso/commit/6c17649b787206674d4bd181d56e28d71f48403b))

## [2.7.0](https://github.com/studio-design/gesso/compare/v2.6.0...v2.7.0) (2026-10-23)


### Features

* **adapters:** default the symfony and psr-7 policy hooks from the shared configuration ([#614](https://github.com/studio-design/gesso/issues/614)) ([a44de39](https://github.com/studio-design/gesso/commit/a44de39f1d878bc02d29e25e42337c55c17e455c))
* **adapters:** spec-driven http client fakes for consumer-side contract testing ([#617](https://github.com/studio-design/gesso/issues/617)) ([1ac0609](https://github.com/studio-design/gesso/commit/1ac060962ac93ed9764c09837d3cc199966533c4))
* **cli:** accept --format and --output-file on every gesso subcommand ([#620](https://github.com/studio-design/gesso/issues/620)) ([d61d272](https://github.com/studio-design/gesso/commit/d61d272920d870d3c56e1c6eb5800a4b1727d360))
* **cli:** default coverage:merge and coverage:gate from gesso.php via --config ([#626](https://github.com/studio-design/gesso/issues/626)) ([c40877d](https://github.com/studio-design/gesso/commit/c40877d719b42d77bb667e246de1750f8e4630f6))
* **config:** share configuration between phpunit and laravel ([#593](https://github.com/studio-design/gesso/issues/593)) ([cfd51e4](https://github.com/studio-design/gesso/commit/cfd51e49ee328f1fab4299afe2c2c6bb98dbb097))
* **contract:** move named contract checks to the Contract namespace behind a deprecated Fuzz alias ([#608](https://github.com/studio-design/gesso/issues/608)) ([fd09867](https://github.com/studio-design/gesso/commit/fd0986733056bedc3bb0474857ebf04b6fefb8c2))
* **doctor:** emit an equivalent gesso.php with --emit-config ([#627](https://github.com/studio-design/gesso/issues/627)) ([4928950](https://github.com/studio-design/gesso/commit/49289502a0dd00c898884ba75b4155173dec6a6f))
* **enum-drift:** evaluate enum drift once per paratest run ([#613](https://github.com/studio-design/gesso/issues/613)) ([22d66a5](https://github.com/studio-design/gesso/commit/22d66a54328cee77ec04844cb305ee598b11f4b7))
* **laravel:** read route-side parity exclusions and the spec list from config ([#621](https://github.com/studio-design/gesso/issues/621)) ([7100c9b](https://github.com/studio-design/gesso/commit/7100c9b42d5ac29d9fa13c35b12a8a95f3f4a655))
* **stubs:** support explicit request prefixes ([#592](https://github.com/studio-design/gesso/issues/592)) ([0a4bb67](https://github.com/studio-design/gesso/commit/0a4bb6769b2ce03e194c2e8a4e7cdb22cbf07673))
* **validation:** honor form encoding style, explode, and part headers ([#619](https://github.com/studio-design/gesso/issues/619)) ([1ac648b](https://github.com/studio-design/gesso/commit/1ac648b135a3fbdf1db3827e0f3d38c16986e9ba))
* **validation:** preserve body boundaries across adapters and doctor ([#566](https://github.com/studio-design/gesso/issues/566)) ([b305a8c](https://github.com/studio-design/gesso/commit/b305a8c21d11aa9add02b9f6c10805202405270e))


### Bug Fixes

* **ci:** resolve phpstan 2.3 findings and pin dev analysis tools ([#600](https://github.com/studio-design/gesso/issues/600)) ([53a47f1](https://github.com/studio-design/gesso/commit/53a47f1d2be006306828862ce98e947c81f73478))
* **config:** lower-case setting values without ext-mbstring ([#570](https://github.com/studio-design/gesso/issues/570)) ([53a728f](https://github.com/studio-design/gesso/commit/53a728f0831aa388edff425c9c6434ea776c0907))
* **config:** normalise gesso.php enum values like the extension parameters ([#609](https://github.com/studio-design/gesso/issues/609)) ([e127a4b](https://github.com/studio-design/gesso/commit/e127a4b0b90fd64604156b528d52a391d296ebb7))
* **docs:** update locked vue and source-map-js past high advisories ([#601](https://github.com/studio-design/gesso/issues/601)) ([35bd5d3](https://github.com/studio-design/gesso/commit/35bd5d3eeda4e34e37587666dab80f1ecd6ba53d))
* **phpunit:** tolerate the sealed event facade in the pest --parallel orchestrator ([#599](https://github.com/studio-design/gesso/issues/599)) ([8a0f745](https://github.com/studio-design/gesso/commit/8a0f74541748653c804455c06b1f0843782ce4d3))
* **validation:** decode adapter JSON bodies as objects so a nested {} is not read as [] ([#561](https://github.com/studio-design/gesso/issues/561)) ([006aeaa](https://github.com/studio-design/gesso/commit/006aeaad962040af37576efb1bf7649566fc8001))

## [2.6.0](https://github.com/studio-design/gesso/compare/v2.5.0...v2.6.0) (2026-08-12)


### Features

* **config:** give plain phpunit suites the laravel-only validation-policy keys ([#540](https://github.com/studio-design/gesso/issues/540)) ([5390c74](https://github.com/studio-design/gesso/commit/5390c745210b5ece938c9136611b44d41d09c569))
* **config:** read gesso.php through a single validated loader ([#547](https://github.com/studio-design/gesso/issues/547)) ([c1ad97c](https://github.com/studio-design/gesso/commit/c1ad97cf0e57563f4ef912dba6c7be6e77b810b4))
* **coverage:** record coverage inside the validators so the minimal core setup prints the table ([#538](https://github.com/studio-design/gesso/issues/538)) ([dbc4b54](https://github.com/studio-design/gesso/commit/dbc4b545593f13c9ba57ce60bd56fe378769bdc6))
* **laravel:** deprecate auto_inject_dummy_bearer and document the credentials superset ([#541](https://github.com/studio-design/gesso/issues/541)) ([deba58e](https://github.com/studio-design/gesso/commit/deba58e10d04ae6e82a623bfbf2c991b60feee48))


### Bug Fixes

* **spec:** apply $ref sibling keywords in 3.1/3.2 schema objects ([#544](https://github.com/studio-design/gesso/issues/544)) ([0883d1f](https://github.com/studio-design/gesso/commit/0883d1f75b359ebab4104378f4fd3d7835fd3f65))

## [2.5.0](https://github.com/studio-design/gesso/compare/v2.4.0...v2.5.0) (2026-08-07)


### Features

* **cli:** add `gesso --version` and a `tool` identity block to doctor JSON ([#518](https://github.com/studio-design/gesso/issues/518)) ([62ae2ee](https://github.com/studio-design/gesso/commit/62ae2ee37e23ff045a06a06286c75f7bad693c8a))
* **coverage:** allow explicit state export so sharded CI jobs can be merged like paratest workers ([#533](https://github.com/studio-design/gesso/issues/533)) ([4161810](https://github.com/studio-design/gesso/commit/4161810aaa259c38811512a06100829556ee4155))
* **deprecations:** add the E_USER_DEPRECATED channel and the standing deprecation rule ([#522](https://github.com/studio-design/gesso/issues/522)) ([3dfa3cf](https://github.com/studio-design/gesso/commit/3dfa3cf23264e7fef319410b6fdb56a8818026ea))
* **identity:** rename the env vars and artisan commands to the gesso brand ([#525](https://github.com/studio-design/gesso/issues/525)) ([c0801a3](https://github.com/studio-design/gesso/commit/c0801a37fcadea5f7144a4031437b528737e7fd9))
* **spec:** keep servers[].url out of path matching and name it in the failure ([#534](https://github.com/studio-design/gesso/issues/534)) ([2972387](https://github.com/studio-design/gesso/commit/2972387fd2a86450a5a282a226c2c0c044fab09c))
* **validation:** name the undeclared +json content type on a body failure ([#532](https://github.com/studio-design/gesso/issues/532)) ([c753a46](https://github.com/studio-design/gesso/commit/c753a460dcc1f6e4c654cf15c562f174d87fdd95))


### Bug Fixes

* **build:** stop shipping tests, benchmarks, and internal design docs to consumers ([#515](https://github.com/studio-design/gesso/issues/515)) ([4d67894](https://github.com/studio-design/gesso/commit/4d678948f41b2b63d342534842445805ed35431e))
* **fuzz:** reuse one faker generator so GC cannot reseed a seeded run ([#531](https://github.com/studio-design/gesso/issues/531)) ([12431ed](https://github.com/studio-design/gesso/commit/12431ed01ab20c3221def1d355e368ce92651929))

## [2.4.0](https://github.com/studio-design/gesso/compare/v2.3.0...v2.4.0) (2026-08-05)


### Features

* **cli:** add coverage:gate for spec patch coverage ([#490](https://github.com/studio-design/gesso/issues/490)) ([601a86a](https://github.com/studio-design/gesso/commit/601a86aca5178b8753406e9a4c22b6da8ff70e91))
* **cli:** scaffold test stubs for uncovered operations ([#491](https://github.com/studio-design/gesso/issues/491)) ([8f9d957](https://github.com/studio-design/gesso/commit/8f9d9576e82b339e8a5e145ae5039c6d52efccd4))
* **coverage:** gate the set of uncovered responses with a committed baseline ([#489](https://github.com/studio-design/gesso/issues/489)) ([4a210d5](https://github.com/studio-design/gesso/commit/4a210d556f38804e9897ba4ba8bf500899eded91))
* **fuzz:** add ignored_auth and missing_required_header contract checks ([#484](https://github.com/studio-design/gesso/issues/484)) ([9445ab3](https://github.com/studio-design/gesso/commit/9445ab34f468ace904660597f315ed9d5038393b))
* **validation:** validate form request bodies against their schemas ([#486](https://github.com/studio-design/gesso/issues/486)) ([b3254a5](https://github.com/studio-design/gesso/commit/b3254a5939871363585509a94eba44f2f06cf719))


### Bug Fixes

* **cli:** accept OpenAPI 3.1+ documents that omit paths or responses ([#479](https://github.com/studio-design/gesso/issues/479)) ([c8bb5b5](https://github.com/studio-design/gesso/commit/c8bb5b563fab3317f57654a0f30a71f0bac6e316))
* **cli:** reject a spec shadowed by a sibling entry document in coverage:gate ([#494](https://github.com/studio-design/gesso/issues/494)) ([34d12d0](https://github.com/studio-design/gesso/commit/34d12d07e86d8e7517e8c8b28939bc88f5cd677a))
* **coverage:** skip responses object extensions in the declared set ([#495](https://github.com/studio-design/gesso/issues/495)) ([2fccd0b](https://github.com/studio-design/gesso/commit/2fccd0b95144b037fb3fb73144585888a54cd3e7))
* **schema:** read an empty Schema Object as "any value" instead of an array ([#483](https://github.com/studio-design/gesso/issues/483)) ([fc096ac](https://github.com/studio-design/gesso/commit/fc096acbdf95f639e4cfbae857535666215d87eb))

## [2.3.0](https://github.com/studio-design/gesso/compare/v2.2.0...v2.3.0) (2026-08-03)


### Features

* **coverage:** report SDK decoder exercise coverage ([#465](https://github.com/studio-design/gesso/issues/465)) ([82fd407](https://github.com/studio-design/gesso/commit/82fd407bf2113876d72a20adfd871443fa5966d9))
* **fuzz:** add response payload explorer with SDK round-trip assertions ([#462](https://github.com/studio-design/gesso/issues/462)) ([c755e88](https://github.com/studio-design/gesso/commit/c755e88916b3cb1f4a3016e69d58b375e0a1255d))
* **fuzz:** add spec-wide SDK round-trip plan ([#464](https://github.com/studio-design/gesso/issues/464)) ([632cdfa](https://github.com/studio-design/gesso/commit/632cdfab0f1df5b205e5ddbc028370e70d2d5192))
* **fuzz:** branch-complete case generation across composition choice points ([#461](https://github.com/studio-design/gesso/issues/461)) ([15c73c1](https://github.com/studio-design/gesso/commit/15c73c174f85cdc388d7ea1002ef811178a758f9))
* **fuzz:** explore named component schemas ([#463](https://github.com/studio-design/gesso/issues/463)) ([f1ce665](https://github.com/studio-design/gesso/commit/f1ce665c4f169be6280c37b83ceb15d734fa44ba))
* **validation:** extract shared response schema resolution for reuse outside the response validator ([#460](https://github.com/studio-design/gesso/issues/460)) ([675ee6b](https://github.com/studio-design/gesso/commit/675ee6ba66a09ff1ee1be8c9d0cb69d6628ce45f))


### Bug Fixes

* **docs:** correct stale parallel baseline-generation claims ([#457](https://github.com/studio-design/gesso/issues/457)) ([526891b](https://github.com/studio-design/gesso/commit/526891b6b2638b4967da3af53eb20ea5d6b36e2e))
* **fuzz:** cover nullable enum branches ([#467](https://github.com/studio-design/gesso/issues/467)) ([d09faa6](https://github.com/studio-design/gesso/commit/d09faa6fc2968d00a3b4a748037c00a2aa747608))
* **strict:** treat map-shaped additionalProperties objects as data, not drift ([#459](https://github.com/studio-design/gesso/issues/459)) ([212b733](https://github.com/studio-design/gesso/commit/212b7335096209ec6a7043834c560299f770cf01))
* **validation:** reject null response content ([#466](https://github.com/studio-design/gesso/issues/466)) ([68adc03](https://github.com/studio-design/gesso/commit/68adc03154b9f073938bfbe5c336e7290e20b399))

## [2.2.0](https://github.com/studio-design/gesso/compare/v2.1.0...v2.2.0) (2026-07-31)


### Features

* **baseline:** support baseline generation under parallel test runners ([#426](https://github.com/studio-design/gesso/issues/426)) ([b0b5256](https://github.com/studio-design/gesso/commit/b0b5256c04b71a23f2e080ffe6835f785d6948aa))
* **coverage:** create the parent directory for coverage output paths instead of hard-failing ([#452](https://github.com/studio-design/gesso/issues/452)) ([ec0c7fc](https://github.com/studio-design/gesso/commit/ec0c7fcb99adee5ab8cf3871fee7f383e6bd2361))
* **schema:** support YAML files in #[BoundToOpenApiEnum] bindings ([#456](https://github.com/studio-design/gesso/issues/456)) ([7ee9f4a](https://github.com/studio-design/gesso/commit/7ee9f4a1c0399798f72f745145ce8428e83a7e5c))
* **security:** let consumers acknowledge unvalidatable security schemes ([#450](https://github.com/studio-design/gesso/issues/450)) ([703bafb](https://github.com/studio-design/gesso/commit/703bafbc23870d102a0f70490116aff23a1dabb6))
* **spec:** authenticated remote spec sources ([#432](https://github.com/studio-design/gesso/issues/432)) ([ab569ee](https://github.com/studio-design/gesso/commit/ab569ee11f1a9433debd57d6f255d8d63e846e38))
* **strict:** detect undocumented response properties ([#431](https://github.com/studio-design/gesso/issues/431)) ([dd3548d](https://github.com/studio-design/gesso/commit/dd3548db7ab8e0400139c70b2b4526550c1e2df4))
* **validation:** parse non-exploded query parameter serializations ([#451](https://github.com/studio-design/gesso/issues/451)) ([19f04ef](https://github.com/studio-design/gesso/commit/19f04ef9c72e2be5451e858463b550d5b1519e7d))


### Bug Fixes

* **compat:** omit [@internal](https://github.com/internal) traits from the public-api baseline ([#424](https://github.com/studio-design/gesso/issues/424)) ([11949ae](https://github.com/studio-design/gesso/commit/11949ae84ace9cc6102dc89448bc021e6626ddb0))
* **coverage:** skip the threshold gate on partial runs ([#453](https://github.com/studio-design/gesso/issues/453)) ([86e1d1a](https://github.com/studio-design/gesso/commit/86e1d1ab8d0eb0a5e01b57f0d657333ff0b631e9))
* **fuzz:** build unsupported_method probes from path parameters only ([#455](https://github.com/studio-design/gesso/issues/455)) ([fdeba94](https://github.com/studio-design/gesso/commit/fdeba94802a43d86bf89ffda22dd10c126a37bb7))
* **fuzz:** exclude methods documented by colliding path templates from unsupported_method probes ([#454](https://github.com/studio-design/gesso/issues/454)) ([c38bd66](https://github.com/studio-design/gesso/commit/c38bd66dfa39d47cabb9248a534edbe149afb40c))

## [2.1.0](https://github.com/studio-design/gesso/compare/v2.0.0...v2.1.0) (2026-07-30)


### Features

* **baseline:** enforce violation baseline and report stale entries ([#419](https://github.com/studio-design/gesso/issues/419)) ([d839cd0](https://github.com/studio-design/gesso/commit/d839cd09c37fd7d2b7140bf98d80e6a6ccc60837))
* **baseline:** violation fingerprints and baseline generation run ([#416](https://github.com/studio-design/gesso/issues/416)) ([f97d621](https://github.com/studio-design/gesso/commit/f97d62132e7a3f59897459d5d37b99b727eda7d6))
* **dx:** append curl reproduction commands to validation and exploration failures ([#410](https://github.com/studio-design/gesso/issues/410)) ([aa98a09](https://github.com/studio-design/gesso/commit/aa98a093508ec6354f13495d24563b0c817b1f27))
* **fuzz:** named contract checks with unsupported_method ([#421](https://github.com/studio-design/gesso/issues/421)) ([57fed13](https://github.com/studio-design/gesso/commit/57fed13f31f93ae60e14b6770a911b12f0724e8e))
* **output:** let adapters and the phpunit extension select json failure output ([#415](https://github.com/studio-design/gesso/issues/415)) ([80603c3](https://github.com/studio-design/gesso/commit/80603c3fd454ee735533fbff73d287fabd535910))
* **output:** populate body issue schema context and add versioned json output ([#414](https://github.com/studio-design/gesso/issues/414)) ([9c6b947](https://github.com/studio-design/gesso/commit/9c6b9473f56c01024059e31d033799262fa3cc12))
* **result:** expose structured validation issues with stable categories ([#413](https://github.com/studio-design/gesso/issues/413)) ([47985a9](https://github.com/studio-design/gesso/commit/47985a90f9df2c7719f8e61c4575ee88c3693957))


### Bug Fixes

* **baseline:** mark body-decode failures with a synthetic parse keyword ([#422](https://github.com/studio-design/gesso/issues/422)) ([5fd0b2b](https://github.com/studio-design/gesso/commit/5fd0b2b03a268db4b3616d0f1a3ad4a444090b91))
* **extension:** keep empty defaultTestSuite guard analyzable on phpunit 13.2.6 ([#411](https://github.com/studio-design/gesso/issues/411)) ([ee72ca2](https://github.com/studio-design/gesso/commit/ee72ca2b7258e06c4e8edcb7c16fc815d4d1f45a))

## [2.0.0](https://github.com/studio-design/gesso/compare/v2.0.0-beta.5...v2.0.0) (2026-07-24)


### Bug Fixes

* **docs:** show beta constraint on home page ([#386](https://github.com/studio-design/gesso/issues/386)) ([c811155](https://github.com/studio-design/gesso/commit/c811155171fddcc1d10cc3381f9926b4495e754e))


### Miscellaneous Chores

* **docs:** update Tombo to v0.12.0 ([#389](https://github.com/studio-design/gesso/issues/389)) ([0c91a6e](https://github.com/studio-design/gesso/commit/0c91a6eb8d5f0d1c3d0a7b3471b3060a42759638))
* **release:** promote v2 stable ([#388](https://github.com/studio-design/gesso/issues/388)) ([3fe6d0f](https://github.com/studio-design/gesso/commit/3fe6d0f667d20c47679b32e738b55433244c9fdf))

## [2.0.0-beta.5](https://github.com/studio-design/gesso/compare/v2.0.0-beta.4...v2.0.0-beta.5) (2026-07-23)


### Features

* **docs:** redesign site with tombo ([#382](https://github.com/studio-design/gesso/issues/382)) ([a694b07](https://github.com/studio-design/gesso/commit/a694b072909c8b588b19a79814ff47d990ff674f))


### Bug Fixes

* **docs:** keep footer clear of sidebar ([#384](https://github.com/studio-design/gesso/issues/384)) ([0f7717b](https://github.com/studio-design/gesso/commit/0f7717b76bb5d83f289a2d015b1100efa5f22fe2))
* **docs:** use wide layout for reference content ([#385](https://github.com/studio-design/gesso/issues/385)) ([2bb72b9](https://github.com/studio-design/gesso/commit/2bb72b9a3aeee126454e8a6f70116d7837c53982))

## [2.0.0-beta.4](https://github.com/studio-design/gesso/compare/v2.0.0-beta.3...v2.0.0-beta.4) (2026-07-17)


### Performance Improvements

* **spec:** combine templated path patterns ([#378](https://github.com/studio-design/gesso/issues/378)) ([b6abc9f](https://github.com/studio-design/gesso/commit/b6abc9f4f1856242dd95e764977c988f3ccd54a2))
* **spec:** index OpenAPI path matches ([#377](https://github.com/studio-design/gesso/issues/377)) ([db5f358](https://github.com/studio-design/gesso/commit/db5f3582812dae9cefc03aa52d4105cf67695790))
* **validation:** reuse compiled schemas across validations ([#376](https://github.com/studio-design/gesso/issues/376)) ([45771aa](https://github.com/studio-design/gesso/commit/45771aa0dfe2f7c38f4e073b6976b60c233142f4))

## [2.0.0-beta.3](https://github.com/studio-design/gesso/compare/v2.0.0-beta.2...v2.0.0-beta.3) (2026-07-17)


### ⚠ BREAKING CHANGES

* **coverage:** harden sidecar merge trust boundary ([#372](https://github.com/studio-design/gesso/issues/372))
* **enum:** confine bound spec paths to enum root ([#371](https://github.com/studio-design/gesso/issues/371))
* **spec:** confine entry specs to base path ([#370](https://github.com/studio-design/gesso/issues/370))
* **refs:** confine local references to spec root ([#369](https://github.com/studio-design/gesso/issues/369))
* **api:** internalize implementation types ([#359](https://github.com/studio-design/gesso/issues/359))
* **exception:** remove deprecated ref reasons ([#358](https://github.com/studio-design/gesso/issues/358))
* **laravel:** classify external route parity operations ([#357](https://github.com/studio-design/gesso/issues/357))
* **response:** require strict tracker dependency ([#355](https://github.com/studio-design/gesso/issues/355))

### Features

* **laravel:** classify external route parity operations ([#357](https://github.com/studio-design/gesso/issues/357)) ([615815a](https://github.com/studio-design/gesso/commit/615815a34bd161b21849cbae7ef5ce7299307fcb))


### Bug Fixes

* **build:** exclude generated files from archives ([#362](https://github.com/studio-design/gesso/issues/362)) ([df6f83b](https://github.com/studio-design/gesso/commit/df6f83b8a04638fa7f9c72c99b591391e061d74b))
* **ci:** enforce least-privilege workflow tokens ([#363](https://github.com/studio-design/gesso/issues/363)) ([f813917](https://github.com/studio-design/gesso/commit/f813917896fb19cc9c18a5805893435d46f90993))
* **coverage:** harden sidecar merge trust boundary ([#372](https://github.com/studio-design/gesso/issues/372)) ([febda6b](https://github.com/studio-design/gesso/commit/febda6b9800863e1279e09e984af789d15ae1469))
* **coverage:** secure sidecar file writes ([#364](https://github.com/studio-design/gesso/issues/364)) ([e47e2db](https://github.com/studio-design/gesso/commit/e47e2dbb5c1d4612f580cd7f10d61e7cc875c228))
* **enum:** confine bound spec paths to enum root ([#371](https://github.com/studio-design/gesso/issues/371)) ([0d67f4b](https://github.com/studio-design/gesso/commit/0d67f4be51c4dc39de89566b271b0dfa7471e447))
* **fuzz:** diversify pattern-generated strings ([#356](https://github.com/studio-design/gesso/issues/356)) ([6434e16](https://github.com/studio-design/gesso/commit/6434e16291333977ca1bde90c0322c95f1945f28))
* **laravel:** preserve multipart request body presence ([#373](https://github.com/studio-design/gesso/issues/373)) ([a473059](https://github.com/studio-design/gesso/commit/a4730596467d12c210f33b528bad920c4598ba16))
* **refs:** bound remote response bodies ([#368](https://github.com/studio-design/gesso/issues/368)) ([e994974](https://github.com/studio-design/gesso/commit/e9949740fef93251bb9fe07b68f8373270c45daa))
* **refs:** confine local references to spec root ([#369](https://github.com/studio-design/gesso/issues/369)) ([8043ac0](https://github.com/studio-design/gesso/commit/8043ac0f7cd7cd5c6439c8d745ef8c3f31595d5c))
* **refs:** redact credentials from remote errors ([#365](https://github.com/studio-design/gesso/issues/365)) ([0d79e38](https://github.com/studio-design/gesso/commit/0d79e38768569dfa07ca03309653ac17a1ea5b42))
* **refs:** redact response body read errors ([#367](https://github.com/studio-design/gesso/issues/367)) ([efb6556](https://github.com/studio-design/gesso/commit/efb6556f115a6082e9c8e2440969ec4d9fe3bf9f))
* **refs:** require a remote ref host allowlist ([#366](https://github.com/studio-design/gesso/issues/366)) ([9ff0f73](https://github.com/studio-design/gesso/commit/9ff0f73bb5534dbd1bdc3fa19ccf3b68c7deb95c))
* **request:** reject absent required bodies without schemas ([#353](https://github.com/studio-design/gesso/issues/353)) ([25910fd](https://github.com/studio-design/gesso/commit/25910fd804f6c00083e1a3b2ca6105bfa94aa588))
* **security:** reject malformed requirement shapes ([#354](https://github.com/studio-design/gesso/issues/354)) ([b1f4494](https://github.com/studio-design/gesso/commit/b1f44940f5c25e82a7178f47d28b53355c3dab12))
* **spec:** confine entry specs to base path ([#370](https://github.com/studio-design/gesso/issues/370)) ([f787e85](https://github.com/studio-design/gesso/commit/f787e857e4b72bf1a32132ad6791aa5eba35deb6))


### Code Refactoring

* **api:** internalize implementation types ([#359](https://github.com/studio-design/gesso/issues/359)) ([76086da](https://github.com/studio-design/gesso/commit/76086dac1f8d57beb973c4331ea1bcd15a7cc08a))
* **exception:** remove deprecated ref reasons ([#358](https://github.com/studio-design/gesso/issues/358)) ([ccbf8cb](https://github.com/studio-design/gesso/commit/ccbf8cba80b319bb589f625e1e9dedad5160b214))
* **response:** require strict tracker dependency ([#355](https://github.com/studio-design/gesso/issues/355)) ([584165f](https://github.com/studio-design/gesso/commit/584165ff950d067b329ae3ba14f1653ed8df8231))

## [2.0.0-beta.2](https://github.com/studio-design/gesso/compare/v2.0.0-beta.1...v2.0.0-beta.2) (2026-07-15)


### Bug Fixes

* **fuzz:** make Laravel exploration examples executable ([#349](https://github.com/studio-design/gesso/issues/349)) ([a0d2f08](https://github.com/studio-design/gesso/commit/a0d2f08258eccf544b1fb209412a734efb173fbd))

## [2.0.0-beta.1](https://github.com/studio-design/gesso/compare/v1.10.0...v2.0.0-beta.1) (2026-07-15)


### ⚠ BREAKING CHANGES

* **identity:** rename diagnostic and resolver identifiers ([#344](https://github.com/studio-design/gesso/issues/344))
* **coverage:** publish the gesso json contract ([#343](https://github.com/studio-design/gesso/issues/343))
* **cli:** consolidate commands under gesso ([#342](https://github.com/studio-design/gesso/issues/342))
* **laravel:** adopt the gesso configuration identity ([#341](https://github.com/studio-design/gesso/issues/341))
* **namespace:** adopt the gesso package identity ([#340](https://github.com/studio-design/gesso/issues/340))
* **runtime:** require php 8.3 and maintained test runners ([#338](https://github.com/studio-design/gesso/issues/338))

### Features

* **cli:** consolidate commands under gesso ([#342](https://github.com/studio-design/gesso/issues/342)) ([c597f19](https://github.com/studio-design/gesso/commit/c597f1928c07ff9ac34391eeca0eece8c789b4c2))
* **coverage:** publish the gesso json contract ([#343](https://github.com/studio-design/gesso/issues/343)) ([0f51511](https://github.com/studio-design/gesso/commit/0f51511ba6c59abe3311cfd3152c7c4638e9296c))
* **identity:** rename diagnostic and resolver identifiers ([#344](https://github.com/studio-design/gesso/issues/344)) ([286f099](https://github.com/studio-design/gesso/commit/286f09914a3c596c6635b935fcdae1705b5c5291))
* **laravel:** adopt the gesso configuration identity ([#341](https://github.com/studio-design/gesso/issues/341)) ([768dc39](https://github.com/studio-design/gesso/commit/768dc393186617c43d71c0e6219f0206fedf577d))
* **namespace:** adopt the gesso package identity ([#340](https://github.com/studio-design/gesso/issues/340)) ([29a96d9](https://github.com/studio-design/gesso/commit/29a96d97aaee94a2934f441922abfbe97d1f1395))
* **runtime:** require php 8.3 and maintained test runners ([#338](https://github.com/studio-design/gesso/issues/338)) ([36d46d9](https://github.com/studio-design/gesso/commit/36d46d98bc91faa36aaff5eea8c1531500383549))

## [1.10.0](https://github.com/studio-design/gesso/compare/v1.9.0...v1.10.0) (2026-07-14)


### Features

* **cli:** add gesso command entry point ([#330](https://github.com/studio-design/gesso/issues/330)) ([5556e05](https://github.com/studio-design/gesso/commit/5556e0585ccc08a2861e487189cf1625c0159530))
* **compatibility:** add gesso namespace aliases ([#328](https://github.com/studio-design/gesso/issues/328)) ([3e3d66c](https://github.com/studio-design/gesso/commit/3e3d66ca7a3f9e45bd6ef033efc4608b00663902))

## [1.9.0](https://github.com/studio-design/gesso/compare/v1.8.0...v1.9.0) (2026-07-13)


### Features

* **cli:** add pre-test OpenAPI doctor command ([#291](https://github.com/studio-design/gesso/issues/291)) ([9b6c1f0](https://github.com/studio-design/gesso/commit/9b6c1f0aee6d9cf95db8e6fa346289021629f8c2))
* **fuzz:** add advanced generation strategies ([#296](https://github.com/studio-design/gesso/issues/296)) ([40c787f](https://github.com/studio-design/gesso/commit/40c787fd34061c9551cf111fba77840c21fb8724))
* **fuzz:** add whole-spec exploration ([#295](https://github.com/studio-design/gesso/issues/295)) ([9b30ab2](https://github.com/studio-design/gesso/commit/9b30ab25750704270b1fd1b6f3ab6b5c1f619e04))
* **fuzz:** generate values for common hostname patterns ([#312](https://github.com/studio-design/gesso/issues/312)) ([56e2592](https://github.com/studio-design/gesso/commit/56e25927527ab2c0fe37540533b010802f428cca))
* **fuzz:** include operation context in generation failures ([#311](https://github.com/studio-design/gesso/issues/311)) ([e9a0da0](https://github.com/studio-design/gesso/commit/e9a0da0baeafa750bf505dc67c75a1138a3fab0e))
* **laravel:** add OpenAPI route parity command ([#292](https://github.com/studio-design/gesso/issues/292)) ([532bd4a](https://github.com/studio-design/gesso/commit/532bd4a2973e69cbfb854621a25c936c6fb7ed1b))
* **psr7:** add request and response validation ([#294](https://github.com/studio-design/gesso/issues/294)) ([3a64c9d](https://github.com/studio-design/gesso/commit/3a64c9dcde823e1a859ee9fcb399ff2b6145b538))
* **spec:** add OpenAPI 3.2 support ([#288](https://github.com/studio-design/gesso/issues/288)) ([d06589a](https://github.com/studio-design/gesso/commit/d06589aabcec211be90cc3dd99dfb45ec6cf6d08))
* **spec:** validate OAS 3.1/3.2 with native JSON Schema ([#289](https://github.com/studio-design/gesso/issues/289)) ([8c6416d](https://github.com/studio-design/gesso/commit/8c6416dcd7edf179010f5f1cdc71a1e146a5c403))


### Bug Fixes

* **deps:** require patched Guzzle versions ([#285](https://github.com/studio-design/gesso/issues/285)) ([32274ee](https://github.com/studio-design/gesso/commit/32274ee3208adb9db58c4b5c6c5168cf076a8615))
* **docs:** stabilize PSR-7 interface link ([#316](https://github.com/studio-design/gesso/issues/316)) ([8dd5a12](https://github.com/studio-design/gesso/commit/8dd5a12d6b3d754f70f7a5510120dc12bb5821ae))
* **fuzz:** generate common phone number patterns ([#314](https://github.com/studio-design/gesso/issues/314)) ([68653c3](https://github.com/studio-design/gesso/commit/68653c390c2ac5fd4c09807fe21897132bd13593))
* **fuzz:** generate simple fixed-quantifier regex patterns ([#310](https://github.com/studio-design/gesso/issues/310)) ([5a27f5a](https://github.com/studio-design/gesso/commit/5a27f5a5bf64dbf815a7b01ca4d790618a5ba0c2))
* **laravel:** keep large route parity JSON observable ([#309](https://github.com/studio-design/gesso/issues/309)) ([d2e3767](https://github.com/studio-design/gesso/commit/d2e37674ae3d21bdb0c9e18c89bdb74cabad91c4))
* **spec:** reject unsupported OpenAPI versions ([#287](https://github.com/studio-design/gesso/issues/287)) ([177bf35](https://github.com/studio-design/gesso/commit/177bf35ef36d0c28b7e70b6963fb53824d259924))

## [1.8.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.7.0...v1.8.0) (2026-06-03)


### Features

* **schema:** enforce discriminator.mapping via if/then lowering ([#263](https://github.com/studio-design/openapi-contract-testing/issues/263)) ([0e41606](https://github.com/studio-design/openapi-contract-testing/commit/0e416068b1035ba25226bd59b91de0a76976166a))

## [1.7.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.6.0...v1.7.0) (2026-05-18)


### Features

* **schema:** warn when dependentSchemas / dependentRequired is encountered ([#243](https://github.com/studio-design/openapi-contract-testing/issues/243)) ([8ea767e](https://github.com/studio-design/openapi-contract-testing/commit/8ea767ea1935a044cae936276e3c76b6c258d22a))
* **symfony:** add OpenApiAssertions trait for HttpFoundation contract testing ([#245](https://github.com/studio-design/openapi-contract-testing/issues/245)) ([cccc57d](https://github.com/studio-design/openapi-contract-testing/commit/cccc57d50b690f6049a3c750d5d10ba4943478ac))


### Bug Fixes

* **adapters:** align adapter JSON content-type detection with ContentTypeMatcher ([#253](https://github.com/studio-design/openapi-contract-testing/issues/253)) ([61a8299](https://github.com/studio-design/openapi-contract-testing/commit/61a8299c480de3be38c053e1e23a301046324476))
* **adapters:** type-check literal JSON null / scalar request & response bodies ([#247](https://github.com/studio-design/openapi-contract-testing/issues/247)) ([f7de459](https://github.com/studio-design/openapi-contract-testing/commit/f7de459cb09025a9d95b04466d534e005bfb2395))
* **validation:** guard response validation against malformed content and response specs ([#257](https://github.com/studio-design/openapi-contract-testing/issues/257)) ([18b0a98](https://github.com/studio-design/openapi-contract-testing/commit/18b0a983dd5e1d7be87e4f7839d440dd124d566a))
* **validation:** guard spec traversal against malformed structural nodes ([#259](https://github.com/studio-design/openapi-contract-testing/issues/259)) ([#260](https://github.com/studio-design/openapi-contract-testing/issues/260)) ([f25c0bb](https://github.com/studio-design/openapi-contract-testing/commit/f25c0bb3bc71fb753510ea27684b98404aa42b09))
* **validation:** surface a skip for non-JSON content types that declare a schema ([#254](https://github.com/studio-design/openapi-contract-testing/issues/254)) ([#255](https://github.com/studio-design/openapi-contract-testing/issues/255)) ([44169d4](https://github.com/studio-design/openapi-contract-testing/commit/44169d439d03bc0d4a256a64891b4ae1ebdc0408))

## [1.6.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.5.0...v1.6.0) (2026-05-13)


### Features

* **extension:** add default_testsuite_as_full to neutralize partial-run for defaultTestSuite-resolved selection ([#237](https://github.com/studio-design/openapi-contract-testing/issues/237)) ([ce72f9e](https://github.com/studio-design/openapi-contract-testing/commit/ce72f9eb7fba9af229f364ef0299b3946e91dd0f))

## [1.5.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.4.0...v1.5.0) (2026-05-13)


### Features

* **coverage:** add HTML output for self-contained coverage reports ([#209](https://github.com/studio-design/openapi-contract-testing/issues/209)) ([7e0186d](https://github.com/studio-design/openapi-contract-testing/commit/7e0186dae6f9f1d16e29816126ab477abf0a18af))
* **coverage:** add JSON output for machine-readable coverage reports ([#208](https://github.com/studio-design/openapi-contract-testing/issues/208)) ([d219843](https://github.com/studio-design/openapi-contract-testing/commit/d2198434ef3b43897909db4fd99929c1cef3231d))
* **coverage:** add JUnit XML output for CI dashboard integration ([#207](https://github.com/studio-design/openapi-contract-testing/issues/207)) ([5649f73](https://github.com/studio-design/openapi-contract-testing/commit/5649f73b757db2f091cb260ec59b3805ce7e2af8))
* **pest:** implement toMatchOpenApiResponseSchema / toMatchOpenApiRequestSchema ([#193](https://github.com/studio-design/openapi-contract-testing/issues/193)) ([7f295f7](https://github.com/studio-design/openapi-contract-testing/commit/7f295f7d330476caee44275e5e6e0c1be0b96209))
* **pest:** scaffold pest plugin entrypoint ([#188](https://github.com/studio-design/openapi-contract-testing/issues/188)) ([25d1fd8](https://github.com/studio-design/openapi-contract-testing/commit/25d1fd8a8f321f1f81b7e2a97529e63882f3880d))
* **strict_required:** walk nested objects and array elements when collecting always-present keys ([#231](https://github.com/studio-design/openapi-contract-testing/issues/231)) ([bbb9001](https://github.com/studio-design/openapi-contract-testing/commit/bbb90012c7d99faad6f102c828980a1facbf9ed6))
* **strict-required:** aggregate paratest worker observations via sidecar envelope v2 ([#230](https://github.com/studio-design/openapi-contract-testing/issues/230)) ([4caef4a](https://github.com/studio-design/openapi-contract-testing/commit/4caef4a2d2538d1508c47f4bbdd605459885b474))
* **validator:** add strict_required mode for detecting schema under-description ([#225](https://github.com/studio-design/openapi-contract-testing/issues/225)) ([82b315f](https://github.com/studio-design/openapi-contract-testing/commit/82b315fb7089e1d96a4fbd8323ed85e5597652bb))
* **validator:** add strict_required_per_call mode for per-call drift detection ([#232](https://github.com/studio-design/openapi-contract-testing/issues/232)) ([efaa869](https://github.com/studio-design/openapi-contract-testing/commit/efaa86990bcd44a62b6e61a7da42a18dd718ca1e))


### Bug Fixes

* **extension:** skip persistent coverage outputs on partial PHPUnit runs ([#222](https://github.com/studio-design/openapi-contract-testing/issues/222)) ([04e532d](https://github.com/studio-design/openapi-contract-testing/commit/04e532d162b9aba94a8f277455cc4d8453e2ce88))
* **ref-resolver:** preserve $ref keys inside opaque-data fields ([#220](https://github.com/studio-design/openapi-contract-testing/issues/220)) ([3acc6e1](https://github.com/studio-design/openapi-contract-testing/commit/3acc6e164c5deb285805f09dbff6657387b14dd3))
* **request:** coerce empty array body to stdClass when schema accepts object ([#218](https://github.com/studio-design/openapi-contract-testing/issues/218)) ([e599b7d](https://github.com/studio-design/openapi-contract-testing/commit/e599b7d028af2917992dddec0ce42fa26531277b))
* **schema-converter:** preserve sibling items as additionalItems when lowering prefixItems ([#213](https://github.com/studio-design/openapi-contract-testing/issues/213)) ([17cc7ee](https://github.com/studio-design/openapi-contract-testing/commit/17cc7ee7abbca51e9fde89b426be2c596e2befbc))
* **schema-converter:** recurse into if/then/else, patternProperties, propertyNames, contains, dependentSchemas ([#215](https://github.com/studio-design/openapi-contract-testing/issues/215)) ([bbd35f7](https://github.com/studio-design/openapi-contract-testing/commit/bbd35f71b69501950b269965721f79bb336af78e))

## [1.4.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.3.0...v1.4.0) (2026-05-11)


### Features

* **phpunit:** add AssertsNoEnumDrift trait for PHPUnit-aware enum drift assertions ([#186](https://github.com/studio-design/openapi-contract-testing/issues/186)) ([655ef1a](https://github.com/studio-design/openapi-contract-testing/commit/655ef1abe05574286cde602be1eb950998dfa790))


### Reverts

* ci(release-please): use GitHub App token to trigger required checks ([#183](https://github.com/studio-design/openapi-contract-testing/issues/183)) ([#184](https://github.com/studio-design/openapi-contract-testing/issues/184)) ([0bf8fe5](https://github.com/studio-design/openapi-contract-testing/commit/0bf8fe5d9603e8149ec02a5b692862e7cd12c6f4))

## [1.3.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.2.0...v1.3.0) (2026-05-08)


### Features

* **request:** auto-inject dummy credentials for non-bearer auth schemes ([#180](https://github.com/studio-design/openapi-contract-testing/issues/180)) ([14e560f](https://github.com/studio-design/openapi-contract-testing/commit/14e560fffe652c04647ad8bf1cf8bcfdf6fa7606))
* **request:** downgrade validation to skipped on documented 4xx response ([#182](https://github.com/studio-design/openapi-contract-testing/issues/182)) ([3ea6089](https://github.com/studio-design/openapi-contract-testing/commit/3ea6089550db6fd79a6c1463755a17d86dae8674))

## [1.2.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.1.0...v1.2.0) (2026-05-08)


### Features

* **schema:** resolve #[BoundToOpenApiEnum] from optional enum_spec_base_path ([#171](https://github.com/studio-design/openapi-contract-testing/issues/171)) ([d0bc6fd](https://github.com/studio-design/openapi-contract-testing/commit/d0bc6fd6c2d79e05edb917deefd22b8dc1b84b0b))


### Bug Fixes

* **coverage:** blank line between endpoint heading and response table ([#176](https://github.com/studio-design/openapi-contract-testing/issues/176)) ([f2a9710](https://github.com/studio-design/openapi-contract-testing/commit/f2a97107ddda16006fcb835a49c2e059c593ff89)), closes [#174](https://github.com/studio-design/openapi-contract-testing/issues/174)

## [1.1.0](https://github.com/studio-design/openapi-contract-testing/compare/v1.0.0...v1.1.0) (2026-05-07)


### Features

* **extension:** opt-in auto-discovery of #[BoundToOpenApiEnum] enums ([#168](https://github.com/studio-design/openapi-contract-testing/issues/168)) ([95e34a9](https://github.com/studio-design/openapi-contract-testing/commit/95e34a939b032cc6f5e0ffa1ec3eec3c1c6cdee4))
* **schema:** enum drift detection between OpenAPI spec and bound PHP enums ([#166](https://github.com/studio-design/openapi-contract-testing/issues/166)) ([7910f09](https://github.com/studio-design/openapi-contract-testing/commit/7910f09674d9ebbe20adc2b0a251e19373e075b5))

## v1.0.0 — 2026-05-01

API stability commitment release.

There is no behaviour change vs v0.19.0 — v1.0.0 is a stability promotion,
not a feature release. Every fix from the dogfood cycle
(v0.17.0 → v0.18.0 → v0.19.0) is in v1.0.0 unchanged. The internal-product
suite that surfaced #159 (root cascade dedup) and #161 (array-boundary
cascade dedup) now passes against v0.19.0 with no remaining noise; v1.0.0
freezes that surface.

What v1.0.0 commits to:

- Anything not marked `@internal` is covered by SemVer for the entire v1.x
  line. The public surface was audited end-to-end (#157), and PHPStan's
  bleedingEdge `*.internalClass` rules enforce the boundary in CI (#158)
  against the root namespace `Studio\`. Any code outside that namespace
  that constructs / calls / type-hints against / accesses constants on an
  `@internal` symbol fails the build. Downstream consumers who enable
  bleedingEdge in their own PHPStan setup get the same enforcement.
- Supported runtimes: PHP 8.2–8.4 (CI matrix), PHPUnit 11–13,
  `opis/json-schema ^2.6`, Laravel via `orchestra/testbench`
  `^9 || ^10 || ^11`. The full matrix and the policies for adding / dropping
  versions are in the README's "Versioning and support policy" section.
- Bug fixes and security updates land on the latest minor of v1.x. There is
  no LTS branch for older minors — upgrade to the latest minor to receive
  fixes.

See [UPGRADING.md](UPGRADING.md) for v0.x → v1.0.0 migration notes (in
practice: only relevant if you were calling `@internal` symbols; all
documented public surface is unchanged).

## v0.19.0 — 2026-05-01

Second dogfood-driven UX fix release. The internal-product run of v0.18.0
confirmed that the original cascade dedup landed cleanly at the document
root, but the same suite surfaced a follow-up: any `{ data: [Item] }`-shaped
envelope still produced a tower of `additionalProperties` cascade lines
because the walker bailed at the first array index. v0.19.0 extends the
walker to descend through `items` (single-schema form and Draft 07 tuple
form, including the shape `OpenApiSchemaConverter` lowers OAS 3.1
`prefixItems` to) and adds six regression tests covering tuple
out-of-range, composition above an array, mixed `properties` + `items`,
digit-only property names, empty array data, and mixed-boolean tuples.
The conservative bail-out contract is unchanged: composition keywords,
`additionalProperties: <schema>`, `patternProperties`, `additionalItems`,
and boolean schemas at item level still preserve the original message,
so a real additional-property violation is never silently swallowed.

### Fixed

- **Schema validator — `additionalProperties: false` cascade dedup now
  applies across array boundaries**. v0.18.0's dedup walked the schema
  only via `properties.<name>`, so a data path that crossed an `items`
  boundary (`{ data: [Item] }`-shaped envelopes) bailed at the array
  index and the cascade message at `[/data/0]` / `[/data/0/<inner>]`
  re-inflated the failure surface back up to the root. The walker now
  descends through `items` for int segments — both the single-schema
  form (`items: <schema>`) and the Draft 07 tuple form (`items: [...]`,
  also the shape `OpenApiSchemaConverter` lowers OAS 3.1 `prefixItems`
  to). Composition keywords, `additionalProperties: <schema>`,
  `patternProperties`, `additionalItems`, boolean schemas at item level,
  and out-of-range tuple indices still bail safely so a real
  additional-property violation is never silently swallowed.
  Closes #161.

## v0.18.0 — 2026-05-01

Dogfood-driven UX fix release. The internal-product run of v0.17.0
surfaced a single but high-impact issue: opis's `additionalProperties:
false` keyword cascaded a pseudo-error naming declared properties as
"not allowed" whenever any sub-property failed its schema, doubling
the failure count in a 1280-test suite and routinely misdirecting
contributors to the wrong fix. v0.18.0 ships the structural dedup
along with regression coverage for edge cases discovered during the
review (property names with commas, empty-string keys, leading
whitespace, JSON-Pointer-escape characters).

### Fixed

- **Schema validator — `additionalProperties: false` cascading pseudo-error
  is now stripped**. opis's `PropertiesKeyword::validate()` skips its
  `addCheckedProperties()` call whenever any sub-property fails its
  schema, leaving the validation context without `$checked`. The
  follow-on `additionalProperties: false` keyword then sees every
  property the data carries as "unchecked" and reports declared
  properties as not-allowed — a single enum failure on one property
  silently inflated into two errors, the second of which read as
  "these declared properties are not allowed by the schema", the
  opposite of what the schema actually said. The validator now walks
  opis's `ValidationError` tree, reads the raw list of "additional"
  property names from `args()['properties']`, and filters out names
  that ARE declared in the schema's `properties` keyword at that path.
  Names that survive the filter are genuinely additional; if every
  listed name was a cascade artifact the whole message is dropped.
  Mixed cases (declared failure + genuine extra) keep the real extra
  in the rewritten message. The property-name comparison is fully
  structural — raw arrays from opis + raw path segments from
  `DataInfo::fullPath()` — so property names containing commas,
  whitespace, empty strings, or JSON-Pointer-escape-worthy characters
  all compare correctly. Schemas the dedup can't resolve (composition
  keywords routing data through `oneOf` / `allOf`, missing `properties`
  keyword) keep the original message untouched. Closes #159.

## v0.17.0 — 2026-05-01

The dogfood-driven v1.0.0 release candidate. Internal-product testing of
v0.16.0 surfaced one behavioural gap (multi-JSON content-type per-status
schema selection — `application/problem+json` bodies were silently judged
against the success-shape `application/json` schema) plus three v1.0
contract items (warning channel pinning, API surface audit, `@internal`
static enforcement) that were already on the prep list. This release
lands all four. The shipped public API is now byte-equivalent to the
planned v1.0.0 contract — the only remaining v1.0.0 work is the tag bump
and the README Stability badge swap.

### Changed

- **Response validator — per-content-type schema selection for multi-JSON
  specs**. When a response carries a JSON-flavoured `Content-Type` and the
  spec declares multiple JSON keys for the same status (e.g.
  `application/json` AND `application/problem+json`), the validator now
  prefers the spec key that exactly matches the actual `Content-Type` before
  falling back to the first JSON key. Previously the first JSON key always
  won, so a problem-details body served as `application/problem+json` would
  be judged against the success-shape `application/json` schema — silently
  passing if the body happened to satisfy the success shape, or wrongly
  failing if it didn't. This is a behavioural change for users relying on
  the legacy first-JSON-wins semantics with multi-JSON specs; single-JSON
  specs and vendor `+json` suffixes the spec doesn't enumerate are
  unaffected. Closes #152.

### Documentation

- **Versioning and support policy** documented in README. New section
  pins SemVer commitments for v1.x: which classes/methods/configs are
  frozen, which are explicitly `@internal` (and therefore not covered),
  and the support matrix for PHP / PHPUnit / `opis/json-schema`. Refs
  #113.
- **Warning channel contract** is now documented in README under
  "Supported features and known limitations". Pins
  `trigger_error(..., E_USER_WARNING)` with category-tagged messages
  (`[security]`, `[OpenAPI Schema]`) as the v1.0 official API surface
  for silent-pass signals. Includes consumption recipes (PHPUnit
  `failOnWarning`, programmatic capture via `set_error_handler`,
  per-category suppression) and an explicit deferral note for the
  structured-channel alternatives (typed exceptions, PSR-3 logger,
  `OpenApiValidationResult` warnings array) — those can be added in
  v1.x as additive enhancements without breaking the v1.0 contract.
  Closes #149.

### Internal

- **`@internal` is now enforced statically**. The CI PHPStan run includes
  `bleedingEdge.neon` so `new.internalClass` / `method.internalClass` /
  `staticMethod.internalClass` / `return.internalClass` /
  `parameter.internalClass` / `classConstant.internalClass` /
  `catch.internalClass` violations fail the build. The boundary is the
  **root namespace** (`Studio`) — any code outside it that instantiates,
  calls, type-hints against, or accesses constants on an `@internal`
  symbol surfaces as a PHPStan error. Downstream consumers who enable
  bleedingEdge in their own PHPStan setup get the same enforcement
  automatically. Two third-party `@internal` exemptions are configured
  (PHPUnit `AssertionFailedError` / `Exception` and `TestCase::name()`)
  — those are PHPUnit's own contract concerns, not ours, and removing
  them would block our test code from doing perfectly normal
  exception-boundary assertions. The `phpstan/phpstan` `require-dev`
  constraint was bumped from `^2.0` to `^2.1.13` (the floor where
  these rules ship) so a lockfile downgrade cannot silently disable
  the enforcement. A regression probe at
  `tests/Fixtures/Phpstan/InternalEnforcementProbe.php` lives in the
  `Acme\PhpstanProbe` namespace with deliberate boundary crossings +
  inline `@phpstan-ignore` directives; if the rules ever stop firing,
  bleedingEdge's `reportUnmatchedIgnoredErrors` flips the suppressions
  into hard CI failures. Closes #148.
- **API surface audit for v1.0**: 28 implementation-detail classes
  picked up class-level `@internal` docblock markers so the v1.0.0
  SemVer contract excludes them. Covers the per-validator helpers
  under `Validation\Request\` / `Validation\Response\` / `Validation\Support\`,
  the `Spec\` machinery (`OpenApiSchemaConverter`, `OpenApiPathMatcher`,
  `OpenApiPathSuggester`, `OpenApiRefResolver`, `RefResolutionContext`),
  the PHPUnit `CoverageReportSubscriber`, `Coverage\CoverageMergeCommand`
  (the `bin/openapi-coverage-merge` CLI surface remains covered — the
  class itself is the implementation detail behind it), and
  `Fuzz\SchemaDataGenerator`. The `ConsoleOutput` enum is intentionally
  NOT marked `@internal` because it appears on the public
  `Coverage\ConsoleCoverageRenderer::render()` signature; its string
  values (`default`, `all`, `uncovered_only`, `active_only`) remain part
  of the v1.0 SemVer surface as the documented `console_output` config
  parameter. Wording on the existing `Internal\` and
  `Laravel\Internal\StackTraceFilter` markers normalised to the same
  boilerplate sentence. No behavioural change — the public entry points
  (`OpenApiResponseValidator`, `OpenApiRequestValidator`,
  `OpenApiCoverageTracker`, `Coverage\*` renderers,
  `Fuzz\OpenApiEndpointExplorer`, `Laravel\*`, attributes, exceptions,
  enums, `OpenApiSpecLoader`) remain user-callable. Refs #113.

### Fixed

- **Schema converter — `discriminator.mapping` silent-strip** now emits a
  one-shot `E_USER_WARNING` when first encountered. The keyword is OAS-only
  and was already stripped before handing the schema to opis, but the
  silent strip meant a polymorphic body with the wrong `discriminator`
  value would pass as long as it satisfied any branch — masking serialiser
  bugs. The warning surfaces this so users notice the unenforced mapping.
  The strip behaviour itself is unchanged. Closes #147.
- **Schema converter — unknown `format` keywords now warn**. opis silently
  accepts any string for unrecognised `format` values, so a typo like
  `format: emial` (instead of `email`) was passing every string. The
  converter now emits a one-shot `E_USER_WARNING` per unknown format value
  on conversion. Allowlist covers all 19 opis Draft 06+ formats plus the
  7 OAS advisory hints (`int32`, `int64`, `float`, `double`, `byte`,
  `binary`, `password`) which are deliberately not enforced and do not
  warn. Closes #151.

## v0.16.0 — 2026-05-01

The "v1.0.0 hardening" release: a competitive review against Spectator,
league/openapi-psr7-validator, osteel, and kirschbaum surfaced six
silent-pass bugs in the OAS-to-Draft-07 conversion plus a content-type
range matching gap. All six are fixed below, and the security validator
now warns loudly when oauth2 / openIdConnect / mutualTLS / http-basic /
http-digest schemes are encountered (previously silent — the worst-class
failure mode for a contract-testing tool). The API surface picks up
`@internal` markers on test/serialisation helpers so v1.0.0 can freeze
the public API without those leaking into the SemVer contract. The
release also lands tag-driven release automation, CI hardening, and
end-to-end fixture coverage for every README-claimed schema feature.

### Fixed

- **Schema converter — `nullable: true` next to `enum`** now appends `null` to
  the enum so opis Draft 07 actually accepts null values. Previously only
  `type` was rewritten, causing `enum: ["a", "b"]` + `nullable: true` to
  reject `null` against the enum constraint even though OAS 3.0 considers
  null a valid value.
- **Schema converter — `examples` (Draft 2020-12 array form)** is now
  stripped from OAS 3.0 schemas as well as 3.1. Singular `example` was
  already removed for both versions; `examples` was inconsistently kept on
  3.0, leaving an unrecognised Draft 07 keyword in the output.
- **Schema converter — OAS 3.1 `const`** is now lowered to `enum: [value]`.
  Draft 07 has no native `const`, so the keyword silently passed before —
  a `const: "fixed"` schema would accept any value of the right type.
- **Schema converter — `unevaluatedProperties` / `unevaluatedItems`** now
  emit a one-shot `E_USER_WARNING` when first encountered. opis Draft 07
  has no implementation for these 2019-09 keywords, so the constraint
  silently dropped before — a contract test relying on `unevaluatedProperties:
  false` for object closure would always pass. Earlier work in this cycle
  also wrongly listed `patternProperties`, `contentMediaType`, and
  `contentEncoding` as unsupported; opis Draft 06+ implements all three
  natively, so warning about them was misinformation. The warning set is
  now trimmed to the two keywords genuinely dropped.
- **Schema converter — `$schema` is now stripped** from converter output.
  An OAS 3.1 author who declared `$schema: ".../draft/2020-12/schema"` on
  an inline schema would force opis to interpret our already-Draft-07-
  lowered schema under 2020-12, where the array-form `items` we emit for
  `prefixItems` is invalid. Stripping keeps the validator draft consistent
  with what the converter actually produces.
- **Validator was running against opis Draft 2020-12 instead of Draft 07**.
  `OpenApiSchemaConverter` lowers OAS 3.1 keywords to Draft 07 (e.g.
  `prefixItems` → array-form `items`, valid Draft 07 tuple validation but
  rejected by 2020-12). The runner did not pin opis to a draft version,
  so opis used its 2020-12 default and rejected populated `prefixItems`
  shapes with `InvalidKeywordException`. Surface only because no fixture
  posted real data through a tuple shape — `OpenApiSchemaConverterTest`
  unit tests verified the conversion result but not that opis could
  validate against it. Now the runner explicitly calls
  `parser()->setDefaultDraftVersion('07')`.
- **Content-type matcher — wildcard ranges**. `findContentTypeKey()` now
  resolves with most-specific-first priority: exact match → `<type>/*` →
  `*/*`. `findJsonContentType()` resolves with literal `application/json`
  / `+json` first, falling back to `application/*` only — `text/*`,
  `image/*`, `multipart/*`, and `*/*` are intentionally NOT returned as
  JSON-acceptable, since routing those through JSON schema validation
  would re-introduce the silent-pass class this fix is meant to eliminate.
  Specs using OpenAPI 3.x §4.7.10 media-type ranges previously skipped
  JSON schema validation silently because the matcher only compared
  literally.
- **Security validator — `oauth2` / `openIdConnect` / `mutualTLS` / `http`
  (non-`bearer`) silent-pass** now emits a one-shot `E_USER_WARNING` per
  scheme name on first encounter. The validator continues to silently pass
  requirements containing only these schemes (false-negative avoidance —
  blocking a test for a spec we cannot evaluate is worse than letting it
  through), but the warning surfaces the limitation so a green test against
  an unauthenticated request does not stay invisible. This is the
  worst-class silent failure for a contract-testing tool, and matches the
  schema-converter precedent of warning loudly when a constraint is not
  being enforced. Closes #146.

### Changed

- **Public-API hygiene** — `OpenApiSpecLoader::clearCache()` / `evict()` /
  `reset()`, `OpenApiCoverageTracker::reset()` / `exportState()` /
  `importState()`, and `ValidatesOpenApiSchema::resetValidatorCache()` are
  now annotated `@internal`. They remain `public` for the PHPUnit extension
  / paratest sidecar protocol but are no longer part of the user-facing
  surface that v1.0.0 will freeze.

### Documentation

- README gains a "Supported features and known limitations" section that
  pins down body-validation media types, parameter style support,
  security-scheme coverage, schema feature handling, HTTP-method coverage,
  and spec features that are not consulted (webhooks, callbacks, links,
  server URL templates, etc.). Important for v1.0.0 expectation-setting:
  the library favours loud failures or explicit `Skipped` outcomes over
  silent passes, but where features are out of scope it now says so
  explicitly rather than leaving users to discover it through silently
  green tests.
- New `CONTRIBUTING.md`, `SECURITY.md`, `UPGRADING.md`, GitHub issue
  templates, and pull request template. v1.0.0 will draw a wider audience
  than v0.x; structured templates reduce triage cost and pin the SemVer /
  security-disclosure expectations explicitly.

### Release infrastructure

- **CI hardening**. Added `composer-validate` and `composer-audit` jobs.
  Added a `--prefer-lowest` matrix leg so constraint changes that
  accidentally require a newer minor of opis/json-schema or PHPUnit are
  caught instead of silently breaking downstream pin-pinned consumers.
- **Tag-driven release pipeline**. Pushing a `v*` tag now runs the full
  CI matrix once more and then publishes a GitHub Release with
  auto-generated notes via `gh release create --generate-notes`. Notes
  are grouped by PR labels per `.github/release.yml`. Eliminates the
  "tagged but forgot to publish the Release" footgun.
- **PR title convention enforcement** via `amannn/action-semantic-pull-request`.
  History was already conventional-style; the workflow formalises it so
  the squash-merge commit history stays parseable for changelog
  automation.
- **`composer.json` polish** — added `scripts` (`composer test` /
  `stan` / `cs` / `cs-check` / `ci`), `support` URLs, and `archive.exclude`
  so Packagist tarballs ship without `tests/`, `.github/`, dotfiles, etc.
- **Renovate** now runs Mondays Asia/Tokyo, auto-merges runtime *patch*
  updates as well as the existing dev minor/patch group. Runtime *minor*
  stays manual because `opis/json-schema` semantics may shift.

### Internal

- **End-to-end fixture coverage filled in for every README-claimed
  schema feature.** Three new fixtures (`composition.json` covering
  `oneOf` / `anyOf` / `not` / three forms of `additionalProperties`;
  `formats-and-numeric.json` covering eight format keywords plus
  numeric constraints; `petstore-3.1.json` extended with eight new
  endpoints for OAS 3.1-specific surface) plus `FixtureCoverageTest`,
  a new integration test file that round-trips each new fixture
  through the validator pipeline. Before this work, every covered
  feature had unit-only coverage in `OpenApiSchemaConverterTest`
  with inline schemas — a regression at the spec-loader / ref-resolver
  / converter / opis-runner boundary would have escaped. Test count
  in this release line moved from 1052 to over 1080. `discriminator`
  is included in the fixture for documentation purposes only — the
  README already states it is silently stripped, and the new tests
  pin that the underlying `oneOf` union still validates correctly.

## v0.15.0 — 2026-04-30

The "v1.0 prep" release: namespaces reorganised so the public surface
reads cleanly, `Coverage/` extracted out of `PHPUnit/` so future Pest
and Symfony adapters can share it without dragging the PHPUnit runner
in, plus schema-driven request fuzzing (`ExploresOpenApiEndpoint`),
a `min_coverage` CI gate (#135), and trimmed failure stack traces
(#131). Breaking only on FQCN imports — see the migration table below.

### Changed (breaking)

- **Namespace reorganisation — top-level cleanup ahead of v1.0.0**. Twenty-two
  classes moved out of the `Studio\OpenApiContractTesting\` top-level namespace
  into focused subnamespaces (`Attribute\`, `Coverage\`, `Exception\`, `Spec\`),
  and six coverage classes moved out of `PHPUnit\` into the new `Coverage\`.
  PHPUnit/ slims down to just the runner-facing extension, subscriber, and
  console output enum.

  No compat shim — pre-1.0 breaking changes are the contract for this
  release line (see the project banner above). Update any `use` statement
  pointing at a moved class.

  | Old FQCN | New FQCN |
  | --- | --- |
  | `Studio\OpenApiContractTesting\OpenApiSpec` | `Studio\OpenApiContractTesting\Attribute\OpenApiSpec` |
  | `Studio\OpenApiContractTesting\SkipOpenApi` | `Studio\OpenApiContractTesting\Attribute\SkipOpenApi` |
  | `Studio\OpenApiContractTesting\InvalidOpenApiSpecException` | `Studio\OpenApiContractTesting\Exception\InvalidOpenApiSpecException` |
  | `Studio\OpenApiContractTesting\InvalidOpenApiSpecReason` | `Studio\OpenApiContractTesting\Exception\InvalidOpenApiSpecReason` |
  | `Studio\OpenApiContractTesting\SpecFileNotFoundException` | `Studio\OpenApiContractTesting\Exception\SpecFileNotFoundException` |
  | `Studio\OpenApiContractTesting\OpenApiSpecLoader` | `Studio\OpenApiContractTesting\Spec\OpenApiSpecLoader` |
  | `Studio\OpenApiContractTesting\OpenApiSpecResolver` | `Studio\OpenApiContractTesting\Spec\OpenApiSpecResolver` |
  | `Studio\OpenApiContractTesting\OpenApiRefResolver` | `Studio\OpenApiContractTesting\Spec\OpenApiRefResolver` |
  | `Studio\OpenApiContractTesting\RefResolutionContext` | `Studio\OpenApiContractTesting\Spec\RefResolutionContext` |
  | `Studio\OpenApiContractTesting\OpenApiSchemaConverter` | `Studio\OpenApiContractTesting\Spec\OpenApiSchemaConverter` |
  | `Studio\OpenApiContractTesting\OpenApiPathMatcher` | `Studio\OpenApiContractTesting\Spec\OpenApiPathMatcher` |
  | `Studio\OpenApiContractTesting\OpenApiPathSuggester` | `Studio\OpenApiContractTesting\Spec\OpenApiPathSuggester` |
  | `Studio\OpenApiContractTesting\OpenApiCoverageTracker` | `Studio\OpenApiContractTesting\Coverage\OpenApiCoverageTracker` |
  | `Studio\OpenApiContractTesting\EndpointCoverageState` | `Studio\OpenApiContractTesting\Coverage\EndpointCoverageState` |
  | `Studio\OpenApiContractTesting\ResponseCoverageState` | `Studio\OpenApiContractTesting\Coverage\ResponseCoverageState` |
  | `Studio\OpenApiContractTesting\InvalidThresholdConfigurationException` | `Studio\OpenApiContractTesting\Coverage\InvalidThresholdConfigurationException` |
  | `Studio\OpenApiContractTesting\PHPUnit\ConsoleCoverageRenderer` | `Studio\OpenApiContractTesting\Coverage\ConsoleCoverageRenderer` |
  | `Studio\OpenApiContractTesting\PHPUnit\MarkdownCoverageRenderer` | `Studio\OpenApiContractTesting\Coverage\MarkdownCoverageRenderer` |
  | `Studio\OpenApiContractTesting\PHPUnit\CoverageMergeCommand` | `Studio\OpenApiContractTesting\Coverage\CoverageMergeCommand` |
  | `Studio\OpenApiContractTesting\PHPUnit\CoverageThresholdEvaluator` | `Studio\OpenApiContractTesting\Coverage\CoverageThresholdEvaluator` |
  | `Studio\OpenApiContractTesting\PHPUnit\CoverageSidecarReader` | `Studio\OpenApiContractTesting\Coverage\CoverageSidecarReader` |
  | `Studio\OpenApiContractTesting\PHPUnit\CoverageSidecarWriter` | `Studio\OpenApiContractTesting\Coverage\CoverageSidecarWriter` |

  Unchanged FQCNs (kept for stability or because they live with framework code):
  the public `OpenApiResponseValidator` / `OpenApiRequestValidator` entry
  points, the top-level enums (`HttpMethod`, `OpenApiVersion`,
  `OpenApiValidationOutcome`, `SchemaContext`), `OpenApiValidationResult`,
  `SkipOpenApiResolver`, everything under `Laravel\`, `Fuzz\`, `Internal\`,
  and `Validation\`, plus the runner-facing
  `PHPUnit\{OpenApiCoverageExtension, CoverageReportSubscriber, ConsoleOutput}`.

  `phpunit.xml.dist` users: the bootstrap class
  `Studio\OpenApiContractTesting\PHPUnit\OpenApiCoverageExtension` does **not**
  change — that one stays in `PHPUnit\`.

### Added

- **#136 — Schema-driven request fuzzing (`ExploresOpenApiEndpoint` trait)**.
  Generates N happy-path request inputs for a single (method, path) operation
  directly from the OpenAPI spec — the first PHP library to ship Schemathesis
  / property-based contract testing as a built-in primitive. Spec-name
  resolution mirrors `ValidatesOpenApiSchema` (method/class `#[OpenApiSpec]`
  attribute → `openApiSpec()` override → `default_spec` config). Each generated
  case is wrapped in an `ExploredCase` DTO (body / query / headers / pathParams)
  and the returned `ExplorationCases` collection exposes both `foreach` and a
  fluent `each(callable)` helper:
  ```php
  $this->exploreEndpoint('POST', '/v1/pets', cases: 50)
      ->each(fn ($input) => $this->postJson('/api/v1/pets', $input->body)
          ->assertSuccessful());
  ```
  The HTTP path through Laravel keeps using the existing `ValidatesOpenApiSchema`
  auto-assert hook, so response validation and coverage tracking are unchanged.
  When `fakerphp/faker` is installed (already transitive via
  `orchestra/testbench`), generation produces realistic strings (email, uuid,
  URLs) and a `seed:` argument locks output for deterministic CI; without
  faker, the generator falls back to deterministic primitives that still pass
  the schema. Out-of-scope for this slice (tracked separately): boundary
  values, negative-case generation, `oneOf`/`anyOf`/`allOf` composition, regex
  `pattern`, and full-spec auto-exploration.

- **#135 — `min_coverage` threshold gate for CI**. New PHPUnit extension
  parameters `min_endpoint_coverage` / `min_response_coverage` (percent,
  optional) and `min_coverage_strict` (default `false` → warn-only, set to
  `true` to exit non-zero on a miss) make contract coverage gateable the
  same way PHPUnit's own `--coverage-threshold` works. The gate aggregates
  over every spec listed in `specs=` (raw covered/total counts are summed
  across specs, then a single percent is compared). The merge CLI gains
  matching `--min-endpoint-coverage` / `--min-response-coverage` /
  `--min-coverage-strict` flags so paratest workflows can gate too. Both
  paths emit a `[OpenAPI Coverage] FAIL: …` line to stderr on a strict
  miss (or `WARN:` when warn-only).
  - Strict mode **fails fast on an unevaluable gate**, never silently passes:
    a non-numeric / out-of-range threshold throws
    `InvalidThresholdConfigurationException` (extension) or exits 2 (merge
    CLI), and an empty test run with a configured threshold exits 1 with
    `no contract test coverage was recorded`. Warn-only mode keeps the
    historical exit codes and only logs.

### Fixed

- **#131 — Clean stack trace for contract validation failures**. PHPUnit's
  failure block no longer surfaces this library's internal frames or
  Laravel's `MakesHttpRequests` / `TestResponse` testing-concern frames
  before the user's test line. The trait intercepts the
  `AssertionFailedError` raised at its own failure sites and re-throws
  with a trimmed trace. Behavior change is trace-only — exception type,
  message, and the user-visible test line are unchanged. No user-side
  configuration is required.

## v0.14.0 — 2026-04-28

Parallel-runner support unblocks `pest --parallel` / paratest in
downstream CI. Non-breaking minor release: sequential PHPUnit behaviour
is unchanged; the new behaviour is gated on paratest's `TEST_TOKEN`
environment variable.

### Added

- **#129 — paratest / Pest `--parallel` support**. Coverage state is
  per-process, so under paratest each worker previously produced a
  partial report that either overwrote (`output_file`) or stacked
  (`GITHUB_STEP_SUMMARY`) the others. The extension now detects
  paratest workers via `TEST_TOKEN` and writes per-worker JSON sidecars
  instead of rendering. A new `vendor/bin/openapi-coverage-merge` CLI
  combines the sidecars into a single report after the parallel run
  finishes — same workflow shape as `phpunit/php-code-coverage` +
  `phpcov merge`.
- New optional `sidecar_dir` parameter on `OpenApiCoverageExtension`
  (default `sys_get_temp_dir()/openapi-coverage-sidecars`). Workers
  drop sidecars here; the merge CLI reads from the same path.
- New public APIs: `OpenApiCoverageTracker::exportState()` /
  `importState()` expose the JSON-safe state and union-merge primitives
  for callers building custom aggregators. `STATE_FORMAT_VERSION = 1`
  is stamped on every payload.
- New `vendor/bin/openapi-coverage-merge` CLI. Flags:
  `--spec-base-path`, `--specs`, `--strip-prefixes`, `--sidecar-dir`,
  `--output-file`, `--github-step-summary`, `--console-output`,
  `--no-cleanup`, `--help`.
- **Worker write failures now fail the merge loudly.** When a worker
  cannot persist its sidecar it drops a `failed-<token>.json` marker
  in the sidecar dir; the merge CLI exits non-zero (`FATAL`) when any
  markers are present, since a missing worker would silently
  under-count coverage.

### Documentation

- README adds a "Parallel test runners" section covering the workflow,
  sidecar directory defaults, the full CLI flag table, and notes on
  failure-marker handling, stale sidecars across runs, and the merge
  CLI's inability to set `allowRemoteRefs` (consumers using HTTP `$ref`
  must pre-bundle or wrap the merge step).

### Migration

- Sequential PHPUnit / Pest runs need no changes — the new code paths
  are gated on `TEST_TOKEN` (set only by paratest).
- Parallel runs require an extra step: after `pest --parallel` /
  `paratest`, run `vendor/bin/openapi-coverage-merge --spec-base-path=…
  --specs=…` to combine the sidecars into a single coverage report.

Install via `composer require --dev studio-design/openapi-contract-testing:^0.14`.

## v0.13.0 — 2026-04-25

Spec compliance + critical bug fix surfaced by the v0.12.0 dogfood
session against a real Laravel 12 project.

### Fixed

- **#124 — Empty `{}` body validates against `type: object`** (was the
  v1.0 blocker from dogfood). PHP's `json_decode('{}', true) === []`
  collided with the body validator preserving `[]` as a JSON array, so
  the natural Laravel `$response->json()` path failed against a spec
  declaring `type: object`. The body validator now coerces `[]` to
  `stdClass` when the schema's top-level type explicitly accepts an
  object (`type: object` or `type: ["object", ...]` in OAS 3.1).
  Composition keywords (`oneOf` / `anyOf` / `allOf`) intentionally do
  NOT trigger coercion — type-mismatch errors still surface for
  `type: array` schemas where the empty-array body is genuinely wrong.

### Added

- **#125 — `default` response key support**. The validator now
  consults `responses.default` when the literal status code isn't
  declared. Validation still runs the schema; the matched key is
  reported as `"default"` in `OpenApiValidationResult::matchedStatusCode()`
  and in coverage rows.
- **#126 — `1XX`/`2XX`/`3XX`/`4XX`/`5XX` range key support** (case-insensitive
  per spec; both `5XX` and `5xx` accepted). The validator now matches
  range keys when no exact status key is declared. The matched spec
  key (preserving the spec author's casing) flows through to coverage.
- Lookup priority is **exact > range > default** (the conventional
  resolution shared by major OpenAPI tooling — the spec describes the
  three forms but does not normatively rank them). Specs that declare
  both `503` and `5XX` resolve `503` to the explicit entry; `599` falls
  through to `5XX`; `418` falls through to `default` if declared.
- `tests/fixtures/specs/spec-fallback.json` exercises every priority
  branch in the new lookup.

### Changed

- **`OpenApiValidationResult::matchedStatusCode()` semantics shift**:
  pre-v0.13, this always returned the literal HTTP status string (e.g.
  `"503"`). With the new fallback, it returns the **spec key** the
  validator actually matched — so a spec declaring only `5XX` now
  reports `matchedStatusCode() === "5XX"` for a 503 response. Callers
  building `503 → row` maps from the result will see the key change
  for any status that resolves via fallback. Skipped responses still
  report the literal status (skip happens before key resolution).

### Documentation

- **#123** — README comparison table now correctly shows `✅` for
  response header validation (was `❌` despite shipping in v0.12.0).
- **#127** — README Installation section calls out the
  `symfony/yaml` requirement for YAML specs as a dedicated callout
  block, not buried in the Requirements list.

## v0.12.0 — 2026-04-25

This release closes Sprint A — every issue scheduled before v1.0 except the
monorepo split (#114). Big-ticket items: response header validation, external
`$ref` resolution (local files + opt-in HTTP(S)), and a fully overhauled
coverage tracker that records at `(status, content-type)` granularity. See
each section below for migration notes.

### Sprint A highlights

- **#110 — Response header validation**: `OpenApiResponseValidator::validate()`
  now accepts an optional `?array $responseHeaders` and validates them against
  the spec's `headers:` block on the matched response. Errors use the
  `[response-header.<Name>]` prefix. The Laravel trait wires this in
  automatically by passing `$response->headers->all()`.
- **#108 — External `$ref` resolution**: relative file refs
  (`./schemas/pet.yaml#/Pet`) now resolve transparently at spec load time;
  cycles, broken paths, and missing files surface as structured errors rather
  than crashes. Opt-in HTTP(S) ref resolution is available by passing a
  PSR-18 `ClientInterface` + PSR-17 `RequestFactoryInterface` to
  `OpenApiSpecLoader::configure()` with `allowRemoteRefs: true` —
  Guzzle / Symfony HttpClient both work. See `composer.json` `suggest`.
- **#112 — README competitor comparison**: full feature matrix vs Spectator,
  league/openapi-psr7-validator, hkulekci/...

### Breaking — coverage granularity (#111)

- **Coverage granularity expanded** to `(method, path, statusCode, contentType)`
  ([#111](https://github.com/studio-design/openapi-contract-testing/issues/111)).
  - `OpenApiCoverageTracker::record()` is **removed**. Use the new
    `recordRequest(spec, method, path)` and
    `recordResponse(spec, method, path, statusKey, contentTypeKey, schemaValidated, skipReason?)`.
    Library-internal call sites (the Laravel trait) are updated automatically;
    direct callers must migrate. `$contentTypeKey` is `?string`: pass `null`
    when no content-type lookup applies (e.g. the response was skipped before
    content negotiation, or it is a 204-style entry) — null is internally
    stored under the `*` sentinel and reconciled against spec declarations
    that have no `content` block.
  - `OpenApiCoverageTracker::__construct` is now `private`. The class was
    static-only in practice but you could previously call `new` on it; that
    now raises `Error`. Use the static API directly.
  - `OpenApiCoverageTracker::computeCoverage()` returns a new shape with
    per-endpoint sub-rows (one per declared `(status, content-type)` pair),
    response-level totals, an `EndpointSummary['state']` field
    (`all-covered` | `partial` | `uncovered` | `request-only`), and an
    `unexpectedObservations` list. Old keys (`covered`, `uncovered`, `total`,
    `coveredCount`, `skippedOnly`, `skippedOnlyCount`) are gone.
  - `OpenApiCoverageTracker::getCovered()` is retained as a diagnostic shim
    returning `array<spec, array<"METHOD path", true>>`. Prefer
    `hasAnyCoverage(spec): bool` for presence checks and `computeCoverage()`
    for full results.
  - `MarkdownCoverageRenderer` and `ConsoleCoverageRenderer` produce
    visibly different output (per-endpoint sub-rows, partial/skipped
    markers). Consumers that scrape these outputs may need updates.
  - `OpenApiResponseValidator::validate()` now returns
    `OpenApiValidationResult::skipped()` (was: silent `success()`) when the
    spec declares only non-JSON content types and the caller did not supply
    a `responseContentType` — there is no schema engine to validate against,
    so coverage records the response as `skipped` instead of crediting it
    as validated. Callers that pass the actual response Content-Type
    continue to be marked `validated` whenever the type is in the spec.
  - Coverage rates are now reported at **two granularities** — endpoint
    (`endpointFullyCovered / endpointTotal`) and response definition
    (`responseCovered / responseTotal`).

### Added

- `OpenApiValidationResult::matchedStatusCode()` and `matchedContentType()`
  expose which spec response key and media-type key the validator selected,
  so coverage tracking can record per-pair granularity. For skipped
  responses, `matchedStatusCode()` is the **literal HTTP status string**
  (e.g. `"503"`) and is reconciled to spec range keys (`5XX` / `5xx` /
  `default`) at compute time.
- `OpenApiCoverageTracker::ANY_CONTENT_TYPE` (`"*"`) sentinel for responses
  recorded before content-type lookup (skipped, 204, non-JSON-only).
- `Validation/Response/ResponseBodyValidationResult` DTO carries the body
  validator's errors plus the matched spec content-type key. Replaces the
  bare `string[]` return.
- New fixture `tests/fixtures/specs/range-keys.json` exercising spec-side
  `5XX` and `default` response keys for reconciliation tests.
- `CoverageReportSubscriber` extracted from the inline anonymous subscriber
  in `OpenApiCoverageExtension` so PHPStan can resolve the imported
  `CoverageResult` shape end-to-end.

### Changed

- `Validation/Response/ResponseBodyValidator::validate()` returns
  `ResponseBodyValidationResult` instead of `string[]`. Internal class —
  external callers were not expected, but if you instantiated it directly,
  unwrap `->errors` from the new return value.
- `Validation/Support/ContentTypeMatcher::findContentTypeKey()` is added
  to surface the spec's literal media-type key (with original casing)
  matching a normalized content-type. Used by the body validator and
  coverage tracker so the spec author's casing is preserved in reports.

### Notes

- Spec-undefined statuses observed at runtime (e.g. real `503` against a
  spec that declares neither `503` nor `5XX`) now appear in
  `EndpointSummary['unexpectedObservations']` rather than silently inflating
  endpoint coverage. Behavior change worth flagging for users that relied
  on the old loose counting.
- Skip-by-status-code remains opt-in via `skip_response_codes`; matched
  literal statuses (e.g. `"503"`) reconcile against any spec range key
  (`5XX` / `5xx` / `default`) declared on the same endpoint at compute
  time, so a `5\d\d` skip on an endpoint declaring `5XX: application/json`
  surfaces as `skipped` rather than `uncovered`.
- A spec that declares both `default` and `5XX` for the same content-type
  on the same endpoint is treated as **two distinct response definitions**
  in the totals — a single `503` recording credits both. Spec authors
  rarely write both; if they do, response-level totals reflect that.
- `OpenApiCoverageTracker::computeCoverage()` emits `E_USER_WARNING`
  (visible to PHPUnit) when the spec contains structurally invalid
  branches inside `paths` (e.g. `responses: 200` as a scalar). Coverage
  proceeds with the malformed entries omitted; without the warning the
  user would silently see a smaller `responseTotal` than reality.

### Other changes since v0.11.0

40 PRs landed in this window. Highlights not already covered above:

- Auto-validate-request hook (#69 — Laravel trait validates the request
  body, query, headers, cookies, and security against the spec on every
  HTTP test call when `auto_validate_request: true`)
- Auto-inject-dummy-bearer for `actingAs()` tests (#75)
- `withoutValidation()` / `withoutResponseValidation()` /
  `withoutRequestValidation()` per-test scoped opt-outs
- `skipResponseCode()` per-test fluent API on top of the config-level
  `skip_response_codes` (#76)
- `#[SkipOpenApi]` attribute for class- and method-level opt-outs (#55)
- `#[OpenApiSpec]` attribute for class- and method-level spec selection
- `OpenApiValidationOutcome` enum — exhaustive `match` over
  `Success` / `Failure` / `Skipped` instead of the two prior bool predicates
- Per-sub-validator error boundary (#92) — opis `RuntimeException`
  thrown from a body or header validator no longer aborts the whole
  orchestrator; surfaces as a structured `[response-body]` /
  `[response-header]` error string with the original `getPrevious()`
  chain preserved
- YAML spec loading via `symfony/yaml` (#80)
- Internal `$ref` resolution (#77)
- readOnly / writeOnly enforcement on response / request bodies (#52)
- Vendor-suffix JSON content types (`application/problem+json`,
  `application/vnd.api+json`, ...) treated as JSON-compatible
- Strip-prefixes (`/api`) for path matching
- `console_output` modes: `default` / `all` / `uncovered_only`
  (overridable via `OPENAPI_CONSOLE_OUTPUT` env var)

For the complete commit list:
`git log v0.11.0..v0.12.0 --oneline`.
