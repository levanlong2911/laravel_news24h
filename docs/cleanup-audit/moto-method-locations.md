# Phụ lục: vị trí hàm và điều kiện xử lý

Chụp ngày 2026-12-09. Số dòng là vị trí trước khi sửa, không phải lệnh xóa tự động. `REMOVE_AFTER_CALLERS` là ứng viên có điều kiện; giữ helper nếu code mới còn gọi. Đọc báo cáo chính trước khi dùng.

## app/Http/Controllers/Video/LegacyVideoController.php

SHA256: `a00f8843f1a67385ebb90ae1b8b1eee69ffa810085bbe061fc251c1256c77cd1`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `renderDesignImage` | 13–27 | DELETE_FILE_AFTER_ROUTES |
| `approveReference` | 29–42 | DELETE_FILE_AFTER_ROUTES |
| `deleteReference` | 44–64 | DELETE_FILE_AFTER_ROUTES |
| `lockReferences` | 66–75 | DELETE_FILE_AFTER_ROUTES |
| `writeReferencePrompt` | 77–97 | DELETE_FILE_AFTER_ROUTES |
| `writeReferencePlan` | 99–112 | DELETE_FILE_AFTER_ROUTES |
| `decideReferencePlanItem` | 114–125 | DELETE_FILE_AFTER_ROUTES |
| `renderReferencePlanItem` | 127–141 | DELETE_FILE_AFTER_ROUTES |
| `referenceSheetPreview` | 143–165 | DELETE_FILE_AFTER_ROUTES |
| `approveEnvironment` | 167–184 | DELETE_FILE_AFTER_ROUTES |
| `environment` | 186–202 | DELETE_FILE_AFTER_ROUTES |
| `createEnvironment` | 204–237 | DELETE_FILE_AFTER_ROUTES |
| `generateStoryboard` | 239–260 | DELETE_FILE_AFTER_ROUTES |
| `recheckStoryboard` | 262–273 | DELETE_FILE_AFTER_ROUTES |
| `acceptStoryboardFinding` | 275–292 | DELETE_FILE_AFTER_ROUTES |
| `confirmShotReference` | 294–311 | DELETE_FILE_AFTER_ROUTES |
| `approveStoryboard` | 313–335 | DELETE_FILE_AFTER_ROUTES |
| `sceneKeyframePreview` | 337–349 | DELETE_FILE_AFTER_ROUTES |
| `renderSceneKeyframe` | 351–378 | DELETE_FILE_AFTER_ROUTES |
| `retrySceneKeyframe` | 380–404 | DELETE_FILE_AFTER_ROUTES |
| `saveSceneReferences` | 406–428 | DELETE_FILE_AFTER_ROUTES |
| `chooseSceneKeyframe` | 430–448 | DELETE_FILE_AFTER_ROUTES |
| `chooseFilmViews` | 450–472 | DELETE_FILE_AFTER_ROUTES |
| `approveSceneKeyframe` | 474–492 | DELETE_FILE_AFTER_ROUTES |
| `keyframeJson` | 495–504 | DELETE_FILE_AFTER_ROUTES |
| `keyframeOutcome` | 506–511 | DELETE_FILE_AFTER_ROUTES |

## app/Services/VideoProjectService.php

