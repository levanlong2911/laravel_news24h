# Phương án gỡ luồng cũ, giữ bộ moto mới nhất đã phát hành trong DB

Ngày khảo sát: 2026-12-09. HEAD khi khảo sát: `5bac8fba7d41e304323075d11243c91e865babc1`.

Đây là bản xem trước, chưa phải bản vá. Không chạy lệnh xóa theo số dòng một cách tự động. Không có thay đổi code ứng dụng, route, cấu hình chạy hoặc dữ liệu DB trong lượt khảo sát này.

## 1. Chuẩn giữ lại và giới hạn của kết luận

Theo yêu cầu sau cùng, chuẩn đối chiếu là revision **đã published mới nhất trong DB** của category moto/workflow `harley_custom_v1`, không phải default release trong config và không phải số version lớn nhất của tên file.

Trong DB local đã đọc, revision published cao nhất của mỗi phase cũng chính là revision có `is_current=true`; không thấy hai revision current cùng phase trong tập đã khảo sát. Có 17 phase/action, liên kết tới 24 schema khác nhau. Tất cả hash prompt của snapshot phải được kiểm trước triển khai; snapshot kèm theo ghi trường `hash_ok`.

| Phase/action | Revision giữ | Schema được liên kết và phải giữ |
|---|---:|---|
| 1 — Inspiration | 4 | MotoEvidence 1.0.0; MotoEvidenceApiOutput 2.0.0 |
| 2 — DNA | 7 | MotoDna 2.0.0; MotoDnaApiOutput 1.0.0 |
| 3 — Design | 22 | MotoDesign 4.1.0 |
| 4 — Ý tưởng | 2 | MotoScriptIdeas 1.0.1 |
| 4 — Kịch bản | 23 | MotoScript 4.2.0 |
| 5 — Locations | 10 | MotoLocations 6.0.0 |
| 6 — Scenes | 19 | MotoScenes 4.0.0 |
| 7 — Shots | 30 | MotoShots 8.0.0 |
| 8 — Reference | 4 | MotoReferencePrompt 1.2.1 |
| 9 — Keyframe prompt | 9 | MotoKeyframePrompt 1.0.2 |
| 10 — Clip | 25 | MotoClipPlan 3.1.0; MotoClipPrompt 1.0.1 |
| 11 — Film | 1 | MotoFilmPolicy 1.0.0; MotoFilmPlan 1.1.0 |
| 11 — Edit | 1 | MotoFilmEditPolicy 1.0.0; MotoFilmEditPlan 1.0.0 |
| 11 — QC | 1 | MotoFilmQCPolicy 1.0.0; MotoFilmQCReport 1.0.0 |
| 12 — Nội dung | 1 | SocialPublishingPlan 1.0.0 |
| 12 — Review | 1 | SocialPublishingReview 1.0.0 |
| 12 — Platforms | 1 | SocialPlatformPolicy 1.0.0; SocialPackage 1.0.0 |

ID, hash và source_file chính xác có trong [snapshot DB](moto-current-db-baseline.json). Giữ cả schema ở role input: một số schema API output hiện được liên kết qua role/context đầu vào; không xóa vì tên role có chữ input.

Việc resolver đọc được prompt/schema không chứng minh toàn bộ dây chuyền đã render và nghiệm thu thành công. Phải kiểm nguồn bàn giao và các mẫu end-to-end trước khi xóa nhánh dự phòng.

Code có release tới v24 nhưng default vẫn là v17. DB local có ba project moto: một chưa ghim release, một v4 và một v5; không có project moto v24 trong tập đã đọc. Không lấy bộ dữ liệu cũ đó làm bằng chứng luồng mới đã chạy đủ 12 phase. Không suy rộng kết quả local thành trạng thái server.

## 2. Cách đọc danh sách vị trí

- [Phụ lục hàm theo file](moto-method-locations.md): các lớp chính, hàm và dòng đầu/cuối.
- [CSV kiểm kê](moto-method-inventory.csv): 4.749 hàm trong 345 file thuộc các module video đã quét; có SHA256 mỗi file.
- `DELETE_FILE_AFTER_ROUTES`: xóa cả file sau khi gỡ route và caller được nêu.
- `REMOVE_AFTER_CALLERS`: vùng đề nghị loại sau khi tách hết caller và xác nhận nhánh mới không dùng. Đây không phải danh sách được phép xóa hàng loạt.
- `MOVE_THEN_DELETE_FILE`: di chuyển chức năng nhỏ còn dùng rồi mới xóa file chứa nó.
- `EXTRACT_CONSTANTS_THEN_REMOVE`: tách hằng số dùng chung trước khi xóa thuật toán cũ.
- `KEEP_CURRENT_DEPENDENCY`: helper được lần theo lời gọi nội bộ từ entry của định dạng mới; phải giữ.
- `KEEP_OR_REVIEW_SHARED`: chưa đủ bằng chứng loại; mặc định giữ. Không hiểu nhãn này là chứng nhận toàn bộ thân hàm đều mới.

