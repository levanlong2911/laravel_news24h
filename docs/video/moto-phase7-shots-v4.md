# Phase 7 v4 — kế hoạch shot của bản dàn dựng phim (release moto-cinematic-3s-v20)

Bộ bàn giao cho dev: hợp đồng đã code trong release `moto-cinematic-3s-v20` (kế thừa v19, chỉ đổi Phase 7). Mọi giá
trị, mẫu và mã lỗi dưới đây lấy từ code và test (`tests/Unit/MotoShotsFilmTest.php`,
`tests/Feature/MotoLocationsV16FlowTest.php` — test `test_v20_…`).

**Trạng thái: đã có bàn giao Phase 7 (`moto-shots-handoff-v1`) và nhánh đọc v4 cho Reference, keyframe, prompt
ảnh/video, clip, render-scene và nguồn/draft/planner Three.js.** Các nhánh kiểm nguồn và khả năng trước API; việc đọc
được handoff không đồng nghĩa dựng đầy đủ mọi action. Module 3D giữ giới hạn profile và behavior/converter thực có
(mục 9, 11). Chưa gọi API thật để thử provider biên dịch schema, chưa seed/chuyển release của dự án thật.

## 1. Phạm vi và nghiệm thu

**Giữ nguyên**: action `spec.shots`, stage `PlanningStageName::SHOTS`, bước hàng đợi `shots`, `ShotWriterService`,
`RunPlanningStageJob`; claim/lease/reset/stream/lịch sử/token/chi phí/mã thao tác; route, nút và khung màn hình;
Phase 9/10 vẫn để AI viết prompt.

**Tên hợp đồng**

| Thứ | Giá trị |
|---|---|
| Release | `moto-cinematic-3s-v20` (extends v19); `default_release` vẫn v17, không dự án nào tự chuyển |
| Đầu vào | `moto-shots-input-v15` (`MotoShotFilmInput`) |
| Đầu ra | `moto-shots-v4`, schema `MotoShots 4.0.0`, gửi qua Structured Outputs (`spec.shots` thêm vào `structured_output.actions`) |
| Prompt | phase-7 rev 24 (`resources/ai/moto/releases/moto-cinematic-3s-v20/phase-7-rev24.md`), based_on rev 23 |
| Bộ kiểm | `moto-shots-film-check-v1` (`MotoShotsFilmCheck`) |
| Bàn giao | `moto-shots-handoff-v1` (`MotoShotFilmPlanner`), khung hình `moto-shots-frames-v1` |
| Màn hình | `MotoShotFilmPresenter` đổ vào đúng các khoá Blade cũ (mục 8) |
| Seeder | `database/seeders/data/ai_phases_moto_cinematic_3s_v20.php` |
| Mẫu | `docs/video/moto-phase7-shots-v4/{ok,partial,fail}.json` (mục 4) |
| Reference v4 | `moto-reference-film-plan-v1`, `MotoReferencePlan@3.0.0`, schema `resources/ai/moto/schemas/MotoReferenceFilmPlan.schema.json` |
| Prompt adapter | `moto-film-prompt-input-v1`: bổ sung dữ liệu native vào tác vụ Phase 9/10 hiện có |
| Quay lui | `video:moto-release-rollback`: preview mặc định, kiểm version, khôi phục release và selection snapshot trong một transaction |

**Nghiệm thu** (dữ liệu Stormtrooper đã duyệt, chép ra `tests/Fixtures/moto/stormtrooper_shots_v4_sources.json`)

