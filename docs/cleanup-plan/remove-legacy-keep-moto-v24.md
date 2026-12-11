# Phương án gỡ code cũ — chỉ giữ luồng moto mới nhất (Phase 1–12)

> Trạng thái: **PHƯƠNG ÁN, chưa xóa gì.** Khảo sát ngày 2026-12-09 trên nhánh `moto-harley-davidson`, working tree hiện tại (có file chưa commit).
> Số dòng ghi trong tài liệu là số dòng **hôm nay**. Khi xóa từ trên xuống, số dòng phía dưới sẽ lệch, nên mỗi đợt phải dò lại bằng tên hàm hoặc chuỗi neo trước khi sửa.

---

## 0. Cách khảo sát (để biết độ tin cậy của danh sách)

| Công cụ | Cho biết gì | Giới hạn |
|---|---|---|
| `graph.php` dùng `token_get_all` trên `app/`, `resources/views`, `config`, `routes`, `database`. Kết quả: 811 class, cạnh `A → B` kèm số dòng | Class nào dùng class nào, ở dòng nào | Không thấy lời gọi theo chuỗi (`app('...')`, `'ReferenceImageForm'`, `config(...)->class`). Những chỗ đó đã grep riêng |
| `cut.php`: bỏ các cạnh nằm trong nhánh legacy (theo khoảng dòng), chặn `LegacyVideoController`, `VideoProjectService`, `RefuseV63Project`, rồi tính closure từ gốc moto mới | Phần nào còn sống sau khi cắt | Chỉ ở mức class. Mức method phải đọc tay (mục 5–7) |
| `methodmap.php`: với từng method, liệt kê các hằng format/input của `MotoContract`/`MotoPipelineRelease` mà nó dùng, rồi xếp OLD / MIX / NEW so với v24 | Method nào chỉ phục vụ format cũ | Chỉ là heuristic. Đã sửa tay các hằng "chỉ có một bản" (xem mục 7.0) |
| `routes.json` (`route:list`), `unused.json` (`code:scan-unused`), grep view theo route name | Route ↔ controller ↔ view | `code:scan-unused` báo nhầm 13 route 3d-studio vì JS tự dựng URL |
| Đọc DB `test` (chỉ đọc) | Project nào pin release nào; revision nào v24 pin | Chưa xem DB server |

Không có pcov/xdebug nên không đo được coverage lúc chạy. Mọi danh sách dưới đây là **phân tích tĩnh + đọc code**. Vì vậy mỗi đợt xóa đều có cổng kiểm (mục 10).

---

## 1. "Luồng mới nhất" là gì — định nghĩa phần GIỮ

### 1.1 Release đích: `moto-cinematic-3s-v24` (sau khi gộp toàn bộ chuỗi `extends`)

Chuỗi hiện tại: v24 → v22 → v21 → v20 → v19 → v18 → v17 → v16 → v15 → v14 → v13 → v12 → v11 → v10 → v9 → v8 → v7 → v5 → v4 → v3 → v2 → v1.
Giá trị v24 thực sự dùng (đọc bằng `rel.php`, đã gộp `extends`):

| Phase | input_format | Output (schema@version, format) | Revision v24 pin (id → rev) |
|---|---|---|---|
| 1 Inspiration | `phase1-article-v1` | evidence `moto-evidence-v1` | f19f5237 → rev 4 |
| 2 DNA | `moto-dna-input-v3` | MotoDna@2.0.0, `moto-dna-v2` | 85674279 → rev 7 |
| 3 Design | `moto-design-input-v2` | MotoDesign@4.1.0, `moto-design-v4` | 93e8b8e1 → rev 22, a34305c2 → rev 16 |
| 4 Script ideas | `moto-script-ideas-input-v2` | MotoScriptIdeas, `moto-script-ideas-v1` | 8d4e601e → rev 2 |
| 4 Script | `moto-script-input-v9` | MotoScript@4.2.0, `moto-script-v4` | bd3dfec0 → rev 23 |
| 5 Locations | `moto-locations-input-v6` | MotoLocations@6.0.0, `moto-locations-v6` | 8631ed0c → rev 10 |
| 6 Scenes | `moto-scenes-input-v10` | MotoScenes@4.0.0, `moto-scenes-v4` | 9404b108 → rev 19, 74a6013c → rev 10, fdb14b6f → rev 11 |
| 7 Shots | `moto-shots-input-v17` | MotoShots@8.0.0, `moto-shots-v8` → canonical `moto-shots-canonical-v1` → handoff v2 | 319203b0 → rev 29, 7c67f081 → rev 30, 7d229e23 → rev 10, 33d2d1df → rev 11 |
| 8 Reference | (không pin, đọc revision current) | `moto-reference-prompt-v3` | current |
| 9 Keyframe prompt | `moto-keyframe-prompt-input-v6` | `moto-keyframe-prompt-v1` | ec5bbd46 → rev 9 |
| 10 Clip plan/prompt | `moto-clip-prompt-input-v12` | MotoClipPlan@3.1.0 `moto-clip-plan-v3`, MotoClipPrompt@1.0.1 | 11c1281c → 23, 9d094a52 → 24, 614b92f3 → 25, 44595a74 → 16 |
| 11 Film edit / QC | — | MotoFilmEditPlan, MotoFilmQcReport | cfaefec5 → 1, 1ea30f37 → 1 |
| 12 Social | (không thuộc release, đọc phase-12 current) | — | current |

Policy v24 có `clip_execution` (moto-clip-execution-v1), `keyframe`, `film`, `scenes.operations`, `shots.camera_catalog` và `script.style_reference`.

### 1.2 File tài nguyên mà v24 vẫn đọc từ thư mục release CŨ — không được xóa theo tên thư mục

- `resources/ai/moto/releases/moto-cinematic-3s-v13/style-reference-v1.json`
- `resources/ai/moto/releases/moto-cinematic-3s-v18/MotoSceneOperations-1.0.0.json`
- `resources/ai/moto/releases/moto-cinematic-3s-v22/MotoCameraCatalog-1.0.0.json`
- `resources/ai/moto/releases/moto-cinematic-3s-v24/*` (MotoShots-8.0.0.schema.json, phase-7-rev29.md, phase-7-rev30.md)

`MotoDesignAssembly.php` cũng đọc một đường dẫn trong `resources/ai/moto/releases` (grep ra file này). Phải xác định đúng file trước đợt 4.

### 1.3 Revision v24 pin đến từ file seed nào (không xóa nhầm seed)

v24 pin 21 revision. Có mặt trong DB `test`: 21/21. Chúng nằm rải trong các file seed **cũ**:
`ai_phases_moto_cinematic_3s_v10/v11/v12/v15/v17/v19/v24.php`, `release_moto_cinematic_3s_v1.php`, `ai_phases_moto_phase_3_v16.php`, `ai_phases_moto_phase_10_rev23/24/25.php`, `ai_phases_moto_phase_11_edit.php`, `ai_phases_moto_phase_11_qc.php`.
Ngoài ra còn phải giữ revision current của phase-8 (reference) và phase-12 (social): `ai_phases_moto_phase_8*.php`, `ai_phases_social_phase_12.php`.

Muốn xóa các file seed cũ thì **trước hết** phải dồn những revision cần giữ vào một file seed mới (mục 9).

---

## 2. Sự thật đáng chú ý + các quyết định cần bạn chốt