CSV là kiểm kê và phân loại ứng viên, không phải phân tích reachability hoàn chỉnh của PHP/container/Blade/queue. Những lời gọi động và chia sẻ ngoài phạm vi entry phải được kiểm lại lúc thực hiện. Số dòng là mốc của bản khảo sát, sẽ đổi sau lần chỉnh sửa đầu tiên. Dùng tên class/hàm và SHA256 để đối chiếu; sau đó cập nhật manifest thao tác.

## 3. Những phần tuyệt đối không xóa nguyên thư mục

1. `app/Video/Moto`: chứa luồng đang giữ, không phải toàn bộ là code cũ.
2. `app/Video/Superyacht/Spec` và `Support`: resolver, manifest, TaskContext, CanonicalJson đang được moto dùng.
3. `app/Video/FinalComposition`: MotoFilmRenderService vẫn dùng CompositionExecutor và CompositionDecor; MotoFilmQcService dùng CompositionMeasure.
4. `app/Video/Render/Video`: MotoClipRenderService vẫn dùng SceneShotFactory và SceneClipDispatchService, cùng worker/provider/receipt dùng chung.
5. `app/Services/Video/ModelSheet` và `app/Video/ModelSheet`: master, chia ô, duyệt, hash, nguồn thiết kế vẫn là chức năng hiện hành.
6. `app/Video/Moto3D`, JS `moto3d`, các tài nguyên 3D đã phát hành: phải kiểm pin/snapshot riêng; version 1.x không có nghĩa là luồng moto AI cũ.
7. Model/repository của project, stage, asset, render, selection, cost, review: dùng chung giữa các phase.
8. `ai_phases`, `ai_json_schemas`, lịch sử stage và ảnh/video đã lưu: không xóa dữ liệu để làm sạch source code.

Không xóa toàn bộ schema cũ theo tên phiên bản. Bộ mới vẫn dùng Evidence 1.0.0, nhiều schema 1.x của Phase 9–12 và cấu trúc canonical nội bộ có phiên bản khác schema AI.

## 4. Trình tự bắt buộc trước lần xóa đầu tiên

1. Lưu baseline Git và backup DB theo quy trình triển khai hiện có. Không ghi đè thay đổi chưa commit của người dùng.
2. Chụp bộ 17 phase/action đang giữ thành manifest bất biến; thêm đủ action kỹ thuật và policy mà chúng sử dụng.
3. Dựng danh sách phụ thuộc schema, instructions, source policy, camera catalog, operation catalog, style reference, font và renderer. Không chỉ giữ 24 hàng schema trực tiếp nếu có phụ thuộc gián tiếp.
4. Thay chuỗi kế thừa release trong config bằng cấu hình độc lập khớp bộ DB đã chụp, hoặc một đường resolver mới đọc đúng bộ current. Job đã claim phải dùng manifest/snapshot của chính nó, không tự đọc latest lại giữa lượt.
5. Đối với dữ liệu/approval đã lưu, giữ nguồn đã ghim; việc prompt current thay đổi không tự làm mất nội dung đã duyệt hoặc thu tiền chạy lại.
6. Chặn việc thực thi mới theo định dạng đã ngừng hỗ trợ. Với project cũ, giữ lịch sử và file; không gán release mới hoặc đổi format/hash/approval cho dữ liệu cũ. Nếu bỏ cả bộ đọc chuyên biệt, cần màn lịch sử đọc raw JSON/text/file chung thay thế trước khi bỏ parser. Project muốn chạy luồng mới phải đi qua quy trình chuyển đổi có kiểm chứng, hoặc tạo project mới.
7. Kiểm tra queue, scheduler, job đang chạy và failed job có thể retry trên đúng môi trường triển khai. Local không có stage pending/running không chứng minh server cũng vậy.

Không thể đồng thời xóa toàn bộ bộ xử lý cũ và hứa mọi project v4/v5 tiếp tục chạy như cũ mà không chuyển đổi. Phương án này giữ dữ liệu lịch sử, chỉ giữ một đường thực thi sản xuất mới.

## 5. Route và controller

### 5.1. Route xác định được là entry luồng cũ

`routes/web.php`:

- Dòng 31: bỏ import `LegacyVideoController` sau khi bỏ hai nhóm dưới.
- Dòng 324–337: bỏ nhóm reference/environment cũ và middleware của nhóm.
- Dòng 338–352: bỏ nhóm storyboard/keyframe theo scene cũ.