| # | Tiêu chí | Trạng thái |
|---|---|---|
| 1 | 5 scene / 8 beat / 13 action / 9 use; đủ 28 part theo thứ tự thiết kế; giữ PR03 | Đạt (unit) |
| 2 | `prop:PR01` ≠ `part:P13`: `part:PR01`, `prop:P13` bị từ chối; design_ref chỉ là liên kết | Đạt (unit) |
| 3 | AC12 giữ U007/BG05 rồi U008/BG06, chạy tiếp qua cut (start → finish), không bắt đầu lại | Đạt (unit) |
| 4 | B02 giữ nguyên câu "five straight lines"; B08 giữ "reflection band" và overlay "Kitewing" | Đạt (unit) |
| 5 | B08 không bị kéo dài khỏi 1,4 s (coverage.7) | Đạt (unit) |
| 6 | 16 s ở 24 fps = 384 khung; mỗi shot ≥ 1 khung; shot nối khung liền nhau | Đạt (unit) |
| 7 | Kết quả chỉ hiện sau khi action/beat hoàn thành và luôn nằm trong ít nhất một khung | Đạt (unit) |
| 8 | Không có trạng thái nào được bịa: động cơ không khai → không bao giờ là "off"; `present` ≠ đã lắp | Đạt (unit) |
| 9 | Thiếu behavior 3D (AC03, AC04, AC12) không làm rơi action: giữ và gắn `execution_gap` | Đạt (unit) |
| 10 | Một lượt gọi API, không review, không repair; system = rev 24; schema gửi = schema PHP kiểm; input = payload PHP dựng | Đạt (feature, API giả) |
| 11 | partial / RULE FAIL / nguồn đổi (stale) không bao giờ được duyệt | Đạt (feature) |
| 12 | Có bản hợp lệ đang dùng thì lượt chạy lại chỉ là ứng viên; bản stale thì lượt mới tự duyệt | Đạt (feature) |
| 13 | Reader native đọc v4; thiếu ảnh, profile, behavior/converter báo đúng nguyên nhân trước API | Đạt (unit/feature: shot source, reference, keyframe, clip, parts detail, 3D) |
| 14 | Lượt cũ v19 và màn hình cũ không đổi | Đạt (test v18/v19 cũ vẫn qua) |
| 15 | Có mặt đọc trên cả khoảng: tham chiếu chỉ có mặt giữa shot vẫn `in_frame`; `must_show` và kết quả chỉ trong khoảng tham chiếu có mặt (PR03 đặt từ 1600 ms mà `must_show` 0–1000 ms → `state.2`) | Đạt (unit) |
| 16 | Mỗi đoạn `camera_path` ≥ 1 khung (đoạn 1 ms → `frames.2`) | Đạt (unit) |
| 17 | Đầu vào giữ đủ `seat_point`, `grip_points`, `peg_points` và mọi điều kiện của limit (`requires`, `procedures`, `governs`, `otherwise_configurations`); trích `IN:` tới các trường đó giải được | Đạt (unit) |
| 18 | Không còn lệnh `video:shots-revise` | Đạt (feature) |
| 19 | Mẫu ok/partial/fail là câu trả lời đầy đủ, qua schema và đúng verdict ghi trong doc | Đạt (unit) |
| 20 | API biên dịch được schema | **Chưa kiểm** — chờ lượt thật có duyệt. Đo cục bộ: 51 nút sau khi bung `$ref` (MotoScenes 4.0.0 đã qua API: 52) |
| 21 | Trạng thái theo thời điểm sự kiện; hai action ghi cùng state/placement/connection khi đồng thời bị từ chối | Unit `MotoShotFilmHandoffTest` |
| 22 | Context giữ đầy đủ nguồn/catalóg/execution; handoff có role, appearance, môi trường, pins và sai số frame | Unit `MotoShotFilmHandoffTest` |
| 23 | Overlay “Kitewing” hiện đúng vùng chữ 0–1400 ms; tên người/đạo cụ được giải từ nguồn | Unit presenter và Blade hiện có |
| 24 | Prompt native giữ opening/later riêng; clip dùng 1400 ms của B08, không kế thừa 3000 ms | Unit `MotoShotFilmConsumersTest` |
| 25 | Rollback preview không ghi; version cũ bị từ chối; apply khôi phục release và selection đã snapshot | Feature `test_v20_rollback_…` |

## 2. Chuỗi nguồn (không bao giờ lấy "lượt thành công mới nhất")

`MotoShots::filmInputs()` đọc theo đúng thứ tự, mỗi bước khớp pin của bước trước, sai là dừng trước khi tạo lượt:

1. Lựa chọn scene đang dùng qua `SceneSourceService::approvedHandoff()` — phải là `moto-scenes-v4` + handoff
   `moto-scenes-handoff-v1`.
2. `metadata.source` và `metadata.context` của chính lượt scene đó.
3. Kịch bản qua `ScriptSourceService::approvedForScenes()`: token phải bằng `source.script` của lượt scene, định dạng
   `moto-script-v4`.
4. Thiết kế qua `MotoScenes::filmDesign()` (đọc `MotoDesign::decodedRows` như lượt scene): pin phải bằng `source.design`.
5. Chữ địa điểm qua `LocationSourceService::approvedText()`: `stage_id` + `content_hash` phải bằng `source.locations`,
   định dạng `moto-locations-v6`, giải bằng `MotoLocationPlanner::compactData()`.
6. Catalog thao tác lấy từ `context.operations` của lượt scene; version phải bằng pin; nếu sha256 release bằng pin thì
   nội dung phải bằng nhau.
7. Tỉ lệ khung từ payload lượt scene (`variables.aspect_ratio`); fps từ profile đầu ra của chính sách phim
   (`MotoFilmPlanService::contract()['profile']`, Stormtrooper: `moto-portrait-1080p30-v1`, 30 fps).

Lượt shot ghim `source = {scenes: token, operations: {version, sha256}, film_profile: {id, fps, hash}}`;
`context.sources` giữ thêm pins trực tiếp script/design/location để dựng handoff. Nguồn cũ
(`sourceProblem`) khi token scene đang dùng khác pin hoặc profile đổi.