SHA256: `877fb6dd3912d60966e65dee014a0353bab2d5a736be1c6eda2c9357e2506f52`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `__construct` | 235–267 | REMOVE_AFTER_CALLERS |
| `listAll` | 269–272 | MOVE_THEN_DELETE_FILE |
| `getdataByArticleId` | 275–295 | MOVE_THEN_DELETE_FILE |
| `getdataByprojectId` | 297–300 | MOVE_THEN_DELETE_FILE |
| `renderDesignImage` | 306–354 | REMOVE_AFTER_CALLERS |
| `approveReference` | 361–366 | REMOVE_AFTER_CALLERS |
| `deleteReference` | 371–374 | REMOVE_AFTER_CALLERS |
| `approveEnvironmentReference` | 381–389 | REMOVE_AFTER_CALLERS |
| `approveSceneKeyframe` | 397–429 | REMOVE_AFTER_CALLERS |
| `sceneKeyframeCells` | 434–463 | REMOVE_AFTER_CALLERS |
| `sceneClipCells` | 473–536 | REMOVE_AFTER_CALLERS |
| `finalCompositionCells` | 546–646 | REMOVE_AFTER_CALLERS |
| `renderFinalComposition` | 659–835 | REMOVE_AFTER_CALLERS |
| `failComposition` | 843–856 | REMOVE_AFTER_CALLERS |
| `refreshed` | 862–869 | REMOVE_AFTER_CALLERS |
| `pruneQuietly` | 871–881 | REMOVE_AFTER_CALLERS |
| `logQuietly` | 889–896 | REMOVE_AFTER_CALLERS |
| `blockingComposition` | 909–944 | REMOVE_AFTER_CALLERS |
| `leftEvidence` | 958–973 | REMOVE_AFTER_CALLERS |
| `runDirectory` | 983–995 | REMOVE_AFTER_CALLERS |
| `canonicalJson` | 1003–1018 | REMOVE_AFTER_CALLERS |
| `usedCut` | 1024–1039 | REMOVE_AFTER_CALLERS |
| `usedCutProblem` | 1046–1087 | REMOVE_AFTER_CALLERS |
| `finalCompositionManifest` | 1094–1133 | REMOVE_AFTER_CALLERS |
| `recordComposedFinal` | 1138–1161 | REMOVE_AFTER_CALLERS |
| `pruneOldFinals` | 1172–1206 | REMOVE_AFTER_CALLERS |
| `finalRowView` | 1218–1245 | REMOVE_AFTER_CALLERS |
| `keyframeCellView` | 1251–1288 | REMOVE_AFTER_CALLERS |
| `sceneSourceCells` | 1296–1322 | REMOVE_AFTER_CALLERS |
| `referenceReadiness` | 1329–1467 | REMOVE_AFTER_CALLERS |
| `referenceNeedHash` | 1470–1473 | REMOVE_AFTER_CALLERS |
| `confirmShotReference` | 1478–1531 | REMOVE_AFTER_CALLERS |
| `referenceImageFacts` | 1537–1567 | REMOVE_AFTER_CALLERS |
| `sceneSourceCell` | 1575–1652 | REMOVE_AFTER_CALLERS |
| `anchorForDisplay` | 1655–1671 | REMOVE_AFTER_CALLERS |
| `sceneManifestSlots` | 1680–1761 | REMOVE_AFTER_CALLERS |
| `manifestBasis` | 1768–1789 | REMOVE_AFTER_CALLERS |
| `referencePanel` | 1792–1809 | REMOVE_AFTER_CALLERS |
| `previousShotKeyframe` | 1814–1843 | REMOVE_AFTER_CALLERS |
| `referenceChoice` | 1846–1854 | REMOVE_AFTER_CALLERS |
| `referenceOptions` | 1860–1917 | REMOVE_AFTER_CALLERS |
| `referenceExtras` | 1924–2036 | REMOVE_AFTER_CALLERS |
| `plannedReferenceArtifacts` | 2042–2064 | REMOVE_AFTER_CALLERS |
| `referenceNeedKinds` | 2066–2078 | REMOVE_AFTER_CALLERS |
| `sceneIdentityKeys` | 2084–2089 | REMOVE_AFTER_CALLERS |
| `manifestEntry` | 2097–2102 | REMOVE_AFTER_CALLERS |
| `pickView` | 2109–2125 | REMOVE_AFTER_CALLERS |
| `approvedPlate` | 2133–2179 | REMOVE_AFTER_CALLERS |
| `filmRoomPlate` | 2184–2220 | REMOVE_AFTER_CALLERS |
| `missingRoomPlateReason` | 2223–2246 | REMOVE_AFTER_CALLERS |
| `filmRoomKeyframe` | 2251–2261 | REMOVE_AFTER_CALLERS |
| `chooseFilmKeyframe` | 2266–2304 | REMOVE_AFTER_CALLERS |
| `screenplayEnvironmentRequirement` | 2313–2352 | REMOVE_AFTER_CALLERS |
| `environmentContext` | 2358–2395 | REMOVE_AFTER_CALLERS |
| `designSpaces` | 2401–2426 | REMOVE_AFTER_CALLERS |
| `roomPhase` | 2434–2464 | REMOVE_AFTER_CALLERS |
| `sceneEnvironmentRequirement` | 2473–2512 | REMOVE_AFTER_CALLERS |
| `profiledEnvironmentRequirement` | 2523–2585 | REMOVE_AFTER_CALLERS |
| `rememberSource` | 2587–2594 | REMOVE_AFTER_CALLERS |
| `approvedPlates` | 2597–2625 | REMOVE_AFTER_CALLERS |
| `environmentProfileFor` | 2627–2643 | REMOVE_AFTER_CALLERS |
| `approvedReferenceViews` | 2646–2690 | REMOVE_AFTER_CALLERS |
| `designReferenceOptions` | 2693–2724 | REMOVE_AFTER_CALLERS |
| `referencePageData` | 2727–2761 | REMOVE_AFTER_CALLERS |
| `writeReferencePrompt` | 2767–2775 | REMOVE_AFTER_CALLERS |
| `renderReferenceDirect` | 2781–2840 | REMOVE_AFTER_CALLERS |
| `referenceSheetPreview` | 2845–2854 | REMOVE_AFTER_CALLERS |
| `renderReferenceSheet` | 2860–2914 | REMOVE_AFTER_CALLERS |
| `referencePlanSource` | 2920–3030 | REMOVE_AFTER_CALLERS |
| `referencePlanNeeds` | 3038–3089 | REMOVE_AFTER_CALLERS |
| `referencePlanCatalog` | 3094–3119 | REMOVE_AFTER_CALLERS |
| `writeReferencePlan` | 3124–3151 | REMOVE_AFTER_CALLERS |
| `decideReferencePlanItem` | 3156–3199 | REMOVE_AFTER_CALLERS |
| `renderReferencePlanItem` | 3205–3271 | REMOVE_AFTER_CALLERS |
| `referencePlanPanel` | 3276–3334 | REMOVE_AFTER_CALLERS |
| `referencePlanLinks` | 3339–3380 | REMOVE_AFTER_CALLERS |
| `environmentPageData` | 3383–3445 | REMOVE_AFTER_CALLERS |
| `selectedEnvironmentRequirements` | 3450–3499 | REMOVE_AFTER_CALLERS |
| `environmentRequirementsOf` | 3505–3547 | REMOVE_AFTER_CALLERS |
| `renderEnvironmentDirect` | 3553–3635 | REMOVE_AFTER_CALLERS |
| `environmentMediaModel` | 3640–3653 | REMOVE_AFTER_CALLERS |
| `environmentSpec` | 3661–3718 | REMOVE_AFTER_CALLERS |
| `positiveInt` | 3720–3727 | REMOVE_AFTER_CALLERS |
| `choice` | 3733–3738 | REMOVE_AFTER_CALLERS |
| `modelsWithAnEnvironmentRender` | 3741–3751 | REMOVE_AFTER_CALLERS |
| `environmentProfile` | 3753–3765 | REMOVE_AFTER_CALLERS |
| `selectedProductionScreenplay` | 3767–3770 | REMOVE_AFTER_CALLERS |
| `productionScreenplayContent` | 3773–3781 | REMOVE_AFTER_CALLERS |
| `productionSubjectKey` | 3784–3813 | REMOVE_AFTER_CALLERS |
| `referenceAnchor` | 3815–3827 | REMOVE_AFTER_CALLERS |
| `productionAnchor` | 3829–3858 | REMOVE_AFTER_CALLERS |
| `generateStoryboard` | 3862–3931 | REMOVE_AFTER_CALLERS |
| `recheckStoredStoryboard` | 3936–3981 | REMOVE_AFTER_CALLERS |
| `storedStoryboardAnswer` | 3986–4003 | REMOVE_AFTER_CALLERS |
| `planStoryboard` | 4010–4114 | REMOVE_AFTER_CALLERS |
| `storyboardFilm` | 4119–4134 | REMOVE_AFTER_CALLERS |
| `designStoryboardSource` | 4140–4174 | REMOVE_AFTER_CALLERS |
| `legacyStoryboardSource` | 4179–4198 | REMOVE_AFTER_CALLERS |
| `storyboardSourceChange` | 4204–4232 | REMOVE_AFTER_CALLERS |
| `authorScenePlan` | 4240–4371 | REMOVE_AFTER_CALLERS |
| `generateFilmCut` | 4378–4454 | REMOVE_AFTER_CALLERS |
| `filmCutInputs` | 4459–4497 | REMOVE_AFTER_CALLERS |
| `filmIdentity` | 4503–4523 | REMOVE_AFTER_CALLERS |
| `filmCutRows` | 4529–4586 | REMOVE_AFTER_CALLERS |
| `artifactFileExists` | 4588–4595 | REMOVE_AFTER_CALLERS |
| `artifactFileSize` | 4597–4604 | REMOVE_AFTER_CALLERS |
| `isLegacyFilmRow` | 4606–4611 | REMOVE_AFTER_CALLERS |
| `filmCutDrift` | 4616–4667 | REMOVE_AFTER_CALLERS |
| `filmCutView` | 4672–4705 | REMOVE_AFTER_CALLERS |
| `filmSegments` | 4712–4908 | REMOVE_AFTER_CALLERS |
| `renderFilmSegment` | 4917–4959 | REMOVE_AFTER_CALLERS |
| `chooseFilmReferenceViews` | 4965–5007 | REMOVE_AFTER_CALLERS |
| `filmSegmentPlan` | 5013–5025 | REMOVE_AFTER_CALLERS |
| `filmSegmentNeedsReview` | 5031–5061 | REMOVE_AFTER_CALLERS |
| `storyboardApproval` | 5066–5086 | REMOVE_AFTER_CALLERS |
| `storyboardFindings` | 5091–5101 | REMOVE_AFTER_CALLERS |
| `findingUnblocked` | 5104–5107 | REMOVE_AFTER_CALLERS |
| `acceptStoryboardFinding` | 5112–5156 | REMOVE_AFTER_CALLERS |
| `approveStoryboard` | 5161–5277 | REMOVE_AFTER_CALLERS |
| `latestScenePlan` | 5283–5326 | REMOVE_AFTER_CALLERS |
| `storyboardRun` | 5329–5352 | REMOVE_AFTER_CALLERS |
| `storyboardScenes` | 5355–5380 | REMOVE_AFTER_CALLERS |
| `selectedScenePlan` | 5388–5419 | REMOVE_AFTER_CALLERS |
| `commitScenePlan` | 5427–5485 | REMOVE_AFTER_CALLERS |
| `storyboardRows` | 5491–5565 | REMOVE_AFTER_CALLERS |
| `orphanScenePlan` | 5578–5609 | REMOVE_AFTER_CALLERS |
| `screenplayScenesOf` | 5615–5621 | REMOVE_AFTER_CALLERS |
| `continuableScenes` | 5627–5659 | REMOVE_AFTER_CALLERS |
| `storyboardPacket` | 5666–5746 | REMOVE_AFTER_CALLERS |
| `storyboardShots` | 5756–6020 | REMOVE_AFTER_CALLERS |
| `clipDurationsMs` | 6023–6038 | REMOVE_AFTER_CALLERS |
| `storyboardObjects` | 6044–6081 | REMOVE_AFTER_CALLERS |
| `storyboardAfterJump` | 6092–6193 | REMOVE_AFTER_CALLERS |
| `storyboardCoverage` | 6200–6244 | REMOVE_AFTER_CALLERS |
| `storyboardVisibleObjects` | 6250–6267 | REMOVE_AFTER_CALLERS |
| `storyboardStateChanges` | 6274–6303 | REMOVE_AFTER_CALLERS |
| `storyboardReferenceNeeds` | 6310–6368 | REMOVE_AFTER_CALLERS |
| `storyboardCamera` | 6371–6455 | REMOVE_AFTER_CALLERS |
| `storyboardRoomEnd` | 6458–6487 | REMOVE_AFTER_CALLERS |
| `storyboardText` | 6489–6502 | REMOVE_AFTER_CALLERS |
| `storyboardOutput` | 6512–6530 | REMOVE_AFTER_CALLERS |
| `canonical` | 6536–6553 | REMOVE_AFTER_CALLERS |
| `planShapeOf` | 6558–6600 | REMOVE_AFTER_CALLERS |
| `sceneRenderGate` | 6605–6688 | REMOVE_AFTER_CALLERS |
| `planHash` | 6691–6694 | REMOVE_AFTER_CALLERS |
| `ownedScene` | 6696–6711 | REMOVE_AFTER_CALLERS |
| `isPlaceShot` | 6713–6720 | REMOVE_AFTER_CALLERS |
| `sourceRoleForMode` | 6722–6729 | REMOVE_AFTER_CALLERS |
| `manifestEntryShaped` | 6731–6746 | REMOVE_AFTER_CALLERS |
| `sourcePairIntact` | 6752–6783 | REMOVE_AFTER_CALLERS |
| `freshApprovedSource` | 6789–6830 | REMOVE_AFTER_CALLERS |
| `snapshotSource` | 6836–6860 | REMOVE_AFTER_CALLERS |
| `snapshotSourcesIntact` | 6866–6877 | REMOVE_AFTER_CALLERS |
| `lockedAnchor` | 6882–6897 | REMOVE_AFTER_CALLERS |
| `readLockedAnchor` | 6902–6940 | REMOVE_AFTER_CALLERS |
| `anchorLockReplaced` | 6943–6951 | REMOVE_AFTER_CALLERS |
| `anchorSourceFromLock` | 6957–6960 | REMOVE_AFTER_CALLERS |
| `proposedAnchorSource` | 6963–6978 | REMOVE_AFTER_CALLERS |
| `readProposedAnchorSource` | 6981–7025 | REMOVE_AFTER_CALLERS |
| `anchorSourceFromConfirmation` | 7028–7046 | REMOVE_AFTER_CALLERS |
| `resolveSource` | 7049–7124 | REMOVE_AFTER_CALLERS |
| `snapshotKeyframeBelongsToSourceScene` | 7127–7142 | REMOVE_AFTER_CALLERS |
| `sceneKeyframeModels` | 7145–7159 | REMOVE_AFTER_CALLERS |
| `sceneKeyframeMedia` | 7165–7194 | REMOVE_AFTER_CALLERS |
| `sceneImageSpec` | 7201–7227 | REMOVE_AFTER_CALLERS |
| `buildSceneImageRequest` | 7232–7289 | REMOVE_AFTER_CALLERS |
| `specForExistingCandidate` | 7292–7363 | REMOVE_AFTER_CALLERS |
| `verifiedManifestBytes` | 7369–7403 | REMOVE_AFTER_CALLERS |
| `shotReferenceGate` | 7408–7441 | REMOVE_AFTER_CALLERS |
| `clipSourcesNeedReview` | 7443–7465 | REMOVE_AFTER_CALLERS |
| `keyframeNeedsReview` | 7467–7472 | REMOVE_AFTER_CALLERS |
| `keyframeReviewReason` | 7475–7529 | REMOVE_AFTER_CALLERS |
| `sourceLabel` | 7532–7540 | REMOVE_AFTER_CALLERS |
| `sourceState` | 7543–7564 | REMOVE_AFTER_CALLERS |
| `sceneImageView` | 7570–7610 | REMOVE_AFTER_CALLERS |
| `sceneImagePreview` | 7615–7650 | REMOVE_AFTER_CALLERS |
| `claimSceneRender` | 7655–7719 | REMOVE_AFTER_CALLERS |
| `dispatchSceneCandidate` | 7722–7762 | REMOVE_AFTER_CALLERS |
| `renderSceneImage` | 7767–7814 | REMOVE_AFTER_CALLERS |
| `saveReferenceChoice` | 7820–7907 | REMOVE_AFTER_CALLERS |
| `resumeSceneCandidate` | 7910–7964 | REMOVE_AFTER_CALLERS |
| `addUsage` | 7971–7992 | REMOVE_AFTER_CALLERS |
| `usageColumn` | 7998–8013 | REMOVE_AFTER_CALLERS |
| `storableText` | 8018–8023 | REMOVE_AFTER_CALLERS |
| `safeOutput` | 8029–8040 | REMOVE_AFTER_CALLERS |
| `quietLog` | 8043–8049 | REMOVE_AFTER_CALLERS |
| `unresolvedShotCodes` | 8055–8068 | REMOVE_AFTER_CALLERS |
| `checkShotStates` | 8074–8102 | REMOVE_AFTER_CALLERS |
| `sceneWarnings` | 8105–8130 | REMOVE_AFTER_CALLERS |
| `mentionsAny` | 8133–8142 | REMOVE_AFTER_CALLERS |
| `sceneView` | 8147–8213 | REMOVE_AFTER_CALLERS |
| `readableReview` | 8225–8257 | REMOVE_AFTER_CALLERS |
| `roundProvesPass` | 8266–8283 | REMOVE_AFTER_CALLERS |
| `readableRound` | 8288–8349 | REMOVE_AFTER_CALLERS |
| `readableUsage` | 8355–8372 | REMOVE_AFTER_CALLERS |
| `readableEvidence` | 8377–8396 | REMOVE_AFTER_CALLERS |
| `readableRoundError` | 8399–8406 | REMOVE_AFTER_CALLERS |
| `reviewForRevision` | 8411–8476 | REMOVE_AFTER_CALLERS |
| `profileForRevision` | 8481–8508 | REMOVE_AFTER_CALLERS |
| `preservationForRevision` | 8513–8530 | REMOVE_AFTER_CALLERS |
| `videoPrompt` | 8536–8564 | REMOVE_AFTER_CALLERS |
| `shotMoments` | 8567–8576 | REMOVE_AFTER_CALLERS |
| `visibleObjects` | 8583–8601 | REMOVE_AFTER_CALLERS |
| `framedObjectMoves` | 8607–8618 | REMOVE_AFTER_CALLERS |
| `objectNames` | 8624–8635 | REMOVE_AFTER_CALLERS |
| `objectLines` | 8641–8652 | REMOVE_AFTER_CALLERS |
| `changedObjectLines` | 8660–8682 | REMOVE_AFTER_CALLERS |
| `sceneSetting` | 8685–8690 | REMOVE_AFTER_CALLERS |
| `keyframeDelta` | 8692–8716 | REMOVE_AFTER_CALLERS |
| `cameraLines` | 8722–8765 | REMOVE_AFTER_CALLERS |
| `clipCamera` | 8768–8779 | REMOVE_AFTER_CALLERS |
| `spaceOfScene` | 8785–8791 | REMOVE_AFTER_CALLERS |
| `identitySummary` | 8794–8821 | REMOVE_AFTER_CALLERS |
| `headingBody` | 8823–8846 | REMOVE_AFTER_CALLERS |
| `priorityBlock` | 8848–8861 | REMOVE_AFTER_CALLERS |
| `digest` | 8864–8867 | REMOVE_AFTER_CALLERS |