Các route trong hai nhóm:

| Dòng | Route name |
|---:|---|
| 326 | video-projects.design-image-enqueue |
| 327 | video-projects.reference-approve |
| 328 | video-projects.reference-delete |
| 329 | video-projects.reference-prompt |
| 330 | video-projects.reference-sheet-preview |
| 331 | video-projects.reference-lock |
| 332 | video-projects.reference-plan |
| 333 | video-projects.reference-plan-decide |
| 334 | video-projects.reference-plan-render |
| 335 | video-projects.environment-approve |
| 336 | video-projects.environment |
| 340 | video-projects.storyboard-generate |
| 341 | video-projects.storyboard-approve |
| 342 | video-projects.storyboard-recheck |
| 343 | video-projects.storyboard-finding-accept |
| 344 | video-projects.scene-reference-confirm |
| 345 | video-projects.scene-keyframe-preview |
| 346 | video-projects.scene-keyframe-render |
| 347 | video-projects.scene-references |
| 348 | video-projects.scene-keyframe-use |
| 349 | video-projects.film-reference-views |
| 350 | video-projects.scene-keyframe-retry |
| 351 | video-projects.scene-keyframe-approve |

Trước khi bỏ route, gỡ form/JS/link gọi tên route trong Blade và command. Các file lịch sử có thể giữ mô tả route nhưng không được còn caller sản xuất.

### 5.2. Controller xóa toàn bộ sau khi gỡ entry

`app/Http/Controllers/Video/LegacyVideoController.php`: bỏ toàn bộ file, gồm 26 hàm có vị trí ở phụ lục. Đây là controller duy nhất được gắn hai nhóm route kể trên. Kiểm lại caller ngoài route và test trước khi xóa.

### 5.3. Controller mới còn chứa fallback cũ

| File | Vùng | Thực hiện |
|---|---|---|
| SceneController.php | index 46–128 | Giữ nhánh `SceneSourceService::supports` ở 51–64; bỏ phần `SceneStep`/latestScenePlan/filmCutView và return cũ từ 66 tới cuối hàm. Thêm từ chối rõ ràng cho project không hỗ trợ, không tự rơi về nhánh cũ. |
| ReferenceController.php | index 11–59 | Giữ PartsDetailService, MotoCharacterReferenceService và panel hiện hành; bỏ fallback gọi referencePageData ở 44–58. |
| ReferenceController.php | createReference 224–243 | Bỏ sau khi index không còn gọi. |
| RenderVideoController.php | action 14–38 | Giữ clipAction và đường xử lý input hiện hành; bỏ fallback prompt cũ sau khi tách input ra rõ ràng. |
| RenderVideoController.php | renderShotClip 138–167; approveShotClip 170–181; refusedShotClip 183–188; dispatchRefusal 191–199; renderFilmSegment 210–243 | Ứng viên bỏ sau khi gỡ sceneRender/sceneSelect cũ. Không đụng clipAction, sentFields, review, still, index. |
| RenderVideoController.php | sceneRender 245–281; sceneSelect 283–301; clipRefused 307–327; sceneFile 333–356; scenePoll 358–370 | Gỡ nhánh scene/film-segment cũ. Trước khi bỏ route/file/poll phải tìm cả URL do service/worker sinh ra; nếu đường mới dùng chung URL thì giữ hoặc thay URL trước. |
| FinalCompositionController.php | index 11–30 | Giữ MotoFilmRenderService::screen; bỏ return fallback dùng finalCompositionCells ở 25–29. |
| FinalCompositionController.php | render 39–77 | Giữ requestPolicyFilm; bỏ nhánh CompositionPlanBuilder::SIZES/renderFinalComposition ở 47–76. |
| FinalCompositionController.php | file 83–124 | Giữ ownedFinal/receipt/servable; bỏ fallback theo session/video_path ở 98–123 sau khi có cách phục vụ file lịch sử nếu cần. |
| FinalCompositionController.php | status, approve, document, QC, requestChanges, requestPolicyFilm | Giữ toàn bộ hành vi hiện hành, quyền và kiểm hash. |

Giữ route chung của Phase 1–12; chúng không trở thành route cũ chỉ vì tên còn chữ vessel hoặc scene. Không gỡ Phase 12 ở nhóm route riêng phía sau dòng 355.

### 5.4. Base controller và middleware

`VideoController.php` đang inject `VideoProjectService` tại 28–33. Sau khi bỏ fallback, bỏ dependency này và chuyển các controller còn lại sang base nhẹ/OwnedProjectController. Giữ chrome 36–44, wantsReferencePart 47–50, shotPlanChosen 53–57 nếu còn caller.

Các hàm thông báo 78–261 chỉ bỏ từng hàm sau khi caller cũ mất; không xóa bản dịch toàn cục theo tên gần giống.

