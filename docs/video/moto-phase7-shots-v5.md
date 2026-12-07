# Phase 7 v5 — lịch use/action khai một lần (release moto-cinematic-3s-v21)

Bản triển khai của "Final Phase 7 — bản hợp nhất". Mọi giá trị dưới đây lấy từ code và test
(`tests/Unit/MotoShotsCompactTest.php`, `tests/Feature/MotoLocationsV16FlowTest.php` — test `test_v21_…`).

**Trạng thái: đã code và kiểm cục bộ + API giả. Chưa seed DB thật, chưa chuyển dự án thật, chưa gọi API thật —
provider chưa xác nhận biên dịch được schema, chất lượng quay của AI chưa được đo.** Các hợp đồng v20 (rev24,
MotoShots 4.0.0, input v15) giữ nguyên, không bị ghi đè.

## 1. Tên hợp đồng

| Thành phần | Giá trị |
|---|---|
| Release | `moto-cinematic-3s-v21`, kế thừa v20, chỉ đổi Phase 7; `default_release` vẫn v17 |
| Input gửi AI | `moto-shots-input-v16` (`MotoShotFilmInput::buildCompact()` / `project()`) |
| Câu trả lời của AI | `moto-shots-v5`, schema `MotoShots 5.0.0` (`resources/ai/moto/releases/moto-cinematic-3s-v21/`) |
| Prompt | phase-7 revision 25 (`phase-7-rev25.md`, 3.722 byte, LF, không BOM), based_on rev24 |
| Bộ giải | `moto-shots-compact-codec-v1` (`MotoShotsCompactCodec`) |
| Bộ kiểm lịch | `moto-shots-schedule-check-v1` (`MotoShotsScheduleCheck`) |
| Cấu trúc nội bộ | cấu trúc shot của `moto-shots-v4`, kiểm bằng `moto-shots-film-check-v1` |
| Handoff | `moto-shots-handoff-v1` (`MotoShotFilmPlanner`), khung hình `moto-shots-frames-v1` |
| Trạng thái theo khung | `moto-shots-frame-state-v1` (`MotoShotFilmPlanner::stateAtFrame()`) |
| Nguồn truy vết | `moto-shots-provenance-v1` (trong context của lượt) |
| Input Three.js | `moto-3d-film-input-v2` (`Moto3DFilmShotSource`), hợp đồng `resources/ai/moto/schemas/Moto3DFilmInput-2.0.0.schema.json` |
| Seeder | `database/seeders/data/ai_phases_moto_cinematic_3s_v21.php` |
| Mẫu | `docs/video/moto-phase7-shots-v5/{ok,partial,fail}.json`, `3d-input-{ready,missing}.json` |

```text
raw_response → document v5 (kiểm MotoShots 5.0.0)
             → MotoShotsCompactCodec::decode (giải chặt)
             → MotoShotsScheduleCheck (lịch use / action / shot)
             → MotoShotsCompactCodec::canonical (cấu trúc shot v4)
             → MotoShotsFilmCheck (nghiệp vụ) → MotoShotFilmPlanner (handoff)
             → Reference / keyframe / clip / Three.js
```

Lượt lưu giữ nguyên JSON v5 (`output_json.document`, `format`, `wire_format` = `moto-shots-v5`, `raw_response`,
`content_hash`). Context ghim: `format`, `wire_format`, `input_format`, `codec_version`, `schedule_check_version`,
`canonical_format`, `planner_version`, `frame_policy_version`, `frame_state_version`, `prompt_hash`, `schema_hash`,
`contract_pins`, `provenance`. Kết quả kiểm có `derivable` và `canonical {format, codec_version,
schedule_check_version, hash}`; khi bộ giải hoặc bộ kiểm lịch từ chối thì `derivable=false`, `canonical=null`,
`derived=null` — lịch sai không bao giờ vào planner (`ScriptEvaluation`).

## 2. Input v16

Khoá theo thứ tự gửi: `input_format, policy, film, story, beats, characters, roles, scene_plan, design, locations,
backgrounds, location_continuity, operations, source_facts`. So với v15: bỏ danh mục `evidence`, thêm `policy` và
`source_facts`; mười nhóm còn lại gửi nguyên như v15 (không cắt part nào).