## app/Http/Controllers/Video/RenderVideoController.php

SHA256: `38dde41a581deaf5428ea5fdc43a0edc3de46eb28bbbf9bd603e13d1b6f62e29`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `action` | 14–38 | KEEP_OR_REVIEW_SHARED |
| `clipAction` | 43–93 | KEEP_OR_REVIEW_SHARED |
| `sentFields` | 96–99 | KEEP_OR_REVIEW_SHARED |
| `review` | 102–110 | KEEP_OR_REVIEW_SHARED |
| `still` | 113–124 | KEEP_OR_REVIEW_SHARED |
| `index` | 126–135 | KEEP_OR_REVIEW_SHARED |
| `renderShotClip` | 138–167 | REMOVE_AFTER_CALLERS |
| `approveShotClip` | 170–181 | REMOVE_AFTER_CALLERS |
| `refusedShotClip` | 183–188 | REMOVE_AFTER_CALLERS |
| `dispatchRefusal` | 191–199 | REMOVE_AFTER_CALLERS |
| `renderFilmSegment` | 210–243 | REMOVE_AFTER_CALLERS |
| `sceneRender` | 245–281 | REMOVE_AFTER_CALLERS |
| `sceneSelect` | 283–301 | REMOVE_AFTER_CALLERS |
| `clipRefused` | 307–327 | KEEP_OR_REVIEW_SHARED |
| `sceneFile` | 333–356 | REMOVE_AFTER_CALLERS |
| `scenePoll` | 358–370 | REMOVE_AFTER_CALLERS |