`app/Http/Kernel.php:72` alias `video.v4` và `RefuseV63Project` chỉ bỏ sau khi thay các gọi trực tiếp `refusedBy()` trong controller mới. Middleware `video.shot-plan`/RefuseWithoutShotPlan bảo vệ bước sau: giữ hoặc thay bằng guard tương đương, không bỏ chỉ vì nằm cạnh alias cũ.

## 6. Monolith VideoProjectService

`app/Services/VideoProjectService.php`: dài 8.868 dòng tại bản khảo sát, chứa reference, environment, storyboard, film-cut, scene-keyframe, clip và composition cũ.

Mục tiêu là xóa cả file sau khi giải quyết các caller sau:

1. LegacyVideoController và các fallback controller ở mục 5.
2. RenderVideoService: bỏ phụ thuộc monolith và các nhánh scene/film-segment cũ.
3. VideoController và constructor VideoTaskController: tách các dependency chỉ phục vụ DI cũ.
4. `VideoCanaryLastFrame`: bỏ command cũ hoặc chuyển sang dịch vụ render hiện hành trước khi bỏ dependency.
5. `ShotSelectionReconciler`: còn gọi filmSegmentNeedsReview và clipSourcesNeedReview; tách phần dùng cho clip hiện hành và bỏ nhánh cần monolith.

Ba hàm không nên xóa chức năng mà không thay thế:

- listAll: 269–272.
- getdataByArticleId: 275–295.
- getdataByprojectId: 297–300.

Chuyển chúng sang service/repository project hiện hành nếu có caller, rồi bỏ bản ở monolith. Không sao chép cả monolith sang một tên class mới.

Toàn bộ hàm còn lại có dòng đầu/cuối trong phụ lục. Chỉ xóa file khi không còn reference thực thi và container không cần dựng nó.

## 7. Loại moto cũ theo từng phase

### Phase 1–2: giữ entry đang hoạt động

Giữ `InspirationController`, `InspirationService`, Preparation, InputBuilder; `DesignDnaController`, `DesignDnaService`, Submission, QueuedRun, InputBuilder và Answer.

Giữ StageQueue, PlanningStageStore, RunPlanningStageJob và source/fingerprint/claim guards.

MotoContract::evidenceFromApiEntries/facts/features vẫn cần vì Phase 1 mới dùng MotoEvidenceApiOutput 2.0.0 để tạo bản record MotoEvidence 1.0.0. Không xóa converter này vì nó tạo cấu trúc record phiên bản 1.

Các nhánh legacy/non-moto trong SourceCheck, ClaudeInspirationAnalyst và CanonicalConceptInputBuilder chỉ bỏ sau khi lần theo caller của các module khác; không suy ra toàn bộ là rác vì module moto không dùng một nhánh.

### Phase 3: giữ Design 4.1.0, bỏ assembly và build state cũ

`MotoDesign.php`:

- format 82–90: chỉ giữ đường MotoDesign 4.x của bộ mới.
- assembly 98–120 và assemble 122–125: bỏ sau khi DesignInputBuilder/DesignAnswer không còn gọi nhánh protocol cũ.
- evaluate 157–199: giữ đường evaluateRows; bỏ phần kiểm Design v1/v2/v3 sau nhánh đó.
- giữ rowsSources 207–216, rowsSchemaVersion 224–227, decodedRows 236–243, evaluateRows 250–296.

`DesignInputBuilder.php:61–178`: giữ rowsDesign, sourcesV4 và output schema trực tiếp; bỏ nhánh generation-schema/assembly protocol/old API converters sau khi cố định định dạng đang giữ.

`DesignAnswer.php:48–89`: giữ decodeV4/encodeV4 và record hiện hành; bỏ chuyển đổi API entries/compact/rows của thiết kế kiểu cũ nếu không còn request snapshot đang chạy.

`MotoDesignAssembly.php`: không xóa file. sourcesV4 1765–1793 vẫn gọi fromDna 377–428; decodeV4/encodeV4 và helper của chúng vẫn dùng. Phụ lục đánh dấu các method cũ có thể loại và helper đã lần theo để giữ. Không xóa nguyên dải 243–1756.

`MotoDesignCheck.php`: giữ scoredRows 208–231 và rowsIssues 239–801; giữ các helper mà chúng gọi. Phần scored 124–198 và các kiểm BS/checkpoint cũ là ứng viên bỏ; result/keys/ids không được xóa nếu nhánh rows còn dùng.

`MotoDesignStates.php`: bỏ sau khi tách mọi fallback normalize ở PartsDetailService, ShotPromptWriterService, MotoScript/Locations/Scenes/Shots và code kiểm cũ. Bộ mới không có BS/checkpoint, nhưng caller vẫn tồn tại trong source hiện tại.

