# Danh sách thao tác gỡ code cũ — giữ một đường moto Phase 1–12 (bản final 2026-12-09)

Sản phẩm đầu tiên theo điều khoản 1. Mỗi dòng ghi: vị trí, SHA256 file trước sửa, thao tác, bằng chứng (caller bị gỡ / caller đang giữ), thay thế, kiểm chứng, trạng thái.
Số dòng tính tại HEAD `5bac8fba7d41e304323075d11243c91e865babc1`. Một đợt chỉ chạy khi mọi dòng của nó là **Đủ điều kiện**; dòng **Chưa đủ điều kiện / Chưa đủ bằng chứng** giữ nguyên code.

Trạng thái: `Đủ điều kiện` · `Đã làm` · `Chưa đủ điều kiện` · `Chưa đủ bằng chứng` · `Giữ` · `Giữ — chỉ đọc lịch sử`.

---

## Đợt 0 — Chuẩn bị (mục 4)

| Việc | Kết quả |
|---|---|
| HEAD | `5bac8fba7d41e304323075d11243c91e865babc1` (nhánh `moto-harley-davidson`). File chưa commit có từ trước: `app/Video/Moto/MotoDesign.php` (M), 8 test (M), `StructuredOutput*.php`, `MotoDesignMaterials.php`, `docs/cleanup-*`, `docs/prompt-drafts/`, `resources/ai/moto/drafts/`, `scripts/moto3d/*` mới, test mới, `test_before_pull_20261116.sql` — không đụng tới. |
| Backup DB `test` | `D:/4. Project web/db-backups/test_before_cleanup_20261209.sql`, 70 845 600 byte, sha256 `7fc9c734769cab0ef50198675810932640812bed880d0f81ffd32c0ece6ccb64`. |
| Kiểm restore | Nạp vào DB tạm `news24h_restorecheck`: 62 bảng, projects 18, stages 497, phases 273, schemas 126, renders 382 — khớp `test`; DB tạm đã xoá. |
| Baseline test | Chạy từng file test tuần tự trên `news24h_test` (chạy cả suite một lượt chết vì `max_execution_time 60s` do một test đặt `set_time_limit`). Kết quả: xem mục "So sánh test" (dòng Baseline). |
| Manifest 17 action | `docs/cleanup-audit/moto-current-db-baseline.json` đối chiếu lại DB `test` 2026-12-09: 17/17 khớp — id, revision = bản published cao nhất, `is_current`, `content_sha256` = sha256 của `prompt_content` tính lại, hash từng schema liên kết (`schema_sha256`) và trạng thái published. |
| Hàng đợi (local) | `QUEUE_CONNECTION=sync`; `jobs` 0, `failed_jobs` 0; planning stage: 360 succeeded, 137 failed, không có pending/running; `video_renders.status=pending` 23 hàng nhưng `execution_status` đều succeeded/failed (luồng scene_clip/film_segment/openai cũ, 2026-09-03 → 2026-10-15) — không có lượt đang chạy. **Server chưa kiểm** (không có quyền truy cập từ máy này) — xem phần triển khai. |

---

## Đợt 1 — Release độc lập `moto-current-db-20261209`

| # | Vị trí | SHA256 trước sửa | Thao tác | Bằng chứng | Thay thế | Kiểm chứng | Trạng thái |
|---|---|---|---|---|---|---|---|
| 1.1 | `app/Video/Moto/MotoPipelineRelease.php` hằng số | `839dec94be3477b11b3ab5e6f5022e889128d1f7c0ee280ce5f24123fa778df7` | Thêm `CURRENT_DB = 'moto-current-db-20261209'`, thêm vào `CINEMATIC_RELEASES` | `cinematic()` = release nằm trong `CINEMATIC_RELEASES`; thiếu thì mọi kiểm `cinematic()` trả false | — | `php -l`; resolve 17 action | Đủ điều kiện |
| 1.2 | `config/video.php` `contracts.workflows.harley_custom_v1.releases` | `f23cfe02b4e5f2d921ff4d2fb5332af36457c997290fa45c0080334c2a1992ec` | Thêm khối release mới: `design_format`, `phases` = 17 phase, mỗi phase đúng 1 revision (id + sha256 từ manifest; `input_format` lấy từ v24 nếu v24 có), `actions` = action v24 đã gộp chuỗi `extends`, `policy` = policy của chính v24 viết ra literal; **không `extends`** | `PhaseResolver::release()` chỉ gộp khi có `extends`; `choose()` với catalogue chọn bản published mới nhất có trong danh sách, đúng hash, đúng marker input | Sinh tự động bằng script từ config v24 + manifest (không gõ tay id/hash) | so sánh resolve từng action: release mới vs v24 cho ra cùng phase id | Đủ điều kiện |
| 1.3 | `config/video.php` `default_release` | như trên | `CINEMATIC_V17` → `CURRENT_DB` (chỉ project mới; `pin()` ghi release lúc tạo project) | `MotoPipelineRelease::chosen()` chỉ dùng `default_release` khi project chưa ghim và chưa chạy Phase 2 | **R3**: thêm khoá `unpinned_release` = `CINEMATIC_V17` (giá trị `default_release` của HEAD); `chosen()` (project đã có, chưa ghim) đọc `unpinned_release`, chỉ `pin()` lúc tạo project mới đọc `default_release` | project ghim cũ giữ nguyên (`of()` không sửa); project cũ chưa ghim vẫn ra release như HEAD (xem mục R) | Đã làm (sửa lại) |
| 1.4 | `MotoPipelineRelease::of()` | — | **Không sửa** (yêu cầu bản final) | — | — | — | Giữ |

---

## Đợt 2 — Tách phần dùng chung

| # | Vị trí | SHA256 trước sửa | Thao tác | Bằng chứng | Thay thế | Kiểm chứng | Trạng thái |
|---|---|---|---|---|---|---|---|
| 2.1 | `VideoProjectController::index` 29–40, `show` 42–71 | `8f2e3e5e7bae80e789e0436d3733a169880fec12618e1fc1c219db833eeeb7d8` | `listAll` → `VideoProjectRepositoryInterface::listAllWithCounts($actor)`; `getdataByprojectId` → `getById($id)` | `VideoProjectService::listAll` 269–272 và `getdataByprojectId` 297–300 chỉ gọi đúng 2 hàm repository này | gọi repository trực tiếp | route `video-projects.index`, `video-projects.anchor` | Đủ điều kiện |
| 2.2 | `VideoProjectController::store` 16–27 | như trên | `getdataByArticleId` → service mới `App\Services\Video\VideoProjectOpenService::open()` (thân hàm chuyển nguyên: kiểm article, `findOrCreateByArticleId` — quyền/tìm-hoặc-tạo/category-workflow/pin release/chống trùng nằm trong repository —, ném lại `AuthorizationException`, log lỗi khác) | `VideoProjectService::getdataByArticleId` 274–295 | service riêng, không đưa vào base controller | tạo project từ article (test) | Đủ điều kiện |
| 2.3 | `VideoProjectController::show` 53 `VesselDesign::isDesignFirst` | như trên | Thay bằng workflow đã xác nhận của project: category → `contracts.categories` → `MotoContract::is()`. Project khác (yacht, không category): panel moto = null + thông báo rõ "luồng cũ đã gỡ, chỉ xem lịch sử" | Mọi project hiện không có `metadata_json.workflow` → đang lấy `config('video.screenplay.workflow')` = `design_first_v1` cho cả yacht | không dùng `true` toàn hệ thống | anchor moto và yacht | Đủ điều kiện |
| 2.4 | `RenderVideoService::earlierAction` 279–314 nhánh `input` 284–289 | `c2622cb959f4f6b2bc3d2d8cdaa69747faaab3fd078a20f12de40d472d9145e9` | Tách thành hàm public `saveInput()` giữ `expected_revision`, `expected_source_stage`, `expected_source_hash`; controller gọi thẳng | Route `clip-prompt-action` action `input` đi qua `earlierAction` vì controller dòng 20 loại `input` khỏi `clipAction` | `RenderVideoService::saveInput()` | test input/409 | Đủ điều kiện |
| 2.5 | `VideoController::refusedBy`/`refusedClipStep` 64–76 + `SceneController:49`, `ReferenceController:14,64` | `5e6d188d82ed160571a92891cce58a53e8f625ab4acc3900ce23729ae61b21c5` | Bỏ `RefuseV63Project`; thay bằng helper `refusedUnsupported(bool $supported)` trả thông báo rõ (JSON 409 / GET → anchor + error / POST → back) khi luồng moto hiện hành không nhận project | `RefuseV63Project` chỉ cho qua project moto được hỗ trợ (`SceneSourceService`/`MotoClipSourceService`/`PartsDetailService::supports`) và **cho project yacht/legacy rơi vào nhánh cũ** | `supports()` của service từng bước | route scene/reference/render-video/final với project moto và yacht | Đủ điều kiện |
| 2.6 | `ShotSelectionReconciler::verdict` 91–180 + `selectedProduction` 196–… | `eb100c77c996fd8d8a4870a1d3e6053de86f178a1269a3b3efacfec1523b29f6` | Gỡ nhánh `FILM_TASK` (gọi `VideoProjectService::filmSegmentNeedsReview`) và `clipSourcesNeedReview`, cùng phần kiểm screenplay (`ScreenplayApprovalService`, `ScreenplayContentHash`, `ScenePlanAuthor`): render không mang `review_before_use` → `stale` lý do `legacy_flow_retired` (không tự chọn) | `verdict()` chỉ được gọi khi `! ShotIntentService::reviewBeforeUse($render)` (`dispatch` 152, `complete` 237, `manualSelect` 301) và từ `RenderVideoService::clipState` 629 / `VideoProjectService` 482 (đều bị gỡ). Mọi render moto hiện hành ghi `selection_policy=review_before_use` (`MotoClipRenderService::executionRequest` 549; Dynamic Crop cộng `$frozen` cùng nguồn) | `motionSpecHash()` giữ nguyên (dùng bởi MotoDynamicCropService, SceneClipDispatchService) | test clip moto; render cũ không được tự chọn | Đủ điều kiện |
| 2.7 | `MotoWork::ON/OFF` → `Moto3DShotDraft` 440–446 | (đợt 3) | Tách hằng ON/OFF trước khi thu gọn MotoWork | spec mục 8 Phase 6 | — | — | Lập ở đợt 3 |
| 2.8 | `resources/views/video-projects/partials/vessel-design-panel.blade.php:12` | `95e6edb19cf5fab976b440cf4f33713a544f33f36ac6407baec6c78d8e74c5e7` | `YachtDesignCheck::PASS` → `MotoDesignCheck::PASS` (cùng giá trị `'PASS'`) | spec mục 7 YachtDesign | — | view:cache | Đủ điều kiện |
| 2.9 | `app/Services/Video/MotoDesignRevisionService.php:23` | (tính lúc sửa) | Bỏ `use ...YachtDesignCheck` không dùng | import không có lần dùng nào trong file | — | php -l | Đủ điều kiện |