## app/Services/Video/RenderVideoService.php

SHA256: `c2622cb959f4f6b2bc3d2d8cdaa69747faaab3fd078a20f12de40d472d9145e9`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `__construct` | 39–56 | KEEP_OR_REVIEW_SHARED |
| `usesShotClipFlow` | 62–65 | KEEP_OR_REVIEW_SHARED |
| `usesClipExecution` | 68–75 | KEEP_OR_REVIEW_SHARED |
| `page` | 78–123 | KEEP_OR_REVIEW_SHARED |
| `shotPanel` | 126–129 | KEEP_OR_REVIEW_SHARED |
| `motionReferenceClip` | 136–139 | KEEP_OR_REVIEW_SHARED |
| `sourceProblem` | 145–152 | KEEP_OR_REVIEW_SHARED |
| `action` | 165–272 | KEEP_OR_REVIEW_SHARED |
| `earlierAction` | 279–314 | KEEP_OR_REVIEW_SHARED |
| `clipSettingsChanges` | 322–354 | KEEP_OR_REVIEW_SHARED |
| `review` | 361–382 | KEEP_OR_REVIEW_SHARED |
| `still` | 385–396 | KEEP_OR_REVIEW_SHARED |
| `clipFile` | 403–414 | KEEP_OR_REVIEW_SHARED |
| `rendersFilmSegment` | 417–422 | REMOVE_AFTER_CALLERS |
| `sceneRender` | 431–512 | REMOVE_AFTER_CALLERS |
| `submitted` | 515–520 | REMOVE_AFTER_CALLERS |
| `sceneSelect` | 530–564 | REMOVE_AFTER_CALLERS |
| `scenePoll` | 572–588 | REMOVE_AFTER_CALLERS |
| `clipSummary` | 596–616 | REMOVE_AFTER_CALLERS |
| `clipState` | 623–669 | REMOVE_AFTER_CALLERS |
| `clipModels` | 678–702 | REMOVE_AFTER_CALLERS |

## app/Http/Controllers/Video/FinalCompositionController.php

SHA256: `4e3034f00edac302c71b224c90be146ac3d21a0c7cce96ed43928148e26bad26`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `index` | 11–30 | KEEP_OR_REVIEW_SHARED |
| `render` | 39–77 | KEEP_OR_REVIEW_SHARED |
| `file` | 83–124 | KEEP_OR_REVIEW_SHARED |
| `status` | 127–135 | KEEP_OR_REVIEW_SHARED |
| `approve` | 138–156 | KEEP_OR_REVIEW_SHARED |
| `document` | 159–175 | KEEP_OR_REVIEW_SHARED |
| `qc` | 178–187 | KEEP_OR_REVIEW_SHARED |
| `qcReview` | 190–213 | KEEP_OR_REVIEW_SHARED |
| `qcFinding` | 216–244 | KEEP_OR_REVIEW_SHARED |
| `qcSettle` | 247–263 | KEEP_OR_REVIEW_SHARED |
| `requestChanges` | 266–281 | KEEP_OR_REVIEW_SHARED |
| `qcAnswer` | 284–291 | KEEP_OR_REVIEW_SHARED |
| `usesFilmPolicyFlow` | 294–297 | KEEP_OR_REVIEW_SHARED |
| `requestPolicyFilm` | 300–330 | KEEP_OR_REVIEW_SHARED |

## app/Http/Controllers/Video/ReferenceController.php

SHA256: `fefae217bc961c3bd0366900dcffa4925a74c049707dc5c2c57e5075f327ed6d`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `index` | 11–59 | KEEP_OR_REVIEW_SHARED |
| `partsDetail` | 61–158 | KEEP_OR_REVIEW_SHARED |
| `character` | 160–222 | KEEP_OR_REVIEW_SHARED |
| `createReference` | 224–243 | REMOVE_AFTER_CALLERS |

## app/Http/Controllers/Video/SceneController.php

SHA256: `30df9fa87a8e685e02ea1a5b6a60f9633e70c368d612a115be7b37f120768333`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `run` | 15–35 | KEEP_OR_REVIEW_SHARED |
| `reset` | 37–44 | KEEP_OR_REVIEW_SHARED |
| `index` | 46–128 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoDesign.php

SHA256: `199e79ea18f8d90da72494baf6196497eccd04ad3ad27104dee5772b91781409`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `__construct` | 16–16 | KEEP_OR_REVIEW_SHARED |
| `execution` | 18–21 | KEEP_OR_REVIEW_SHARED |
| `checkVersion` | 23–26 | KEEP_OR_REVIEW_SHARED |
| `markers` | 32–37 | KEEP_OR_REVIEW_SHARED |
| `modelSheetConfig` | 43–46 | KEEP_OR_REVIEW_SHARED |
| `schemas` | 54–59 | KEEP_OR_REVIEW_SHARED |
| `pinnedSchemas` | 65–70 | KEEP_OR_REVIEW_SHARED |
| `themed` | 73–76 | KEEP_OR_REVIEW_SHARED |
| `format` | 82–90 | KEEP_OR_REVIEW_SHARED |
| `schemaText` | 93–96 | KEEP_OR_REVIEW_SHARED |
| `assembly` | 98–120 | REMOVE_AFTER_CALLERS |
| `assemble` | 122–125 | REMOVE_AFTER_CALLERS |
| `runSettings` | 128–131 | KEEP_OR_REVIEW_SHARED |
| `payload` | 140–150 | KEEP_OR_REVIEW_SHARED |
| `evaluate` | 157–199 | KEEP_OR_REVIEW_SHARED |
| `rowsSources` | 207–216 | KEEP_OR_REVIEW_SHARED |
| `rowsSchemaVersion` | 224–227 | KEEP_OR_REVIEW_SHARED |
| `decodedRows` | 236–243 | KEEP_OR_REVIEW_SHARED |
| `evaluateRows` | 250–296 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoDesignAssembly.php