## 3. Đầu vào `moto-shots-input-v15`

Giá trị chép nguyên văn từ nguồn; PHP chỉ cộng thời điểm phim từ độ dài beat đã duyệt.

| Khoá | Nội dung |
|---|---|
| `film` | `aspect_ratio`, `fps`, `total_ms`, `music_brief` |
| `story` | `selected_idea_id, main_idea, logline, hero_beat, final_payoff` |
| `beats` | `id, start_ms, end_ms` + mọi trường đã duyệt: `act, duration_ms, purpose, visual_intent, action, result, character_ids, part_refs, feature_refs, transition_intent, sound_intent, overlay_text` |
| `characters` / `roles` | `id, role_id, description` / `id, name, description` (vai của thiết kế) |
| `scene_plan` | `uses`, `props` (`id, name, kind, design_ref, evidence_ref, basis`), `scenes` (beats, thời gian, staging, transition, placements, states, connections, assumptions, action_ids, conflicts), `actions` (scene, beats, operation, actor_refs, subject_refs, roles, use_ids, hand, start/end_condition, result, evidence_refs) |
| `design` | motorcycle (10 trường), parts (14), features, connections, systems, identity_rules, `rider_interface` (9: `rider, seat_point, grip_points, peg_points, riding_position, contact_points, controls_use, passenger, clearances`), `operational_limits` (11: `id, feature, applies_to, conditions, requires, procedures, governs, otherwise, otherwise_configurations, static_display, basis`) |
| `locations` | nơi quay, kiến trúc, zone, object (`object:LOC01/O02`) |
| `backgrounds` | khung nhìn, điều kiện, `visible_objects`, `set_state`, `avoid` |
| `location_continuity` | như chữ địa điểm |
| `operations` | `version`, `vocabulary`, `parent_relations`, và chỉ các operation dùng tới: `id, description, actor_kinds, actor_role, actor_count, staging_roles, detail_unknown_allowed` — không gửi phần thực thi |
| `evidence` | bảng dẫn chứng của lượt scene: `{id, path, value}` (`SRC_…`) |

Ngữ cảnh kiểm giữ `originals` (toàn bộ script/design/location/scene handoff), `indexes` (kể cả role, scene, action,
use, beat, evidence), catalog `operations`, `executions` theo AC, `plate_objects` (base + `set_state`, kèm `basis`),
`execution_gaps` và `check_policy`. `sources` giữ pins trực tiếp scene/script/design/location, operation và profile.
Writer thêm `contract_pins` của prompt/schema/bundle. Không đưa catalog thực thi, engineering notes hay model-sheet
prompt vào payload lập shot. Mô tả role cần quay vẫn được gửi.

**Dạng tham chiếu**: `vehicle`, `character:CH01`, `part:P13`, `prop:PR01`, `object:LOC01/O02`; camera nhắm thêm được
`location:LOC01`, `zone:LOC01/Z01`, `feature:F1`; kết quả: `action:AC02:result`, `beat:B02:result`; dẫn chứng: `SRC_…`
hoặc `IN:<đường dẫn>` (bản ghi trong list gọi bằng id, ví dụ `IN:design.parts.P13.surfaces`,
`IN:design.operational_limits.L01.requires`, `IN:design.rider_interface.seat_point`; không trỏ vào `evidence`).

**Bung phụ thuộc** (`MotoShotFilmInput::dependencies`, BFS có tập đã thăm): anchor của placement và vật đặt lên tham
chiếu theo quan hệ cha; cha/con của connection change; `design_ref` của prop (liên kết, không đồng nhất); part của
feature; mọi part `present` của vehicle; part cha, connection thiết kế, màu, cấu hình, đèn, giới hạn vận hành. Tham
chiếu không trỏ tới bản ghi nào: dừng dựng đầu vào (`requireResolved`) hoặc lỗi `source.2` khi kiểm.

## 4. Đầu ra `moto-shots-v4` (`MotoShots 4.0.0`)

Gốc: `format` (const `moto-shots-v4`), `status` (`ok | partial | fail`), `data {shots, conflicts}`, `flags`. Mọi object
đóng khoá, mọi trường bắt buộc, **không trường nào nhận null**, không `pattern/min/max/uniqueItems/oneOf/anyOf` — giới
hạn dưới đây do PHP kiểm (mã lỗi trong ngoặc). Schema chỉ chứa quyết định của AI; khung hình, tiến độ, trạng thái, phụ
thuộc do PHP tính. Bảng hàng gọn: mỗi hàng là list chuỗi đúng số ô, ms viết bằng chữ số, tính từ đầu shot, khoảng
`[start, end)` có ít nhất một khung ở `film.fps` (`frames.2`).

**Từ điển trường của một shot**