| # | Sự thật đã kiểm | Hệ quả | Cần bạn chốt |
|---|---|---|---|
| D1 | `default_release` hiện là **v17**, không phải v24 (`config/video.php` ~2118) | Project mới tạo hôm nay chạy v17. Nếu chỉ giữ v24 thì phải đổi default sang v24 và gộp phẳng v24 | Đích là **v24** (đề xuất) hay v17? |
| D2 | DB `test` có 15 project: Moto 3 cái (1 legacy không pin, 1 v4, 1 v5), Yacht 9, 6 không có category. **Không project nào pin v17+** | Gỡ xong thì 15 project này **không mở được nữa**: code đọc format cũ bị xóa, `MotoPipelineRelease::of()` không còn LEGACY | Xóa hẳn các project này và dữ liệu con? Giữ dòng DB nhưng ẩn? Hay gỡ code mà để DB nguyên? |
| D3 | DB server (CentOS) chưa được kiểm | Có thể có project thật trên v4/v5/yacht | Kiểm DB server trước đợt 1 (chỉ đọc) |
| D4 | Hạ tầng dùng chung đang nằm dưới namespace "Superyacht"/"YachtDesign" (mục 4). Ví dụ `CanonicalJson` có 67 cạnh từ code moto, `PhaseResolver` 26, `ResolvedPhase` 17 | Không được xóa theo tên namespace | Đề xuất: đợt gỡ **giữ nguyên tên**. Đổi tên/namespace làm riêng sau (đụng hơn 100 file) |
| D5 | Website tin tức (Article, Post, Domain, Keyword, Tag, Ads, RawArticle, NewsWeb…) nằm ngoài luồng video | Ngoài phạm vi | Giữ nguyên (đề xuất) |
| D6 | `tests/` chỉ để local. Nhiều test phủ luồng cũ | Xóa code thì các test đó lỗi | Xóa/sửa test đi kèm từng đợt? (theo memory: không tự xóa test khi chưa được phép) |
| D7 | Phase 8 AI review đã nghỉ từ 716d23d. Mọi ô Reference đều là part → prompt_ready, nên các đường review/accept/recheck không còn tới được | Đây là "moto cũ" | Gỡ luôn trong đợt 3? (đề xuất có) |
| D8 | Probe/dev command: `video:probe-*`, `video:list-gemini-models`, `video:canary-last-frame`, `video:compose-preview`, `prompt:check`, `prompt:diff` | Không thuộc pipeline | Giữ cái nào? (`canary-last-frame` dùng `VideoProjectService` nên phải xóa hoặc viết lại) |
| D9 | File untracked của structured output (`app/Video/Llm/StructuredOutput*.php`), `docs/prompt-drafts/`, `resources/ai/moto/drafts/` | Không có code nào tham chiếu | Không nằm trong phương án này. Bạn tự quyết |
| D10 | `RenderWorkerController` (API `api/internal/render-worker/*`, 9 route) không có tham chiếu từ moto | Có thể là worker render ngoài máy | Còn dùng worker ngoài không? |

---

## 3. Không được xóa — những bẫy dễ xóa nhầm

1. **Hằng format chỉ có một bản là format HIỆN HÀNH**, dù tên không có hậu tố mới: `KEYFRAME_PROMPT_FORMAT` (moto-keyframe-prompt-v1), `CLIP_PROMPT_FORMAT` (moto-clip-prompt-v1), `SCRIPT_IDEAS_FORMAT`, `REFERENCE_FORMAT`, `CLIP_PLAN_FORMAT_V3`, `EVIDENCE_*`, `ARTICLE_INPUT`.
2. **`SHOTS_FORMAT_V4` vẫn sống trong v24.** Canonical v1 được chuyển về cấu trúc shot của v4. `MotoShotsFilmCheck`, `MotoShotFilmPlanner`, `MotoShotFilmPresenter`, `MotoShotFilmSource` và `ShotSourceService::formatOf` đều dùng nó. Chỉ gỡ `V5`/`V7` sau khi đọc từng chỗ.
3. **`CLIP_PLAN_SCHEMA_V3` (3.0.0)**: run của phase-10 rev 23/24 (v24 vẫn pin) còn dùng. Không gỡ.
4. **`RenderVideoService::earlierAction()` chưa chết hẳn.** Hành động `input` của v24 đi qua nó: `RenderVideoController::action` gọi khi `$action === 'input'`. Chỉ được gỡ các nhánh `prompt` / `prompt-approve` của màn cũ, và phải chuyển `input` sang `clipAction` trước.
5. **Giá trị enum là dữ liệu DB:** `PlanningStageName::YACHT_DESIGN = 'yacht_design'` là stage Design của moto. Không đổi tên, không xóa.
6. **`VesselDesign::isDesignFirst()`** quyết định cả trang anchor của moto (`VideoProjectController.php:53`). Phải thay bằng `true` hoặc bỏ cờ trước khi xóa `VesselDesign`.
7. **`vessel-design-panel.blade.php` là panel Phase 3 của moto** (tên cũ). Dòng 12 dùng `YachtDesignCheck::PASS`, phải thay bằng `MotoDesignCheck::PASS` (cùng giá trị `'PASS'`) trước khi xóa `YachtDesignCheck`.
8. **Key config tên "superyacht" mà moto đang đọc:** `video.superyacht.contracts` (chứa cả workflow `harley_custom_v1`, dòng 2123–3248), `.design`, `.dna`, `.locations`, `.model_sheet`, `.script`, `.variables`, `.*_stream`. Chỉ xóa nhánh con của yacht trong đó, không xóa cả khối.
9. **Thư mục release cũ v13/v18/v22** còn chứa file v24 đọc (mục 1.2).
10. **`MotoPipelineRelease::of()`** đang trả `LEGACY` khi project không pin. Sau khi gỡ, nó phải trả release mặc định (v24). Không xóa hàm này vì nó được gọi khắp nơi.
11. **`ShotSelectionReconciler`** được `MotoDynamicCropService` dùng. Chỉ cắt nhánh `FILM_TASK` (dòng 115–128) và kiểm keyframe-source (dòng 144–146).
12. **`EnvironmentPlatePrompt`** do `MotoKeyframeService` dùng; `ScenePreservationPrompt` và `ShotIntentService` do clip moto dùng; `FinalComposition/*` do `MotoFilmRenderService` dùng; `Render/*` do clip, 3D và dynamic crop dùng.
13. **`RefuseWithoutShotPlan`** (`video.shot-plan`) vẫn chặn bước clip/film của moto. Giữ. Chỉ `RefuseV63Project` bị gỡ.

---

## 4. Danh sách GIỮ (theo phase) — để đối chiếu khi xóa

> "Giữ" nghĩa là giữ file. Bên trong file vẫn có thể có method cũ cần cắt (mục 6–7).

**Hạ tầng chung (dù tên là yacht):**
- `app/Video/Superyacht/Support/CanonicalJson.php`
- `app/Video/Superyacht/Spec/{PhaseResolver, ResolvedPhase, TaskContext, ActionContract, PhaseRevisions, EnvelopeValidator}.php`
- `app/Video/Superyacht/Validation/{Violation, ValidationReport}.php` (do `EnvelopeValidator`, `ResolvedPhase`, `ScriptEvaluation` dùng)
- `app/Video/YachtDesign/DesignRunPolicy.php`, `DesignWorkflow.php`
- `app/Video/DesignDna/DnaCheck.php`
- `app/Video/Locations/{LocationReferencePrompt, LocationWorkflow}.php`
- `app/Video/Script/*`, `app/Video/Scenes/SceneWorkflow.php`, `app/Video/Shots/ShotWorkflow.php`, `app/Video/Schema/*`
- `app/Video/Llm/*` (trừ StructuredOutput* untracked, xem D9), `app/Video/Concept/*` (trừ `Handoff/CompiledAnchorPrompt`), `app/Video/Evidence/{Evidence, EvidenceIndex, EvidenceSource, ProvenanceLevel}`, `app/Video/Article/*`, `app/Video/Media/*`, `app/Video/Queue/*`, `app/Video/Render/**` (trừ `Video/FilmSegmentPrompt`)