- `policy`: `{shots_max, concurrency: {default: "sequential", allowed_pairs: []}}`. `allowed_pairs` chỉ lấy từ bằng
  chứng máy đọc được của nguồn đã duyệt; nguồn hiện không có nên luôn rỗng.
- Evidence: toàn bộ chỉ mục gốc nằm trong `context.provenance.evidence` (`id → {path, value, ref}`). Với mỗi mục,
  PHP tìm trường của payload chứa đúng giá trị (so `===`), kể cả khi đường dẫn đã đổi (`uses.*` →
  `scene_plan.uses.*`), và ghi `ref = IN:<path>`; giá trị không nhóm nào giữ thì vào `source_facts` (`{id, path,
  value}`, `ref = IN:source_facts.<id>.value`). Sau khi chiếu, mọi `ref` được giải lại và so với giá trị gốc.
- Mọi `SRC_*` trong `scene_plan` (action, prop, transition, placement, state, connection) đổi thành `IN:` đã xác
  minh; `SRC_*` không có trong chỉ mục → dừng trước API.
- AI trích `IN:<đường dẫn nhìn thấy>`; `SRC_*` không còn giải được trong payload v16.

Đo trên dữ liệu Stormtrooper thật (chỉ đọc): payload 122.530 → 89.097 byte, 3 `source_facts`, 241 id truy vết.

## 3. Câu trả lời v5

Root: `format`, `status`, `data {uses, actions, shots, conflicts}`, `flags`. Mỗi shot 15 trường: `id, end_ms,
purpose, in_frame, off_frame, must_show, camera, camera_path, composition, first_frame, end_frame, results, cut,
assumptions, evidence_refs`.

| Bảng | Ô (đều là chuỗi) |
|---|---|
| `data.uses` | `use_id, end_ms` |
| `data.actions` | `action_id, start_ms, end_ms` |
| `off_frame` | `ref, effect` |
| `must_show` | `ref, start_ms, end_ms, detail` |
| `camera` (một hàng) | `target_ref, scale, lens_mm, height_m, distance_m, azimuth_deg, elevation_deg` |
| `camera_path` | `end_ms, move, framing, look_at_ref, description` |
| `composition` (một hàng) | `primary_focus, foreground, background, spatial_relationship, depth_and_framing` |
| `results` | `source_refs, at_ms, until_ms, must_show_refs` |
| `cut` (một hàng) | `kind, intent` |
| `conflicts` | `shot, ref, blocking, evidence_ref, note` |

**Mọi thời gian là mili-giây tuyệt đối trên phim.** `shot.end_ms` là số nguyên JSON; ô thời gian chỉ nhận `0` hoặc
số nguyên dương không có số 0 ở đầu, tối đa 9 chữ số (`"1600ms"`, `"1.6s"`, `"1e3"`, `" 1600"`, `"+1600"`, `"01"`
và chuỗi có xuống dòng ở cuối như `"1600\n"` bị từ chối, không ép kiểu; số camera và id shot cũng được neo tới ký
tự cuối cùng). Khoảng `[start, end)`, mỗi khoảng ≥ 1 khung theo `frame(t) = floor(t × fps / 1000 +
0.5)`.

AI khai: lịch use, lịch action, chỗ cắt, mục đích, trong/ngoài khung, must_show, camera mở đầu (mục tiêu riêng),
đường máy kèm mô tả, composition, khung đầu, khung cuối, khoảng đọc kết quả và đối tượng đọc, cut kèm intent, dẫn
chứng. PHP suy ra: scene, đầu shot, đầu use, giao use/action với shot, phase, `use_ids`, tiến độ, id và điểm đầu
đoạn camera, `from_shot`, transition của shot đầu scene (chép từ nguồn), trạng thái, khung hình.

## 4. Mã lỗi