Giữ MotoDesignPatch/MotoDesignRefs khi công cụ sửa design mới hoặc schema diagnostics còn gọi; không gỡ cả công cụ vá vì nó từng xuất hiện trong sửa lỗi BS.

### Model sheet thuộc Phase 3

Giữ `app/Services/Video/ModelSheet/*`, master/sets/source/reads/render/QA/approval và MotoSheetPrompt.

Rà riêng các fallback đọc design v1–v3 trong ModelSheetSource và code QA. Chỉ bỏ nhánh không thể xuất hiện trong bộ DB mới. Bộ cắt ảnh master, SHA256, thao tác duyệt và file được duyệt không phải code cũ.

### Phase 4: giữ kịch bản 4.2.0 và bước ý tưởng

Giữ ScriptIdeaService/MotoScriptIdeas/MotoScriptIdeasCheck; đây là action hiện hành, không phải luồng phụ bỏ đi.

`MotoScript.php`: giữ filmStoryInputs 426–481, filmSubjectV4 487–605, filmSubjectProblems 611–636, filmStoryTimeline 642–678, pinnedDesign 703–721. inputs 206–277 và derive 330–370 là hàm trộn: thay thân chỉ còn đường mới trước khi bỏ phần BS/checkpoint và projection cũ.

`MotoScriptCheck.php`: giữ filmStory 201–359, maximumFilmIssues 367–388 và result 1265–1277 cùng helper được gọi. scored 99–193 và các helper kiểm BS, event operating support, lifespan, mustName cũ là ứng viên loại; vị trí từng hàm có trong phụ lục.

MotoScriptReferences và MotoScriptValidation chỉ bỏ sau khi consumerDocument và mọi chỗ project design_refs cũ không còn dùng. Không tạo lại việc suy nghĩa văn xuôi để thay các luật đã bỏ.

### Phase 5: giữ Locations 6.0.0 và shared-reference

`MotoLocations.php`: giữ filmInputs 239–277, normalizeAnswer 305–308, renderHold 107–112 và sharedReference 120–140 sau khi thu hẹp cho V6. Bỏ nhánh build 332–442 và các helper subjects/operations/conditions/limits/present/box/unknown chỉ phục vụ inventory BS sau khi xác nhận không có caller ngoài.

`MotoLocationPlanner.php`: plan 40–161 giữ đường `LOCATIONS_FORMAT_V6 -> compactData -> film`; bỏ phần còn lại xử lý v1–v4. Giữ film 168–242, compactData 253–331, filmParts 449–486 và helper được chúng gọi. Không xóa hàm film vì nó xử lý cấu trúc nội bộ dù schema AI là V6.

`MotoLocationsCheck.php`: giữ film 172–203, filmIssues 210–395 và result 1667–1679; thu hẹp scored dispatcher; các hàm supportIssues/dossierIssues/setDesignIssues/fit và helper tương ứng thuộc nhánh cũ là ứng viên bỏ theo caller.

Giữ MotoLocationsAnswer, MotoLocationImagePlan, LocationSourceService, LocationImageService và chọn ảnh chuẩn/chỉnh biến thể. Không làm mất khả năng dùng lại ảnh bối cảnh.

### Phase 6: giữ Scenes 4.0.0, bỏ bộ theo dõi công việc cũ

`MotoScenes.php`: giữ filmInputs 249–300, filmDesign 308–331, filmSourceProblem 337–368. inputs/check/sourceProblem/format/checkVersion/plannerVersion là dispatcher cần thu hẹp cho bộ mới. Bỏ build 440–625, workDesign 631–641, progression 648–665, locationData 230–242 sau khi nhánh cũ không còn gọi.

`MotoScenePlanner.php`: giữ film 31–156 và binding 164–214; bỏ plan 223–380 và endingCheckpoint 389–412 sau khi dispatcher derive đi thẳng vào film.

Giữ MotoSceneFilmInput, MotoSceneOperations, MotoScenesFilmCheck, SceneSourceService, SceneWriterService và SceneEvaluation. MotoScenesCheck là file cũ có thể bỏ khi không còn các nhánh/command cần nó.

`MotoWork.php`: cần tách các hằng ON/OFF trước. Moto3DShotDraft hiện dùng chúng ở 440–446 để phân loại part trên/ngoài xe. Không xóa file ngay khi bỏ work tracking.

### Phase 7: giữ Shots 8.0.0 và canonical pipeline

Giữ MotoShotFilmInput, MotoShotFilmPlanner, MotoShotFilmPresenter, MotoShotFilmPrompt, MotoShotFilmSource, MotoShotFrameResolver, MotoShotsCameraCodec, MotoShotsScheduleCheck, MotoShotsCameraCheck và MotoShotsFilmCheck.