**Phase 1–2:** `Services/Video/Inspiration/*`, `Video/Inspiration/*` (trừ `CategoryCreativeProfile`), `Services/Video/DesignDna/*`, `InspirationController`, `DesignDnaController`.
**Phase 3 + model sheet:** `Services/Video/Design/*`, `Services/Video/ModelSheet/*`, `Video/ModelSheet/*`, `DesignApprovalLock`, `DesignRevisionRuns`, `MotoDesignRevisionService`, `DesignController`.
**Phase 4:** `Services/Video/Script/*`, `ScriptController`.
**Phase 5:** `LocationSourceService`, `LocationWriterService`, `LocationReferenceService`, `LocationController`.
**Phase 6–7:** `SceneSourceService`, `SceneWriterService`, `ShotSourceService`, `ShotWriterService`, `ShotPromptWriterService`, `SceneController` (nhánh moto), `ShotController`.
**Phase 8:** `PartsDetailService`, `MotoCharacterReferenceService`, `ReferenceWriterService`, `SheetCropService`, `ReferenceController` (nhánh moto).
**Phase 9:** `KeyframePromptWriterService`, `MotoKeyframe*Service`, `ShotRenderPlanService`, `KeyframeController`.
**Phase 10 + 3D:** `MotoClip*Service`, `ClipPromptWriterService`, `PromptSelectionReader`, `RenderVideoService` (phần execution), `RenderVideoController` (phần execution), `Video3D*Service`, `Video3D*Controller`, `MotionReference*`, `app/Video/Moto3D/*` (39 file).
**Phase 11:** `MotoFilm*Service`, `FinalCompositionReconciler`, `FinalCompositionController` (nhánh film policy), `app/Video/FinalComposition/*`, `app/Video/Moto/Film/*`.
**Phase 12:** `SocialPublishingController`, `Services/Video/Social/*`, `Video/Social/*`, `PublishSocialPackageJob`.
**Ảnh/queue chung:** `DesignImageStore` (cắt match arm cũ), `DesignImageQueue`, `DesignImageDirectRenderer`, `ImageRenderQueue`, `GeminiImageClient`, `OpenAiImageClient`, `PlanningStageStore`, `StageQueue`, `SpecStageRunner`, `QueuedImageService`, `QueuedStageService`, `ProjectOwnershipService`, `VideoTaskService`, `StageAnswerRejected`, `VisualIdentityStore` (chỉ hằng `DEFAULT_SUBJECT_KEY` còn được dùng).
**Commands giữ:** `video:moto-*` (7 lệnh), `video:3d-*` (4 lệnh), `video:design-revise`, `video:scenes-revise`, `video:script-revise` (đều là CLI của moto), `video:prune-runner-logs`, `video:recover-expired-planning-stages`, `video:reclaim-expired-design-image-leases`, `video:recover-expired-render-leases`, `video:poll-provider`, `video:final-recover`, `video:free-claims`, `video:ffmpeg-check`, `video:queue-*`, `code:scan-unused`.

---

## 5. ĐỢT 1 — Gỡ luồng du thuyền / scene-storyboard cũ (UI + controller + `VideoProjectService`)

### 5.1 Routes — `routes/web.php`

| Dòng | Nội dung | Làm gì |
|---|---|---|
| 31 | `use App\Http\Controllers\Video\LegacyVideoController;` | Xóa |
| 324–337 | Group `middleware 'video.v4'`: 11 route (design-image-enqueue, reference-approve/delete/prompt/sheet-preview/lock/plan/plan-decide/plan-render, environment-approve, environment) | Xóa cả group |
| 338–352 | Group `['video.shot-plan','video.v4']`: 12 route (storyboard-generate/approve/recheck/finding-accept, scene-reference-confirm, scene-keyframe-preview/render, scene-references, scene-keyframe-use, film-reference-views, scene-keyframe-retry/approve) | Xóa cả group |
| (trong group RenderVideoController) | `scene-clip-render` (POST scenes/{sceneId}/clip), `scene-clip-select`, `scene-clip-poll`, `scene-clip-file` | Xóa 4 route. Chỉ `show.blade.php` dùng chúng |

`app/Http/Kernel.php:72`: xóa alias `'video.v4' => RefuseV63Project::class`. **Giữ** dòng 73 `'video.shot-plan'`.

### 5.2 Xóa nguyên file

| File | Dòng | Lý do |
|---|---|---|
| `app/Http/Controllers/Video/LegacyVideoController.php` | 512 | 23 route ở trên |
| `app/Http/Middleware/RefuseV63Project.php` | 60 | Chỉ chặn project v6.3 khỏi bước v4. Sau đợt này không còn bước v4 |
| `app/Services/VideoProjectService.php` | 8 868 | Xem 5.4: chuyển 3 method sang chỗ khác trước |
| `app/Console/Commands/VideoCanaryLastFrame.php` | 256 | Dùng `VideoProjectService`, `latestScenePlan` (D8) |
| `app/Form/{EnvironmentImageForm, ReferenceImageForm, SceneKeyframeApproveForm, SceneKeyframeRenderForm, SceneClipRenderForm, AnchorImageForm}.php` | 84+174+27+34+37+53 | Chỉ Legacy/nhánh legacy dùng. `AnchorImageForm` không có ai gọi |
| `resources/views/video-projects/environment.blade.php` | 560 | Chỉ `LegacyVideoController@environment` render |
| `resources/views/video-projects/show.blade.php` | 898 | Màn Render video cũ (scene clip + clip theo shot khi chưa có execution policy) |
| `resources/views/video-projects/partials/{keyframe-result, keyframe-tools, reference-cards, reference-render-fields}.blade.php` | 56+45+96+45 | Chỉ được include trong nhánh legacy của `scene.blade` / `reference.blade` |
| `resources/views/video-projects/partials/moto-reference-decisions.blade.php` | 29 | `code:scan-unused` báo không ai dùng |
| `public/assets/js/keyframe-preview-gate.js` | — | Chỉ `scene.blade.php:561` (nhánh legacy) nạp. Kiểm lại bằng grep trước khi xóa |

**Giữ** `AnchorApproveForm` (DesignController dùng) và `ModelSheetRenderForm`.

### 5.3 Cắt nhánh trong file trộn

**`app/Http/Controllers/Video/VideoController.php`** (base của 14 controller)
- Dòng 12, 24, 28, 31: bỏ `VideoProjectService $videoProjectService` khỏi property và constructor. Mọi controller con gọi `parent::__construct($videoProjectService, …)` phải sửa theo: `VideoTaskController.php:8,15,20` và các controller còn lại kế thừa constructor.
- Dòng 7 (import `RefuseV63Project`) và dòng 75: `refusedClipStep()` chỉ còn `return $this->refusedBy(RefuseWithoutShotPlan::class, 'clips');`.
- `renderOutcome()` (dòng 78+): chỉ `ReferenceController::createReference` và Legacy dùng. Xóa nếu grep không còn ai gọi.

**`ReferenceController.php`**
- Dòng 14 và 64: xóa dòng `refusedBy(RefuseV63Project…)`.
- `index()`: bỏ `if ($parts->supports($id))` (dòng 18), giữ thân nhánh moto (19–44). Xóa nhánh legacy dòng 46–58 (POST → `createReference`, `referencePageData`). Project không phải moto thì trả 404 bằng `abort_unless($parts->supports($id), 404)`.
- Xóa `createReference()` (dòng 224–243).