| Trường | Kiểu | Rỗng được? | Giới hạn | Đơn vị |
|---|---|---|---|---|
| `id` | chuỗi | không | `SCxx_SHyy` của scene, SH01 liên tiếp, không trùng (ids.2/3/5) | — |
| `scene` | chuỗi | không | id scene của `scene_plan` (ids.4) | — |
| `start_ms`, `end_ms` | số nguyên | — | 0 ≤ start < end ≤ độ dài scene; shot nối liền, phủ kín scene (timeline.1/5); ≥ 1 khung (frames.1) | ms từ đầu scene |
| `purpose` | chuỗi | không (relations.9) | — | — |
| `use_spans` | hàng `use_id, start_ms, end_ms` | không | use của scene; phủ kín shot không hở không chồng (timeline.3); một location (relations.1) | ms |
| `action_spans` | hàng `action_id, phase, start_ms, end_ms, use_ids` | được (shot không có action) | phase `whole/start/continue/finish`; use_ids cách dấu cách, nằm trong use_spans (relations.2, timeline.4); chuỗi phase trên shot liền nhau (progress.1–5) | ms |
| `in_frame` | list chuỗi | được | `vehicle/character/part/prop/object` có trong đầu vào, object của location shot, mỗi cái một lần (relations.3–5); có mặt ở location shot lúc nào đó trong shot (state.1) | — |
| `off_frame` | hàng `ref, effect` | được | không nằm trong in_frame, effect có chữ (relations.6) | — |
| `must_show` | hàng `ref, start_ms, end_ms, detail` | được | ref của in_frame, detail có chữ (relations.8); có mặt suốt khoảng (state.2) | ms |
| `camera` | đúng 1 hàng `target_ref, scale, lens_mm, height_m, distance_m, azimuth_deg, elevation_deg` | không | target thuộc in_frame/location/zone/feature (camera.1); scale `extreme_wide/wide/medium/close/macro` (camera.2); lens 8–400, height 0–150, distance 0,05–500, azimuth 0–359,99 hoặc `""` khi target không gắn xe, elevation −90–90 (camera.3) | mm, m, m, độ, độ |
| `camera_path` | hàng `id, start_ms, end_ms, move, framing, look_at_ref, description` | không | SEG01… liền nhau từ 0 tới độ dài shot (camera.4/6); move `static/push/pull/slide/pan/tilt/orbit/crane/track/drone`, framing như scale, description có chữ (camera.5); mỗi đoạn ≥ 1 khung (frames.2) | ms |
| `composition` | đúng 1 hàng `primary_focus, foreground, background, spatial_relationship, depth_and_framing` | primary_focus không | — | — |
| `first_frame`, `end_frame` | chuỗi | không (relations.9) | — | — |
| `results` | hàng `source_refs, at_ms, until_ms, must_show_refs` | được | source_refs cách dấu cách `action:ACxx:result`/`beat:Bxx:result` của scene (results.1); at ≥ lúc hoàn thành (results.4); must_show_refs thuộc in_frame (results.2), có mặt suốt khoảng (state.3); mỗi kết quả hiện ít nhất một lần (results.3) | ms |
| `transition_in` | đúng 1 hàng `from_shot, kind, intent` | — | shot đầu: `"", opening`; shot đầu scene: shot trước + kiểu transition của scene; còn lại `continuous` (relations.10) | — |
| `assumptions` | list chuỗi | được | — | — |
| `evidence_refs` | list chuỗi | được | `SRC_…` có trong `evidence` hoặc `IN:<đường dẫn>` có giá trị (source.1) | — |

Gốc: `data.conflicts` là hàng `shot, ref, blocking, evidence_ref, note` (shot/ref có thật hoặc `""`, blocking
`"true"/"false"`, conflicts.1); `status` `ok` khi không còn xung đột chặn, `partial` khi còn (status.1), `fail` khi không
có kế hoạch dùng được; `flags` list chuỗi, chỉ có nội dung khi `fail`.

**Mẫu đầy đủ** (một shot một dòng; test `test_the_samples_of_the_handoff_doc_…` chứng minh từng file qua schema và đúng
verdict):

| File | Nội dung | Kết quả kiểm |
|---|---|---|
| [ok.json](moto-phase7-shots-v4/ok.json) | đúng câu trả lời của bộ sinh test cho fixture Stormtrooper: 9 shot, AC12 start→finish qua cut | PASS · ok · dùng được → tự duyệt RULE khi chưa có kế hoạch đang dùng |
| [partial.json](moto-phase7-shots-v4/partial.json) | đủ 9 shot của mẫu ok + một xung đột chặn ở SC05_SH03 | PASS · partial → lưu để xem, không bao giờ được duyệt (`heldByStatus`) |
| [fail.json](moto-phase7-shots-v4/fail.json) | tình huống giả định đầu vào thiếu nền; không shot, lý do ở `flags` | FAIL |