---

## Đợt 5 — Routes, controller, view, JS, form (mục 5, 10)

Bằng chứng caller của từng route (grep `route('video-projects.<tên>'` trong app/, resources/, config/; JS chỉ nhận URL qua data-attribute từ Blade):

| Route | Caller đang có | Caller bị gỡ cùng đợt |
|---|---|---|
| design-image-enqueue | environment.blade:307, partials/reference-cards:80 | cả hai bị xoá |
| reference-approve / reference-delete | partials/reference-cards:32/41 | xoá |
| reference-prompt / -sheet-preview / -lock / -plan / -plan-decide / -plan-render | reference.blade 387/527/69/163/262/275 (nhánh không phải moto) | nhánh cũ reference.blade bị gỡ |
| environment / environment-approve | environment.blade 124/266, reference.blade:53, scene.blade:22,418, VideoProjectService:1596, LegacyVideoController 201,235 | tất cả bị gỡ |
| storyboard-generate | không còn caller | — |
| storyboard-approve / -recheck / -finding-accept, scene-reference-confirm, scene-references | scene.blade 51/69/109/321/410, VideoProjectService 1616 | nhánh cũ scene.blade, monolith |
| scene-keyframe-preview / -render | partials/keyframe-tools 38/39 | xoá |
| scene-keyframe-use | VideoProjectService:1600 | monolith |
| film-reference-views | show.blade:190 | xoá |
| scene-keyframe-retry / -approve | partials/keyframe-result 46/33 | xoá |
| scene-clip-render | MotoClipSelectionService::screen 763, show.blade:259 | `screen()` + show.blade |
| scene-clip-select | MotoClipSelectionService::cell 1342, show.blade:330 | `cell()` + show.blade |
| scene-clip-poll | MotoClipSelectionService::state 1281, ::cell 1341, RenderVideoService::clipState 656, show.blade:84 | các hàm trên + `clipState` |
| **scene-clip-file** | MotoClipSelectionService::renderEntry 1088 (đang dùng), MotoFilmRenderService:367 (đang dùng) | **Giữ** |

| # | Vị trí | SHA256 trước sửa | Thao tác | Trạng thái |
|---|---|---|---|---|
| 5.1 | `routes/web.php` 31 (import), 323–352 (23 route `video.v4`) | `ca22e4657546afb439171670220fdd26ac73d5f495e37e2da8ae7f9b17b9dafb` | Xoá sau khi form/link/JS gọi chúng đã gỡ | Đủ điều kiện (sau 5.6–5.9) |
| 5.2 | `routes/web.php` 251–253 `scene-clip-render/select/poll` | như trên | Xoá; **giữ 254 `scene-clip-file`** | Đủ điều kiện (sau 5.4, 9.x `screen/state/cell`) |
| 5.3 | `app/Http/Controllers/Video/LegacyVideoController.php` (26 method) | `a00f8843f1a67385ebb90ae1b8b1eee69ffa810085bbe061fc251c1256c77cd1` | Xoá file | Đủ điều kiện (caller duy nhất: routes/web.php) |
| 5.4 | `RenderVideoController` `renderShotClip` 138, `approveShotClip` 170, `refusedShotClip` 183, `dispatchRefusal` 191, `renderFilmSegment` 210, `sceneRender` 245, `sceneSelect` 283, `clipRefused` 307, `scenePoll` 358; `action` 24–37 (dispatch prompt cũ) | `38dde41a581deaf5428ea5fdc43a0edc3de46eb28bbbf9bd603e13d1b6f62e29` | Xoá; `action`: `input` → `saveInput`, hành động khác khi không có execution policy → từ chối rõ; giữ `clipAction`, `review`, `still`, `index`, **`sceneFile` 333–356** | Đủ điều kiện |
| 5.5 | `app/Http/Middleware/RefuseV63Project.php`; `app/Http/Kernel.php:72` alias `video.v4` | `09bdd2f2…87ab` / `b1a1e013…25cc8` | Xoá sau 2.5 và 5.1; giữ `video.shot-plan` | Đủ điều kiện |
| 5.6 | `SceneController::index` 46–128 | `30df9fa8…68333` | Giữ nhánh `supports` 51–62; gỡ 64–127 (SceneStep…) → project không hỗ trợ nhận thông báo rõ | Đủ điều kiện |
| 5.7 | `ReferenceController::index` 47–58, `createReference` 224–243 | `fefae217…6ed995` | Gỡ; giữ 44 trở lên | Đủ điều kiện |
| 5.8 | `FinalCompositionController` index 25–29, render 47–76 | `4e3034f0…bad26` | Gỡ → thông báo rõ | Đủ điều kiện |
| 5.9 | `FinalCompositionController::file` | như trên | **Giữ — chỉ đọc lịch sử**: DB `test` có 5 `video_finals` ready có file của project yacht `a2a5809c…`; nhánh này chỉ đọc file đã có, không dùng VideoProjectService. Bản bổ sung bỏ điều kiện shot-plan khi đọc; giữ kiểm quyền, sở hữu, biên đường dẫn và receipt/hash của bản policy | Giữ — chỉ đọc lịch sử |
| 5.10 | `RenderVideoController::sceneFile` + `RenderVideoService::clipFile` 403–414 | — | Giữ (nhánh `findOwnedLegacyVideoRenderOrFail` = chỉ đọc lịch sử); chỉ còn kiểm shot-plan | Giữ |
| 5.11 | Views xoá: `environment.blade.php` (`6b9c50b6…`), `show.blade.php` (`5a92467e…`), partials `keyframe-result` (`7ca15b97…`), `keyframe-tools` (`adc43939…`), `reference-cards` (`59586da0…`), `reference-render-fields` (`ba295d76…`) | — | Xoá; include chỉ còn ở nhánh cũ scene/reference | Đủ điều kiện |
| 5.12 | `scene.blade.php` 10–549 (`@else` 12–548), script `@unless` 560–1164 | `359352c6…1d0` | Chỉ giữ include `scenes-panel` + script chung | Đủ điều kiện |
| 5.13 | `reference.blade.php` `@else` 11–463, script `@else` 523–635 | `a53ea8dc…f7c` | Chỉ giữ nhánh `motoReference` | Đủ điều kiện |
| 5.14 | `final-composition-preview.blade.php` form cũ 359–416 | `cdc325e5…176b` | Gỡ nhánh `@else` | Đủ điều kiện |
| 5.15 | `public/assets/js/keyframe-preview-gate.js` | `575116cb…c973c20` | Xoá (chỉ scene.blade:561 nạp, nằm trong khối `@unless` bị gỡ) | Đủ điều kiện |
| 5.16 | `video-producer.js` (`8535542d…`), `final-composition.js` (`8548387b…`) | — | Chỉ sửa handler chết (sẽ ghi từng handler khi làm) | Chưa đủ bằng chứng (lập khi làm) |
| 5.17 | Form xoá: `EnvironmentImageForm`, `ReferenceImageForm`, `SceneKeyframeApproveForm`, `SceneKeyframeRenderForm`, `SceneClipRenderForm`, `AnchorImageForm` | — | Xoá; caller chỉ ở LegacyVideoController / `ReferenceController::createReference` / `RenderVideoController::sceneRender` (bị gỡ); `AnchorImageForm` không có caller. Giữ `AnchorApproveForm`, `ModelSheetRenderForm` (DesignController dùng) | Đủ điều kiện |

---

## Đợt 6 — Monolith và engine cũ (mục 6, 7)

Bảng phụ thuộc (script quét app/, config/, routes/, resources/views, database/, bootstrap/; tính cả FQCN và `use`): file **được giữ** còn nhắc tới ứng viên xoá.

| Ứng viên | File giữ còn tham chiếu (phải gỡ trước) |
|---|---|
| `VideoProjectService` | VideoController, VideoTaskController, RenderVideoService, ShotSelectionReconciler, environment.blade |
| `VesselDesign` | VideoProjectController:53 |
| `ScreenplayContentHash`, `ScreenplayApprovalService` | ShotSelectionReconciler |
| `ScenePlanAuthor` | AppServiceProvider, ShotSelectionReconciler |
| `FilmCutAuthor` | RenderVideoService:16,421 |
| `FilmSegmentPrompt` | SceneClipDispatchService:230 (nhánh film-segment) |
| `ReferenceSheet`, `ReferencePromptWriter` | DesignImageStore 314–331 (nhánh khớp identity hash), reference.blade (nhánh cũ) |
| `ReferenceEnvironment`, `ReferenceView` | reference.blade nhánh cũ, partials bị xoá |
| `AnchorDesignPrompt`, `AnthropicTextClient`, `OpenAiTextClient`, `GeometryPromptAuthor`, `TextCompletionClient`, `CharacterAnchorPromptService`, `VesselDesignService`, `ScreenplaySubjectService`, `ProductionSelectionService`, `SchemaValidator`, `StateGeometryCompiler`, `BuildStates`, `DocumentValidator` | AppServiceProvider (binding) |
| `DocumentValidator`, `Invariants/ArrayInvariantContext` | lệnh `VideoSpecValidate`, `VideoSpecCheckFixtures` |
| `SuperyachtDesign`, `DesignProse` | DesignService 26/29/289/309–312, config/video.php (adapter yacht) |
| `SuperyachtLocations`, `SuperyachtScript` | config/video.php (mapping yacht) |
| `YachtDesignCheck` | vessel-design-panel:12 (2.8), MotoDesignRevisionService:23 (2.9) |
| `LocationReferencePlanner` | chỉ docblock ở LocationReferencePrompt:16, LocationSourceService:142 (không phải code) |
| Còn lại (Screenplay khác, Prompt khác, IdentityPreservationPrompt, FilmCutPlan, ScenePlanException/Result, SceneProfile, StoryboardPlanCheck, ScreenplayExpansionService, CreativeProfileResolver, CategoryCreativeProfile, CompiledAnchorPrompt, BuildStateText, Superyacht Locations/Script/Invariants còn lại, VideoCanaryLastFrame, 6 form) | không file giữ nào tham chiếu |

Chi tiết từng dòng của đợt 6 sẽ ghi SHA256 ngay trước khi xoá (bảng "Đợt 6 — thực hiện").

---

## Đợt 3 — Thu gọn Phase 3–7 (mục 8) — đã làm

Quy tắc chung: interface giữ nguyên chữ ký (điều khoản 2). Hàm private chết được gỡ lặp đến khi `privdead` = 0. SHA256 trước sửa ở Phụ lục A.