`MotoShots.php`: giữ filmInputs 315–410; canonicalOf 568–588; located 598–615; compactCheck 623–683 sau khi thu hẹp cho V8; filmResources 1207–1253 và các helper đang dùng. inputs 209–308, format/check/derive là dispatcher cần tách.

Bỏ build 802–1010, environment 1019–1058, plateConditions 1064–1070, precheck 1076–1150 khi không còn branch kiểu cũ. MotoShotPlanner/MotoShotsCheck chỉ bỏ sau khi ngừng các format trước V8 và caller liên quan.

`MotoShotsCameraCodec`: V8 còn cần decodeCells, cellObject, cells, paramKeys, canonical, schema checks và helper. Không xóa cả codec. decode của V6 và compact codec V5 là ứng viên loại theo caller. Tên SHOTS_CANONICAL_V1 không phải schema AI cũ; bộ mới vẫn dùng cấu trúc nội bộ đó.

### Phase 8: giữ Reference 1.2.1 và ảnh nhân vật

Giữ PartsDetailService và toàn bộ đường plan/layout/review/render/process/approve hiện hành; MotoCharacterReferenceService và ReferenceWriterService. Không xóa Phase 8 vì số revision nhỏ hoặc một số bước plan được code tạo thay vì AI.

Rà MotoReferencePlanner theo caller thực tế: không xóa nguyên file chỉ vì tên giống reference cũ. ReferencePromptWriter/ReferenceView/ReferenceEnvironment là ứng viên cũ sau khi gỡ monolith; xác nhận lại caller và template trước khi bỏ.

### Phase 9: giữ keyframe theo shot

Giữ KeyframeController, KeyframePromptWriterService, ShotPromptWriterService, MotoKeyframePrompt, các service tạo/chọn/duyệt ảnh hiện hành.

ShotPromptWriterService còn fallback `MotoDesignStates::normalize` tại khoảng dòng 723: bỏ nhánh này khi chỉ nhận design 4.1.0, không xóa toàn bộ writer hoặc source checks.

Gỡ scene-keyframe theo storyboard ở LegacyVideoController/VideoProjectService. Không gỡ ảnh keyframe hiện hành theo shot cùng lúc.

### Phase 10: giữ execution policy và provider

`RenderVideoService.php`:

- page 78–123: giữ nhánh đầu dùng selection->panel/render-video; bỏ hai nhánh trả `video-projects.show` cũ sau khi đảm bảo nguồn mới đầy đủ.
- action 165–272: giữ xử lý execution; bỏ dispatch sang earlierAction khi không còn consumer kiểu cũ.
- earlierAction 279–314: KHÔNG xóa cả hàm ngay. Nhánh input + usesClipExecution vẫn được controller hiện hành gọi; chuyển lưu input sang action/service hiện hành trước, rồi bỏ phần prompt/prompt-approve cũ.
- sceneRender 431–512, sceneSelect 530–564, scenePoll 572–588 và helpers cũ: bỏ sau khi route và URL sinh động không còn dùng.
- giữ shotPanel, motionReferenceClip, sourceProblem, review, still, clipFile và execution settings; các hàm kiểm xung đột/thay nguồn không phải fallback cũ.

Giữ MotoClipSourceService, MotoClipPlanService, MotoClipRenderService, MotoClipSelectionService, MotoClipReviewFramesService, MotoDynamicCropService, ClipPromptWriterService và provider clients/workers.

`MotoClipPlanBuilder` vẫn chứa cả plan cũ và executionPlan/executionClip mới. Không xóa file. Chỉ bỏ nhánh plan/clip đời trước sau khi chứng minh không còn sử dụng; policy/capability/crop/source video/3D reference đang dùng phải giữ.

Giữ SceneShotFactory và SceneClipDispatchService vì MotoClipRenderService hiện hành gọi chúng. Không xóa theo tiền tố Scene.

### Phase 11: giữ đầy đủ Film/Edit/QC

Giữ MotoFilmSourceService, MotoFilmPlanService, MotoFilmRenderService, MotoFilmApprovalService, MotoFilmQcService và các lớp `app/Video/Moto/Film`.

Giữ CompositionExecutor, CompositionDecor, CompositionMeasure và các dependency của executor. Chỉ bỏ code điều phối composition cũ trong monolith và fallback controller. Không xóa nguyên thư mục FinalComposition.

Giữ kiểm receipt/hash, preview/final purpose, approval, download, document và QC. Không đổi trạng thái duyệt phim vì dọn cấu trúc code.

### Phase 12: giữ nguyên Social Publishing