SHA256: `141457561e6d88218162cb61652cc4626b288c4ed256f3f854896d6a0c6b256b`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `protocolOf` | 243–252 | REMOVE_AFTER_CALLERS |
| `sources` | 262–369 | REMOVE_AFTER_CALLERS |
| `fromDna` | 377–428 | KEEP_CURRENT_DEPENDENCY |
| `input` | 434–445 | REMOVE_AFTER_CALLERS |
| `generationSchema` | 452–561 | REMOVE_AFTER_CALLERS |
| `apiOutputSchema` | 570–593 | REMOVE_AFTER_CALLERS |
| `apiConverter` | 596–604 | REMOVE_AFTER_CALLERS |
| `fromApiCompact` | 607–635 | REMOVE_AFTER_CALLERS |
| `compactValue` | 638–645 | REMOVE_AFTER_CALLERS |
| `decodeCompact` | 651–775 | REMOVE_AFTER_CALLERS |
| `fromApiRows` | 783–804 | REMOVE_AFTER_CALLERS |
| `failedRowsData` | 811–830 | REMOVE_AFTER_CALLERS |
| `compactRowsData` | 837–947 | REMOVE_AFTER_CALLERS |
| `compactSpecs` | 956–989 | REMOVE_AFTER_CALLERS |
| `compactPart` | 996–1020 | REMOVE_AFTER_CALLERS |
| `compactFeature` | 1027–1048 | REMOVE_AFTER_CALLERS |
| `compactStage` | 1055–1109 | REMOVE_AFTER_CALLERS |
| `compactRider` | 1117–1154 | REMOVE_AFTER_CALLERS |
| `compactPoint` | 1160–1163 | REMOVE_AFTER_CALLERS |
| `parentsById` | 1173–1188 | REMOVE_AFTER_CALLERS |
| `parentNamed` | 1196–1199 | REMOVE_AFTER_CALLERS |
| `rowsByKind` | 1208–1225 | KEEP_CURRENT_DEPENDENCY |
| `rowValues` | 1233–1246 | KEEP_CURRENT_DEPENDENCY |
| `cellValue` | 1254–1281 | KEEP_CURRENT_DEPENDENCY |
| `numberOf` | 1288–1310 | KEEP_CURRENT_DEPENDENCY |
| `integerOf` | 1317–1322 | KEEP_CURRENT_DEPENDENCY |
| `booleanOf` | 1329–1336 | KEEP_CURRENT_DEPENDENCY |
| `objectWith` | 1344–1353 | KEEP_CURRENT_DEPENDENCY |
| `listAt` | 1360–1367 | KEEP_CURRENT_DEPENDENCY |
| `fromApiEntries` | 1370–1407 | REMOVE_AFTER_CALLERS |
| `entriesToObject` | 1413–1442 | REMOVE_AFTER_CALLERS |
| `assemble` | 1451–1602 | REMOVE_AFTER_CALLERS |
| `unitPaths` | 1610–1638 | REMOVE_AFTER_CALLERS |
| `matched` | 1645–1679 | KEEP_CURRENT_DEPENDENCY |
| `coverage` | 1686–1718 | KEEP_CURRENT_DEPENDENCY |
| `ordered` | 1721–1738 | REMOVE_AFTER_CALLERS |
| `reorder` | 1741–1751 | REMOVE_AFTER_CALLERS |
| `number` | 1753–1756 | REMOVE_AFTER_CALLERS |
| `sourcesV4` | 1765–1793 | KEEP_CURRENT_DEPENDENCY |
| `inputV4` | 1799–1808 | KEEP_CURRENT_DEPENDENCY |
| `schemaVersionV4` | 1816–1825 | KEEP_CURRENT_DEPENDENCY |
| `decodeV4` | 1836–1962 | KEEP_CURRENT_DEPENDENCY |
| `encodeV4` | 1972–2179 | KEEP_CURRENT_DEPENDENCY |
| `partV4` | 2186–2214 | KEEP_CURRENT_DEPENDENCY |
| `featureV4` | 2222–2243 | KEEP_CURRENT_DEPENDENCY |
| `departureV4` | 2250–2259 | KEEP_CURRENT_DEPENDENCY |
| `specsV4` | 2269–2291 | KEEP_CURRENT_DEPENDENCY |
| `profileV4` | 2299–2312 | KEEP_CURRENT_DEPENDENCY |
| `systemsV4` | 2321–2342 | KEEP_CURRENT_DEPENDENCY |
| `namedV4` | 2349–2356 | KEEP_CURRENT_DEPENDENCY |
| `rowKindsV4` | 2359–2368 | KEEP_CURRENT_DEPENDENCY |
| `motorcycleNamed` | 2376–2391 | KEEP_CURRENT_DEPENDENCY |
| `limitsNamed` | 2399–2451 | KEEP_CURRENT_DEPENDENCY |
| `limitsV4` | 2461–2494 | KEEP_CURRENT_DEPENDENCY |
| `riderV4` | 2503–2543 | KEEP_CURRENT_DEPENDENCY |
| `viewsV4` | 2552–2577 | KEEP_CURRENT_DEPENDENCY |
| `pointV4` | 2583–2586 | KEEP_CURRENT_DEPENDENCY |
| `byKey` | 2595–2608 | KEEP_CURRENT_DEPENDENCY |
| `stringsAt` | 2615–2624 | KEEP_CURRENT_DEPENDENCY |
| `shown` | 2627–2630 | KEEP_CURRENT_DEPENDENCY |

## app/Video/Moto/MotoScript.php

SHA256: `944c50bf62eec443ce8ca454b0f9551b189b5a742843d7af57850fbdc853fcb5`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `schemaViolations` | 36–67 | KEEP_OR_REVIEW_SHARED |
| `__construct` | 120–123 | KEEP_OR_REVIEW_SHARED |
| `bind` | 125–133 | KEEP_OR_REVIEW_SHARED |
| `twoStep` | 136–139 | KEEP_OR_REVIEW_SHARED |
| `ideasSettings` | 146–153 | KEEP_OR_REVIEW_SHARED |
| `format` | 155–163 | KEEP_OR_REVIEW_SHARED |
| `checkVersion` | 165–173 | KEEP_OR_REVIEW_SHARED |
| `projectionVersion` | 175–182 | KEEP_OR_REVIEW_SHARED |
| `settings` | 184–204 | KEEP_OR_REVIEW_SHARED |
| `inputs` | 206–277 | KEEP_OR_REVIEW_SHARED |
| `sourceProblem` | 279–323 | KEEP_OR_REVIEW_SHARED |
| `check` | 325–328 | KEEP_OR_REVIEW_SHARED |
| `derive` | 330–370 | KEEP_OR_REVIEW_SHARED |
| `consumerDocument` | 372–381 | KEEP_OR_REVIEW_SHARED |
| `validation` | 383–386 | KEEP_OR_REVIEW_SHARED |
| `validationInput` | 388–391 | KEEP_OR_REVIEW_SHARED |
| `systemText` | 393–401 | KEEP_OR_REVIEW_SHARED |
| `select` | 407–417 | REMOVE_AFTER_CALLERS |
| `filmStoryInputs` | 426–481 | KEEP_OR_REVIEW_SHARED |
| `filmSubjectV4` | 487–605 | KEEP_OR_REVIEW_SHARED |
| `filmSubjectProblems` | 611–636 | KEEP_OR_REVIEW_SHARED |
| `filmStoryTimeline` | 642–678 | KEEP_OR_REVIEW_SHARED |
| `sourceNames` | 684–697 | KEEP_OR_REVIEW_SHARED |
| `pinnedDesign` | 703–721 | KEEP_OR_REVIEW_SHARED |
| `stage` | 723–729 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoScriptCheck.php