> **Sửa theo review (R2), thay cho cách làm ban đầu của 3.5–3.10:** cách đầu tiên (hàm kiểm trả `UNSCORED`, `derive()`/`plan()`/`normalizeAnswer` từ chối format cũ) làm **mất lịch sử**, vì `ScriptEvaluation::of()` chạy lại `normalizeAnswer` → `check` → `derive` trên câu trả lời đã lưu mỗi lần panel hiển thị. Nay tách hai quyền: **bộ đọc** (`check`/`scored`, `derive`/`plan`, `normalizeAnswer`, `sourceProblem`/`completeContext`) khôi phục nguyên HEAD và đánh dấu "chỉ đọc lịch sử"; **bộ dựng lượt mới** (`inputs()`/`build()` và helper chỉ chúng dùng) vẫn gỡ và từ chối format cũ phía server. Cột "Thao tác" bên dưới ghi phần còn hiệu lực.

| # | File | Thao tác | Giữ lại (lý do) | Trạng thái |
|---|---|---|---|---|
| 3.1 | `Services/Video/Design/DesignAnswer.php` | `output()` từ chối input không có `SOURCES_V4` ("định dạng thiết kế cũ thuộc luồng đã gỡ"); bỏ import `StageQueue` | converter/assembly trên run V4 vẫn bị từ chối như cũ | Đã làm |
| 3.2 | `Moto/MotoDesignProse.php` (mới) | ~~Phần moto của `DesignProse` chuyển nguyên văn~~ — **đã bỏ theo review (R2)**: file mới bị xoá, `YachtDesign/DesignProse.php` khôi phục nguyên HEAD, đánh dấu "chỉ đọc lịch sử" | — | Thay bằng R2 |
| 3.3 | `Services/Video/Design/DesignService.php` | Bỏ `handoff()` (không caller — mục 7.5). **Theo review (R2)**: `name` đọc lại `yacht_bible.name ?? vessel.name ?? motorcycle.name`, `loa`, `yacht_anchor`, `prose` → `DesignProse::text` như HEAD | `instructionVersion` không đổi (tham gia nhận diện) | Đã làm (sửa lại) |
| 3.4 | `partials/vessel-design-panel.blade.php` | ~~Bỏ hậu tố LOA và dòng YACHT ANCHOR~~ — **khôi phục theo review (R2)** (comment Blade "chỉ đọc lịch sử"); giữ 2.8 | panel giữ (phục vụ moto + đọc lịch sử yacht) | Đã làm (sửa lại) |
| 3.5 | `Moto/MotoDesign.php`, `MotoDesignCheck.php`, `Design/DesignInputBuilder.php` | `format()` (lượt mới) chỉ V4. **R2**: `MotoDesignCheck` khôi phục HEAD (chỉ đọc lịch sử); `MotoDesign::evaluate()` chấm bản cũ qua `storedFormat()` (match của HEAD); `MotoDesignRevisionService::diagnose()` dùng `storedFormat()`, `revise()` vẫn dùng `format()` | `assembly/assemble` — Chưa đủ điều kiện (còn caller) | Đã làm (sửa lại) |
| 3.6 | `Moto/MotoScriptCheck.php` | **R2**: khôi phục nguyên HEAD, đánh dấu chỉ đọc lịch sử | — | Thay bằng R2 |
| 3.7 | `Moto/MotoScript.php` | `inputs()` chỉ đường film V4; bỏ `sourceNames`, `SHOT_DURATION_MS`, property `releasePolicy/film`. **R2**: `derive()` khôi phục nhánh v1/v2/v3 (chỉ đọc lịch sử) | `MotoScriptValidation`, `MotoScriptReferences` | Đã làm (sửa lại) |
| 3.8 | `Moto/MotoLocations.php`, `MotoLocationsAnswer.php`, `MotoLocationsCheck.php`, `MotoLocationPlanner.php` | `inputs()`/`build` chỉ V6/film; bỏ build/limits/usability/fit…, chỉ dẫn V4 trong `systemText`. **R2**: `MotoLocationsAnswer` khôi phục (không xoá), `normalizeAnswer` gọi lại `MotoLocationsAnswer::prepare`, `MotoLocationsCheck`, `MotoLocationPlanner` khôi phục HEAD | `inputsVersion/format/formats`, `supportIssues`, `FITS/CONTRADICTS/UNVERIFIED` | Đã làm (sửa lại) |
| 3.9 | `Moto/MotoScenesCheck.php`, `MotoScenePlanner.php`, `MotoScenes.php` | `MotoScenes::inputs()` chỉ film; bỏ `build/locationData/progression/BEAT_KEYS`. **R2**: `MotoScenesCheck`, `MotoScenePlanner` khôi phục HEAD | `evidencePathProblem`, hằng VERSION; `check/derive/sourceProblem/workDesign` | Đã làm (sửa lại) |
| 3.10 | `Moto/MotoShots.php` | `inputs()` thiếu cells → từ chối (cần SHOTS_INPUT_V17/FORMAT_V8); bỏ build/environment/precheck… | `check/derive` format cũ = đọc lịch sử | Đã làm |
| 3.11 | `MotoWork` (2.7) | Không thu gọn | nhiều caller (Moto3DShotDraft, MotoShotPlanner…) | Chưa đủ điều kiện |

## Đợt 4 — Thu gọn Phase 8–12 (mục 9) — đã làm

| # | File | Thao tác | Trạng thái |
|---|---|---|---|
| 4.1 | `Services/Video/ShotPromptWriterService.php` | **R2**: `sourcePins()` (bộ đọc, cũng dùng để xác minh lượt đã lưu qua `pinsUnder`) đọc lại design cũ bằng `MotoDesignStates::normalize` như HEAD; `pins()` (chuẩn bị lượt mới) từ chối design không phải V4 | Đã làm (sửa lại) |
| 4.2 | `Services/Video/PartsDetailService.php` | **R2**: `sheetSources` đọc lại design cũ như HEAD (kế hoạch, master, review đã lưu hiện lại); `runProblem()` từ chối design không phải V4 ở `save()`, `render()` và `assertRenderSpec()` (worker gửi ảnh) | Đã làm (sửa lại) |
| 4.3 | `MotoDesignStates` | Giữ: còn dùng ở MotoLocations::pinnedDesign (MotoSocialSource), MotoScriptCheck, MotoWork, MotoShotPlanner, MotoShotsCheck, MotoDesignCheck | Chưa đủ điều kiện |
| 4.4 | Phase 8 review/accept | Giữ: route `parts-detail/{action}` vẫn whitelist hai action này | Chưa đủ điều kiện |
| 4.5 | `MotoClipSelectionService` | bỏ `screen`, `state`, `cell` (caller duy nhất: show.blade + route clip cũ) | Đã làm |

## Đợt 5 — thực hiện

Mọi dòng 5.1–5.15, 5.17 ở bảng trên: **Đã làm**. 5.16: `video-producer.js` không có handler nào gắn với view/route đã gỡ → không sửa; `final-composition.js`: bỏ hàm `mirrorRatio` và lời gọi (chỉ phục vụ form cũ 359–416), `node --check` OK. Thêm: `RenderVideoService::page()` chỉ trả view render-video hoặc từ chối; bỏ `sceneRender/sceneSelect/scenePoll/rendersFilmSegment/clipSummary/clipModels/submitted/clipState`; `VideoController` bỏ dependency `VideoProjectService` (constructor còn `AdminCustomValidator`, `ProjectOwnershipService`) và `renderOutcome/anchorMessage/referenceMessage/sceneKeyframeMessage`; `VideoTaskController` sửa constructor tương ứng. Route có tên: 270 → 244 (gỡ đúng 23 route `video.v4` + `scene-clip-render/select/poll`; `scene-clip-file` giữ).

## Đợt 6 — thực hiện (mục 6, 7)