`MotoShotsCompactCodec.*`: `rows.1` (không phải mảng hàng), `rows.2` (bảng một hàng), `rows.3` (số ô / kiểu ô),
`time.1` (ô thời gian), `time.2` (`end_ms` của shot), `number.1` (số camera), `text.1` (mô tả trống hoặc `"-"`),
`strings.1` (mảng chuỗi).

`MotoShotsScheduleCheck.*`: `uses.1` lạ/trùng, `uses.2` thiếu, `uses.3` sai thứ tự, `uses.4` không có khung,
`uses.5` không phủ đúng beat; `actions.1` lạ/trùng, `actions.2` thiếu, `actions.3` không có khung, `actions.4` ra
ngoài use của nó, `actions.5` không chạm đủ use, `actions.6` sai thứ tự bắt đầu, `actions.7` chồng nhau không có
quyền; `shots.1` id/scene, `shots.2` thứ tự/đánh số, `shots.3` kết thúc sai/không có khung, `shots.4` không phủ
scene, `shots.5` quá `shots_max`, `shots.6` hơn một location/background; `times.1` khoảng ngoài shot; `camera.1`,
`camera.2` đường máy; `cut.1`.

Sau khi chuyển đổi, bộ kiểm v4 giữ nguyên toàn bộ mã của nó (coverage, resources, state, results, camera,
relations, source, conflicts, status) — không xoá mã nào.

## 5. Quy tắc chốt

- Một shot: một location và một background; đổi background thì cắt, action tiếp tục bằng đồng hồ chung.
- Hai action chỉ chồng thời gian khi cặp đó có trong `policy.concurrency.allowed_pairs`; có quyền vẫn phải không
  dùng chung actor/subject/prop/tool và không ghi cùng state/placement/connection.
- Kết quả: AI chọn khoảng và đối tượng đọc; PHP chỉ kiểm không sớm hơn mốc hoàn thành (`action.end`; beat:
  `max(end)` các action của beat, hoặc `beat.start` khi beat không có action), nằm trong shot, ≥ 1 khung, đối tượng
  thuộc `in_frame` và có mặt suốt khoảng.
- Khung: `start_frame` bao gồm, `end_frame` không bao gồm; khung cuối là `end_frame − 1`. Trạng thái của khung `k`
  gồm các sự kiện có khung lượng tử hoá ≤ `k`. `states.before`/`states.after` là trạng thái tại ranh giới logic;
  `states.frames.{first,last}` (chỉ lượt v5) là trạng thái khung đầu/khung cuối — keyframe và Three.js đọc cái này,
  không dùng `states.after` làm ảnh khung cuối.
- Đọc lịch sử: mỗi lượt được đọc bằng format/hợp đồng chính nó ghim (`ShotSourceService::formatOf()`), không theo
  release hiện tại của dự án; không nhận ra phiên bản thì báo không đọc lại được, giữ selection.
- Tự duyệt: chỉ khi dự án không có kế hoạch hợp lệ đang dùng; điều kiện này được kiểm lại trong transaction giữ
  khoá dự án (`ShotSourceService::planInUse()`), cùng selection version và source pins.
- Sửa tay shot vẫn được gỡ.

## 6. Handoff

Cấu trúc `moto-shots-handoff-v1` không đổi tên hay nghĩa trường. Lượt v5 thêm: `versions.{wire_format,
canonical_format, codec, schedule_check, frame_state, provenance}`, mỗi shot `source_provenance` (nguồn PHP xác
định: transition vào scene, action shot chiếu, các hàng đổi trạng thái trong shot — tách khỏi `evidence` là dẫn
chứng AI trích) và `states.frames`. `versions.input` lấy từ context của lượt (lượt v15 vẫn ghi v15).

## 7. Input Three.js `moto-3d-film-input-v2`