SHA256: `305191cbcc40d0686ba0f82f3f2b9256704cbc5ea5e013351dd643649f0ef629`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `evaluate` | 74–89 | KEEP_OR_REVIEW_SHARED |
| `scored` | 99–193 | REMOVE_AFTER_CALLERS |
| `filmStory` | 201–359 | KEEP_CURRENT_DEPENDENCY |
| `maximumFilmIssues` | 367–388 | KEEP_CURRENT_DEPENDENCY |
| `facts` | 394–500 | REMOVE_AFTER_CALLERS |
| `mustName` | 506–515 | REMOVE_AFTER_CALLERS |
| `stageMustName` | 521–531 | REMOVE_AFTER_CALLERS |
| `filmFacts` | 537–616 | REMOVE_AFTER_CALLERS |
| `coverageIssues` | 624–656 | REMOVE_AFTER_CALLERS |
| `filmIssues` | 663–684 | REMOVE_AFTER_CALLERS |
| `heroIssues` | 691–696 | REMOVE_AFTER_CALLERS |
| `referenceIssues` | 706–764 | REMOVE_AFTER_CALLERS |
| `designIssues` | 772–840 | REMOVE_AFTER_CALLERS |
| `cardIssues` | 851–899 | REMOVE_AFTER_CALLERS |
| `eventCardIssues` | 908–940 | REMOVE_AFTER_CALLERS |
| `eventIssues` | 950–1070 | REMOVE_AFTER_CALLERS |
| `operatingIssues` | 1080–1117 | REMOVE_AFTER_CALLERS |
| `canonical` | 1123–1137 | REMOVE_AFTER_CALLERS |
| `sourceIssues` | 1144–1167 | REMOVE_AFTER_CALLERS |
| `lifespan` | 1173–1179 | REMOVE_AFTER_CALLERS |
| `limitIndex` | 1185–1201 | REMOVE_AFTER_CALLERS |
| `useSubjects` | 1208–1217 | REMOVE_AFTER_CALLERS |
| `featureComplete` | 1223–1226 | REMOVE_AFTER_CALLERS |
| `place` | 1232–1235 | REMOVE_AFTER_CALLERS |
| `marker` | 1238–1241 | REMOVE_AFTER_CALLERS |
| `unitForms` | 1244–1247 | REMOVE_AFTER_CALLERS |
| `stateIndex` | 1249–1252 | REMOVE_AFTER_CALLERS |
| `s` | 1254–1257 | REMOVE_AFTER_CALLERS |
| `result` | 1265–1277 | KEEP_CURRENT_DEPENDENCY |

## app/Video/Moto/MotoLocations.php

SHA256: `c59fd58d017a8c6396c2201c01511008c56c7543ea642a53586b2523f247c066`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `__construct` | 48–48 | KEEP_OR_REVIEW_SHARED |
| `bind` | 56–64 | KEEP_OR_REVIEW_SHARED |
| `format` | 74–84 | KEEP_OR_REVIEW_SHARED |
| `formats` | 87–96 | KEEP_OR_REVIEW_SHARED |
| `checkVersion` | 98–101 | KEEP_OR_REVIEW_SHARED |
| `renderHold` | 107–112 | KEEP_OR_REVIEW_SHARED |
| `sharedReference` | 120–140 | KEEP_OR_REVIEW_SHARED |
| `plannerVersion` | 142–151 | KEEP_OR_REVIEW_SHARED |
| `inputsVersion` | 153–163 | KEEP_OR_REVIEW_SHARED |
| `settings` | 165–180 | KEEP_OR_REVIEW_SHARED |
| `inputs` | 182–232 | KEEP_OR_REVIEW_SHARED |
| `filmInputs` | 239–277 | KEEP_OR_REVIEW_SHARED |
| `completeContext` | 279–282 | KEEP_OR_REVIEW_SHARED |
| `sourceProblem` | 284–293 | KEEP_OR_REVIEW_SHARED |
| `check` | 295–298 | KEEP_OR_REVIEW_SHARED |
| `derive` | 300–303 | KEEP_OR_REVIEW_SHARED |
| `normalizeAnswer` | 305–308 | KEEP_OR_REVIEW_SHARED |
| `systemText` | 310–319 | KEEP_OR_REVIEW_SHARED |
| `build` | 332–442 | REMOVE_AFTER_CALLERS |
| `subjects` | 453–483 | REMOVE_AFTER_CALLERS |
| `operations` | 490–504 | REMOVE_AFTER_CALLERS |
| `conditions` | 511–523 | REMOVE_AFTER_CALLERS |
| `limits` | 530–564 | REMOVE_AFTER_CALLERS |
| `present` | 571–600 | REMOVE_AFTER_CALLERS |
| `box` | 606–620 | REMOVE_AFTER_CALLERS |
| `unknown` | 623–626 | REMOVE_AFTER_CALLERS |
| `pinnedDesign` | 632–650 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoLocationPlanner.php

SHA256: `c7cc2f2311b05cc0a40a6c4a61d202246d27be1a723067a76556a81714dea6f8`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `style` | 30–33 | KEEP_CURRENT_DEPENDENCY |
| `plan` | 40–161 | KEEP_OR_REVIEW_SHARED |
| `film` | 168–242 | KEEP_CURRENT_DEPENDENCY |
| `compactData` | 253–331 | KEEP_CURRENT_DEPENDENCY |
| `reached` | 339–345 | KEEP_CURRENT_DEPENDENCY |
| `portions` | 353–383 | KEEP_CURRENT_DEPENDENCY |
| `inView` | 390–419 | KEEP_CURRENT_DEPENDENCY |
| `absent` | 426–441 | KEEP_CURRENT_DEPENDENCY |
| `filmParts` | 449–486 | KEEP_CURRENT_DEPENDENCY |
| `setDesignParts` | 494–535 | REMOVE_AFTER_CALLERS |
| `dossierParts` | 543–582 | REMOVE_AFTER_CALLERS |
| `promptParts` | 589–616 | REMOVE_AFTER_CALLERS |
| `size` | 619–633 | REMOVE_AFTER_CALLERS |
| `conflict` | 639–654 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoLocationsCheck.php

SHA256: `d4dc225938092ffaa838444b03d54c8ae5c20fe158636fa8a59c8d64b92f0e52`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `evaluate` | 42–51 | KEEP_OR_REVIEW_SHARED |
| `scored` | 60–164 | KEEP_OR_REVIEW_SHARED |
| `film` | 172–203 | KEEP_CURRENT_DEPENDENCY |
| `filmIssues` | 210–395 | KEEP_CURRENT_DEPENDENCY |
| `supportIssues` | 412–435 | REMOVE_AFTER_CALLERS |
| `backgroundIssues` | 437–506 | REMOVE_AFTER_CALLERS |
| `quoteIssues` | 515–530 | REMOVE_AFTER_CALLERS |
| `conflictIssues` | 540–597 | REMOVE_AFTER_CALLERS |
| `evidenceProblem` | 605–608 | REMOVE_AFTER_CALLERS |
| `resolve` | 616–665 | REMOVE_AFTER_CALLERS |
| `dossierIssues` | 675–808 | REMOVE_AFTER_CALLERS |
| `cameraDifference` | 821–861 | REMOVE_AFTER_CALLERS |
| `setDesignIssues` | 871–1061 | REMOVE_AFTER_CALLERS |
| `pairIssues` | 1072–1157 | REMOVE_AFTER_CALLERS |
| `usability` | 1170–1173 | REMOVE_AFTER_CALLERS |
| `fit` | 1203–1460 | REMOVE_AFTER_CALLERS |
| `objectFit` | 1483–1561 | REMOVE_AFTER_CALLERS |
| `overlap` | 1568–1574 | REMOVE_AFTER_CALLERS |
| `subjects` | 1581–1602 | REMOVE_AFTER_CALLERS |
| `positive` | 1605–1608 | REMOVE_AFTER_CALLERS |
| `measure` | 1614–1617 | REMOVE_AFTER_CALLERS |
| `dimensionProblem` | 1623–1633 | REMOVE_AFTER_CALLERS |
| `footprint` | 1639–1658 | REMOVE_AFTER_CALLERS |
| `result` | 1667–1679 | KEEP_CURRENT_DEPENDENCY |

