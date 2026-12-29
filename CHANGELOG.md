# Changelog

# 0.14.1 (2026-12-29)

## Documentation

- verify Boost examples against Laravel authorization (#221, [9d92efe](https://github.com/kirchdev/laravel-pbac/commit/9d92efe19dd35d6801ddf0d17769db5ee1c64cb7)) [#195](https://github.com/kirchdev/laravel-pbac/issues/195)

# 0.14.0 (2026-12-29)

## Features

- accept enums as role and permission names (#216, [763f246](https://github.com/kirchdev/laravel-pbac/commit/763f246f1e558b785c7e63e1077872f8f90fba1f))

## Bug Fixes

- **migrations:** use the direct endpoint of a pooled PBAC connection (#217, [2d3f21e](https://github.com/kirchdev/laravel-pbac/commit/2d3f21e7952135a510a90edd5668b7ebc549e9b8))

# 0.13.2 (2026-12-29)

## Bug Fixes

- **types:** match the return type of forceCreate in Laravel 13.49 (#205, [de7eca7](https://github.com/kirchdev/laravel-pbac/commit/de7eca7eae8329bada0049627878216c949db53d))

# 0.13.1 (2026-12-22)

## Documentation

- publish a failed release before the next promotion (#197, [06a554b](https://github.com/kirchdev/laravel-pbac/commit/06a554b7b5a00a24016ea623110697838d4b637e))

# 0.13.0 (2026-12-17)

## ⚠ BREAKING CHANGES

- require exact holder and target morph keys (#177, [8383938](https://github.com/kirchdev/laravel-pbac/commit/8383938b1d3d4fb0e9f5b5f41dc5a5f4bef6a646))
- restrict scoped role grants on context records (#171, [9c5be82](https://github.com/kirchdev/laravel-pbac/commit/9c5be82b1361754cf563285d7cc15c1c776be6e1))
- require holder opt-in for role inheritance (#175, [37167ef](https://github.com/kirchdev/laravel-pbac/commit/37167efb30c37a98496b77d295ee92991385933b))

## Features

- **docs:** document combining PBAC with Laravel policies (#148, [6e4d30f](https://github.com/kirchdev/laravel-pbac/commit/6e4d30f113a48097554d43c87d85460121057ccc))
- add record access discovery and batch inspection (#149, [042a970](https://github.com/kirchdev/laravel-pbac/commit/042a97021e6299fc84bcbbe788cd5cff6cdc0372))
- let login users name their PBAC actor (#152, [7e47ef5](https://github.com/kirchdev/laravel-pbac/commit/7e47ef5f2c61cc8063de70649c9b22a7ed013c10))

## Bug Fixes

- read actor role checks from the write connection (#146, [34a95ef](https://github.com/kirchdev/laravel-pbac/commit/34a95ef3d276ad94af0b02d3319fd78a8979f2ed))
- **auth:** handle nullable target contexts (#147, [e03e343](https://github.com/kirchdev/laravel-pbac/commit/e03e343a12f1785d311702605caeceb937aa93f3))
- remove grants when their target is deleted (#151, [f37a7d4](https://github.com/kirchdev/laravel-pbac/commit/f37a7d4d053f140772aea89f46151b8c0a676df2))
- **tooling:** skip CHANGELOG.md in the pre-commit formatter (#183, [b37c541](https://github.com/kirchdev/laravel-pbac/commit/b37c541737a1d4f01d6b95d84c74bc3ad1215110))
- match permission names and role command identifiers exactly (#173, [60c53f0](https://github.com/kirchdev/laravel-pbac/commit/60c53f0db996ece9ddc793b1528b84d872b35f9c))
- preserve targeted grants when syncing related IDs (#176, [b36a666](https://github.com/kirchdev/laravel-pbac/commit/b36a666cc0bc3e7ecf6dbc110e7bdbc2b355e3d1))
- resolve mapped actors for list access (#179, [881337d](https://github.com/kirchdev/laravel-pbac/commit/881337d7d80dba6545e6dd9db479bd97148fe038))
- reject flat Spatie role collisions across guards (#180, [c68233f](https://github.com/kirchdev/laravel-pbac/commit/c68233fd9e46ab8269050badea488cac9d1320ba))
- handle unsaved targets and deleted active contexts (#174, [f99bedf](https://github.com/kirchdev/laravel-pbac/commit/f99bedf79f38da22c05c56245adedb3b71b153a8))
- make role permission lookups read-only and use the writer (#170, [5a772ad](https://github.com/kirchdev/laravel-pbac/commit/5a772ad9390ae657a6016acc35634d10b33165d5))
- harden grant and assignment writes (#185, [35b10de](https://github.com/kirchdev/laravel-pbac/commit/35b10de1dd37402fb5bd2f223116815cf82fc260))
- reject top-level OR filters on pivot writes (#178, [368d2b7](https://github.com/kirchdev/laravel-pbac/commit/368d2b796c4e377338e6c19c9d78b495f3e52c45))
- batch permission lookups for large context sets (#181, [20f522e](https://github.com/kirchdev/laravel-pbac/commit/20f522e8ffb7142e2d76ac9d66479cc73e533b5a))
- use the writer for pivot relation mutations (#182, [6982968](https://github.com/kirchdev/laravel-pbac/commit/6982968901cbde88921aba469eed8848059f4771))
- scope decision cache to database connections (#172, [d21f580](https://github.com/kirchdev/laravel-pbac/commit/d21f58049414a893b647246ae40fdcf9e843ae41))
- enforce a single database connection for PBAC (#186, [31c716c](https://github.com/kirchdev/laravel-pbac/commit/31c716cde0056c31f70136f764ebbdb42d7119b6))

## Documentation

- explain why records are missing from lists (#153, [77b47b5](https://github.com/kirchdev/laravel-pbac/commit/77b47b5e46466a0c4bb04868d16d337af89c64cb))
- **agents:** require signed commits (#154, [34f1535](https://github.com/kirchdev/laravel-pbac/commit/34f153536f2bc601bd41016ce448bb1dc8366931))
- document role rollouts across contexts (#150, [06edcfa](https://github.com/kirchdev/laravel-pbac/commit/06edcfaed514a0c8ebff84592ef3f3adfdbb12bd))

## [0.12.0](https://github.com/kirchDev/laravel-pbac/compare/v0.11.2...v0.12.0) (2026-12-14)


### Features

* **docs:** add the generated brand assets ([#127](https://github.com/kirchDev/laravel-pbac/issues/127)) ([84d934f](https://github.com/kirchDev/laravel-pbac/commit/84d934fbf61c317728e0f384da36fcbab7a4552a))
* **docs:** polish the PBAC landing page ([#131](https://github.com/kirchDev/laravel-pbac/issues/131)) ([5bcba11](https://github.com/kirchDev/laravel-pbac/commit/5bcba1199e35a2b19a6ffb2689805d070aef1cbe))
* **docs:** shorten the landing terminal and consolidate features ([#133](https://github.com/kirchDev/laravel-pbac/issues/133)) ([f778ec3](https://github.com/kirchDev/laravel-pbac/commit/f778ec3ae15db2aad257e98fe74b5ed57ffb47af))
* **docs:** showcase PBAC on the landing page ([#129](https://github.com/kirchDev/laravel-pbac/issues/129)) ([8b22a34](https://github.com/kirchDev/laravel-pbac/commit/8b22a3442902ef4f71d21ebe86470214a05a03b4))


### Bug Fixes

* **docs:** update duxt to 0.23.0 ([#130](https://github.com/kirchDev/laravel-pbac/issues/130)) ([2c32960](https://github.com/kirchDev/laravel-pbac/commit/2c32960684b0c4561f8ab2b8800e5e4696fbae2e))
* **docs:** update duxt to 0.24.0 ([#132](https://github.com/kirchDev/laravel-pbac/issues/132)) ([fc16a4a](https://github.com/kirchDev/laravel-pbac/commit/fc16a4a89c97a582a64218ae0658c7508ca82cfb))
* **docs:** update duxt to 0.24.1 ([#134](https://github.com/kirchDev/laravel-pbac/issues/134)) ([ea2ab4c](https://github.com/kirchDev/laravel-pbac/commit/ea2ab4c291da6af9d6835ec3dd8314c7822d9dd9))
* **docs:** update duxt to 0.25.0 ([#135](https://github.com/kirchDev/laravel-pbac/issues/135)) ([c639a58](https://github.com/kirchDev/laravel-pbac/commit/c639a588a6c97ca1b127d89f421c2fe02343e3f0))

## [0.11.2](https://github.com/kirchDev/laravel-pbac/compare/v0.11.1...v0.11.2) (2026-12-13)


### Bug Fixes

* **docs:** name the hero comparison button Compare tools ([#124](https://github.com/kirchDev/laravel-pbac/issues/124)) ([c096192](https://github.com/kirchDev/laravel-pbac/commit/c096192caf7f6c2f6051bf32ea942076c98cdc85))

## [0.11.1](https://github.com/kirchDev/laravel-pbac/compare/v0.11.0...v0.11.1) (2026-12-13)


### Bug Fixes

* **docs:** update duxt to 0.22.1 ([#121](https://github.com/kirchDev/laravel-pbac/issues/121)) ([948a23f](https://github.com/kirchDev/laravel-pbac/commit/948a23f9c7959df1579c3a6f68da0372721d2a8d))

## [0.11.0](https://github.com/kirchDev/laravel-pbac/compare/v0.10.2...v0.11.0) (2026-12-12)


### Features

* **docs:** publish documentation release lines ([#118](https://github.com/kirchDev/laravel-pbac/issues/118)) ([6999313](https://github.com/kirchDev/laravel-pbac/commit/69993135c74dd47775808b8db73d0400306d8574))


### Bug Fixes

* **docs:** show the comparison as one table ([#117](https://github.com/kirchDev/laravel-pbac/issues/117)) ([7b0addb](https://github.com/kirchDev/laravel-pbac/commit/7b0addbab02a23ea135ec326f1e582227cf24b61))

## [0.10.2](https://github.com/kirchDev/laravel-pbac/compare/v0.10.1...v0.10.2) (2026-12-12)


### Bug Fixes

* **docs:** explain every partial comparison mark ([341b7ff](https://github.com/kirchDev/laravel-pbac/commit/341b7ffee5f42640b65d69d8603df8fd598f842d))
* **docs:** update duxt to 0.21.0 ([2ecbd98](https://github.com/kirchDev/laravel-pbac/commit/2ecbd9827d7735f89b7325027e9fa3bec71e5cc9))
* **docs:** update duxt to 0.21.0 ([#115](https://github.com/kirchDev/laravel-pbac/issues/115)) ([86f2514](https://github.com/kirchDev/laravel-pbac/commit/86f2514a2b7bcf7c2caf25042ca935fa465090e9))

## [0.10.1](https://github.com/kirchDev/laravel-pbac/compare/v0.10.0...v0.10.1) (2026-12-12)


### Bug Fixes

* **docs:** drop per-cell sources and most comparison notes ([f63ceb5](https://github.com/kirchDev/laravel-pbac/commit/f63ceb5a8fed83e8f0beef45672d123d31966968))
* **docs:** drop per-cell sources and most comparison notes ([#111](https://github.com/kirchDev/laravel-pbac/issues/111)) ([3271596](https://github.com/kirchDev/laravel-pbac/commit/327159600c255ecbb071a9a1e05fe13457ccce41))

## [0.10.0](https://github.com/kirchDev/laravel-pbac/compare/v0.9.0...v0.10.0) (2026-12-11)


### Features

* **docs:** organize package comparisons by capability ([8d99a37](https://github.com/kirchDev/laravel-pbac/commit/8d99a377c18cfa23c15da395e271ac37ecfbccf7))
* **docs:** organize package comparisons by capability ([#109](https://github.com/kirchDev/laravel-pbac/issues/109)) ([e47d3b0](https://github.com/kirchDev/laravel-pbac/commit/e47d3b0fe6ca79b3ef68aed98fd8c822a874b1b2))
* **docs:** publish upcoming documentation on main pushes ([f4752d6](https://github.com/kirchDev/laravel-pbac/commit/f4752d6bb603928bcbf710ca17a9da65324a6bd6))
* **docs:** publish upcoming documentation on main pushes ([#107](https://github.com/kirchDev/laravel-pbac/issues/107)) ([0c03be9](https://github.com/kirchDev/laravel-pbac/commit/0c03be9918fab5acbb239dfad68dc951a00cc164))


### Bug Fixes

* **docs:** trim comparison notes to material differences ([8c859e9](https://github.com/kirchDev/laravel-pbac/commit/8c859e9bed76c012634b000dac9942c57d2eb7f0))

## [0.9.0](https://github.com/kirchDev/laravel-pbac/compare/v0.8.1...v0.9.0) (2026-12-11)


### Features

* **docs:** update duxt to 0.18.0, source the comparison and add a releases page ([#104](https://github.com/kirchDev/laravel-pbac/issues/104)) ([edbacc1](https://github.com/kirchDev/laravel-pbac/commit/edbacc15e803e01b94b6dae5d56df807beea69d8))

## [0.8.1](https://github.com/kirchDev/laravel-pbac/compare/v0.8.0...v0.8.1) (2026-12-11)


### Bug Fixes

* **deps:** drop the ignore for the two framework advisories ([#100](https://github.com/kirchDev/laravel-pbac/issues/100)) ([a7403f1](https://github.com/kirchDev/laravel-pbac/commit/a7403f1f59a076866eb8f63cbf75d52d106f156d))
* **deps:** ignore two framework advisories with broken ranges ([#97](https://github.com/kirchDev/laravel-pbac/issues/97)) ([76313cf](https://github.com/kirchDev/laravel-pbac/commit/76313cf0e3b0c9d5158fbddb0ed9466b3837fa4a))
* **www:** show the shield instead of the book as the site mark ([#99](https://github.com/kirchDev/laravel-pbac/issues/99)) ([015d6d1](https://github.com/kirchDev/laravel-pbac/commit/015d6d1bebc201801f2ccdf5a14f1469039ae0b3))


### Documentation

* align the docs, README and contributing guide with the sibling repos ([#102](https://github.com/kirchDev/laravel-pbac/issues/102)) ([a03550f](https://github.com/kirchDev/laravel-pbac/commit/a03550f131f0081fa3e776ae867feca14884a2f7))
* rebuild the docs around one page per feature ([#101](https://github.com/kirchDev/laravel-pbac/issues/101)) ([b88349b](https://github.com/kirchDev/laravel-pbac/commit/b88349b27caf527244fd9dfdd15209f2c786a1e8))

## [0.8.0](https://github.com/kirchDev/laravel-pbac/compare/v0.7.2...v0.8.0) (2026-12-09)


### ⚠ BREAKING CHANGES

* bind roles to individual context models
* Replace organisation roles and resolver APIs with model contexts.

### Features

* bind roles to individual context models ([a5544dd](https://github.com/kirchDev/laravel-pbac/commit/a5544dd66e6a9825cd8215efd08806bca4135c20)), closes [#88](https://github.com/kirchDev/laravel-pbac/issues/88)
* cache stored access policies per request ([d101419](https://github.com/kirchDev/laravel-pbac/commit/d10141997dd6751582f8ae6bd07a055712a73797)), closes [#86](https://github.com/kirchDev/laravel-pbac/issues/86)
* check authorization across multiple contexts ([6a03050](https://github.com/kirchDev/laravel-pbac/commit/6a030504aab961537037ccf8e788e04dbb0f8826)), closes [#89](https://github.com/kirchDev/laravel-pbac/issues/89)
* enforce registered access policies before role checks ([af1086a](https://github.com/kirchDev/laravel-pbac/commit/af1086a84986debedf24cedbe3bfe182e5f02ce4)), closes [#79](https://github.com/kirchDev/laravel-pbac/issues/79)
* inherit context roles through direct team membership ([203cf1e](https://github.com/kirchDev/laravel-pbac/commit/203cf1eb4547c305e669b5d8141da9f9fcc5f79d)), closes [#77](https://github.com/kirchDev/laravel-pbac/issues/77)
* manage restricted role assignments from artisan ([34e8165](https://github.com/kirchDev/laravel-pbac/commit/34e81651b95879de2758a416d8784db127386d2a)), closes [#87](https://github.com/kirchDev/laravel-pbac/issues/87)
* manage stored policy entries by id ([f2e0b19](https://github.com/kirchDev/laravel-pbac/commit/f2e0b19eba6966d546f16e7424e7367dc1c5119b)), closes [#87](https://github.com/kirchDev/laravel-pbac/issues/87)
* publish the organisation role upgrade separately ([1bf1d56](https://github.com/kirchDev/laravel-pbac/commit/1bf1d567a42a2211e91617469f35f844fcd7fb1e)), closes [#85](https://github.com/kirchDev/laravel-pbac/issues/85)
* scope role assignments to model contexts ([1da3b4e](https://github.com/kirchDev/laravel-pbac/commit/1da3b4e1908469f83884becf706470db172a3667)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* support conditions on role permissions ([2f9478e](https://github.com/kirchDev/laravel-pbac/commit/2f9478e722bb492348942c4931d3568a97b8f1f5)), closes [#78](https://github.com/kirchDev/laravel-pbac/issues/78)


### Bug Fixes

* clean up assignments of deleted context roles ([62f6054](https://github.com/kirchDev/laravel-pbac/commit/62f60546ccdf73603ccc5a799d5f6097417421e4)), closes [#88](https://github.com/kirchDev/laravel-pbac/issues/88)
* enforce policy lifecycle and rollback guarantees ([f443693](https://github.com/kirchDev/laravel-pbac/commit/f443693c15bc5036f2e83d04d82c4b42e5138206)), closes [#79](https://github.com/kirchDev/laravel-pbac/issues/79)
* invalidate authorization after quiet permission writes ([360dd5e](https://github.com/kirchDev/laravel-pbac/commit/360dd5e1a3ff6b8096d427fb8d7fb5abc0029109)), closes [#86](https://github.com/kirchDev/laravel-pbac/issues/86)
* keep role context types immutable after creation ([5691039](https://github.com/kirchDev/laravel-pbac/commit/56910394cc6d4b5e045f30b31c2810d3afdf6d7a)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* keep saved permission grants immutable ([c16252c](https://github.com/kirchDev/laravel-pbac/commit/c16252c660d91786be022a37903caac5ed1d85e1)), closes [#78](https://github.com/kirchDev/laravel-pbac/issues/78)
* normalize conflicting context instances ([3581a39](https://github.com/kirchDev/laravel-pbac/commit/3581a39eff46d243ab6bddb7441135468ad1b7af)), closes [#89](https://github.com/kirchDev/laravel-pbac/issues/89)
* order Spatie import pages by complete source keys ([ce80f53](https://github.com/kirchDev/laravel-pbac/commit/ce80f533f8bf01108eabd841047b047de14062be)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* preserve application columns during role upgrades ([8f0b8ac](https://github.com/kirchDev/laravel-pbac/commit/8f0b8ac8225fc7f57c507c3e500668ce083189ab)), closes [#85](https://github.com/kirchDev/laravel-pbac/issues/85)
* preserve conditional permission grants across writes and checks ([e2e3e8a](https://github.com/kirchDev/laravel-pbac/commit/e2e3e8a5fd59ba80111422a706f786201ff56c4b)), closes [#78](https://github.com/kirchDev/laravel-pbac/issues/78)
* preserve equivalent context copies ([d269105](https://github.com/kirchDev/laravel-pbac/commit/d269105ca6572012b35ae93bc26ea28f893f95ae)), closes [#89](https://github.com/kirchDev/laravel-pbac/issues/89)
* preserve exact role and grant identities during migration ([f8a93a3](https://github.com/kirchDev/laravel-pbac/commit/f8a93a3912634cabcaa069df163c929c7c8e7a0a)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* preserve grant restrictions across relationship writes ([97e7e79](https://github.com/kirchDev/laravel-pbac/commit/97e7e79b34ad1a143ba424c66c61ccf049370452)), closes [#78](https://github.com/kirchDev/laravel-pbac/issues/78)
* preserve identity defaults and foreign keys across migrations ([6d5e8a9](https://github.com/kirchDev/laravel-pbac/commit/6d5e8a9d9ba5cc6a614ac97d596a318f1a71c56b)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* preserve legacy role scopes across migration retries ([66b0085](https://github.com/kirchDev/laravel-pbac/commit/66b00857a6e18a3ffd864ff470448aa81879fc35)), closes [#85](https://github.com/kirchDev/laravel-pbac/issues/85)
* preserve persisted model identities in role operations ([5b44911](https://github.com/kirchDev/laravel-pbac/commit/5b4491152160157f1d05ff08dce21a942946d24b)), closes [#77](https://github.com/kirchDev/laravel-pbac/issues/77)
* preserve role command calls for model wrappers ([c5f1422](https://github.com/kirchDev/laravel-pbac/commit/c5f1422e11e37abfdc03d31ab1eaa7206ab2760f)), closes [#87](https://github.com/kirchDev/laravel-pbac/issues/87)
* preserve role data during organisation upgrades ([61e50b3](https://github.com/kirchDev/laravel-pbac/commit/61e50b3d353e42d7a1c664ce678ad5b49f29e6f0)), closes [#85](https://github.com/kirchDev/laravel-pbac/issues/85)
* preserve role identity and scope during context imports ([c86ccf7](https://github.com/kirchDev/laravel-pbac/commit/c86ccf7ff73bb94516f0b5f05c12a8bcd5b44e01)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* preserve team scope in Spatie imports ([19672cb](https://github.com/kirchDev/laravel-pbac/commit/19672cbbb9ec684017bbfec8e3989c7fdbf351c3)), closes [#88](https://github.com/kirchDev/laravel-pbac/issues/88)
* reject unresolved team scope in Spatie imports ([0ce058e](https://github.com/kirchDev/laravel-pbac/commit/0ce058e42fd47b89797509335a2af5c7b65b069c)), closes [#88](https://github.com/kirchDev/laravel-pbac/issues/88)
* resolve authorization in the active Octane request ([cacd801](https://github.com/kirchDev/laravel-pbac/commit/cacd8012e966f56593cebe481df0de41e0c78b14)), closes [#86](https://github.com/kirchDev/laravel-pbac/issues/86)
* resolve imported role and permission references through their parents ([53ab8e3](https://github.com/kirchDev/laravel-pbac/commit/53ab8e3b537d87a846ca4eeeff0e84665a7b9c90)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* respect transaction boundaries and policy actor types ([07189e6](https://github.com/kirchDev/laravel-pbac/commit/07189e6c04b6aa2d070c740316198e8ff071ed94)), closes [#79](https://github.com/kirchDev/laravel-pbac/issues/79)
* resume inheritance migrations with MariaDB string keys ([a253429](https://github.com/kirchDev/laravel-pbac/commit/a2534296c9cf2a54e5517b1ad0ff231fc44a0807)), closes [#77](https://github.com/kirchDev/laravel-pbac/issues/77)
* serialize role changes and revoke inheritance from deleted teams ([01d4bf9](https://github.com/kirchDev/laravel-pbac/commit/01d4bf963b7c25b43beb21808d629070700bc72f)), closes [#77](https://github.com/kirchDev/laravel-pbac/issues/77)
* serialize role context changes with assignment writes ([f9b8f16](https://github.com/kirchDev/laravel-pbac/commit/f9b8f16f4d406247919ae6f921b572a89d770d3c)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* serialize whole role changes across transaction snapshots ([11ff73a](https://github.com/kirchDev/laravel-pbac/commit/11ff73a492fc46639f86f17f67e9c234a242957f)), closes [#77](https://github.com/kirchDev/laravel-pbac/issues/77)


### Documentation

* add the missing steps to the upgrade guide ([77978e5](https://github.com/kirchDev/laravel-pbac/commit/77978e57c4c515981b9f1b79718b50924f624b4c))
* clarify quiet writes on custom permission models ([498f5b4](https://github.com/kirchDev/laravel-pbac/commit/498f5b4704a6967c9749bcf4d28c339b1c970ba6)), closes [#86](https://github.com/kirchDev/laravel-pbac/issues/86)
* clarify role type checks and upgrade cleanup ([10febcc](https://github.com/kirchDev/laravel-pbac/commit/10febcc01f61f1bd05cf7dddfc1c3e2c40db47a8)), closes [#76](https://github.com/kirchDev/laravel-pbac/issues/76)
* clarify supported permission grant writes ([97dada0](https://github.com/kirchDev/laravel-pbac/commit/97dada0a804a79e451836aaebb6bdda203af8a36)), closes [#78](https://github.com/kirchDev/laravel-pbac/issues/78)
* clarify the request lifetime of role decisions ([bbd252a](https://github.com/kirchDev/laravel-pbac/commit/bbd252ad3ecbd52cf36654c2b16a1f22df34e33c)), closes [#79](https://github.com/kirchDev/laravel-pbac/issues/79)
* document contexts, conditions and policies in full ([0fb994b](https://github.com/kirchDev/laravel-pbac/commit/0fb994bd6dae10c6eb0b49a5ff968eba400567b7)), closes [#61](https://github.com/kirchDev/laravel-pbac/issues/61)
* drop the removed cache settings from the README ([0e690ff](https://github.com/kirchDev/laravel-pbac/commit/0e690ff94953f68951177a566201c4c11cb869a3))
* record the architecture decisions behind roles, contexts and policies ([c66e2aa](https://github.com/kirchDev/laravel-pbac/commit/c66e2aa3aa21c1233bc886e523c4609e9949cf8c))


### Refactor

* remove the unused cache settings ([6e25d6c](https://github.com/kirchDev/laravel-pbac/commit/6e25d6c26ed08cbfbba2d9766d70a33234745f05))
* remove the unused trace switch ([5b5463e](https://github.com/kirchDev/laravel-pbac/commit/5b5463eb63a76f06f3c94182c016cbc0d72fd679))

## [0.7.2](https://github.com/kirchDev/laravel-pbac/compare/v0.7.1...v0.7.2) (2026-12-08)


### Bug Fixes

* limit role syncing to the selected organisation scope ([8dce4d7](https://github.com/kirchDev/laravel-pbac/commit/8dce4d7887654a565eb885bfc8e5cff87efb0772)), closes [#80](https://github.com/kirchDev/laravel-pbac/issues/80)


### Documentation

* link the package's ports to the other Laravel stacks ([0267827](https://github.com/kirchDev/laravel-pbac/commit/0267827785055d72a903f89995b658701f51aa14))
* name the frameworks Laravel for Go and Laravel for Rust ([#75](https://github.com/kirchDev/laravel-pbac/issues/75)) ([09fe574](https://github.com/kirchDev/laravel-pbac/commit/09fe574785452b22feb36baa18acb9fd7bb3f43b))

## [0.7.1](https://github.com/kirchDev/laravel-pbac/compare/v0.7.0...v0.7.1) (2026-11-25)


### Bug Fixes

* **types:** declare the trace and last-decision methods on the Pbac facade ([0800629](https://github.com/kirchDev/laravel-pbac/commit/0800629c521dd32f2dc80afef7e294927dde402b))


### Documentation

* **agents:** drop the CLAUDE.md mirror in favour of AGENTS.md ([1821f35](https://github.com/kirchDev/laravel-pbac/commit/1821f35b2546309c11bd4a619255c1948252cbfa))
* **agents:** trim AGENTS.md to its rules and traps ([d42cd82](https://github.com/kirchDev/laravel-pbac/commit/d42cd8244a99210b3b9c42bb9f85569fecfb135d))
* **contributing:** trim the guide and correct the branch and tooling facts ([4227ecd](https://github.com/kirchDev/laravel-pbac/commit/4227ecd1709b432f627f4e21b599f1bef6b783d8))
* correct the trace and octane facts in the spatie migration guide ([ab5ff29](https://github.com/kirchDev/laravel-pbac/commit/ab5ff2976783a080067e584777045dfb002b0bf7))
* drop the hand-written table of contents from the spatie guide ([15be371](https://github.com/kirchDev/laravel-pbac/commit/15be371ffeb540e572ca72dc79a98c1d2478b800))
* move the spatie migration guide into a duxt guides section ([5410355](https://github.com/kirchDev/laravel-pbac/commit/541035536e4aefcbd18e1bf095e8a46d95dc4888))
* **readme:** correct stale facts and restore the canonical section order ([3a2815c](https://github.com/kirchDev/laravel-pbac/commit/3a2815c01a916df0deadab020ea6f75769012f53))
* **readme:** fold reference detail into collapsible blocks ([7aa45e1](https://github.com/kirchDev/laravel-pbac/commit/7aa45e13350be87d299bf69772cfa7a92482f8bb))
* **readme:** state that an allowed response carries no reason message ([d52df75](https://github.com/kirchDev/laravel-pbac/commit/d52df75d7ab7cdc8101d221b66516e6f3a455dab))

## [0.7.0](https://github.com/kirchDev/laravel-pbac/compare/v0.6.1...v0.7.0) (2026-10-12)


### ⚠ BREAKING CHANGES

* move to pnpm 12
* this repository now requires pnpm 12.

### Features

* **ci:** call the central workflow bodies instead of copying them ([48fe9ee](https://github.com/kirchDev/laravel-pbac/commit/48fe9ee90e155bab58d4efe548673d4cd665cd1d))


### Bug Fixes

* **ci:** bump the bodies to v0.1.2 ([cdb689d](https://github.com/kirchDev/laravel-pbac/commit/cdb689db51edffc4a46d5b78a10aaa881d28a1e5))
* **ci:** bump the workflow bodies to v0.1.3 ([5184fa0](https://github.com/kirchDev/laravel-pbac/commit/5184fa0827938aba355ebed7bc987015233f25b8))
* **ci:** grant the permissions the called bodies need ([5d14099](https://github.com/kirchDev/laravel-pbac/commit/5d14099629f1409141b67e52a9c85c90aa4eaf69))
* **ci:** pin the workflow bodies to v0.2.0 and drop paths-ignore ([120a620](https://github.com/kirchDev/laravel-pbac/commit/120a6206b3842049de8e0b38102cbac48b30f0ec))
* **ci:** pin the workflow bodies to v0.5.0 ([ec25dce](https://github.com/kirchDev/laravel-pbac/commit/ec25dce464225dc3b5ee54cf99228bcae9d1b7e3))
* **ci:** pin the workflow bodies to v0.7.0 ([a7974b0](https://github.com/kirchDev/laravel-pbac/commit/a7974b05ef26d9a9b98c85ffdb8626120580af31))
* **config:** correct the codex policy match examples ([d40cfe3](https://github.com/kirchDev/laravel-pbac/commit/d40cfe314700d71abaa11d00decd8acb001bf4fd))


### Reverts

* go back to pnpm 11.25.0 ([9935488](https://github.com/kirchDev/laravel-pbac/commit/9935488b98962db0c78dd3e3faf10c44ec6d24fe))


### Chores

* move to pnpm 12 ([8b9f707](https://github.com/kirchDev/laravel-pbac/commit/8b9f707e5a03f24c5f6eb5c17646b08fa11221b4))
* move to pnpm 12 ([34584a9](https://github.com/kirchDev/laravel-pbac/commit/34584a9112c421bef84815d6b06b949fe5bf62f6))

## [0.6.1](https://github.com/kirchDev/laravel-pbac/compare/v0.6.0...v0.6.1) (2026-09-01)


### Bug Fixes

* **boost:** separate the resolution rule from type declarations ([1fbf8fa](https://github.com/kirchDev/laravel-pbac/commit/1fbf8fa302f8a923e987538f7374af409738aab9)), closes [#50](https://github.com/kirchDev/laravel-pbac/issues/50)
* **types:** keep the configured models across the role and permission relations ([e517d9e](https://github.com/kirchDev/laravel-pbac/commit/e517d9e233585e8e53624d04285a5180392c8c24)), closes [#50](https://github.com/kirchDev/laravel-pbac/issues/50)

## [0.6.0](https://github.com/kirchDev/laravel-pbac/compare/v0.5.0...v0.6.0) (2026-09-01)


### Features

* **boost:** ship a core guideline and a pbac-development skill ([f514aa7](https://github.com/kirchDev/laravel-pbac/commit/f514aa7078a8dbeefaaab16238bae11ca8a785c5)), closes [#46](https://github.com/kirchDev/laravel-pbac/issues/46)


### Bug Fixes

* **boost:** correct the decision-cache caveat in the skill ([7123ddd](https://github.com/kirchDev/laravel-pbac/commit/7123dddf9d287f3e48b70f9e72012149ec25a1c4)), closes [#46](https://github.com/kirchDev/laravel-pbac/issues/46)
* **boost:** order the setup steps so the list works read top to bottom ([ec03b15](https://github.com/kirchDev/laravel-pbac/commit/ec03b15e7b5f197fcaeb470f927e6fe018ca33c8)), closes [#46](https://github.com/kirchDev/laravel-pbac/issues/46)
* **boost:** publish the config before setting the key types ([81a749b](https://github.com/kirchDev/laravel-pbac/commit/81a749b07ea1810c631ce7d9bf7e0bdad951242c)), closes [#46](https://github.com/kirchDev/laravel-pbac/issues/46)


### Documentation

* **agents:** note the consumer-facing boost resources ([b4e390f](https://github.com/kirchDev/laravel-pbac/commit/b4e390fdfc80b058eb3483903a3c26d3d49d4945)), closes [#46](https://github.com/kirchDev/laravel-pbac/issues/46)

## [0.5.0](https://github.com/kirchDev/laravel-pbac/compare/v0.4.0...v0.5.0) (2026-08-31)


### ⚠ BREAKING CHANGES

* **migrations:** KirchDev\Pbac\Support\PackageMigrations is removed and PbacServiceProvider now extends Spatie\LaravelPackageTools\PackageServiceProvider. Code that booted the provider by hand must call register() before boot(). The package's own migration filenames changed; consumers only ever see the published names, which are unchanged.

### Bug Fixes

* **deps:** require laravel-package-tools 1.93.1 for the migration reuse rule ([36b7162](https://github.com/kirchDev/laravel-pbac/commit/36b71621fe62180465e2b93b066c7b5a59ee6c71)), closes [#43](https://github.com/kirchDev/laravel-pbac/issues/43)


### Performance

* **migrations:** skip the publish map outside the console ([a74da35](https://github.com/kirchDev/laravel-pbac/commit/a74da35c269628777b58d344fb34a1e5944c64ca)), closes [#43](https://github.com/kirchDev/laravel-pbac/issues/43)


### Refactor

* **migrations:** publish migrations through spatie/laravel-package-tools ([e32a141](https://github.com/kirchDev/laravel-pbac/commit/e32a141bd3c1fc6a30335057a0fb5fcbe28a81dc))

## [0.4.0](https://github.com/kirchDev/laravel-pbac/compare/v0.3.0...v0.4.0) (2026-08-27)


### ⚠ BREAKING CHANGES

* **migrations:** the package's migration filenames changed. Consumers are unaffected — they only ever see the published names, which are generated.
* **migrations:** published migrations no longer carry the package's own filenames. A consumer who relied on the removed auto-load and never published must record the published copies as run before migrating; the README upgrade note carries the recipe.
* **migrations:** migrations are no longer auto-loaded. Consumers relying on the auto-load must run `php artisan vendor:publish --tag=pbac-migrations` once; anyone who already published is unaffected, since the filenames are unchanged.

### Features

* **migrations:** publish migrations instead of auto-loading them ([6052e68](https://github.com/kirchDev/laravel-pbac/commit/6052e68db8985cf2d8b9fe0ddcb96a197321d70a)), closes [#39](https://github.com/kirchDev/laravel-pbac/issues/39)
* **migrations:** stamp published migrations at publish time ([0fe57ca](https://github.com/kirchDev/laravel-pbac/commit/0fe57ca22a5b9cc574aabe29a2fb7f0f033733cc))


### Documentation

* **migrations:** document the publish requirement and the upgrade path ([85927ff](https://github.com/kirchDev/laravel-pbac/commit/85927ff67e0cf34942d2474620cec91e88b61fac)), closes [#39](https://github.com/kirchDev/laravel-pbac/issues/39)
* **migrations:** state the unpublished upgrade as a breaking change ([691bcb9](https://github.com/kirchDev/laravel-pbac/commit/691bcb9041e6434be0e56b2ee906f07fbc649f2f))


### Refactor

* **migrations:** move publish naming into PackageMigrations ([ed610a4](https://github.com/kirchDev/laravel-pbac/commit/ed610a47d812d9bc43d77251b0268568be25f9d4))
* **migrations:** name source migrations by sequence instead of date ([160799a](https://github.com/kirchDev/laravel-pbac/commit/160799a63efd9f0b3f40c7317b6ea24968af3e2c))

## [0.3.0](https://github.com/kirchDev/laravel-pbac/compare/v0.2.0...v0.3.0) (2026-08-26)


### Features

* **console:** add role assign and revoke commands ([f3d3f4f](https://github.com/kirchDev/laravel-pbac/commit/f3d3f4f3588c87b12c49fb94bcf766d1abc2bdb9)), closes [#36](https://github.com/kirchDev/laravel-pbac/issues/36)


### Bug Fixes

* **ci:** let the queue PR body wrap itself ([8070d47](https://github.com/kirchDev/laravel-pbac/commit/8070d47e75879d4fd28b0d0ced8c60a594edda60))
* **ci:** read the Queue App PEM from this owner's own -ci mirror ([7835150](https://github.com/kirchDev/laravel-pbac/commit/7835150dc39bb8d97ac39413d11ae830b98087de))


### Documentation

* **readme:** document the role assign and revoke commands ([16f857f](https://github.com/kirchDev/laravel-pbac/commit/16f857fc754f87fc8a9e12a03f0579a0e8c0f525)), closes [#36](https://github.com/kirchDev/laravel-pbac/issues/36)

## [0.2.0](https://github.com/kirchDev/laravel-pbac/compare/v0.1.0...v0.2.0) (2026-07-26)


### Features

* **ci:** run release-please under the kirchDev Release App ([#6](https://github.com/kirchDev/laravel-pbac/issues/6)) ([870c041](https://github.com/kirchDev/laravel-pbac/commit/870c0419abb427f938e37b431e077a7b78f4957f))
* route questions, ideas and possible bugs to the Discord forum ([aaaa26c](https://github.com/kirchDev/laravel-pbac/commit/aaaa26c3ea860b354f8fda1d2d21fab7a8d55ce0))


### Bug Fixes

* align dependabot labels to the stack: convention ([da00b77](https://github.com/kirchDev/laravel-pbac/commit/da00b7793d120c449989f32303da86438910c393))
* align issue-template labels with the label catalog ([ce3aa36](https://github.com/kirchDev/laravel-pbac/commit/ce3aa3658565dba1880ed35c2224aedfc844a667))
* **dependabot:** use area:* labels so Dependabot PRs get labeled ([#17](https://github.com/kirchDev/laravel-pbac/issues/17)) ([4891691](https://github.com/kirchDev/laravel-pbac/commit/489169109f568c807b4619d31e195f42f24a160b))


### Documentation

* add AGENTS.md and document AI/skills setup ([9fda05a](https://github.com/kirchDev/laravel-pbac/commit/9fda05a7fb7aea16dace06d34755a87be16f420e))
* **changelog:** de-duplicate merge-commit entries ([ca2a071](https://github.com/kirchDev/laravel-pbac/commit/ca2a0716bb4f43204add6e5835ff8d0d003930a1))

## 0.1.0 (2026-05-21)


### ⚠ BREAKING CHANGES

* **roles:** passing a role name to assignRole/removeRole/syncRoles without an active organisation context now throws unless `global: true` is set. Existing call sites that relied on the implicit fallback must either pass `global: true`, set the organisation context, or assign by Role instance / primary key (both bypass scope resolution).

### Features

* add spatie/laravel-permission migration command and bulk role assignment API ([#4](https://github.com/kirchDev/laravel-pbac/issues/4)) ([7e352dc](https://github.com/kirchDev/laravel-pbac/commit/7e352dc76ce51a8eac1d965b706f663e63ea0075))
* gate pbac:migrate-from-spatie behind an opt-in config flag ([dd36c8d](https://github.com/kirchDev/laravel-pbac/commit/dd36c8d6598fe2bff16b6a601746e8fd5a6010f0))
* **roles:** require explicit global flag for cross-scope role mutations ([24098be](https://github.com/kirchDev/laravel-pbac/commit/24098bec4d82eb0d7d9049650bebe832edaac44f))
* scaffold laravel-pbac package ([4395272](https://github.com/kirchDev/laravel-pbac/commit/43952723f33bcabbbb4f52d14823576caa4de6f7))
* **trace:** implement decision trace redaction, logging and accessors ([b15d71c](https://github.com/kirchDev/laravel-pbac/commit/b15d71c3518f54f6931dc8b488db805e506bd4ff))


### Performance

* **authorizer:** introduce request-scoped PermissionResolver cache ([0c32645](https://github.com/kirchDev/laravel-pbac/commit/0c32645d87bcc4d3fb8379a63c8516534966e6e3))


### Documentation

* add CLAUDE.md with architecture and tooling guide ([3414430](https://github.com/kirchDev/laravel-pbac/commit/34144306943b4e6f8a9a65384b47695de3d35f0b))
* add code of conduct ([b9c3eff](https://github.com/kirchDev/laravel-pbac/commit/b9c3eff46aa25936bc9db1009f68f45f29581ed2))
* add contributing guide ([2012fa3](https://github.com/kirchDev/laravel-pbac/commit/2012fa32f98c96ae00e1d3d20ad48eaeeafd9f52))
* add migration guide from spatie/laravel-permission ([e12a49a](https://github.com/kirchDev/laravel-pbac/commit/e12a49a02363e2b9024b3b3d3ab353119e4af809))
* add security policy ([5ca398b](https://github.com/kirchDev/laravel-pbac/commit/5ca398b78bd55e741ba69028a314ed0f2e63a923))
* explain cascade-on-delete behaviour for role/permission deletions ([9c50db0](https://github.com/kirchDev/laravel-pbac/commit/9c50db0623311663294bdd7c02c08e837b6b7080))
* polish README with hero, badges, and feature highlights ([f308074](https://github.com/kirchDev/laravel-pbac/commit/f308074d88eb43cada41fea662cd52652ce91f35))
* replace em-dashes with hyphens ([8a2a878](https://github.com/kirchDev/laravel-pbac/commit/8a2a878b19c6a62c35eb86424f5086659736f5f9))
* restore em-dashes, use colons for step headings, add no-warranty notice ([9cbe83d](https://github.com/kirchDev/laravel-pbac/commit/9cbe83d6bcf470b2b1ac0fa648f7fd73a79e8c09))


### Refactor

* **spatie-migration:** extract SpatieMigrationService from console command ([0eed0ae](https://github.com/kirchDev/laravel-pbac/commit/0eed0aef2d4d47bd57a1fb2b1da43aa215a0f389))