| # | Vị trí | Thao tác | Bằng chứng | Trạng thái |
|---|---|---|---|---|
| 6.1 | `config/video.php` adapter `superyacht_v6_3` ở `script.workflows`, `locations.workflows`, `superyacht.design.adapters` | **R2**: entry `script.workflows` và `locations.workflows` khôi phục (adapter là bộ đọc lịch sử); entry design adapter yacht không có ở HEAD nên không thêm | `SuperyachtScript::inputs()` / `SuperyachtLocations::inputs()` ném thông báo luồng đã gỡ | Đã làm (sửa lại) |
| 6.2 | `config/video.php` `contracts.categories.yacht`, `contracts.workflows.superyacht_v6_3`, `workflow_code` | **Giữ** | Còn reader: `PhaseResolver`, `PhaseRelease`, `PhaseRevisions`, `SpecImporter`, `AiPhaseService::workflowOf` (catalog quản trị đọc các hàng yacht đã published trong DB), `ModelSheetSource` | Chưa đủ điều kiện |
| 6.3 | `Providers/AppServiceProvider.php` | Gỡ binding `TextCompletionClient`, `video.scene_plan.client`, `video.anchor_prompt.client`, `GeometryPromptAuthor`, `video.reference_prompt.client`, `video.reference_plan.client`, `video.character_prompt_author`, `AnchorDesignPrompt`, `video.anchor_geometry.client`, `CharacterAnchorPromptService`, `ScenePlanAuthor` + 5 import | Mỗi key chỉ còn được dùng trong class bị xoá (grep app/config/routes/resources/database/bootstrap) | Đã làm |
| 6.4 | như trên | **Giữ** `video.model_sheet_qa.client`, `PhaseResolver`, 4 singleton Superyacht validator | đang dùng / chuỗi DocumentValidator giữ | Giữ |
| 6.5 | `Services/Video/DesignImageStore.php` | Gỡ `createReference()` (nhánh khớp identity hash `ReferenceSheet`/`ReferencePromptWriter`) + `findReferenceByHash` + import | caller duy nhất: `VideoProjectService` 2803/2872/3229 | Đã làm |
| 6.6 | `Render/Video/SceneClipDispatchService.php` | Gỡ đường film-segment (`createFilmSegment`, `buildFilmSegment`, `freezeFilmSegment`) và lối vào canary (`createCanary`, `preflight`, `hashOf`) + import `VideoRenderScene` | caller: chỉ `VideoProjectService` và `VideoCanaryLastFrame`. Giữ hằng `FILM_TASK` (VideoRenderExecutionService đọc hàng film_segment lịch sử, VideoProbeOmni), `PURPOSE_CANARY` (idempotency/branch nội bộ) | Đã làm |
| 6.7 | file xoá (Phụ lục A, dòng `D`) | Xoá: `VideoProjectService` (8 868 dòng), `VideoCanaryLastFrame`, Screenplay/*, Prompt/*, Reference/*, Scene cũ (giữ `ScenePreservationPrompt`, `Scene/Services`), Services/Video cũ, `FilmSegmentPrompt`, `CategoryCreativeProfile`, `CompiledAnchorPrompt`, YachtDesign (giữ `DesignWorkflow`, `DesignRunPolicy`, `DesignProse`), phần dựng lượt của `Superyacht/Locations`, `Superyacht/Script`, + file đợt 5. **R2 — khôi phục làm bộ đọc lịch sử (không xoá)**: `YachtDesign/DesignProse`, `Locations/LocationReferencePlanner`, `Superyacht/Script/{SuperyachtScript, SuperyachtScriptCheck, ScriptProjection}`, `Superyacht/Locations/{SuperyachtLocations, SuperyachtLocationsCheck, SuperyachtLocationsPayload}`; trong `SuperyachtScript`/`SuperyachtLocations` chỉ gỡ phần dựng lượt (`bible/anchors/dimensions`, hằng liên quan), `inputs()` từ chối | container resolve; xem mục R | Đã làm (sửa lại) |
| 6.8 | `Superyacht/Validation/DocumentValidator`, `SchemaValidator`, `StateGeometryCompiler`, `Support/BuildStates`, `Validation/Invariants/*` | **Giữ** | consumer còn: `video:spec-validate`, `video:spec-check-fixtures` (bản final không gỡ hai lệnh này) | Chưa đủ điều kiện |
| 6.9 | `Superyacht/Import/*`, `Enums/*` | Không xoá (mục 7.6: phải đối chiếu lệnh quản trị — `video:spec-import`, `video:spec-clone` còn dùng) | | Chưa đủ điều kiện |
| 6.10 | docblock `LocationReferencePrompt:16`, `LocationSourceService:142`, `OwnedProjectController` | Sửa chữ cho đúng class còn giữ | — | Đã làm |

## Đợt 7 — Config, seeder, tài nguyên (mục 11)

| # | Vị trí | Thao tác | Bằng chứng | Trạng thái |
|---|---|---|---|---|
| 7.1 | `config/video.php` khối `environment`, `scene_plan`, `film_cut`, `screenplay` | Gỡ | Không còn reader (grep `video.<khóa>` trong app/routes/views/bootstrap/database, kể cả truy cập động `config('video')`) | Đã làm |
| 7.2 | `config/video.php` `vessel_design_v4`, `creative_profiles` | Không gỡ (bản final không nêu) — hiện cũng không còn reader | | Còn lại, chờ quyết định |
| 7.3 | Release cũ trong `contracts.workflows.harley_custom_v1.releases` | **Giữ** | Project cũ ghim các release này (điều khoản 3); `PhaseResolver::release()` đọc theo pin | Chưa đủ điều kiện |
| 7.4 | Seed độc lập: `database/seeders/MotoCurrentDbSeeder.php` + `database/seeders/data/moto_current_db_20261209.php` (mới); `AiPhaseSeeder` thêm `protected dataFiles()` (hành vi không đổi) | Sinh từ DB `test` (chỉ SELECT) cho 17 revision ghim + 30 link + 24 schema; đối chiếu từng cột với dữ liệu seed `ai_phases*.php`: 0 sai khác; file không `require` file nào, không đọc `resources/ai` | DB sạch `news24h_test` (`migrate:fresh` + category `moto` + chỉ `MotoCurrentDbSeeder`): phases 17/17, links 30/30, schemas 24/24 trùng fingerprint DB `test`; 17/17 pin release khớp; nội dung prompt/schema lệch 0; chạy lần 2: created 0 | Đã làm |
| 7.5 | Bỏ source cũ khỏi gói deploy (bước 5) | **Không làm**: runtime vẫn đọc tài nguyên trong thư mục release cũ (`style-reference`, `MotoSceneOperations`, `MotoCameraCatalog`…); `AiPhaseSeeder` vẫn nạp mọi `ai_phases*.php` | | Chưa đủ điều kiện |
| 7.6 | Jobs/scheduler | Không xoá job nào; `RunPlanningStageJob` và job ảnh/clip/film/social/3D giữ; resolve `handle()` của mọi job OK | | Giữ |
| 7.7 | Ghi chú config nhắc `video:canary-last-frame` (`config/video.php` ~597, ~623) | Chưa sửa (chỉ là comment) | | Còn lại |

## Mục R — Sửa theo review (R1–R5)

| # | Vấn đề review | Sửa | Kiểm chứng |
|---|---|---|---|
| R1 | Chặn tạo/chạy lượt mới của luồng đã gỡ (yacht `superyacht_v6_3`, chủ đề không ánh xạ, không chủ đề) ở **lớp chuẩn bị thực thi**, cho cả request lẫn worker | `App\Video\Moto\RetiredWorkflow` (`of`/`ofId`/`refuse`/`problemOf`/`message`). Chặn tại: tạo project (`VideoProjectRepository::findOrCreateByArticleId`); input builder Phase 1/2/3 (`InspirationInputBuilder`, `DesignDnaInputBuilder`, `DesignInputBuilder`); `SuperyachtScript::inputs`, `SuperyachtLocations::inputs`; model sheet (`ModelSheetSets::activeSet` không mở/gửi set); worker `RunPlanningStageJob` (đóng stage `failed`, không gọi model); `ImageRenderQueue::run` (ảnh đã xếp hàng); `VideoRenderExecutionService::submit` (`INVALID_REQUEST / workflow_retired`). Lớp request: middleware `RefuseRetiredWorkflow` (alias `video.live`) trên nhóm route ghi | test: `InspirationFlowTest`, `DesignCreationGuardTest`, `ModelSheetFlowTest` (gồm job QA đã xếp hàng trước khi gỡ, retry), `ModelSheetWithoutProxyTest` |
| R1 | Middleware không được che 404/403 hay đọc dữ liệu thừa | `RefuseRetiredWorkflow`: GET/HEAD, request không có id và route tên kết thúc `-reset` cho qua; project không tồn tại / không có người dùng / không có quyền `update` → cho qua để controller trả 404/403 như cũ; chỉ khi có quyền mới kiểm `problemOf` → JSON 409 hoặc `back()` + error | `ScriptPhaseReadsTest` (404 giữ nguyên, reset không đọc article) |
| R2 | Tách quyền chạy khỏi quyền đọc: lịch sử hiện qua bộ đọc, không đánh giá lại bằng định dạng mới | Bộ đọc khôi phục nguyên HEAD, đánh dấu "chỉ đọc lịch sử" (Đợt 3 3.2–3.10, Đợt 4 4.1–4.2, Đợt 6 6.1/6.7). Model sheet: `activeSet($project, history: true)` trả set đã lưu (`latestSucceededForInput` → nếu không có thì set thành công gần nhất có snapshot) để panel hiện, không mở set mới. `PartsDetailService::sheetSources` đọc design cũ qua `MotoDesignStates::normalize`, `runProblem()` từ chối ở `save`/`render`/`assertRenderSpec`. `ShotPromptWriterService::sourcePins` đọc như HEAD, `pins()` từ chối design không phải V4. `MotoDesignRevisionService::revise()` từ chối sửa tay bản thiết kế không phải `moto-design-v4` ("dữ liệu cũ giữ nguyên"), `diagnose()` đọc qua `storedFormat()` | So trang (HEAD vs hiện tại, DB bản sao, mỗi request trong transaction rollback): khác biệt còn lại chỉ là nút/lượt chạy bị từ chối, mốc thời gian, nhãn "cần cập nhật" (xem Còn lại), và model sheet yacht nay hiện set đã lưu |
| R3 | Đổi default không được kéo project cũ chưa ghim sang release mới | Khoá `unpinned_release` = `CINEMATIC_V17` (giá trị `default_release` của HEAD). `MotoPipelineRelease::chosen()` (project đã có, chưa ghim) đọc `unpinned_release`; chỉ `pin()` lúc tạo project mới đọc `default_release` = `CURRENT_DB`. `of()` không sửa | Đợt 1 dòng 1.3 |
| R4 | Phân loại mọi test hỏng; test race/source/lock chuyển sang fixture định dạng hiện hành; test định dạng đã gỡ kỳ vọng từ chối an toàn + dữ liệu giữ nguyên; bỏ câu "bản final không yêu cầu" | Xem mục "So sánh test" | — |
| R5 | Gói rollback tương thích pin mới + thủ tục cho job đang chạy/đang chờ | Xem mục "Triển khai và rollback" | Đã kiểm trên worktree HEAD |

### Trạng thái sau lần bổ sung review

1. **Đã bổ sung đường đọc lịch sử trên các màn hiện có**: scene, reference, render-video và final-composition-preview nhận dữ liệu đã lưu từ `VideoProjectHistoryService` khi không còn engine thực thi phù hợp. Dùng lại route/view, không khôi phục route ghi/engine legacy. Nội dung có phân trang, ảnh và link file; request vẫn kiểm quyền project. Không còn coi anchor là nơi chứa toàn bộ lịch sử của các bước này.
2. **Đã có fixture `moto-design-v4` dựng bằng code**: `MotoDesignV4Fixture` dùng encoder/decoder 4.1.0 thật, schema published và nguồn DNA/camera ghim. `MotoDesignV4RevisionTest` kiểm cả `DesignApprovalLock::checkOf`, duyệt model sheet và biên claim/publish bằng bộ kiểm thật, không chèn cache. Các test guard tách biệt cũ vẫn giữ điểm nối `checked()` và không được dùng làm bằng chứng cho bộ kiểm V4.
3. **Nhãn "cần cập nhật"** không còn hiện trên panel lịch sử của project luồng đã gỡ, vì nhãn đó được tính bằng input của lượt mới, mà lượt mới thì bị từ chối.
4. **Route `*-reset` được middleware cho qua** trên project luồng đã gỡ: reset không gọi model, và để giữ nguyên hành vi đã có của nó (không đọc article để kiểm quyền). Nếu muốn chặn cả reset thì chủ dự án quyết.
5. **Server chưa kiểm kê** job/stage/render đang chờ (máy này không có quyền truy cập), xem SQL ở mục triển khai.
6. 176 case test đã hỏng từ trước (bảng phân loại) chưa sửa.

Các mục 1–3 đã hoàn tất ở code local. Mục 4 ghi lại hành vi reset được giữ; mục 5 là công việc khi triển khai server. Mục 6 thuộc baseline cũ, không phải kết quả chạy lại toàn bộ suite của lần bổ sung dưới đây.

## Kiểm chứng sau khi chép sang cây chính

| Kiểm | Kết quả |
|---|---|
| `php -l` mọi file sửa/mới | OK |
| `route:list` | 263 route (tên: 244); không tên route nào được gọi mà không tồn tại ngoài 7 tên có sẵn từ trước (`change_password`, `register`… giống hệt trước khi sửa) |
| Container (chạy lại sau review) | 739 class resolve (tăng do khôi phục bộ đọc lịch sử ở R2); 2 lỗi có sẵn ở code gốc (`ModelSheetQaQueuedRun`, `CompositionCommand` — value object, gốc cũng lỗi y hệt) |
| `view:cache` | OK; mọi `@include` / `view()` trỏ tới view còn tồn tại |
| `node --check final-composition.js` | OK |
| `git diff --check` | OK |
| Test | xem mục "So sánh test" |

## So sánh test (66 file chạy tuần tự từng file trên `news24h_test`, cùng bộ với baseline) — review R4

Chạy lại sau khi sửa theo review, 2026-12-09. Đếm theo từng case từ log junit; cả hai lượt đều 668 case.

| | pass | fail | error | skip |
|---|---:|---:|---:|---:|
| Baseline (HEAD `5bac8fba`, trước sửa) | 487 | 50 | 129 | 2 |
| Sau sửa theo review | 490 | 46 | 130 | 2 |

- **Không case nào** đạt ở baseline mà nay hỏng. 12 case mới đạt (tính cả các case viết lại dưới tên mới).
- **Mọi case còn hỏng (176 = 46 + 130) đều đã hỏng ở baseline**: cùng case, cùng trạng thái. Chỉ hai case có thông báo lỗi khác baseline:
  - `MotoClipFlowTest::test_opening_the_screen_writes_nothing_and_a_missing_keyframe_still_previews`: trước là fail khi so chuỗi, nay là error vì gọi `MotoClipSelectionService::screen()` đã gỡ (4.5). File này đã 0 pass ở baseline.
  - `SpecContractTest::test_the_committed_contract_fixtures_pass_only_once_the_contract_is_complete`: cùng lý do, chỉ khác mã băm in trong thông báo.

### Phân loại case còn hỏng (tất cả đã hỏng ở baseline)

| File | Case hỏng | Lý do (đã có ở HEAD) |
|---|---:|---|
| `MotoClipFlowTest` | 49 | test gọi `MotoShotPrompt::keyframe()`, hàm không có ở HEAD; 1 case gọi thêm `MotoClipSelectionService::screen()` (đã gỡ ở 4.5) |
| `MotoFilmFlowTest` | 18 | `MotoShotPrompt::keyframe()` không có ở HEAD |
| `MotoClipRaceTest` | 3 | như trên |
| `MotoClipPromptTest` | 14 | `MotoShotPrompt::clip()`, `clipTemplateProblem()`, `VERSION` không có ở HEAD |
| `ModelSheetQaTransportTest` | 19 | `ModelSheetQaValidator` không tồn tại; dữ liệu đầu vào null |
| `MotoAlignCheckTest` | 11 | kết quả kiểm align khác kỳ vọng của test |
| `MotoReferenceSurfaceTest` | 10 | khoá/hằng (`being_made`, `prompts`, `RULE_ANY_MATERIAL`) không có ở HEAD |
| `MotoProseChecksTest` | 9 | chữ ký `MotoScenesCheck::continuityIssues` khác; `MotoShotsCheck::surfaceWarnings` không tồn tại |
| `SpecContractTest` | 12 | fixture hợp đồng chưa đủ (thiếu output slot) |
| `SceneReviseTest` | 7 | golden/kỳ vọng lệch code HEAD |
| `DesignFlowTest` | 3 | golden trước khi tách service lệch |
| `MotoSevenStagesTest` | 3 | hash `script.check` lệch golden; kỳ vọng `default_release` = v5 (HEAD v17, nay `moto-current-db-20261209` theo 1.3); hash prompt `phase-4-rev18.md` |
| `MotoDesignRevisionTest` | 2 | kỳ vọng `default_release` = v5 (như trên); v4 → v5 còn đổi phase-2 |
| `MotoPhase10SeedTest` | 2 | revision resolver khác kỳ vọng |
| `MotoStructureCheckTest` | 2 | fixture `moto-script-v2`; `MotoScript` không giữ bản sao |
| `ReferenceOnlyReleaseTest` | 2 | action `spec.design` thiếu output slot |
| `SpecImportTest` | 2 | số phase import 17 ≠ 19 |
| `StructuredOutputFlowTest` | 2 | phần nối structured output đã revert 2026-12-08 |
| `StructuredOutputSchemaTest` | 1 | như trên |
| `ShotWordingRevisionTest` | 2 | `ShotWriterService::wordingProblem()` không tồn tại |
| `AiPhaseSeederTest` | 1 | thứ tự nạp file seed |
| `MotoCheckRulesTest` | 1 | còn finding không mang mã luật |
| `ScriptFlowTest` | 1 | golden panel thiếu các khoá thêm sau khi ghi (`story_film`, `two_step`, `model`…) |

Những test này hỏng từ trước đợt gỡ code và không liên quan tới thay đổi của đợt này. Đợt này không sửa chúng; sửa hay bỏ là quyết định của chủ dự án.

### Test sửa trong đợt này (chỉ local, không commit; không xoá case nào)

Theo review: test race/source/lock chuyển sang workflow hiện hành (moto); test của định dạng/luồng đã gỡ kỳ vọng **server từ chối an toàn, không gọi model, dữ liệu giữ nguyên**.

| File | Kết quả | Cách sửa |
|---|---|---|
| `InspirationFlowTest` | 19/19 | `test_a_project_whose_category_has_no_workflow_stops_before_the_model`: kỳ vọng `RetiredWorkflow::message('')`, 0 lần gọi model, 0 stage, project vẫn còn |
| `DesignCreationGuardTest` | 29/29 | Chuyển từ yacht sang moto: category ánh xạ `MotoContract::WORKFLOW`, bản thiết kế từ fixture `moto_design_dark_inferno` (`moto-design-v2`), master `ModelSheetMasters::master(moto)`. **Điểm nối test `checked()`**: chưa có câu trả lời `moto-design-v4` nào trong repo/DB, nên kết quả kiểm của bản thiết kế lấy theo kết quả test lưu kèm, đặt vào cache của `DesignApprovalLock::checkOf` (singleton trong test). Khoá, duyệt, chặn lượt và worker chạy code thật; **chính bộ kiểm v4 không được file này phủ** |
| `DesignApprovalRaceTest` | 6/6 | chỉ thay tham chiếu hằng của class đã xoá (cùng giá trị) |
| `ModelSheetFlowTest` | 4/4 | Set yacht đã lưu được đọc cho lịch sử; QA/render bị từ chối trước mọi lần gọi; job QA xếp hàng trước khi gỡ bị worker đóng `failed`, không gọi model; retry bị từ chối; process/approve/reject bị từ chối, giữ master. Đổi tên: `test_the_panel_the_qa_run_a_queued_render_and_its_check_answer_as_before` → `test_the_panel_shows_the_stored_set_and_its_qa_and_render_are_refused_before_any_call`; `test_a_queued_qa_run_is_taken_by_the_worker_which_alone_calls_the_model` → `test_a_qa_run_queued_before_the_retirement_fails_at_the_worker_without_a_call`; `test_a_qa_answer_that_is_not_ready_is_kept_answered_with_retry_and_replaced_only_on_retry` → `test_a_retry_of_the_qa_is_refused_the_same_way`; `test_process_approve_the_approved_sheet_and_reject_answer_as_before` → `test_process_approve_and_reject_are_refused_and_keep_the_master`. Golden cũ giữ nguyên |
| `ModelSheetWithoutProxyTest` | 4/4 (baseline 2/4) | `test_render_still_requires_a_passing_qa` → `test_a_render_of_the_retired_yacht_set_is_refused_before_any_call`; `test_unsupported_historic_geometry_does_not_block_render_and_duplicate_attempt_is_reused` → `test_the_approval_request_of_a_retired_project_is_refused_and_keeps_the_rows`; `test_tampered_prompt_is_rejected_before_render` → `test_a_render_with_a_passing_or_tampered_prompt_is_refused_the_same_way`; case route giữ nguyên |
| `MotoDesignRevisionTest` | 13/15 (2 hỏng như baseline) | 10 case (preview, lưu revision, cùng patch hai lần, sai hash, chỉ bản mới nhất, duyệt giữa claim và publish, nguồn đổi, DNA mới, hết lease, revision làm input) viết lại cùng tên: sửa tay bản `moto-design-v2` bị từ chối; không có revision, không patch hash, 0 lần gọi model; hàng nguồn giữ raw, status, cost 0.81 và verdict FAIL |
| `MotoSevenStagesTest` | 26/29 (3 hỏng như baseline) | `test_every_output_of_a_twelve_stage_design_…` giữ tên: bỏ ba đầu ra của builder đã gỡ (`locations.build`, `scenes.build`, `shots.precheck`; hash vẫn giữ trong file golden), thêm kiểm từ chối lượt mới. 4 case đổi tên: `test_a_beat_of_the_locations_holds_only_the_equipment_of_its_own_checkpoints` → `test_new_locations_of_the_seven_stage_release_are_refused_and_its_design_is_still_read_with_its_checkpoints`; `test_the_scene_input_keeps_the_checkpoints_of_each_beat_and_the_work_reads_their_order` → `test_new_scenes_of_the_seven_stage_release_are_refused_and_the_work_still_reads_the_order_of_its_checkpoints`; `test_the_scene_plan_keeps_the_checkpoints_of_each_beat_and_reads_where_the_scene_opens_and_ends` → `test_a_scene_plan_of_the_seven_stage_release_is_no_longer_built_and_its_script_keeps_where_each_scene_opens_and_ends`; `test_the_checkpoints_reach_from_the_scene_input_through_the_shot_plan_to_the_video_prompt` → `test_no_stage_of_the_seven_stage_chain_builds_a_new_run_and_the_data_it_would_read_stays_as_it_was`. Helper `sevenChain` bỏ cùng builder |
| `ScriptFlowTest` | 2/3 (1 hỏng như baseline) | Golden giữ nguyên. Project ghim v5 (kịch bản trước `moto-script-v4`): chỉ ba chỗ chuẩn bị lượt mới (`run_error` của panel, lý do preview của bản sửa tay, worker nhận lượt xếp hàng) nay mang thông báo từ chối; `source_problem` của lượt đã lưu (bộ đọc) giữ như HEAD |
| `ScriptPhaseReadsTest` | 8/8 | không sửa test; đạt lại nhờ middleware kiểm quyền trước (R1) |
| `tests/Support/YachtDesignFixture.php` | — | chỉ thay tham chiếu hằng (đợt đầu) |

## Bổ sung kiểm chứng các lỗ hổng còn dang dở — 2026-12-09

Phần này cập nhật kết quả sau bảng lịch sử ở trên; không sửa lại log của những lần kiểm trước.

1. **Worker và chủ sở hữu render.** `VideoRenderRepository::findProjectIdOfRender()` truy chủ dự án qua session trực tiếp, shot → session hoặc design image. `VideoRenderExecutionService::submit()` đóng lượt không xác định được chủ (`owner_unknown`) và lượt thuộc workflow đã nghỉ (`workflow_retired`) trước khi gọi provider. `RenderOwnerGuardTest` kiểm cả clip có `video_session_id = NULL` và workflow moto được đi qua guard.
2. **Lịch sử trên đúng các màn cũ.** `VideoProjectHistoryService` chỉ truy vấn dữ liệu đã lưu, có phân trang; các action GET của `SceneController`, `ReferenceController`, `RenderVideoController`, `FinalCompositionController` dùng lại route/view hiện có. Partial `stored-history` hiển thị nội dung đã escape, ảnh, video và kế hoạch final đã lưu. Đây là cách xem dữ liệu lịch sử, không phải khôi phục engine hay bố cục legacy nguyên vẹn. Không thêm route ghi, không gọi lại model, không thay trạng thái duyệt.
3. **Quyền đọc media độc lập với quyền chạy.** Route clip/final vẫn kiểm quyền project và sở hữu bản ghi; không cần shot plan hiện hành chỉ để đọc file cũ. File final legacy phải nằm trong thư mục final sau `realpath`. Bản ghi có khóa `moto_film` vẫn phải qua `ownedFinal`, receipt và hash, kể cả khi project đã đổi workflow; tuyệt đối không rơi về nhánh file legacy khi receipt thiếu hoặc format sai. Truy vấn clip lịch sử kiểm đủ ba loại chủ sở hữu như danh sách lịch sử và loại `motion_reference`. Cột `execution_purpose` trong DB hiện tại là NOT NULL; test dùng dữ liệu đúng ràng buộc đó.
4. **Fixture V4 và biên công bố.** `MotoDesignV4Fixture` tạo câu trả lời V4 bằng codec thật, seed bundle hiện hành trong transaction của DB test và kiểm bằng schema 4.1.0/bộ kiểm thật. `MotoDesignV4RevisionTest` không chèn cache PASS: kiểm thiết kế hợp lệ, đầu vào số không hợp lệ, duyệt model sheet/khoá thiết kế, vá miễn phí/idempotency, raw nguồn thay đổi sau claim, input DNA thay đổi sau claim và apply chồng nhau. `DesignRevisionRuns` trong test điều khiển input và thời điểm xen kẽ; schema/codec/check, claim, transaction công bố và service duyệt vẫn chạy thật. Case apply chồng nhau là xen kẽ xác định trong một tiến trình, không phải stress test hai tiến trình PHP.
5. **Rollback.** Phải xuất patch ra artifact ngoài checkout và kiểm hash trước khi checkout HEAD. Đã kiểm `git apply --check --cached docs/cleanup-audit/rollback-5bac8fba-current-db.patch` trên index HEAD, không ghi index; SHA256 trùng giá trị ghi ở thủ tục bên dưới. Chưa thực hiện deploy/checkout/rollback server.

Kết quả chạy local của lần bổ sung:

- Nhóm hồi quy 8 file: `DesignCreationGuardTest`, `DesignApprovalRaceTest`, `ModelSheetFlowTest`, `ScriptPhaseReadsTest`, `InspirationFlowTest`, `MotoFilmMediaTest`, `MotoFilmPurposeTest`, `MotoFilmRaceTest`: **80 test, 703 assertion, đều đạt**. Có chạy FFmpeg local ở test media, không gọi dịch vụ render.
- Nhóm mới: `RetiredProjectHistoryTest`, `MotoDesignV4RevisionTest`, `RenderOwnerGuardTest`: **18 test, 118 assertion, đều đạt** sau lần sửa cuối; gồm đọc file theo ba loại chủ sở hữu, chặn đọc chéo project, mất file, thoát thư mục final và policy film không có receipt.
- `view:cache`, route list, `git diff --check` và kiểm khả năng áp dụng patch rollback đều đạt.

**Chạy lại toàn bộ sau lần bổ sung (2026-12-10)**: 66 file baseline và 3 file mới, chạy tuần tự từng file trên `news24h_test`. 66 file baseline (668 case): pass 490, fail 46, error 130, skip 2, trùng từng case với lần chạy sau review R4 ở mục "So sánh test". Không case nào đạt ở baseline mà nay hỏng; 176 case còn hỏng vẫn đúng là các case đã hỏng ở baseline. 3 file mới (`RenderOwnerGuardTest`, `RetiredProjectHistoryTest`, `MotoDesignV4RevisionTest`): 18/18 đạt. Không dùng kết quả này để tuyên bố 176 case baseline đã được sửa. Không gọi AI/provider tính phí, không seed DB dự án, không đổi pin/default release và không commit. Seeder của fixture chỉ chạy trong DB test, dưới `DatabaseTransactions`.

## Triển khai và rollback (điều khoản 5, review R5)

### Kiểm kê trước khi deploy và trước khi rollback (chạy trên server, chỉ SELECT)

```sql
SELECT status, COUNT(*) FROM video_planning_stages WHERE status IN ('pending','running') GROUP BY status;
SELECT status, COUNT(*) FROM video_design_images WHERE status IN ('queued','claimed','rendering') GROUP BY status;
SELECT execution_status, COUNT(*) FROM video_renders WHERE execution_status NOT IN ('succeeded','failed') GROUP BY execution_status;
SELECT queue, COUNT(*) FROM jobs GROUP BY queue;
SELECT COUNT(*) FROM failed_jobs;
```

Lưu kết quả (id + project) trước mỗi bước; **server chưa kiểm từ máy này**. Trạng thái ảnh lấy từ `DesignImageStatus` (`queued`, `claimed`, `rendering` = còn đang chờ/chạy).

### Deploy

1. Dừng worker (`php artisan queue:restart` rồi chờ worker thoát, hoặc dừng supervisor) — không còn lượt nào đang giữ class cũ trong bộ nhớ.
2. Chạy kiểm kê ở trên.
3. Deploy code; chạy riêng từng lệnh `composer dump-autoload`, `php artisan route:clear`, `php artisan config:clear`, `php artisan view:clear`; khởi động lại worker.
4. Không xoá dữ liệu job, render, stage, history; không có migration.
5. Seed: DB đã có dữ liệu → không cần; DB mới → `php artisan db:seed --class=MotoCurrentDbSeeder`.
6. Job đã xếp hàng từ trước của project thuộc luồng đã gỡ (yacht, không category): khi worker nhận sẽ bị từ chối an toàn — `RunPlanningStageJob` đóng stage `failed` với thông báo luồng đã gỡ; `ImageRenderQueue::run` từ chối ảnh như lỗi kiểm sẵn có; `VideoRenderExecutionService::submit` đóng render `INVALID_REQUEST / workflow_retired`. Không gọi model, không xoá hàng. Job của moto (class giữ nguyên) chạy như cũ.

### Rollback về HEAD `5bac8fba`

Project tạo sau deploy được ghim `moto-current-db-20261209`, release mà HEAD không có. Nếu rollback trơn, các project đó không resolve được (đã kiểm: HEAD thiếu khối release, `cinematic()` = false). Gói rollback:

1. Dừng worker, chạy kiểm kê (như trên).
2. **Trước checkout**, lưu patch thành artifact ngoài thư mục release/checkout. Kiểm hash nguồn và bản sao; thiếu/sai hash thì dừng rollback. Ví dụ PowerShell dưới đây dành cho người triển khai (không chạy tự động trong đợt sửa):

   ```powershell
   $rollbackSource = Join-Path (Get-Location) 'docs/cleanup-audit/rollback-5bac8fba-current-db.patch'
   $rollbackArtifact = 'D:\4. Project web\db-backups\rollback-5bac8fba-current-db.patch'
   $rollbackExpected = '7cebb4c764d0b940aafae3b29367657450945b393b8cef8aa4e14d99b7325bf8'
   if ((Get-FileHash -LiteralPath $rollbackSource -Algorithm SHA256).Hash.ToLowerInvariant() -ne $rollbackExpected) { throw 'Rollback source hash mismatch' }
   Copy-Item -LiteralPath $rollbackSource -Destination $rollbackArtifact -ErrorAction Stop
   if ((Get-FileHash -LiteralPath $rollbackArtifact -Algorithm SHA256).Hash.ToLowerInvariant() -ne $rollbackExpected) { throw 'Rollback artifact hash mismatch' }
   ```

   Dùng artifact đó khi deploy lại HEAD `5bac8fba` (hoặc checkout trên cây triển khai sạch, không ghi đè thay đổi chưa commit): `git apply --check "D:/4. Project web/db-backups/rollback-5bac8fba-current-db.patch"`, rồi `git apply` với **cùng đường dẫn tuyệt đối**. Không phụ thuộc file trong checkout mới. Patch chỉ thêm hằng `CURRENT_DB`, `CINEMATIC_RELEASES` và khối release độc lập; không đổi default V17 của HEAD hay pin project.
3. `composer dump-autoload`; clear cache; khởi động lại worker.
4. Không restore DB, không sửa pin, không xoá dữ liệu: các hàng do `MotoCurrentDbSeeder` thêm (nếu có) chính là các revision đã published, HEAD đọc bình thường. Backup `test_before_cleanup_20261209.sql` vẫn còn.
5. Job đang chờ lúc rollback: không job class nào bị xoá trong đợt này (7.6) nên payload đã serialize vẫn mở được trên HEAD. Stage/ảnh/render đã bị guard mới đóng `failed` giữ nguyên trạng thái đó (HEAD không tự chạy lại); muốn chạy lại thì người dùng tạo lượt mới trên HEAD.

Kiểm chứng gói (worktree HEAD `5bac8fba` + DB bản sao `news24h_cleanup_check` — cả hai là đồ tạm, đã xoá sau khi kiểm; project moto `a326e4aa` gán pin trong bộ nhớ, không lưu): không patch → khối release thiếu, `cinematic` false; có patch → khối release có, `cinematic` true, 11/11 action (`spec.dna` … `spec.script_ideas`) `PhaseResolver::forProject()->ready()` = true — trùng kết quả của cây hiện hành; `default_release` vẫn `moto-cinematic-3s-v17`.

## Phụ lục A — SHA256 trước sửa (HEAD `5bac8fba`; `MotoDesign.php` = bản chưa commit có từ trước)

| Loại | File | SHA256 trước sửa | Dòng |
|---|---|---|---|
| sửa | `app/Http/Controllers/Video/FinalCompositionController.php` | `4e3034f00edac302c71b224c90be146ac3d21a0c7cce96ed43928148e26bad26` | +11 −53 |
| sửa | `app/Http/Controllers/Video/OwnedProjectController.php` | `c78ed78699e1d77b8ea84c67d72a14bfb0ebc6018f22fedf676c424c3b16d446` | +1 −3 |
| sửa | `app/Http/Controllers/Video/ReferenceController.php` | `fefae217bc961c3bd0366900dcffa4925a74c049707dc5c2c57e5075f327ed6d` | +22 −58 |
| sửa | `app/Http/Controllers/Video/RenderVideoController.php` | `38dde41a581deaf5428ea5fdc43a0edc3de46eb28bbbf9bd603e13d1b6f62e29` | +15 −222 |
| sửa | `app/Http/Controllers/Video/SceneController.php` | `30df9fa87a8e685e02ea1a5b6a60f9633e70c368d612a115be7b37f120768333` | +8 −75 |
| sửa | `app/Http/Controllers/Video/VideoController.php` | `5e6d188d82ed160571a92891cce58a53e8f625ab4acc3900ce23729ae61b21c5` | +27 −188 |
| sửa | `app/Http/Controllers/Video/VideoProjectController.php` | `8f2e3e5e7bae80e789e0436d3733a169880fec12618e1fc1c219db833eeeb7d8` | +22 −5 |
| sửa | `app/Http/Controllers/Video/VideoTaskController.php` | `ab9a1d4f18aec16579261055c7d18f91e052e1b6b5fe9fabf40fcfb72ad74305` | +1 −3 |
| sửa | `app/Http/Kernel.php` | `b1a1e013fa1932d51a0653db246aeedc117949e6f7a9dd13481dc2bb0fa25cc8` | +0 −1 |
| sửa | `app/Providers/AppServiceProvider.php` | `2bf347328a7a39f91b0658706355973fdac90241bd7394b9a9fa91640cfcf309` | +0 −186 |
| sửa | `app/Services/Video/Design/DesignAnswer.php` | `838951689d588158f440d12916f4195cb151f93eae3347f8cd5f9a46e34cc6ca` | +8 −37 |
| sửa | `app/Services/Video/Design/DesignInputBuilder.php` | `fd19d6045f2061e8cc08a57f05fddb33cd6d511d0113c6c7f317d8dd72e5e813` | +17 −47 |
| sửa | `app/Services/Video/Design/DesignService.php` | `ba0194b8751dc5af1d5f04b8cf597e312f864a92f92514607380606ec0c10391` | +4 −16 |
| sửa | `app/Services/Video/DesignImageStore.php` | `fd4223f35ae9375babfad98679cdd005fa4847f68d4dbbb88c0771bedd99b219` | +0 −86 |
| sửa | `app/Services/Video/LocationSourceService.php` | `307a7d15053752f45a0b7068e3ab4f427dbe68fbe44534cf84bd3d56c492d692` | +1 −1 |
| sửa | `app/Services/Video/MotoClipSelectionService.php` | `ee75f909f2299a821934885e9120487321a49466c1ff30b77eb1e44ac6d2e58a` | +0 −183 |
| sửa | `app/Services/Video/MotoDesignRevisionService.php` | `48b8fbcb12c5f641d1cf6342fa59b5510d13749551128f6c8ac90dda21f8a3d8` | +0 −1 |
| sửa | `app/Services/Video/PartsDetailService.php` | `b308d8d1c8f70d5d6cac6c3ae6ab9591cd5b9be42a851308fd03245188c4fa23` | +6 −4 |
| sửa | `app/Services/Video/RenderVideoService.php` | `c2622cb959f4f6b2bc3d2d8cdaa69747faaab3fd078a20f12de40d472d9145e9` | +14 −389 |
| sửa | `app/Services/Video/ShotPromptWriterService.php` | `f06e9c75502e726248abc903fdce6af2e8b94158f1d82eba985c938f5d76a962` | +5 −3 |
| sửa | `app/Video/Locations/LocationReferencePrompt.php` | `81a2a83c47d8b4ee719122f969648f2debc40bc1bf60fc679c9f1d373731808e` | +1 −1 |
| sửa | `app/Video/Moto/MotoDesign.php` | `199e79ea18f8d90da72494baf6196497eccd04ad3ad27104dee5772b91781409` | +14 −45 |
| sửa | `app/Video/Moto/MotoDesignCheck.php` | `89116fa7339d54740ca91ba33812cf416d8e289c73b38016da814eca4d863e29` | +16 −135 |
| sửa | `app/Video/Moto/MotoLocationPlanner.php` | `c7cc2f2311b05cc0a40a6c4a61d202246d27be1a723067a76556a81714dea6f8` | +3 −288 |
| sửa | `app/Video/Moto/MotoLocations.php` | `c59fd58d017a8c6396c2201c01511008c56c7543ea642a53586b2523f247c066` | +5 −371 |
| sửa | `app/Video/Moto/MotoLocationsCheck.php` | `d4dc225938092ffaa838444b03d54c8ae5c20fe158636fa8a59c8d64b92f0e52` | +6 −1338 |
| sửa | `app/Video/Moto/MotoPipelineRelease.php` | `839dec94be3477b11b3ab5e6f5022e889128d1f7c0ee280ce5f24123fa778df7` | +4 −1 |
| sửa | `app/Video/Moto/MotoScenePlanner.php` | `62a4e8e12558a59a3a2f223a2fab00800f3e95e0a53ca84e62e5511d690e201d` | +4 −189 |
| sửa | `app/Video/Moto/MotoScenes.php` | `f5608a08482b9703f160517718f7a4bf015a1e7e404b7d8e9b2add8c789fa882` | +3 −313 |
| sửa | `app/Video/Moto/MotoScenesCheck.php` | `694c08b81fe5a0e75ee0e6de33a71d26a87e4fa00d05113b3c5357797b2f4e19` | +5 −551 |
| sửa | `app/Video/Moto/MotoScript.php` | `944c50bf62eec443ce8ca454b0f9551b189b5a742843d7af57850fbdc853fcb5` | +6 −133 |
| sửa | `app/Video/Moto/MotoScriptCheck.php` | `305191cbcc40d0686ba0f82f3f2b9256704cbc5ea5e013351dd643649f0ef629` | +5 −666 |
| sửa | `app/Video/Moto/MotoShots.php` | `e3220341412c9abe37edf5a1b0352ce3e8acc5b7140595ee2948029368749d56` | +3 −540 |
| sửa | `app/Video/Render/Video/SceneClipDispatchService.php` | `c2576c1924df2ec5a588ba7e04504fdbc3dc52498ea41d1f0a44cd2fab67774e` | +0 −221 |
| sửa | `app/Video/Scene/Services/ShotSelectionReconciler.php` | `eb100c77c996fd8d8a4870a1d3e6053de86f178a1269a3b3efacfec1523b29f6` | +12 −190 |
| sửa | `config/video.php` | `f23cfe02b4e5f2d921ff4d2fb5332af36457c997290fa45c0080334c2a1992ec` | +590 −205 |
| sửa | `database/seeders/AiPhaseSeeder.php` | `4e23217c034ca7994098d5c0ae65ff1d8c34e3f7c023ff1351d97eab16ae1526` | +10 −4 |
| sửa | `public/assets/js/final-composition.js` | `8548387b3fd9a2c46282f17bd9ba6bf6894c0f6073eb7fe3410c9aa6329b64a2` | +0 −25 |
| sửa | `resources/views/video-projects/final-composition-preview.blade.php` | `cdc325e533e1c81e2f87d560e167875313becd871ba45bfd2f4e7678c8d5176b` | +0 −99 |
| sửa | `resources/views/video-projects/partials/vessel-design-panel.blade.php` | `95e6edb19cf5fab976b440cf4f33713a544f33f36ac6407baec6c78d8e74c5e7` | +2 −5 |
| sửa | `resources/views/video-projects/reference.blade.php` | `a53ea8dc7f77df33a10bc95d5fd716c0313d1c5bb9d8a90889033a701f87ff7c` | +0 −566 |
| sửa | `resources/views/video-projects/scene.blade.php` | `359352c62e0fbd327a9e3a7e139a0e2a4f22bc7b54886816f8b32bb3f51744d0` | +0 −1142 |
| sửa | `routes/web.php` | `ca22e4657546afb439171670220fdd26ac73d5f495e37e2da8ae7f9b17b9dafb` | +0 −34 |
| mới | `app/Services/Video/VideoProjectOpenService.php` | `—` | +52 |
| mới | `app/Video/Moto/MotoDesignProse.php` | `—` | +222 |
| mới | `database/seeders/MotoCurrentDbSeeder.php` | `—` | +19 |
| mới | `database/seeders/data/moto_current_db_20261209.php` | `—` | +7790 |
| xoá | `app/Console/Commands/VideoCanaryLastFrame.php` | `fea516d5aeadb0c1d8dcb4f870b19b748275fe4ee8ca2720e0e081bfe082fae0` | −256 |
| xoá | `app/Form/AnchorImageForm.php` | `35b3058f5f0c144dc704889ffe5fb106eab669996d8365add5b143a9dd198966` | −52 |
| xoá | `app/Form/EnvironmentImageForm.php` | `f893580f1b1dab3450f39d43d99cc4056ebc3111da62d596e92dd5c851ccefae` | −83 |
| xoá | `app/Form/ReferenceImageForm.php` | `b340f4d8ac810cde8b6ef40855b35ee051d9ae54bebd72a5c5a808c8513e3380` | −173 |
| xoá | `app/Form/SceneClipRenderForm.php` | `5b4d1118d6caef47433061f471407b8dbbaa383ea4d9be882d08a1c73725e6f9` | −36 |
| xoá | `app/Form/SceneKeyframeApproveForm.php` | `a22c373e687a879692015477f58dc20e110f4becc19a5e2f4b2bc33feb86ba5e` | −26 |
| xoá | `app/Form/SceneKeyframeRenderForm.php` | `5e7cf20319ec1d103bd46c83b151c0ce6a3481072d60f702c7d4ce4a25d09fd7` | −33 |
| xoá | `app/Http/Controllers/Video/LegacyVideoController.php` | `a00f8843f1a67385ebb90ae1b8b1eee69ffa810085bbe061fc251c1256c77cd1` | −512 |
| xoá | `app/Http/Middleware/RefuseV63Project.php` | `09bdd2f2a9a1463aad530a7aaf762d59713b9f5efb044a9b0834c1b7db9f87ab` | −59 |
| xoá | `app/Services/Video/CharacterAnchorPromptService.php` | `917a3df9e2a617638d3b5a07cf5cd0d652d3a4a5cf9ee31d5dfef8ce052aed7b` | −995 |
| xoá | `app/Services/Video/CreativeProfileResolver.php` | `1fff7fdd0d226707221767f364f92bd295b26985de70aad54f71db4707ce3030` | −33 |
| xoá | `app/Services/Video/ProductionSelectionService.php` | `7bf03b58645118e901e08f8bed23f367de778cf22b190b3535c64b361757b6a9` | −95 |
| xoá | `app/Services/Video/ReferencePromptWriter.php` | `0af602a08543bde907038d12d4893f09b9e50b06de98bcfb51afab22cd1c2182` | −1633 |
| xoá | `app/Services/Video/ScreenplayApprovalService.php` | `b92cae2cd748cb88b43d449317afff4f4adc6c1b8bc56bed6aeb1c670443545d` | −143 |
| xoá | `app/Services/Video/ScreenplayExpansionService.php` | `df6886ccd292df3373c09cbadfec7540a781903573af3a2231f733e256978f35` | −133 |
| xoá | `app/Services/Video/ScreenplaySubjectService.php` | `ad36ad0933fc04c77523d9f0fa61b71982b314fb4b1561330d494904f7fbb36e` | −105 |
| xoá | `app/Services/Video/VesselDesignService.php` | `ae290f12c675b96b69f8ad1029abd34dc93bd5a81ed41a61f5dc3e25a6c358d4` | −306 |
| xoá | `app/Services/VideoProjectService.php` | `877fb6dd3912d60966e65dee014a0353bab2d5a736be1c6eda2c9357e2506f52` | −8868 |
| xoá | `app/Video/Concept/Handoff/CompiledAnchorPrompt.php` | `a320973453a14f0fb5fb96f9c96a671b34ad344d4e2cf2ee961eabeff0d1a652` | −66 |
| xoá | `app/Video/Inspiration/CategoryCreativeProfile.php` | `3532de15ab22679a84f60f980936230e2561c436a0d3979623a6b477e070b18d` | −40 |
| xoá | `app/Video/Locations/LocationReferencePlanner.php` | `95b1e2603d27ccc78ca2fa642eab85cd9c305a3d66acbb8a9e775d991833f5b9` | −507 |
| xoá | `app/Video/Moto/MotoLocationsAnswer.php` | `be3a9ddc2e4df94c148bd3da146d5cf99b85cace6c61e6c7b2dfb9661a537514` | −63 |
| xoá | `app/Video/Prompt/AnchorCoverage.php` | `3fc30ff35d35ab2b3f85965070676a9a323be28259a019aa4e5fcc9d0e8197fd` | −434 |
| xoá | `app/Video/Prompt/AnchorDesignPrompt.php` | `77052594f37876233335438d4f970713dcbb4fc12fd6d1d07ef01dc0cc223161` | −389 |
| xoá | `app/Video/Prompt/AnthropicTextClient.php` | `5a32f4f2751fc0c71cd381905a098dfc5ff7782f286f472ad89f0a99336dedeb` | −122 |
| xoá | `app/Video/Prompt/Exceptions/TextCompletionException.php` | `ac5d6e2b13e57ca9d6f014cdc10348eb46aba234ad77bc5d0d74fe5f063d74b4` | −30 |
| xoá | `app/Video/Prompt/Exceptions/TextCompletionRefusalException.php` | `0ca3f2f3b301e0d818a5392770fa76fa9434855354a198388395638eb62cac24` | −30 |
| xoá | `app/Video/Prompt/GeometryPromptAuthor.php` | `2e900ff4fb79f5fc9fdca53a32f3673409a9a52307a1ea0aeeef9f8a33a75d36` | −217 |
| xoá | `app/Video/Prompt/GeometryPromptResult.php` | `4a2d9505a32df830a6af857bfdc3cc858a4556247ebb960dc27b81c7d3bfbf60` | −36 |
| xoá | `app/Video/Prompt/OpenAiTextClient.php` | `c8504f628ecf2fdcd216cc14e4ad964b902f12d2557feb1845a9a7bd5064063f` | −338 |
| xoá | `app/Video/Prompt/TextCompletionAccounting.php` | `cbd01e31aa17a1ee0972bef78f659f67b951f7d67dbd4513bb7a38b7be7aa262` | −32 |
| xoá | `app/Video/Prompt/TextCompletionClient.php` | `5b1bb8e251c81f1977cb58f31463998128e0e980063c8fff828ece436b724c4a` | −19 |
| xoá | `app/Video/Prompt/TextCompletionResponse.php` | `e9aab34a2704dc19f3b5413c3313ae296b120f794af2931c8ce96911e184069f` | −27 |
| xoá | `app/Video/Reference/IdentityPreservationPrompt.php` | `ed2483942d136e5033829d8001c107fafc7d0ec9104298e64a0f8b7d85621c32` | −71 |
| xoá | `app/Video/Reference/ReferenceEnvironment.php` | `f7e345d0c1e1e9362b82bd50fd8ecbffc0584860a5e2404a584ea8492b09c6ab` | −33 |
| xoá | `app/Video/Reference/ReferenceSheet.php` | `248dfb0544d22df212fc8e5ccefbf0b94abcc180530cf96506e58ffb65ef28a6` | −292 |
| xoá | `app/Video/Reference/ReferenceView.php` | `c1b6d7c968d37aa4981fcbf357b500ed1faeee351accaf64715b9ea921a63c54` | −273 |
| xoá | `app/Video/Render/Video/FilmSegmentPrompt.php` | `5ec3f12be50e8db29e9266976d96835cec5deeb9a2df42b19c74fde37c505f0e` | −199 |
| xoá | `app/Video/Scene/FilmCutAuthor.php` | `3f5d7e94d3ec4e8986b24bce79aea90873aaa0fae0a933ea38a6a54b144e3119` | −28 |
| xoá | `app/Video/Scene/FilmCutPlan.php` | `bbe4ea30b5e5f2589dea31295b1f93da804cf50c864e19641c6324238174d2f0` | −175 |
| xoá | `app/Video/Scene/ScenePlanAuthor.php` | `00428cce669a84aef4aba893c975f874afa223894e8228c0e74a0ada84ed1600` | −453 |
| xoá | `app/Video/Scene/ScenePlanException.php` | `6e1e798da6735ef8dd9be0026c29c64f1e040abc772b94d7bb82f6bd08c31286` | −19 |
| xoá | `app/Video/Scene/ScenePlanResult.php` | `5b46f322be022175ed98ec6ab2fd9f9d9cf2408f1932886640ba3faba4bcc6ca` | −22 |
| xoá | `app/Video/Scene/SceneProfile.php` | `a452bd95e96583eb7f4d022cd99b33fbfd5a99e14c4d8bb73070e109cc223248` | −332 |
| xoá | `app/Video/Scene/StoryboardPlanCheck.php` | `7583701903dae3566e5930854fcfda86c48405e3c8b01357bd8d149391e82bac` | −165 |
| xoá | `app/Video/Screenplay/CreativeInspirationBuilder.php` | `faa15f323e42a9b1eba8af269966fb1927b3723534812472f135193122042a5d` | −40 |
| xoá | `app/Video/Screenplay/DesignLocationBuilder.php` | `ac1a0da76c347317beae1c74a310913a51ea4fa02646adec725a755b9461e2fe` | −1519 |
| xoá | `app/Video/Screenplay/DesignText.php` | `024615c97b55bddd59585f9567974d5f896bbdeb62a999962b41a688a989a868` | −453 |
| xoá | `app/Video/Screenplay/FilmBrief.php` | `fc6106741d584ea1fb81adb0d68be06f1dee5be699fd09ff7064fc7e4ea30664` | −420 |
| xoá | `app/Video/Screenplay/LocationProfile.php` | `6f5d169de682d1a3c78ad8dd50fc213ea0c0b11d52015879eb8c46a23c6e6f91` | −271 |
| xoá | `app/Video/Screenplay/ProtagonistProfile.php` | `dd40af8c0a8656655e6a5717753b9f87963b6d30d6f7ade316278942bb6ac966` | −298 |
| xoá | `app/Video/Screenplay/ProtagonistProfileText.php` | `a989772202af79d72c08c31a4e42f73b8b09585badccaca3177d4cf20ef3acd4` | −187 |
| xoá | `app/Video/Screenplay/SceneBeats.php` | `61e3232c0eae6a105301f63e96c8a5d794fba8d16b7ca98f719068e07559bea1` | −233 |
| xoá | `app/Video/Screenplay/ScreenplayContentHash.php` | `a999426ea358fb6655acd1c93bea2aaf13f2795bc69ddaf502ce74e5d493f293` | −49 |
| xoá | `app/Video/Screenplay/ScreenplayFoundationText.php` | `20fca538c7607469a78df87f08936400a4002436066d99da72051e8b98afc83d` | −133 |
| xoá | `app/Video/Screenplay/ScreenplayText.php` | `f2493ec200025ae5733865dc65852ef1f5cd9b73648cee327a3041df972b603f` | −301 |
| xoá | `app/Video/Screenplay/ScreenplayValidator.php` | `03fd67809b5fd0b12360a4cec38b25b67f69e52065f8351edb80c437b274d550` | −122 |
| xoá | `app/Video/Screenplay/VesselDesign.php` | `853b3afefb3de2ea75d329842503d5c303a5f0757be2fe48b3d448685ce6316f` | −2531 |
| xoá | `app/Video/Superyacht/Locations/SuperyachtLocations.php` | `ba7dd396b2bc4ee43c7d6aa335a4dff71f2d02b7f1f643541b603475ea994381` | −208 |
| xoá | `app/Video/Superyacht/Locations/SuperyachtLocationsCheck.php` | `8ba642084181982f9d8afd4f1448505de8e4e0de393a0ca31ccfb07deb634365` | −1576 |
| xoá | `app/Video/Superyacht/Locations/SuperyachtLocationsPayload.php` | `924b68317e9391e14d5aafe699f6316d0b3e033b5839f0dcfe225d0c79f72280` | −389 |
| xoá | `app/Video/Superyacht/Script/ScriptProjection.php` | `cca3ce7f16700418c9e4eab22528a8444287f5d361e8c6b0eb435cc7d6a211a8` | −28 |
| xoá | `app/Video/Superyacht/Script/SuperyachtScript.php` | `0133165046f3733e3fcdf23a5cc96973f51b9881bc19d05d295d078e435ef459` | −325 |
| xoá | `app/Video/Superyacht/Script/SuperyachtScriptCheck.php` | `94dd2438a36d586974441e3ca55845dc19a5877e8a98f39cba20b7e301f53489` | −638 |
| xoá | `app/Video/YachtDesign/BuildStateText.php` | `7d06176d0ca88d97f2fdc0204ee076ccf63d2e15a5eb6d63f6b70976366b6230` | −79 |
| xoá | `app/Video/YachtDesign/DesignProse.php` | `d38b2a35ae51b3e6211f0222a14758782f1b7b8d1b573d8c8016d8d7b090409f` | −295 |
| xoá | `app/Video/YachtDesign/SuperyachtDesign.php` | `4fa558ddb2fc25bf0f289ef9ebdbde8d8df00683b04d302d12397ba928a0cde0` | −180 |
| xoá | `app/Video/YachtDesign/YachtDesignCheck.php` | `0a88ec98461cb1cf5464c7ce43d095428e80e592bfb52fd1d468fca1732a33ff` | −1480 |
| xoá | `public/assets/js/keyframe-preview-gate.js` | `575116cb2b361f86d29bc5dc98da5a41a539847f1451952b650bbbd636973c20` | −49 |
| xoá | `resources/views/video-projects/environment.blade.php` | `6b9c50b63e0665b03806e3b7a76300f66bf964f006a6c42514263b68d8830d88` | −560 |
| xoá | `resources/views/video-projects/partials/keyframe-result.blade.php` | `7ca15b972d4ea1b12b8745e0bbcbc7a449281c172c6839668618243a02b50e83` | −56 |
| xoá | `resources/views/video-projects/partials/keyframe-tools.blade.php` | `adc43939caac2913de551a833efcb7a8924af765955d3221dbeb134b78a32a2b` | −45 |
| xoá | `resources/views/video-projects/partials/reference-cards.blade.php` | `59586da0ccaa33d88a4ad58b4b9789c57b8db5434145dc059604108c9416b146` | −96 |
| xoá | `resources/views/video-projects/partials/reference-render-fields.blade.php` | `ba295d765b41abf7eb1c260af730b53856b8a1f30a104d6e3a5948e77a447a9e` | −45 |
| xoá | `resources/views/video-projects/show.blade.php` | `5a92467e3032a54f719bb57b4e4cb77157401f788003f902cbbaf9303489acb4` | −898 |