## app/Video/Moto/MotoScenes.php

SHA256: `f5608a08482b9703f160517718f7a4bf015a1e7e404b7d8e9b2add8c789fa882`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `bind` | 44–57 | KEEP_OR_REVIEW_SHARED |
| `__construct` | 88–92 | KEEP_OR_REVIEW_SHARED |
| `format` | 94–102 | KEEP_OR_REVIEW_SHARED |
| `checkVersion` | 104–113 | KEEP_OR_REVIEW_SHARED |
| `plannerVersion` | 115–124 | KEEP_OR_REVIEW_SHARED |
| `inputsVersion` | 126–138 | KEEP_OR_REVIEW_SHARED |
| `settings` | 140–152 | KEEP_OR_REVIEW_SHARED |
| `inputs` | 154–223 | KEEP_OR_REVIEW_SHARED |
| `locationData` | 230–242 | REMOVE_AFTER_CALLERS |
| `filmInputs` | 249–300 | KEEP_OR_REVIEW_SHARED |
| `filmDesign` | 308–331 | KEEP_OR_REVIEW_SHARED |
| `filmSourceProblem` | 337–368 | KEEP_OR_REVIEW_SHARED |
| `sourceProblem` | 370–401 | KEEP_OR_REVIEW_SHARED |
| `check` | 403–408 | KEEP_OR_REVIEW_SHARED |
| `derive` | 410–413 | KEEP_OR_REVIEW_SHARED |
| `systemText` | 415–423 | KEEP_OR_REVIEW_SHARED |
| `build` | 440–625 | REMOVE_AFTER_CALLERS |
| `workDesign` | 631–641 | REMOVE_AFTER_CALLERS |
| `progression` | 648–665 | REMOVE_AFTER_CALLERS |
| `locationsToken` | 672–680 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoScenePlanner.php

SHA256: `62a4e8e12558a59a3a2f223a2fab00800f3e95e0a53ca84e62e5511d690e201d`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `film` | 31–156 | KEEP_CURRENT_DEPENDENCY |
| `binding` | 164–214 | KEEP_CURRENT_DEPENDENCY |
| `plan` | 223–380 | REMOVE_AFTER_CALLERS |
| `endingCheckpoint` | 389–412 | REMOVE_AFTER_CALLERS |

## app/Video/Moto/MotoShots.php

SHA256: `e3220341412c9abe37edf5a1b0352ce3e8acc5b7140595ee2948029368749d56`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `schemaViolations` | 39–56 | KEEP_OR_REVIEW_SHARED |
| `bind` | 67–86 | KEEP_OR_REVIEW_SHARED |
| `__construct` | 139–145 | KEEP_OR_REVIEW_SHARED |
| `format` | 147–158 | KEEP_OR_REVIEW_SHARED |
| `checkVersion` | 161–164 | KEEP_OR_REVIEW_SHARED |
| `plannerVersion` | 167–174 | KEEP_OR_REVIEW_SHARED |
| `inputsVersion` | 176–193 | KEEP_OR_REVIEW_SHARED |
| `settings` | 195–207 | KEEP_OR_REVIEW_SHARED |
| `inputs` | 209–308 | KEEP_OR_REVIEW_SHARED |
| `filmInputs` | 315–410 | KEEP_OR_REVIEW_SHARED |
| `filmProfile` | 417–430 | KEEP_OR_REVIEW_SHARED |
| `filmFps` | 437–444 | KEEP_OR_REVIEW_SHARED |
| `frameStepMs` | 450–460 | KEEP_OR_REVIEW_SHARED |
| `contextProblem` | 462–502 | KEEP_OR_REVIEW_SHARED |
| `sourceProblem` | 504–528 | KEEP_OR_REVIEW_SHARED |
| `check` | 530–537 | KEEP_OR_REVIEW_SHARED |
| `derive` | 539–554 | KEEP_OR_REVIEW_SHARED |
| `canonicalOf` | 568–588 | KEEP_OR_REVIEW_SHARED |
| `located` | 598–615 | KEEP_OR_REVIEW_SHARED |
| `compactCheck` | 623–683 | KEEP_OR_REVIEW_SHARED |
| `systemText` | 685–693 | KEEP_OR_REVIEW_SHARED |
| `resources` | 695–767 | KEEP_OR_REVIEW_SHARED |
| `chosenPlates` | 772–786 | KEEP_OR_REVIEW_SHARED |
| `build` | 802–1010 | REMOVE_AFTER_CALLERS |
| `environment` | 1019–1058 | REMOVE_AFTER_CALLERS |
| `plateConditions` | 1064–1070 | REMOVE_AFTER_CALLERS |
| `precheck` | 1076–1150 | REMOVE_AFTER_CALLERS |
| `referenceCapabilities` | 1156–1170 | KEEP_OR_REVIEW_SHARED |
| `capabilities` | 1176–1200 | KEEP_OR_REVIEW_SHARED |
| `filmResources` | 1207–1253 | KEEP_OR_REVIEW_SHARED |
| `readiness` | 1263–1316 | KEEP_OR_REVIEW_SHARED |
| `nearestView` | 1323–1354 | KEEP_OR_REVIEW_SHARED |
| `viewImages` | 1357–1372 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoShotsCameraCodec.php

SHA256: `69fd0c059da1aab0b47d198a474ed0a84b752d12b3ca4eccf789d6150d2184ee`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `decode` | 73–122 | KEEP_OR_REVIEW_SHARED |
| `decodeCells` | 131–175 | KEEP_OR_REVIEW_SHARED |
| `cellObject` | 183–274 | KEEP_OR_REVIEW_SHARED |
| `verticalMode` | 281–308 | KEEP_OR_REVIEW_SHARED |
| `paramKeys` | 315–349 | KEEP_OR_REVIEW_SHARED |
| `cells` | 356–400 | KEEP_OR_REVIEW_SHARED |
| `cellTime` | 405–410 | KEEP_OR_REVIEW_SHARED |
| `cellNumber` | 415–442 | KEEP_OR_REVIEW_SHARED |
| `canonical` | 451–468 | KEEP_OR_REVIEW_SHARED |
| `schemaProblem` | 481–525 | KEEP_OR_REVIEW_SHARED |
| `cellSchemaProblem` | 539–603 | KEEP_OR_REVIEW_SHARED |
| `valuesOf` | 609–654 | KEEP_OR_REVIEW_SHARED |
| `jsonTypesOf` | 659–670 | KEEP_OR_REVIEW_SHARED |
| `sortedValues` | 676–682 | KEEP_OR_REVIEW_SHARED |
| `object` | 690–744 | KEEP_OR_REVIEW_SHARED |
| `slot` | 752–790 | KEEP_OR_REVIEW_SHARED |
| `number` | 795–798 | KEEP_OR_REVIEW_SHARED |
| `pairs` | 805–818 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoClipPrompt.php