**`SceneController.php`**
- Dòng 49: xóa `refusedBy(RefuseV63Project…, 'scenes')`.
- `index()`: giữ dòng 51–61 (nhánh `SceneSourceService::supports`), đổi `if` thành `abort_unless(...)`. Xóa toàn bộ dòng 63–hết hàm (SceneStep, `latestScenePlan`, `filmCutView`, `sceneKeyframeCells`, `sceneSourceCells`, `storyboard*`, `referenceReadiness`, `storedStoryboardAnswer`, `sceneKeyframeModels`).
- Import `SceneStep` → xóa luôn `app/Enums/SceneStep.php` nếu grep hết người dùng.

**`FinalCompositionController.php`**
- `index()`: giữ nhánh `usesFilmPolicyFlow` (dòng 18–23), xóa dòng 25–30 (`finalCompositionCells`).
- `render()`: giữ dòng 44–46, xóa dòng 47–82 (`renderFinalComposition`, validate size/fps/crf/crossfade).
- `file()` (dòng 83–126): giữ nhánh `usesFilmPolicyFlow`, xóa nhánh còn lại (đọc lại khi sửa).
- `CompositionPlanBuilder::SIZES` chỉ còn được dùng nếu `MotoFilm*` dùng. Grep trước khi xóa.

**`RenderVideoController.php`**
- Xóa: `renderShotClip` (138–169), `approveShotClip` (170–182), `refusedShotClip` (183–190), `dispatchRefusal` (191–209), `renderFilmSegment` (210–244), `sceneRender` (245–282), `sceneSelect` (283–306), `clipRefused` (307–332), `sceneFile` (333–357), `scenePoll` (358–371).
- `action()` (14–41): chuyển `input` sang đường execution, rồi xóa nhánh validate `prompt` / `prompt-approve` của màn cũ (dòng 24–40). **Cần làm trước:** đưa `input` vào `clipAction()` hoặc gọi thẳng `$this->sources->saveInput` (bẫy số 4).

**`app/Services/Video/RenderVideoService.php`**
- Constructor dòng 40: bỏ `VideoProjectService`. Dòng 16: bỏ import `FilmCutAuthor`.
- `page()` (78–124): còn `return ['view' => 'video-projects.render-video', …]`. Xóa nhánh `show` (84–86) và nhánh legacy (88–123).
- `usesClipExecution()`: nếu v24 luôn có policy thì gộp lại. Giữ nguyên trong đợt 1.
- `earlierAction()` (279–320): giữ phần `input`, xóa phần `prompt` / `prompt-approve`.
- `clipFile()` (403–414): giữ nhánh shot clip, xóa `findOwnedLegacyVideoRenderOrFail`. Xóa method này trong `VideoRenderRepository` và interface nếu hết người dùng.
- Xóa: `rendersFilmSegment` (417–422), `sceneRender` (431–514), `submitted` (515–529), `sceneSelect` (530–571), `scenePoll` (572–595), `clipSummary` (596–622), `clipState` (623–677), `clipModels` (678–hết). Hằng `SHOT_CLIP`, `FILM_SEGMENT`, `SCENE_CLIP` cũng xóa nếu hết người dùng.

**`app/Video/Scene/Services/ShotSelectionReconciler.php`**
- Dòng 115–128: xóa nhánh `kind === SceneClipDispatchService::FILM_TASK` (gọi `VideoProjectService::filmSegmentNeedsReview`).
- Dòng 144–146: xóa kiểm `clipSourcesNeedReview`.
- Dòng 16, 26 (`ScreenplayApprovalService`), 19 và 209 (`ScreenplayContentHash`), 213 (`ScenePlanAuthor`): đọc lại sau khi cắt. Nếu chỉ phục vụ scene-plan cũ thì xóa.

**`app/Video/Render/Video/SceneClipDispatchService.php`** (1 010 dòng): bỏ đường `FILM_TASK` / film segment (dùng `FilmSegmentPrompt`). Đọc từng hàm khi làm.

**`app/Http/Controllers/Video/VideoProjectController.php`**
- Dòng 10 và 53: bỏ `VesselDesign::isDesignFirst`, đặt `$designFirst = true` (hoặc bỏ cờ khỏi view).
- Dòng 18, 31, 44: đổi `videoProjectService->getdataByArticleId/listAll/getdataByprojectId` sang chỗ mới (5.4).

**`resources/views/video-projects/reference.blade.php`** (637 dòng)
- Giữ 1–10 (`@if(isset($motoReference)) @include(moto-reference-panel)`) và 469–522 (script moto).
- Xóa `@else` 11–464 và `@else` 523–636. Bỏ `@if/@endif` bọc ngoài.

**`resources/views/video-projects/scene.blade.php`** (1 165 dòng)
- Giữ 10–11 và 556–558.
- Xóa `@else` 12–549 và toàn khối `@unless(isset($scenesPanel))` 560–hết. Bỏ `@if/@endif` bọc ngoài.

**`resources/views/video-projects/anchor.blade.php`**: bỏ điều kiện `@if($designFirst)` ở dòng 175 và 275 (luôn đúng). Kiểm phần `@else` nếu có.

### 5.4 `VideoProjectService` — giữ gì trước khi xóa

| Method | Dòng | Ai gọi | Làm gì |
|---|---|---|---|
| `listAll` | 269–272 | VideoProjectController@index | Chuyển (3 dòng, gọi `videoProjectRepository->listAllWithCounts`) |
| `getdataByArticleId` | 274–295 | VideoProjectController@store | Chuyển (dùng `ArticleService` + repo `findOrCreateByArticleId`) |
| `getdataByprojectId` | 297–300 | VideoProjectController@show | Chuyển |
| `filmSegmentNeedsReview` | 5031 | ShotSelectionReconciler | Hết người gọi sau cắt 5.3 |
| `clipSourcesNeedReview` | 7443 | ShotSelectionReconciler, RenderVideoService | Hết người gọi sau cắt 5.3 |
| Hằng `ENVIRONMENT_*` | — | environment.blade | Hết người dùng khi view bị xóa |
| 211 method còn lại | — | LegacyVideoController / nhánh legacy | Xóa cùng file |

Đề xuất: đưa 3 method vào `VideoProjectController` (hoặc `OwnedProjectController`). **Không tạo service mới** nếu bạn không yêu cầu.

### 5.5 Kết quả mong đợi của đợt 1

`route:list` giảm 27 route. Không còn file nào import `VideoProjectService`, `LegacyVideoController` hay `RefuseV63Project`. Chạy lại `graph.php` + `cut.php` sẽ thấy đợt 2 mở ra.

---

## 6. ĐỢT 2 — Gỡ workflow `superyacht_v6_3` và lõi "screenplay/vessel"

> Chỉ làm sau đợt 1. Đầu đợt chạy lại công cụ để xác nhận mỗi file dưới đây **không còn cạnh vào từ phần GIỮ**.

### 6.1 Xóa nguyên file (đã kiểm: chỉ legacy, Superyacht*, AppServiceProvider hoặc lệnh spec tham chiếu)

**`app/Video/Screenplay/`** — cả thư mục, 13 file / 6 557 dòng: `VesselDesign` (2 532), `DesignLocationBuilder` (1 520), `DesignText`, `FilmBrief`, `LocationProfile`, `ProtagonistProfile`, `ProtagonistProfileText`, `SceneBeats`, `ScreenplayContentHash`, `ScreenplayFoundationText`, `ScreenplayText`, `ScreenplayValidator`, `CreativeInspirationBuilder`.

**`app/Video/Prompt/`** — cả thư mục, 11 file / 1 674 dòng: `AnchorCoverage`, `AnchorDesignPrompt`, `AnthropicTextClient`, `GeometryPromptAuthor`, `GeometryPromptResult`, `OpenAiTextClient`, `TextCompletionAccounting`, `TextCompletionClient`, `TextCompletionResponse`, `Exceptions/TextCompletion*`.