## 5. Bộ kiểm `moto-shots-film-check-v1`

Hàng gọn giải chặt: sai số ô, ô không phải chuỗi, bảng một hàng có số hàng khác 1 → FAIL, không sửa. `format` khác →
UNSCORED. `status: fail` → FAIL. Mỗi lỗi là `Finding::blocking` với `code, subject, path, expected, actual`; có lỗi là
FAIL. Không chấm nội dung (`judge: not_run`).

| Nhóm | Mã | Bắt lỗi |
|---|---|---|
| ids | 1–6 | quá `shots_max` (15); id không `SCxx_SHyy` của scene; trùng; scene lạ; số thứ tự trong scene; thứ tự shot |
| timeline | 1–5 | shot không nối liền 0 → duration của scene; span ngoài shot; use_spans không phủ kín shot; action ngoài span của use nó nêu; scene không phủ đủ |
| frames | 1–2 | shot không có khung nào; khoảng con (span, must_show, kết quả, đoạn camera_path) không có khung nào ở fps của phim |
| coverage | 1–9 | scene không shot; use/action của scene khác; use không được chiếu; use chiếu đứt đoạn; sai thứ tự sequence; use của beat không phủ đúng cửa sổ beat; action không chiếu; action thiếu use |
| relations | 1–10 | hai location trong một shot; use_ids của action; in_frame lạ/object của location khác/trùng; off_frame; actor/subject không trong in hay off frame; must_show; thiếu purpose/composition/first/end frame; transition_in (opening, kiểu của scene, cut/match_cut/continuous) |
| progress | 1–5 | hai span một action trong shot; phase lạ; start/continue/finish sai vị trí; chuỗi không phải whole hoặc start→continue…→finish trên shot liền nhau (bắt đầu lại); action không bắt đầu theo thứ tự `action_ids` |
| resources | 1–2 | hai action chồng thời gian dùng chung actor/subject hoặc ghi cùng state/placement/connection |
| results | 1–4 | tham chiếu kết quả sai dạng/scene; thiếu source/must_show hoặc must_show ngoài khung; kết quả không bao giờ hiện; hiện trước khi hoàn thành |
| camera | 1–6 | target/look_at không hợp lệ; scale; số ngoài khoảng (azimuth "" chỉ khi target không gắn xe); SEG không liền; move/framing/description; path không phủ shot |
| state | 1–5 | có mặt theo khoảng; detach sai cha đang gắn; vòng cha–con trong placements/connections tại thời điểm sự kiện |
| source | 1–2 | dẫn chứng không có trong đầu vào; phụ thuộc không trỏ tới bản ghi |
| conflicts / status | 1 / 1 | hàng xung đột sai; `ok` mà còn chặn, `partial` mà không chặn |

**Có mặt theo khoảng** (`state.1–3`): bộ kiểm đọc `MotoShotFilmPlanner::stateAt` ở đầu khoảng và ở mọi mốc bắt đầu/kết
thúc action nằm trong khoảng — giữa hai mốc placements không đổi. Vắng mặt = `presence: absent`, hoặc location đã biết
khác location của shot; location chưa biết không tính là vắng.

## 6. Bàn giao `moto-shots-handoff-v1`

Dựng từ câu trả lời đã lưu + đầu vào đã ghim; không đọc render, ảnh hay registry nên cùng một lượt luôn ra cùng một
bản (hash ổn định cả sau khi lưu JSON: số nguyên của camera là int).

- Khung hình: `boundary_frame = floor(t_ms × fps / 1000 + 0.5)` trên thời gian phim cộng dồn; khoảng `[start, end)` gồm
  khung từ biên đầu tới biên cuối. Sai số mỗi biên lưu chính xác bằng phân số ms
  `(frame × 1000 − source_ms × fps) / fps`; không sửa source ms để làm kiểm vượt qua.