SHA256: `fc8e572507a18b8f11df39940c846aa2696891ac7fa5aa3dc031b5764462378e`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `bind` | 80–85 | KEEP_OR_REVIEW_SHARED |
| `reading` | 91–97 | KEEP_OR_REVIEW_SHARED |
| `inputFormatFor` | 100–110 | KEEP_OR_REVIEW_SHARED |
| `checkVersionFor` | 129–132 | KEEP_OR_REVIEW_SHARED |
| `soundPolicy` | 172–184 | KEEP_OR_REVIEW_SHARED |
| `format` | 186–189 | KEEP_OR_REVIEW_SHARED |
| `inputsVersion` | 191–194 | KEEP_OR_REVIEW_SHARED |
| `checkVersion` | 196–199 | KEEP_OR_REVIEW_SHARED |
| `settings` | 202–219 | KEEP_OR_REVIEW_SHARED |
| `systemText` | 226–235 | KEEP_OR_REVIEW_SHARED |
| `completedBefore` | 242–261 | KEEP_OR_REVIEW_SHARED |
| `inputs` | 275–446 | KEEP_OR_REVIEW_SHARED |
| `staging` | 453–462 | KEEP_OR_REVIEW_SHARED |
| `events` | 472–502 | KEEP_OR_REVIEW_SHARED |
| `answerSchemas` | 505–508 | KEEP_OR_REVIEW_SHARED |
| `check` | 510–580 | KEEP_OR_REVIEW_SHARED |
| `timingProblems` | 586–618 | KEEP_OR_REVIEW_SHARED |
| `milliseconds` | 621–627 | KEEP_OR_REVIEW_SHARED |
| `span` | 630–633 | KEEP_OR_REVIEW_SHARED |
| `secondsOf` | 635–638 | KEEP_OR_REVIEW_SHARED |
| `derive` | 641–646 | KEEP_OR_REVIEW_SHARED |
| `contextProblem` | 652–661 | KEEP_OR_REVIEW_SHARED |
| `soundProblems` | 667–684 | KEEP_OR_REVIEW_SHARED |
| `usable` | 690–693 | KEEP_OR_REVIEW_SHARED |
| `own` | 699–702 | KEEP_OR_REVIEW_SHARED |
| `result` | 711–723 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoClipPlanBuilder.php

SHA256: `11fe67a7ac43afeecbedfe41194352dd6e50085ec82ede2751cf45f05e6d6505`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `fixed` | 72–75 | KEEP_OR_REVIEW_SHARED |
| `plan` | 102–126 | KEEP_OR_REVIEW_SHARED |
| `clip` | 140–177 | KEEP_OR_REVIEW_SHARED |
| `blocked` | 189–206 | KEEP_OR_REVIEW_SHARED |
| `editWarnings` | 211–214 | KEEP_OR_REVIEW_SHARED |
| `policy` | 223–240 | KEEP_OR_REVIEW_SHARED |
| `internalIds` | 246–269 | KEEP_OR_REVIEW_SHARED |
| `model` | 277–301 | KEEP_OR_REVIEW_SHARED |
| `seconds` | 303–306 | KEEP_OR_REVIEW_SHARED |
| `executionPolicy` | 315–395 | KEEP_OR_REVIEW_SHARED |
| `offer` | 402–466 | KEEP_OR_REVIEW_SHARED |
| `capability` | 476–570 | KEEP_OR_REVIEW_SHARED |
| `sourceDuration` | 576–591 | KEEP_OR_REVIEW_SHARED |
| `divisor` | 593–596 | KEEP_OR_REVIEW_SHARED |
| `options` | 603–636 | KEEP_OR_REVIEW_SHARED |
| `motionReferenceBlocked` | 646–657 | KEEP_OR_REVIEW_SHARED |
| `executionPlan` | 670–689 | KEEP_OR_REVIEW_SHARED |
| `planSchema` | 695–698 | KEEP_OR_REVIEW_SHARED |
| `executionClip` | 713–771 | KEEP_OR_REVIEW_SHARED |
| `keyframePin` | 778–799 | KEEP_OR_REVIEW_SHARED |
| `sourceBlocked` | 810–830 | KEEP_OR_REVIEW_SHARED |
| `executionBlocked` | 840–854 | KEEP_OR_REVIEW_SHARED |
| `executionMedia` | 864–906 | KEEP_OR_REVIEW_SHARED |
| `sourceVideoPin` | 912–928 | KEEP_OR_REVIEW_SHARED |
| `sourceVideoBlocked` | 936–953 | KEEP_OR_REVIEW_SHARED |
| `sourceVideoProblem` | 962–984 | KEEP_OR_REVIEW_SHARED |
| `cropPath` | 992–1066 | KEEP_OR_REVIEW_SHARED |

## app/Video/Moto/MotoPipelineRelease.php

SHA256: `839dec94be3477b11b3ab5e6f5022e889128d1f7c0ee280ce5f24123fa778df7`

| Hàm | Dòng đầu–cuối | Xử lý |
|---|---:|---|
| `of` | 96–101 | KEEP_OR_REVIEW_SHARED |
| `cinematic` | 106–109 | KEEP_OR_REVIEW_SHARED |
| `checkpointed` | 114–117 | KEEP_OR_REVIEW_SHARED |
| `policy` | 123–126 | KEEP_OR_REVIEW_SHARED |
| `structuredOutput` | 136–159 | KEEP_OR_REVIEW_SHARED |
| `dossier` | 164–167 | KEEP_OR_REVIEW_SHARED |
| `setDesign` | 172–175 | KEEP_OR_REVIEW_SHARED |
| `filmLocations` | 180–183 | KEEP_OR_REVIEW_SHARED |
| `filmScenes` | 188–191 | KEEP_OR_REVIEW_SHARED |
| `filmShots` | 196–199 | KEEP_OR_REVIEW_SHARED |
| `compactShots` | 204–207 | KEEP_OR_REVIEW_SHARED |
| `cameraShots` | 212–215 | KEEP_OR_REVIEW_SHARED |
| `cellShots` | 220–223 | KEEP_OR_REVIEW_SHARED |
| `cameraCatalogOf` | 229–246 | KEEP_OR_REVIEW_SHARED |
| `cameraCatalog` | 253–288 | KEEP_OR_REVIEW_SHARED |
| `sceneInputFormat` | 295–304 | KEEP_OR_REVIEW_SHARED |
| `sceneOperations` | 311–342 | KEEP_OR_REVIEW_SHARED |
| `filmLimits` | 349–373 | KEEP_OR_REVIEW_SHARED |
| `storyFilm` | 380–411 | KEEP_OR_REVIEW_SHARED |
| `maximumFilm` | 419–443 | KEEP_OR_REVIEW_SHARED |
| `storyStyleReference` | 450–481 | KEEP_OR_REVIEW_SHARED |
| `scriptSteps` | 488–535 | KEEP_OR_REVIEW_SHARED |
| `wordBudget` | 543–557 | KEEP_OR_REVIEW_SHARED |
| `scriptExecutionConstraints` | 564–608 | KEEP_OR_REVIEW_SHARED |
| `scriptHistory` | 615–635 | KEEP_OR_REVIEW_SHARED |
| `chosen` | 643–659 | KEEP_OR_REVIEW_SHARED |
| `pin` | 667–673 | KEEP_OR_REVIEW_SHARED |
| `withRelease` | 679–684 | KEEP_OR_REVIEW_SHARED |
| `keep` | 687–692 | KEEP_OR_REVIEW_SHARED |
| `inherited` | 698–709 | KEEP_OR_REVIEW_SHARED |
| `movableStages` | 735–738 | KEEP_OR_REVIEW_SHARED |
| `moveProblems` | 749–793 | KEEP_OR_REVIEW_SHARED |
| `record` | 801–809 | KEEP_OR_REVIEW_SHARED |