**`app/Video/Reference/`** — cả thư mục, 4 file / 673 dòng: `IdentityPreservationPrompt`, `ReferenceEnvironment`, `ReferenceSheet`, `ReferenceView`.

**`app/Video/Scene/`** (không phải `Scene/Services`): `FilmCutAuthor`, `FilmCutPlan`, `ScenePlanAuthor`, `ScenePlanException`, `ScenePlanResult`, `SceneProfile`, `StoryboardPlanCheck`. **Giữ** `ScenePreservationPrompt` và `Scene/Services/*`.

**`app/Services/Video/`**: `CharacterAnchorPromptService` (996), `ReferencePromptWriter` (1 634), `VesselDesignService` (307), `ScreenplayExpansionService` (134), `ScreenplaySubjectService` (106), `ScreenplayApprovalService` (144), `ProductionSelectionService` (96), `CreativeProfileResolver` (34).

**`app/Video/Render/Video/FilmSegmentPrompt.php`** (200). **`app/Video/Locations/LocationReferencePlanner.php`** (508). **`app/Video/Inspiration/CategoryCreativeProfile.php`** (41). **`app/Video/Concept/Handoff/CompiledAnchorPrompt.php`** (67).

**`app/Video/YachtDesign/`**: `SuperyachtDesign` (181), `DesignProse` (296), `BuildStateText` (80), `YachtDesignCheck` (1 481). **Giữ** `DesignRunPolicy` và `DesignWorkflow`.

**`app/Video/Superyacht/`**:
- `Import/*` (SpecImporter, SpecClone)
- `Locations/*` (SuperyachtLocations, SuperyachtLocationsCheck, …)
- `Script/*` (SuperyachtScript, SuperyachtScriptCheck, …)
- `Enums/*` (6 file)
- `Spec/PhaseRelease.php`, `Spec/ReferenceOnlyRelease.php`
- `Validation/{DocumentValidator, SchemaValidator, StateGeometryCompiler}.php`, `Validation/Invariants/*` (11 file)
- `Support/BuildStates.php`

**Giữ** `Support/CanonicalJson`, `Spec/{PhaseResolver, ResolvedPhase, TaskContext, ActionContract, PhaseRevisions, EnvelopeValidator}` và `Validation/{Violation, ValidationReport}`.

**Lệnh spec v6.3**: `VideoSpecImport`, `VideoSpecResolve`, `VideoSpecCheckContracts`, `VideoSpecClone`, `VideoSpecValidate`, `VideoSpecCheckFixtures`, `VideoSpecLink`, `VideoPhaseRelease`, `VideoReferenceOnlyRelease`. `VideoSpecResolve` và `VideoSpecCheckContracts` chạy được cho mọi workflow (dùng `PhaseResolver`). Nếu bạn muốn giữ công cụ xem hợp đồng cho moto thì giữ 2 lệnh này và bỏ phần fixture v6.3.

**Dead code sẵn có (0 người gọi):** `app/Video/Editorial/Composition.php`, `app/Video/World/{Event, Relation}.php`, `app/Video/PartsDetail/{PartsDetailCoverage, PartsDetailPlan}.php`.

**Tài nguyên:** `resources/ai/superyacht/**` (spec_v6_3_en.md, schemas, contracts/fixtures), `resources/ai/screenplay/**` (kiểm người đọc trước).

### 6.2 Cắt dòng trong file GIỮ

| File | Dòng | Làm gì |
|---|---|---|
| `app/Providers/AppServiceProvider.php` | 25, 391–393 (`ScenePlanAuthor`); 334–336 và 386 (`AnchorDesignPrompt`); 378–379 (`CharacterAnchorPromptService`); 384 (`ScreenplaySubjectService`); 385 (`VesselDesignService`); 406–409 (`SchemaValidator`, `StateGeometryCompiler`, `BuildStates`, `DocumentValidator`); binding `OpenAiTextClient`/`AnthropicTextClient`/`TextCompletionClient`; `ProductionSelectionService` | Xóa binding. Đọc khối 320–410 khi làm |
| `app/Services/Video/DesignImageStore.php` | 314–322 (`ReferencePromptWriter::DERIVATION_VERSION`, `PLAN_DERIVATION_VERSION`), 324–331 (`ReferenceSheet::DERIVATION_VERSION`) | Xóa các match arm của reference cũ. Đọc `createReference()` 304+ xem còn ai gọi |
| `app/Services/Video/Design/DesignService.php` | 26, 289 (`DesignProse::text`); 29, 309–312 (`handoff` → `SuperyachtDesign::handoff`); 285–287 (`yacht_bible`, `vessel`, `loa`, `yacht_anchor`); `instructionVersion` 300–303 (`spec-v6.3-phase-3`) | Bỏ phần yacht; `prose` = null hoặc bỏ; `handoff` dùng bản moto (xem `MotoDesign`) |
| `app/Services/Video/Design/DesignInputBuilder.php`, `DesignSubmission.php:61`, `DesignApprovalLock.php:151`, `DesignDna/DesignDnaInputBuilder.php:61,102`, `DesignDna/DesignDnaService.php:141`, `Inspiration/InspirationInputBuilder.php:86` | — | Bỏ nhánh `! MotoContract::is(...)`. Workflow chỉ còn moto |
| `app/Services/Video/ModelSheet/ModelSheetMasters.php:35`, `ModelSheetRenderSpec.php:38`, `ModelSheetService.php:85,110,499,677`, `ModelSheetSets.php:71,180`, `ModelSheetSource.php:98,147,272` | — | Bỏ nhánh `superyacht.model_sheet.*`, giữ nhánh `video.moto.model_sheet.*` |
| `app/Services/Video/MotoDesignRevisionService.php` | 23 | Import `YachtDesignCheck` không dùng → xóa |
| `app/Services/Video/MotoDesignRevisionService.php` | 297 | Bỏ nhánh không phải moto |
| `app/Services/Video/Video3DTaskSupport.php` | 296 | Bỏ nhánh không phải moto |
| `app/Repositories/Eloquent/VideoProjectRepository.php` | 49 | Giữ (pin release khi tạo project moto). Đổi sang pin default v24 |
| `app/Video/Media/SpecRouting.php` | 8, 92 | Kiểm phần `LocationReferencePrompt` (giữ) |
| `vessel-design-panel.blade.php` | 12 | `YachtDesignCheck::PASS` → `MotoDesignCheck::PASS` |
| `app/Video/Moto/MotoDesign.php` | — | Đọc `config('video.superyacht.variables')`. Giữ key này hoặc chuyển sang `video.moto` |

### 6.3 Config — `config/video.php` (3 496 dòng)

| Khối | Dòng | Ai đọc | Làm gì |
|---|---|---|---|
| `vessel_design_v4` | 10–18 | không ai | Xóa |
| `creative_profiles` | 756–794 | CreativeProfileResolver | Xóa |
| `environment` | 795–804 | VideoProjectService | Xóa |
| `scene_plan` | 805–840 | AppServiceProvider, ScenePlanAuthor, VPS | Xóa |
| `film_cut` | 841–854 | SceneClipDispatchService, SceneController, VPS | Xóa sau khi cắt 5.3 |
| `screenplay` | 855–993 | ScreenplayApproval, ScreenplayExpansion, VesselDesign, VPS | Xóa |
| `superyacht.contracts.categories.yacht` | 2119 | — | Xóa dòng `'yacht' => 'superyacht_v6_3'` |
| `superyacht.contracts.workflows.superyacht_v6_3` | 3249–~3356 | — | Xóa khối |
| `superyacht.spec_version` … `contract_fixture_dir` | 2111–2115 | lệnh spec | Xóa. **Giữ `workflow_code`** cho đến khi `ModelSheetSource:98` được sửa |
| `superyacht.schema_dir` … `cut_grid_tolerance` | 3357–3432 | validator v6.3 | Xóa sau 6.1 |
| `superyacht.build_state_text`, `design_check`, `states` | 2082–2110 … | YachtDesign / Superyacht | Xóa |
| `superyacht.{dna, design, script, locations, model_sheet, variables, *_stream}` | 1835–2081 | **moto cũng đọc** | Giữ, chỉ xóa adapter/nhánh `superyacht_v6_3` bên trong |
| `<phase>.workflows.superyacht_v6_3` trong `script/locations/scenes/shots/references/keyframe_prompts/clip_prompts/clips` (1000–1095) | — | adapter | Xóa entry yacht |