Khoá: `version, shot_id, source_fingerprint, film, frame_policy, shot, timeline_index, action_ledger, resources,
execution_bindings, assets, capabilities, pins`. `shot` chứa đúng một lần actions/states/appearance/environment;
`timeline_index` chỉ có id, scene, order, shot trước, thời gian và khung; `resources` là mọi part và mọi connection
trong phần phụ thuộc đã ghim của shot (`shot.appearance`) — một connection của part đang quay được giữ dù part ở đầu
kia không có trong khung, nên bộ giải điểm nối cho cùng kết quả như khi đọc cả thiết kế. Mọi trường của hợp đồng
(camera, timeline, tham chiếu, states, ledger…) đều có kiểu; sai kiểu ở bên trong bị từ chối. Đo trên dữ liệu thật,
shot SC01_SH01: 421.603 → khoảng 32 KB.

`assets` (PHP giải, `Video3DSourceService::filmShotSources()`): model 3D đang dùng, node của part trong khung, ảnh
nền đã chọn của từng use (qua kiểm bộ bối cảnh đã duyệt, có hash file), master nhân vật đã duyệt. Mỗi asset có
`kind, semantic_ref, sha256, pin, role` cùng id tương ứng.

`capabilities.requirements[]`: `{code, ref, required_for: layout|full, state: ready|missing|unsupported|stale,
message}`.

| code | required_for | Khi chưa đạt |
|---|---|---|
| `film_profile` | layout | profile khác 24 fps / 9:16 → `unsupported` |
| `model` | layout | chưa có model (`missing`) hoặc dựng từ thiết kế khác (`stale`) |
| `part_node` | layout | part trong khung không có node |
| `geometry_profile` | layout | `prop:` / `object:` chưa có profile hoặc converter |
| `camera_binding` | layout | camera nhắm `feature:` / `zone:` chưa có binding |
| `behavior` | full | operation chưa có behavior hoặc còn execution gap |
| `action_continuation` | full | action đi qua cut: runtime chưa giữ hình học trung gian |
| `background_plate` | full | background chưa có ảnh đã chọn hợp lệ |
| `character_reference` | full | nhân vật chưa có master đã duyệt |

`level`: thiếu điều kiện layout → `blocked`; đủ layout, thiếu điều kiện full → `layout_only`; mọi điều kiện đạt →
`full`. Hai fingerprint: `semantic_fingerprint` băm shot cùng nguồn chữ (token kế hoạch shot, token scene, hash môi
trường của handoff, location) và không chứa id hay hash của ảnh nào; `asset_fingerprint` băm ảnh nền, master nhân
vật, model và node — đổi ảnh nhân vật hay ảnh nền chỉ đổi `asset_fingerprint`, làm hết hạn bản dựng mà không đổi kế
hoạch. Phase 7 không nghiệm thu "dựng đầy đủ mọi action": behavior,
binding, rig và tiếp diễn qua cut là hạng mục riêng của module 3D.

## 8. Số đo (cục bộ, không phải token hay chi phí)

| Thành phần | v20 | v21 |
|---|---:|---:|
| Prompt (UTF-8, LF, không BOM) | 8.822 | 3.722 |
| Schema JSON compact | 1.580 | 1.465 |
| Tổng | 10.402 | 5.187 (giảm 50,13%) |

Unit test đo lại từ file phát hành và chặn tổng vượt 50% baseline. Payload gửi AI, câu trả lời AI, token và chi
phí phải đo từ request thật; câu trả lời do helper test sinh ra không phải bằng chứng chất lượng AI.

## 9. Bảng truy vết nghiệm thu