Giữ SocialPublishingController và `app/Services/Video/Social/*`, package/review/platform policies, cover, export, publishing adapters, credentials, receipt/idempotency và analytics hiện hành.

Action đúng là `spec.social_package`, `spec.social_review`, `spec.social_publish`; không kết luận thiếu action vì tìm `spec.social`. Các nhóm này hiện khai báo ngoài block release riêng trong config; phải đưa vào manifest giữ trước khi thu gọn config.

## 8. Cấu hình, container, CLI và job

### Cấu hình

- `config/video.php:2123` trở đi: workflow moto chứa các release kế thừa; không xóa từ LEGACY tới v22 trước khi chép cấu hình đã resolve của bộ mới sang một cấu hình độc lập.
- Mốc release cũ: LEGACY 2130; v2 2266; v3 2294; v4 2323; v5 2380; v7 2394; v8 2514; v9 2548; v10 2655; v11 2669; v12 2683; v13 2709; v14 2740; v15 2798; v19 2856; v20 2882; v21 2907; v22 2931; v24 2956; v18 2981; v17 3006; v16 3027. Đây là vị trí đầu block, không phải các khoảng xóa độc lập khi còn extends.
- `MotoPipelineRelease.php:18–87`: không bỏ constants/array release trước khi bỏ mọi switch/nhánh bind/command và tháo chuỗi kế thừa.
- Giữ các policy clip, film, social, model catalog, queue và timeout được bộ mới đọc. Không nhầm clip thời lượng ba giây cũ với clip policy có source 3D/keyframe mới.

### Container

`AppServiceProvider` còn binding ScenePlanAuthor ở khoảng 391–398 và constructor phụ thuộc VesselDesignService quanh 385. Gỡ binding cùng class sau khi caller biến mất; giữ resolver, LlmClient, repository và queue bindings hiện hành.

### CLI và jobs

- Giữ `app/Jobs/Video/RunPlanningStageJob.php`: map gồm inspiration, dna, design, model-sheet QA, script_ideas, script, locations, scenes, shots, references, keyframe_prompts, clip_prompts, social write/review.
- Không tìm nhầm đường `app/Jobs/RunPlanningStageJob.php`; file thực nằm trong thư mục Video.
- Rà `VideoMotoRelease`, `VideoMotoReleaseRollback`, `MotoShotReleaseRollbackService`: đổi sang chỉ hỗ trợ bộ được giữ hoặc bỏ công cụ chuyển release cũ sau khi hoàn tất chuyển đổi, không để lệnh còn trỏ tới constants đã xóa.
- `VideoPhaseRelease`/seed/import/schema admin vẫn cần để phát hành prompt/schema mới; không bỏ vì có chữ release.
- Các command canary/probe sử dụng VideoProjectService hoặc payload cũ phải bỏ/chuyển riêng; các công cụ proof 3D hiện hành vẫn giữ.
- Không xóa failed jobs có thể chứa dữ liệu cần điều tra; thay vào đó xác định job nào không còn được phép retry bằng code mới.

## 9. Blade, JavaScript, CSS và form

| File/vùng | Cách xử lý |
|---|---|
| resources/views/video-projects/scene.blade.php | Giữ nhánh scenesPanel/shotsPanel mới. Bỏ phần chỉ đọc SceneStep/storyboard/filmCut/readiness cũ sau khi controller không còn truyền dữ liệu đó. |
| resources/views/video-projects/reference.blade.php | Giữ motoReference và motoCharacters. Bỏ nhánh reference/environment cũ, form gọi 23 route đã gỡ. |
| resources/views/video-projects/show.blade.php | Ứng viên xóa cả view sau khi RenderVideoService không còn trả view này và đã tìm tất cả include/view gọi khác. |
| resources/views/video-projects/render-video.blade.php và partials/moto-clips-panel.blade.php | Giữ màn render mới cùng settings/crop/reference/3D source/prompt/review. |
| resources/views/video-projects/final-composition-preview.blade.php | Giữ giao diện chung và nhánh motoFilm. Bỏ form composition cũ ở 359–416 sau khi controller chỉ truyền dữ liệu policy; không xóa cả view. |
| public/assets/js/video-producer.js | File trộn nhiều màn. Chỉ bỏ event handler/module phục vụ selector/form cũ khi selector không còn trong Blade mới. |
| public/assets/js/final-composition.js | Giữ seek/player/poll/UI đang dùng; bỏ riêng tham số form composition cũ nếu không còn consumer. |
| CSS video-producer.css và form validators | Không xóa selector/rule theo tên. Đối chiếu tất cả view đang giữ trước khi bỏ. |

Sau khi bỏ route, kiểm tên route cả trong JSON được service sinh, data attributes, import JS, links tải file và các URL server trả về. Tìm trong app/routes/views/public/scripts, không chỉ controller.