### 6.4 Dữ liệu catalog (DB) của yacht — làm ở đợt 4

`ai_phases` có 115 revision `workflow_code='superyacht_v6_3'` (31 phase code). Namespace `ai_json_schemas = 'superyacht'` có 32 bản ghi. `ai_phase_schemas` liên kết theo. `database/seeders/data/ai_phases.php` phải đọc lại vì có thể chứa cả yacht lẫn moto gốc.

---

## 7. ĐỢT 3 — Gỡ "moto cũ" (release legacy, v1–v22, format cũ)

### 7.0 Quy tắc phân loại format

Format **giữ**:
- DNA: `DNA_FORMAT_V2`, `DNA_INPUT_V3`
- Design: `DESIGN_INPUT_V2`, `DESIGN_FORMAT_V4`
- Script: `SCRIPT_FORMAT_V4`, `SCRIPT_INPUT_V9`, `SCRIPT_IDEAS_*` (V2 input)
- Locations: `LOCATIONS_INPUT_V6`, `LOCATIONS_FORMAT_V6`
- Scenes: `SCENES_INPUT_V10`, `SCENES_FORMAT_V4`
- Shots: `SHOTS_INPUT_V17`, `SHOTS_FORMAT_V8`, `SHOTS_FORMAT_V6`, `SHOTS_CANONICAL_V1`, `SHOTS_FORMAT_V4` (bẫy 2)
- Keyframe: `KEYFRAME_PROMPT_INPUT_V6`, `KEYFRAME_PROMPT_FORMAT`
- Clip: `CLIP_PROMPT_INPUT_V12`, `CLIP_PROMPT_FORMAT`, `CLIP_PLAN_FORMAT_V3`, `CLIP_PLAN_SCHEMA_V3`, `CLIP_PLAN_SCHEMA_V31`
- Reference: `REFERENCE_*`, `EVIDENCE_*`, `ARTICLE_INPUT`

Format **gỡ**:
- DNA: `DNA_INPUT`, `DNA_INPUT_V2`, `DNA_FORMAT`
- Design: `DESIGN_INPUT`, `DESIGN_FORMAT`, `DESIGN_FORMAT_V2`, `DESIGN_FORMAT_V3`
- Script: `SCRIPT_INPUT` … `SCRIPT_INPUT_V8`, `SCRIPT_FORMAT` … `SCRIPT_FORMAT_V3`, `SCRIPT_IDEAS_INPUT_V1`
- Locations: `LOCATIONS_INPUT` … `LOCATIONS_INPUT_V5`, `LOCATIONS_FORMAT` … `LOCATIONS_FORMAT_V5` (*V5 kiểm lại*: `MotoLocations::renderHold`/`sharedReference` dùng V5 và V6 cùng lúc)
- Scenes: `SCENES_INPUT` … `SCENES_INPUT_V9`, `SCENES_FORMAT` … `SCENES_FORMAT_V3`
- Shots: `SHOTS_INPUT` … `SHOTS_INPUT_V16`, `SHOTS_FORMAT` … `SHOTS_FORMAT_V3`, `SHOTS_FORMAT_V5`, `SHOTS_FORMAT_V7`
- Keyframe: `KEYFRAME_PROMPT_INPUT` (v5), `KEYFRAME_PROMPT_INPUT_V4`
- Clip: `CLIP_PROMPT_INPUT` … `CLIP_PROMPT_INPUT_V11`

### 7.1 `MotoPipelineRelease.php`

| Phần | Dòng | Làm gì |
|---|---|---|
| Hằng `LEGACY`, `CINEMATIC`, `CINEMATIC_V2` … `V22` | 20–86 | Giữ tạm `CINEMATIC_V24` (và `V22` nếu file catalog vẫn trỏ thư mục v22). Xóa các hằng còn lại sau khi config được gộp phẳng |
| `CINEMATIC_RELEASES` | 59 | Còn `[CINEMATIC_V24]` |
| `of()` | 96–100 | Trả default (v24) khi không pin, không trả LEGACY nữa (bẫy 10) |
| `cinematic()` | 106–108 | Luôn true. Đổi người gọi rồi xóa |
| `checkpointed()` | 114–116 | Luôn false (v3). Đổi người gọi rồi xóa |
| `dossier()`, `setDesign()`, `compactShots()`, `sceneInputFormat()` | 164–174, 204–206, 295–303 | Xóa |
| `filmLocations()`, `filmShots()` | 180–182, 196–198 | Còn một format |
| `chosen()`, `inherited()` | 643–658, 698–708 | Logic chọn/đổi release theo lịch sử. Đọc lại; nếu chỉ phục vụ chuyển từ LEGACY thì xóa |
| `HISTORY_KEY` | — | Giữ (metadata project) |

### 7.2 `MotoContract.php` (720 dòng)

- Xóa các hằng format cũ ở 7.0 sau khi không còn người dùng.
- Giữ `WORKFLOW`, `is()`, các hằng execution/policy và evidence.

### 7.3 Method theo file — OLD = xóa cả method; MIX = giữ method, xóa nhánh cũ

(Theo `methodmap.txt`, đã sửa theo 7.0.)

**`app/Video/Moto/MotoScript.php`**
- `bind` 125–132: bỏ `eventful`/`checkpointed` (luôn true/false).
- `format` 155–162 (MIX): chỉ còn V4.
- `inputs` 206–276 (MIX): xóa nhánh DESIGN_FORMAT/V2/V3.
- `sourceProblem` 279–322: đọc lại (SCRIPT_IDEAS hiện hành, có thể **giữ**).
- `derive` 330–369 (MIX): xóa V2/V3.
- Giữ `filmStoryInputs` 426–480, `projectionVersion`, `settings`.

**`MotoScriptCheck.php`**
- `evaluate` 74–88 (MIX): chỉ còn V4.
- Xóa `scored` 99–192 và `result` 1265–1276 nếu `result` chỉ ghi format v1 (kiểm: `filmStory` 201–358 có dùng `result` không).
- Xóa các helper chỉ `scored` gọi (đọc file 1 276 dòng).

**`MotoLocations.php`**
- `bind` 56–63.
- `format` 74–83, `formats` 87–95, `inputsVersion` 153–162: chỉ còn V6.
- Xóa `inputs` 182–231 (OLD).
- `renderHold` 107–111, `sharedReference` 120–139: giữ V6, kiểm V5.
- Giữ `filmInputs` 239–276.

**`MotoLocationsCheck.php`**
- `evaluate` 42–50: chỉ còn `film` (V6).
- Xóa `scored` 60–163, `dossierIssues` 675–807, `fit` 1203–1459, `result` 1667–1678 (kiểm), cùng các helper chỉ chúng gọi.

**`MotoLocationsAnswer.php`**: cả hai method `applies`, `prepare` đều V4 → **xóa file** nếu không còn người gọi.

**`MotoLocationPlanner.php`**: `plan` 40–160, xóa nhánh V3/V4/V5.