- Gốc: `version, format, status, frame_policy, film {aspect_ratio, fps, total_ms, total_frames, music_brief}, sources,
  versions` (input/check/planner/frame/prompt/schema), `content` (nội dung semantic đã ghim), `execution_catalog`,
  shots, coverage, ledger, conflicts, blocking, execution_gaps, flags, unresolved`.
- Mỗi shot: `timeline` (ms của scene, ms phim, khung), `location`, `uses` (nền, zone, khung), `actions` (phase,
  `progress_start/end_ms`, `duration_ms`, `starts`, `completes`, `execution_gap`, khung), `in_frame`, `off_frame`,
  `must_show`, `camera` + `path`, `composition`, `first_frame`, `end_frame`, `results` (chữ kết quả chép từ scene plan
  và kịch bản, khung), `transition_in`, `states {before, after, changes}`, `appearance` (phụ thuộc đã bung),
  `environment` (hồ sơ location, plate gốc, object state và continuity), `sound`, `overlay` theo use/beat với khoảng ms,
  `evidence` (đã giải), `assumptions`. `appearance` giải cả bản ghi cần dùng, không chỉ danh sách ref.
- Ledger giữ operation/roles/actor/subject/hand/conditions/result/execution; các segment theo shot, khoảng trên đồng
  hồ action chung, before/after và frame mapping. Coverage có SC/B/AC/U/BG và các span liên quan.
- Trạng thái (`MotoShotFilmPlanner::stateAt`) áp dụng **theo thời điểm sự kiện**. Cùng biên: completion trước before
  của action kế tiếp; thứ tự ổn định theo nguồn. Action đang chạy là cursor, không nhận state hoàn tất sớm. Khoá chưa
  khai vẫn chưa biết. Ví dụ AC02 kết thúc 1000 ms, AC01 kết thúc 1600 ms: state cuối theo AC01, không theo thứ tự ID.
- Tách kế hoạch hợp lệ, đủ tài nguyên tham chiếu, khả năng thực thi và điều kiện render. `resources` đọc assets hiện
  hành ngoài hash handoff; đủ ảnh không được coi là dựng đủ hành động.

## 7. Duyệt

- Tự duyệt RULE (`basis: rule_pass`, `reviewer_id` rỗng) chỉ khi: status `ok` **và** RULE PASS **và** nguồn còn đúng
  **và** bản dẫn xuất tính lại khớp bản đã lưu **và** không còn xung đột chặn **và** dự án chưa có kế hoạch shot hợp lệ
  đang dùng.
- `keepsPlanInUse` đọc qua `approvedHandoff()` (đọc được v4). Bản đã duyệt nhưng lưu theo định dạng khác định dạng của
  release hiện tại không bị coi là "chưa có kế hoạch": lượt mới chỉ là ứng viên. Bản stale thì không còn hợp lệ: lượt
  mới qua kiểm được tự duyệt.
- Ứng viên được người duyệt bằng nút cũ trên màn hình (`approvable`).

Kế hoạch shot không hỗ trợ sửa tay.

## 8. Màn hình: khoá Blade ← bàn giao

`MotoShotFilmPresenter::panel()` trả `{format, film: true, shots, omissions: []}`; mỗi hàng shot:

| Khoá Blade | Lấy từ bàn giao |
|---|---|
| `film` | `true` — Blade bỏ dòng trạng thái chế tạo, dòng Render và dòng vận hành |
| `id`, `scene`, `purpose`, `composition`, `first_frame`, `end_frame`, `assumptions` | chép nguyên |
| `tl_in_ms`, `tl_out_ms` | `timeline.film_start_ms`, `timeline.film_end_ms` |
| `camera.target` | target, scale, lens/height/distance/azimuth/elevation có đơn vị, khung `start–end (count)` |
| `camera.path[]` | `start_ms, end_ms`, `move` = `SEGxx move`, `framing`, `description`, `look_at` |
| `parts_named[]` | ref + tên nguồn; in_frame/off_frame/must_show và cách xuất hiện |
| `people[]` | tham chiếu `character:` + tên role/description đã giải |
| `event_progress[]` | mỗi action: `event_id` = AC nguồn, phase + tiến độ, `step_ids` = U nguồn; không tạo EV mới |
| `action_timeline[]` | `start_ms, end_ms`, `action` = id + operation + phase + khung, `result` = hoàn thành / tiếp ở shot sau |
| `result` | mỗi kết quả: source_refs, ms, khung, must_show_refs, chữ kết quả |
| `continuity.changes` / `.carries` | thay đổi trạng thái trong shot / trạng thái khi hết shot (placement, state, connection, action đang chạy) |
| `environment` | `mode` background/unplated; `background` = use, nền, zone, ms; `request` null |
| `transition_in.kind` | kind + "từ <shot>" + intent |
| `links.motif` | "dẫn chứng …" (id đã giải) |
| `cards[]` | `overlay` nguồn, chữ và khoảng ms trong shot; không áp mức 1,5 giây |
| `omitted_before`, `coverage_spans`, `work_items`, `camera.target_part`, `links.match_from/repeat_reason` | rỗng/null; không bịa work/checkpoint để vừa template |
| (mức panel) `readiness` | kiểm ảnh nền, model sheet, part reference, master người, keyframe tiếp diễn và file hiện hành; ready/waiting_background/waiting_reference |

Modal ghi đúng việc tự duyệt bản đầu tiên đạt kiểm, giữ bản đang dùng khi tạo lại. Route/nút/bố cục và chuyển tới
Reference giữ nguyên; Reference đã có reader v4. Tham số stage dùng kiểm readiness chỉ là dữ liệu đọc, không lưu vào handoff.

## 9. Ma trận consumer

| Consumer | Định dạng hỗ trợ | Dữ liệu cần | Đọc bàn giao thế nào | Điều kiện chặn với v4 | Test |
|---|---|---|---|---|---|
| Màn hình shot (`ShotWriterService::panel`) | v1, v3, v4 | kế hoạch, check, selection | `inspect` + `approvedHandoff` → presenter | không chặn: hiện qua presenter | feature v20 (GET trang scene) |
| Lượt chạy lại Phase 7 (`keepsPlanInUse`) | mọi định dạng | bản đang dùng còn hợp lệ? | `approvedHandoff` | không chặn: bản hợp lệ giữ chỗ | feature v20 |
| Reference nhân vật (`MotoCharacterReferenceService::source`) | v1/v3/v4 | người theo shot và mô tả đã ghim | native `character:` → identity master, không đoán view | thiếu master/ảnh thì chờ đúng tài nguyên | unit consumers + feature v20 |
| Keyframe / prompt keyframe (`MotoKeyframeSourceService`, `MotoKeyframePrompt`, writer) | v1/v3/v4 | opening states/cursor, camera, appearance, môi trường; kết quả tương lai riêng | `MotoShotFilmPrompt::keyframe`, work rỗng | thiếu ảnh, file/hash/approval hoặc prompt stale thì chặn trước API | unit consumers + feature v20 |
| Prompt clip / clip (`MotoClipSourceService`, `MotoClipPrompt`, writer/builder) | v1/v3/v4 | action/result/camera/state/overlay, nguồn thực gửi | native timing + image/video roles; provider duration do code chọn | thiếu nguồn/chế độ không hợp lệ; layout_only cần xác nhận và giữ danh sách chưa thực hiện | unit consumers + feature v20 |
| Parts detail (`PartsDetailService::preview`, `MotoReferencePlanner`) | v1/v3/v4 | part được quay rõ, placement, hình học thiết kế | schema Reference film riêng; không gán build state/checkpoint | model sheet/reference chưa duyệt; không suy trạng thái đã lắp từ ảnh thiết kế | unit schema + feature v20 |
| 3D (`Video3DSourceService`, film source/adapter, draft/execution/planner) | v1/v3/v4 | model đã bound, ledger/roles, clocks, states, môi trường, pins | giữ native source, biên frame; STEP chỉ là mã runtime, AC nguồn giữ riêng | profile khác 24 FPS/9:16, thiếu model/geometry/profile/converter/behavior; continuation chưa hỗ trợ thì chặn full | unit consumers + feature v20 |
| `ShotRenderPlanService` | v1/v3/v4 | kế hoạch đã duyệt | duration từ native timeline, fingerprint shot, source pins | shot không thuộc selection | feature v20: đúng source duration, ensure idempotent |
| `Video3DTimelineService` | v1/v3/v4 | shot spans, output frames, exports | native source ms và frame allocation, kiểm số frame từng export | profile/nguồn/export frame không khớp | unit frame mapping; chưa render timeline native thật |
| `VideoMotoShotCoverage` | ngữ cảnh COVERAGE cũ | công cụ kiểm legacy | không chuyển nghĩa v4 thành COVERAGE | từ chối hợp đồng khác | không phải bước tạo shot |
| `MotoFilmSourceService` (composer Phase 11) | hợp đồng film legacy | timeline, âm thanh, overlay để ghép phim | v4 từ chối rõ trước render có phí | composer native chưa triển khai | giới hạn ngoài adapter Phase 7/9/10 |

`ShotSourceService::approvedSource()` đọc v4 sau khi kiểm duyệt, nguồn, RULE và tính lại handoff/hash. Các consumer kiểm
tài nguyên và khả năng riêng; không còn một chặn format chung cho toàn bộ downstream. Đọc được source không có
nghĩa đã render thành công; chưa có bằng chứng API thật hoặc video native toàn phim trong đợt kiểm cục bộ này.

## 10. Phát hành và quay lui

- Phát hành theo quy trình dữ liệu prompt: dump → diễn tập → `prompt:diff` → `php artisan db:seed --class=AiPhaseSeeder`
  (thêm `MotoShots 4.0.0` id `5e97b50e-555e-41ef-8d82-717d887f0e93` và phase-7 rev 24 id
  `7ff7b260-ce61-42aa-b6c2-3d8af6c2f9cd`, prompt sha256
  `5b0475bbc6a295a1d49093cf0eb636687dfe3069f8a362a9c387e291048cc65b`). Revision đã seed
  không sửa nữa.
- Chuyển dự án: `php artisan video:moto-release <project> --to=moto-cinematic-3s-v20 --reason=… --apply` (lệnh có sẵn,
  chỉ chuyển khi Phase 7 chưa có lựa chọn hay lượt đang chạy). Không gọi model.
- Khi chuyển v19 → v20, `MotoPipelineRelease::record()` lưu `selection_snapshot.shots` trước chuyển. Không suy lại
  lựa chọn từ lượt succeeded mới nhất. Lệnh chuyển vốn chỉ cho dự án chưa có shot selection, nên snapshot hợp lệ
  của luồng này thường là null.
- Preview quay lui: `php artisan video:moto-release-rollback <project> --to=moto-cinematic-3s-v19
  --expected-shot-version=N --reason="…"`. Xem release và stage sẽ khôi phục. Chưa ghi gì.
- Apply cùng lệnh với `--apply`: giữ project lock, kiểm selection version và không có lượt chờ/chạy; kiểm hợp đồng
  v19 sẵn sàng; khôi phục release **và snapshot selection** cùng transaction. Selection không null tăng version và
  phải qua reader; thất bại thì rollback transaction. Append lịch sử, giữ mọi stage/approval/ảnh/video/chi phí.
- Không có snapshot, đã đổi version, sai cặp v19/v20 hoặc đang chạy thì từ chối. History cũ chưa lưu snapshot
  không được tự đoán. Không thực hiện các lệnh seed/chuyển/quay lui trên dự án thật trong đợt code/test này.

## 11. Thiếu hụt còn lại cho 3D

- Ba action chưa có năng lực thực thi: AC03 `machine_groove` (`mapped_mechanism_limited`), AC04 `fit_part`
  (`mapped_unverified`), AC12 `ride_through` (`no_behavior`) — giữ trong kế hoạch với `execution_gap`.
- Không tự làm prop profile bằng model part mà prop tham khảo. Thiếu profile/converter cho prop/object thì chặn
  khả năng full theo ref cụ thể. Action chia nhiều shot giữ common clock, nhưng behavior chưa biết tiếp diễn phải
  báo thiếu; không chạy lại behavior từ đầu. Không bao gồm viết hết behavior/converter còn thiếu.
- Camera PHP kiểm số/tham chiếu; feature/zone chưa có binding 3D thì chặn và giữ ref nguồn, không thay thành tâm
  địa điểm. Module 3D còn phải giải geometry/rig/contact/va chạm. Reader/draft có dữ liệu native
  không thay thế bằng chứng dựng thực tế. Kiểm unit recognition không được báo thành full render.
- Stormtrooper dùng 30 FPS; 3D hiện chỉ hỗ trợ 24 FPS, 1080×1920. Trả lỗi profile, không đổi FPS/crop/source duration.
- `engine` chưa khai giữ null trong native source. Renderer cần fallback off thì ghi riêng `renderer_defaults` và
  assumptions với basis `runtime_only`, không ghi lại thành sự thật của kịch bản.
- Readiness kiểm tài nguyên hiện hành và file; nguồn được hash/đối chiếu lại trước khi thực gửi. Cần render thật và
  kiểm hình/video riêng khi môi trường/nguồn đã sẵn sàng. Phase 11 composer native vẫn chưa hỗ trợ.

## 12. Bằng chứng kiểm cục bộ và trạng thái phát hành

- Bộ hồi quy gồm `MotoShotsFilmTest`, `MotoShotFilmHandoffTest`, `MotoShotFilmConsumersTest`, schema/request
  Structured Outputs, hai bộ seek-check 3D, toàn bộ `MotoLocationsV16FlowTest` (cả nhánh v18/v19) và
  `AiPhaseSeederTest`: 87 tests, 1968 assertions; 2 tests seeder legacy bỏ qua vì release package ngoài Git không có
  trong workspace. Sau bổ sung test tool dùng chung, vòng placement/attachment và camera chưa bound, chạy lại
  ba bộ unit Phase 7: 22 tests, 823 assertions, đều qua. Không gọi API thật.
- PHP lint qua 37 file của phạm vi thay đổi; Pint qua 12 file mới/bộ kiểm native. `git diff --check` không có lỗi
  whitespace. GET Reference, Keyframes, Render video và Scene qua trong feature test, dùng nguồn fixture và API giả.
- Project Stormtrooper `a35cf7dc-45c6-4685-b247-4453bcf7ec38` được kiểm **chỉ đọc**: vẫn ở v19, chưa chọn shot,
  `can_run=false`. Panel báo rev23 chưa yêu cầu output mà nhánh cũ cần. Kiểm resolver trên bản sao project đặt v20
  cho thấy prompt/input v15 của release chưa seed. Không ghi thay đổi release/selection của project thật.
- Nghiệm thu code và nghiệm thu phát hành là hai việc khác nhau: cần publish/seed đúng hợp đồng, chọn dự án kiểm thử
  và giải quyết giới hạn nguồn/profile trước khi nghiệm thu API hoặc render thực tế. Không coi test local là bằng
  chứng provider đã biên dịch schema hay 3D đã thực hiện mọi hành động.