## 10. Seeder, prompt/schema file và dữ liệu đã phát hành

Không xóa lịch sử DB. Revision published là lịch sử bất biến và có thể được snapshot/approval tham chiếu.

Đối với source file seeder/schema:

1. Lấy các source_file trong snapshot làm danh sách bắt buộc giữ ban đầu.
2. Đi theo mọi `require/include`, `$ref`, dependency, instruction và cấu hình source policy. Một source file giữ có thể được build từ file đời trước; phải tháo phụ thuộc đó trước.
3. Tạo dữ liệu seed độc lập cho bộ mới, bảo toàn ID/hash của những bản phát hành cần tái tạo. Không seed lại bằng ID mới để che việc mất bản cũ.
4. Dựng DB test sạch từ migration + seed mới và so fingerprint với baseline.
5. Chỉ sau đó đưa file prompt/schema không còn được tham chiếu ra khỏi đường deploy/runtime. Có thể giữ trong Git history hoặc gói archive thay vì trộn vào code hoạt động.

Không xóa tất cả `resources/ai/moto/releases/moto-cinematic-3s-v7` theo tên thư mục: phải căn cứ source_file/schema closure của bộ đang giữ. Tương tự, không xóa các migration lịch sử; DB mới còn cần chúng để tạo cấu trúc.

## 11. Test và điều kiện nghiệm thu

Lượt này là khảo sát; không tuyên bố bộ code sau xóa đã được test vì chưa có bản vá.

Khi thực hiện phải có các kiểm tra sau:

1. Chụp baseline test trước khi sửa, phân biệt lỗi có sẵn với lỗi mới.
2. Tests của 17 action giữ xác nhận ID/hash/schema/input/output format đúng bộ DB đã chụp.
3. Golden fixtures cho source/payload/manifest/derived output của bộ mới; chấp nhận thay đổi fingerprint chỉ khi có chủ đích và được ghi rõ.
4. Test route cũ ngừng thực thi, route mới còn đủ quyền và chống double-submit; không route mới rơi vào fallback cũ.
5. Test job nhận/claim/publish khi nguồn thay đổi, cancel/retry, snapshot và receipt; không phát sinh gọi AI thật.
6. Test từ design rows -> script ideas/script -> compact locations -> staged scenes -> shots cells/camera canonical -> references -> keyframe -> clip execution -> film/QC -> social bằng provider giả.
7. Kiểm 3D còn đọc được các hằng/codec/model nó dùng, không ngừng vì xóa MotoWork/MotoDesignStates.
8. Route list, view cache, container resolution, syntax, diff check và build/check JS. Chạy trên DB test, không chạy fixture ghi vào DB sản xuất.
9. Sau đó nghiệm thu một project thật từ Phase 1 tới sản phẩm cuối với chi phí được kiểm soát. Test giả không chứng nhận chất lượng nội dung hoặc provider thực tế.

Không xóa toàn bộ test vì tên có SevenStages hoặc Legacy. Test chỉ dùng fixture cũ thì bỏ/chuyển; test bảo vệ race/approval/hash của code đang dùng phải giữ, đổi fixture về bộ mới khi cần.

## 12. Thứ tự triển khai đề nghị

1. Chụp bộ DB mới nhất, xác nhận schema/action closure và dừng tạo thêm lượt theo code cũ.
2. Chuẩn hóa cấu hình mới độc lập; bảo toàn nguồn lịch sử và đường phục vụ file/JSON đã lưu.
3. Thu hẹp Phase 3–7 về các định dạng mới; giữ helper được bộ mới gọi.
4. Tách fallback controller/service Phase 8–11 và phần input hiện hành trong earlierAction.
5. Gỡ 23 route legacy và LegacyVideoController.
6. Gỡ monolith VideoProjectService sau khi chuyển ba hàm project và các caller còn lại.
7. Gỡ từng class/helper moto cũ khi còn 0 caller sản xuất; tách ON/OFF khỏi MotoWork trước.
8. Gỡ Blade/JS/forms/config/DI/commands/seeders đã mất consumer; không gỡ engine dùng chung.
9. Chạy bộ kiểm hồi quy, rà reference còn sót, và phát hành một gói thay đổi có thể rollback bằng code + cấu hình tương ứng.

Hoàn thành khi chỉ có một đường thực thi cho bộ DB đang giữ, nhưng vẫn giữ nguyên dữ liệu, tài nguyên và chứng cứ duyệt đã lưu. Những mục `KEEP_OR_REVIEW_SHARED` trong CSV chỉ được chuyển sang xóa khi đã bổ sung bằng chứng caller/fixture; không coi kiểm kê này là giấy phép xóa cả 345 file.