**`MotoScenes.php`**
- `$release = LEGACY` dòng 33.
- `bind` 44–56 (SCENES_INPUT_V9): giữ phần V10.
- `format` 94–101: chỉ còn V4.
- Xóa `inputsVersion` 126–137, `inputs` 154–222, `locationData` 230–241.
- Giữ `filmInputs` 249–299, `filmDesign` 308–330, `check` 403–407.

**`MotoScenesCheck.php`**: `evaluate` 31–35 và `result` 525–536 đều là format v1–v3 → **cả file** là check của scenes cũ. Xóa nếu `MotoScenes::check` chỉ gọi `MotoScenesFilmCheck`.

**`MotoSceneFilmInput.php`**: `build` 61–146, xóa nhánh SCENES_INPUT_V9.

**`MotoShots.php`**
- `bind` 67–85.
- `format` 147–157: giữ V8, V6, V4 (canonical).
- `inputsVersion` 176–192: chỉ còn V17.
- Xóa `inputs` 209–307 (OLD).
- `filmInputs` 315–409: giữ.
- `contextProblem` 462–501, `check` 530–536, `derive` 539–553, `compactCheck` 623–682: xóa V5.
- Giữ `canonicalOf`, `located`.

**`MotoShotsCheck.php`**: `evaluate` 52–60 và `result` 1615–1626 (format v1–v3) → **cả file** là check shots cũ. Xóa nếu không còn người gọi.

**`MotoShotsCompactCodec.php`**
- `canonical` 226–308 (V4), `schemaProblem` 321–386 (V4/V5): codec của v5 (`moto-shots-compact-codec-v1`).
- `MotoShotsCameraCodec` thay nó cho v6/v8. Kiểm `MotoShotsCameraCodec` còn gọi hàm nào của CompactCodec, rồi xóa phần v5.

**`MotoShotsCameraCodec.php`**: `decode` 73–121, xóa nhánh V7.

**`MotoShotFilmInput.php`**: xóa `build` 79–185 (V15), `project` 291–352 (V16), `evidence` 643–658 (V15). Giữ `buildCamera` 248–255.

**`MotoShotFilmPlanner.php`**: `plan` 181–345, xóa nhánh `SHOTS_INPUT_V15`/`SHOTS_FORMAT_V5`.

**`MotoShotsFilmCheck.php`**: `evaluate` 69–108, `result` 966–983 → **giữ** (V4 là cấu trúc canonical).

**`MotoDesign.php`**
- `markers` 32–36, `format` 82–89, `evaluate` 157–198: chỉ còn V4.
- Giữ `rowsSources`, `decodedRows`, `evaluateRows`.

**`MotoDesignCheck.php`**
- `evaluate` 110–112 và `result` 1531–1542 là format v1.
- `scored` 124–197 (MIX) chỉ còn V4.
- Xóa helper chỉ phục vụ v1–v3 (đọc file 1 542 dòng).

**`MotoDesignStates.php`**
- Xóa `of` 121–149, `ofFacts` 153–167 (LEGACY).
- `summary` … `rowProblems` 178–402: dùng `->checkpointed`, tức nhánh seven-stage (v3) luôn sai. Xóa nhánh `checkpointed === true` trong từng method. Giữ `normalize` 68–117.

**`MotoDesignAssembly.php`**: giữ các method `*V4`. Đọc các phần không gắn hằng (2 300+ dòng) để tìm builder v1–v3.

**`MotoDnaCheck.php`**: `evaluate` 33–74 và `unscored` 141–150 dùng `DNA_FORMAT` (v1). Kiểm DNA v2 có đi qua `DesignDnaAnswer::checkV2` thay không. Nếu có thì `MotoDnaCheck` chỉ còn phần v2 hoặc xóa.

**`DesignDnaAnswer.php`**: `checkV2` 92–121, bỏ nhánh DNA_FORMAT.
**`DesignDnaInputBuilder.php`**: `build` 87–187, `themedInputFormat` 216–218 chỉ còn V3/V2.

**`MotoKeyframePrompt.php`**: `inputFormatFor` 55–59, `inputs` 160–252, xóa nhánh input v5 (`KEYFRAME_PROMPT_INPUT`) và v4. `format`, `check`, `result` **giữ** (format hiện hành).

**`MotoClipPrompt.php`**
- `inputFormatFor` 100–109, `inputs` 275–445: xóa input v3–v11.
- `format`, `inputsVersion`, `check`, `result`: **giữ** (CLIP_PROMPT_FORMAT hiện hành). Riêng `inputsVersion` trả `CLIP_PROMPT_INPUT` cũ thì phải sửa thành V12.
- Dòng 102–105 (`cinematic()`) bỏ.

**`MotoClipPlanService.php`**: `contract` 44–97, xem lại `CLIP_PROMPT_INPUT` (v3).
**`MotoShotFilmPrompt.php`**: `keyframe` 32–50, `clip` 53–88 → **giữ** (đường v24, theo memory "Phase 9 phải gửi `MotoShotPrompt::keyframe`").
**`MotoShotFilmPresenter.php`**: `panel` 18–25 (V4) → giữ.

**`Services/Video/Script/ScriptHistoryBuilder.php`**: `extract` 144–196, chỉ còn V4.
**`Services/Video/Script/ScriptRevision.php`**: `revise` 44–217 chỉ phục vụ script v1/v2 → **xóa file** nếu `VideoScriptRevise` không gọi (lệnh đó dùng `ScriptService`).
**`Services/Video/ModelSheet/ModelSheetSource.php`**: `motoSource` 203–238, chỉ còn V4.
**`Services/Video/MotoDesignRevisionService.php`**: `diagnose` 49–103, `revise` 111–283, xóa nhánh DESIGN_FORMAT/V2.
**`Services/Video/ShotWriterService.php`**: `prepare` 219–318, `output` 344–357, xóa V5 (giữ V4/V6/V8).
**`Services/Video/ShotSourceService.php`**: `formatOf` 196–200, `heldByStatus` 395–399, xóa V5.
**`Services/Video/MotoShotReleaseRollbackService.php`** (95 dòng) + lệnh `video:moto-release-rollback`: rollback từ v20+ về release trước. Chỉ còn một release thì vô nghĩa. Xóa cả hai? (cần bạn chốt).
**`Services/Video/MotoKeyframeSourceService.php:149`**: `'identity_masters' => cinematic()` → `true`.
**`resources/views/video-projects/partials/script-panel.blade.php`**: dòng 126, 177, 192 (`cinematic()`), và nhánh SCRIPT_FORMAT/V2/V3 → chỉ còn V4.
**`resources/views/video-projects/locations.blade.php`**: nhánh LOCATIONS_FORMAT_V5 → kiểm.

### 7.4 Phase 8 AI review (đã nghỉ) — D7

Đầu đợt 3 chạy `code:scan-unused` + `graph.php`. Danh sách method của `MotoReference`, `MotoReferenceCheck`, `PartsDetailService` không còn route/job gọi tới sẽ hiện ra. Memory ghi các đường `review`/`accept`/`recheck` không còn tới được. Enum `PlanningStageName::REFERENCE_REVIEW` chỉ xóa sau khi xóa dữ liệu (đợt 4).

### 7.5 Config release — `config/video.php` 2856–3027 + các release cũ phía trên

1. **Gộp phẳng v24**: in ra mảng v24 đã gộp (bằng `rel.php`) và ghi thành một khối `moto-cinematic-3s-v24` **không `extends`**.
2. So sánh trước/sau bằng `php -r` để chắc mảng giống hệt.
3. Xóa các khối `harley-custom-legacy-v1`, `moto-cinematic-3s-v1` … `v22`.
4. `default_release` → v24. `previous_default_release` và `legacy_release` → xóa sau khi sửa người đọc.
5. `MotoPipelineRelease` (dòng ~762, kiểm `extends === pinned`) đọc lại cho phù hợp.