| Yêu cầu | Triển khai | Test | Kết quả | Giới hạn |
|---|---|---|---|---|
| Hợp đồng v21 không ghi đè v20 | `config/video.php`, seeder v21 | `test_release_v21_pins_…`, `test_the_v21_prompt_schema_seed_…` | Đạt | — |
| Giảm ≥ 50% prompt + schema | file release v21 | `test_the_v21_prompt_schema_seed_…` | Đạt (5.187 / 10.402) | byte, không phải token |
| Input v16, không tham chiếu treo | `MotoShotFilmInput::project()` | `test_input_v16_drops_…` | Đạt | `allowed_pairs` luôn rỗng với nguồn hiện tại |
| Giữ quyết định quay (camera mở đầu, result, end_frame, description, intent, âm thanh, overlay) | `MotoShotsCompactCodec::canonical()` | `test_a_valid_answer_passes_…` | Đạt | nội dung chữ tự do cần review người |
| whole / start / continue / finish, mốc cut, lượng tử hoá | `canonical()`, planner | `test_phases_progress_and_frames_…` | Đạt | — |
| Trạng thái theo khung | `stateAtFrame()` | `test_the_state_a_frame_shows_…` | Đạt | — |
| Lịch thiếu/trùng/sai thứ tự/ngoài use/không khung | `MotoShotsScheduleCheck` | `test_the_schedule_check_refuses_…` | Đạt (22 mã) | — |
| Giải số chặt, không ép kiểu | `MotoShotsCompactCodec::decode()` | `test_the_codec_reads_rows_…` | Đạt | — |
| Đồng thời, kết quả, beat `max(end)`, beat không action | bộ kiểm lịch + v4 | `test_overlap_needs_the_permission_…` | Đạt | — |
| prop ≠ part, evidence, engine chưa khai, present ≠ đã lắp, không sửa tay | check v4, adapter 3D | `test_references_evidence_and_source_states_…` | Đạt | — |
| Kiểm schema trước API | `MotoShotsCompactCodec::schemaProblem()` | `test_the_schema_is_checked_before_…` | Đạt | không thay bằng chứng provider |
| Input 3D v2, capabilities, hợp đồng có kiểu | `Moto3DFilmShotSource`, `Moto3DFilmInput-2.0.0.schema.json` | `test_the_3d_input_carries_…`, `test_the_3d_input_v2_has_a_typed_contract_…`, `test_a_line_end_after_a_number_…` (25 kiểu sai bị từ chối) | Đạt | — |
| Resources rút gọn giải điểm nối như cả thiết kế | `Moto3DFilmShotSource::inputs()` | `test_the_reduced_3d_resources_solve_every_connection_point_…` | Đạt | — |
| Đổi ảnh chỉ đổi asset fingerprint, qua resolver thật | `Video3DSourceService::filmShotSources()` | `test_a_new_character_or_background_image_changes_the_asset_fingerprint_alone_…` | Đạt | chuỗi nguồn trong test là fixture, không phải DB |
| Xuống dòng cuối chuỗi số / id bị từ chối | `MotoShotsCompactCodec::time()`, `decimal()`, `MotoShotsScheduleCheck` | `test_a_line_end_after_a_number_…` | Đạt | bộ kiểm v4 của lượt v20 giữ nguyên như đã phát hành |
| Một request; 400 không gửi lại; raw v5 giữ nguyên; partial/RULE FAIL không duyệt; ứng viên không thay bản đang dùng; đọc v4 sau khi chuyển v21; consumer và route; rollback v21 → v20 | `ShotWriterService`, `ShotSourceService`, `MotoShotReleaseRollbackService` | `test_v21_answers_once_as_v5_…` (feature, API giả) | Đạt | chưa có lượt API thật |
| Provider biên dịch schema | — | — | **Chưa kiểm** | cần một lượt thật được duyệt |
| Chất lượng quay của AI | — | — | **Chưa kiểm** | cần A/B cùng nguồn, model, cấu hình |
| Three.js dựng đầy đủ action | module 3D | — | **Ngoài phạm vi** | báo theo `capabilities` |

## 10. Phát hành và quay lui

1. `php artisan db:seed --class=AiPhaseSeeder` (thêm schema MotoShots 5.0.0, phase-7 rev25, 2 liên kết).
2. Preview: `php artisan video:moto-release <project> --to=moto-cinematic-3s-v21 --reason="…"`; ghi với `--apply`.
   Lượt chuyển lưu `selection_snapshot.shots`; kế hoạch v4 đang chọn không chặn việc chuyển và vẫn được chọn.
3. Quay lui: `php artisan video:moto-release-rollback <project> --to=moto-cinematic-3s-v20
   --expected-shot-version=<n> --reason="…"` (preview), thêm `--apply` để khôi phục release và selection của
   snapshot trong một transaction; mọi lượt chạy, quyết định duyệt, tài nguyên và chi phí được giữ.