`video:moto-release` (`VideoMotoRelease.php`, 224 dòng) dùng để pin/đổi release cho project. Còn một release thì lệnh còn ý nghĩa không? (cần bạn chốt.)

---

## 8. Tài nguyên prompt/schema trên đĩa

| Đường dẫn | Làm gì |
|---|---|
| `resources/ai/moto/releases/moto-cinematic-3s-v1 … v12, v14 … v17, v19 … v21, v23` | Xóa **sau** khi seed hợp nhất (mục 9) không còn đọc chúng. Riêng v6 và v23 không có release trong config (thư mục mồ côi) |
| `.../v13`, `.../v18`, `.../v22` | Chỉ giữ 3 file ở mục 1.2. Hoặc chuyển 3 file sang `.../v24/` và sửa đường dẫn trong khối v24 đã gộp phẳng |
| `resources/ai/moto/schemas`, `resources/ai/moto/3d` | Giữ phần v24 dùng. Liệt kê theo `ai_json_schemas` còn được link |
| `resources/ai/superyacht/**`, `resources/ai/screenplay/**` | Xóa ở đợt 2, sau khi grep `resource_path('ai/superyacht` và `ai/screenplay` |
| `resources/ai/{camera, profiles, prompts, providers, studio, social}` | Giữ; kiểm từng thư mục bằng grep |

---

## 9. ĐỢT 4 — Dữ liệu (DB + seed). Chỉ làm khi bạn duyệt, có backup

1. **Backup** DB `test` (và DB server nếu áp dụng) vào `D:\4. Project web\db-backups`.
2. **Seed hợp nhất**: dump 21 revision v24 pin, revision current của phase-8/phase-12 (và phase không pin khác), các `ai_json_schemas` + `ai_phase_schemas` chúng link → `database/seeders/data/ai_phases_moto_v24.php`. Kiểm `AiPhaseSeeder` chạy trên DB trống ra đúng các dòng này (so `content_sha256`).
3. Xóa các file `database/seeders/data/ai_phases_*.php` cũ (64 file → còn 2–3).
4. **`ai_phases`**: xóa `workflow_code='superyacht_v6_3'` (115 dòng) và các revision harley không thuộc tập giữ (158 → khoảng 25). Phải xóa `ai_phase_schemas` trước vì có khóa ngoại.
5. **`ai_json_schemas`**: xóa namespace `superyacht` (32) và các schema moto không còn link.
6. **Project và dữ liệu con** (theo D2): `video_projects` + `video_planning_stages`, `video_design_images`, `video_renders`, `video_render_scenes`, `video_shots`, `video_artifacts`, `video_cost_entries`, `video_finals`, `video_final_renders`, `video_review_decisions`, `video_visual_identities`, `video_extraction_artifacts`, `video_sessions`, `video_session_events`, `video_3d_*`, `video_social_*`… của các project bị bỏ. Viết thành **lệnh artisan có `--dry-run`**, không chạy SQL tay.
7. **Bảng chỉ legacy dùng** (chỉ drop sau khi grep model không còn ai dùng): `video_render_plans` (0 dòng), có thể cả `video_sessions` / `video_session_events` / `video_visual_identities` / `video_extraction_artifacts`. Hiện chưa kết luận; kiểm ở cuối đợt 2.
8. **Enum** `PlanningStageName`: `CONCEPT`, `ANCHOR_PROMPT`, `SCREENPLAY*`, `SCENE_PLAN`, `FINALIZE`, `REFERENCE_PROMPT`, `VESSEL_DESIGN`, `REFERENCE_REVIEW` chỉ xóa sau khi không còn dòng `video_planning_stages` mang giá trị đó.
9. Cột `video_projects.selected_screenplay_stage_id`, `selected_scene_plan_stage_id`, `production_selection_version`: drop bằng migration mới (không sửa migration cũ). Cần bạn chốt.

---

## 10. Cổng kiểm sau MỖI đợt (không qua thì không sang đợt sau)

1. `php -l` mọi file đã sửa. `php artisan route:list` không lỗi. Số route khớp dự tính.
2. `php artisan code:scan-unused`, rồi chạy lại `graph.php` + `cut.php` → danh sách "mồ côi mới" chỉ được chứa những file đã định xóa ở đợt sau.
3. Grep "chuỗi cấm" của đợt, ví dụ đợt 1: `VideoProjectService|LegacyVideoController|RefuseV63Project|video\.v4|scene-clip-|storyboard-`. Kết quả phải rỗng.
4. Kiểm config: v24 gộp phẳng phải ra **cùng mảng** với v24 gốc (so `json_encode` + sha256).
5. Test: chạy phpunit trên `news24h_test` qua lock wrapper, **một lần một**. So với baseline đầu đợt (danh sách pass/fail). Test lỗi do code bị gỡ thì báo bạn quyết (D6).
6. Mở thử trên trình duyệt (DB copy, không gọi AI trả phí): anchor, phase 1–7 panel, reference, keyframes, render-video, motion-reference/3D, final composition, social.
7. Commit từng đợt riêng (khi bạn yêu cầu). Không push khi chưa được lệnh.

---

## 11. Ước lượng khối lượng (ước tính từ số dòng, chưa phải số đo sau khi làm)

| Đợt | Xóa nguyên file | Cắt trong file giữ |
|---|---|---|
| 1 | ~11 000 dòng (VideoProjectService 8 868, LegacyVideoController 512, environment/show view 1 458, form, partial) | ~2 300 dòng (reference.blade ~580, scene.blade ~1 140, RenderVideoService ~330, controller ~200) |
| 2 | ~20 000 dòng (Screenplay 6 557, Superyacht phần yacht ~5 000, YachtDesign 2 038, Prompt 1 674, Reference 673, Scene 1 201, service legacy 3 450, lệnh spec ~860) | ~400 dòng (provider, design, model sheet) |
| 3 | ~3 000–5 000 dòng (MotoScenesCheck, MotoShotsCheck, MotoLocationsAnswer, ScriptRevision, phần lớn CompactCodec, …) | ~4 000–6 000 dòng trong khoảng 30 file Moto* (ước tính thô, phải đếm lại khi đọc) |
| 4 | 60+ file seed, ~20 thư mục release, ~250 dòng `ai_phases` | — |

Tổng code PHP + Blade gỡ được ước tính **35–45 nghìn dòng**. Chưa tính seed và tài nguyên prompt.

---

## 12. Thứ tự đề xuất

Chốt D1–D10 → Đợt 0 (backup DB, baseline route/test/graph, kiểm DB server chỉ đọc) → Đợt 1 → cổng → Đợt 2 → cổng → Đợt 3 (gộp phẳng v24 trước, rồi cắt format) → cổng → Đợt 4 (dữ liệu, có `--dry-run`) → cổng cuối.
Đổi tên namespace "Superyacht"/"YachtDesign"/`vessel-design-panel` sang tên trung tính: **ngoài phạm vi**, chỉ làm nếu bạn yêu cầu.

---

## Phụ lục — file công cụ (scratchpad, chỉ đọc)

Thư mục: `C:\Users\Admin\AppData\Local\Temp\claude\e6ad941a49afc936\23b14331-4d12-4c9d-a7d1-ab681b80adab\scratchpad\inv\`
- `graph.php` → `graph.json` (đồ thị class)
- `cut.php` → `cut-p.json`, `cut-np.json` (mô phỏng cắt nhánh)
- `methodmap.php` → `methodmap.txt` (method ↔ format)
- `edges.php` → `edges.txt` (177 cạnh từ code không-legacy vào class tên yacht/legacy)
- `rel.php` (in v24 đã gộp phẳng), `pins.php` (revision v24 ↔ DB ↔ file seed), `projrel.php` (project ↔ release)
