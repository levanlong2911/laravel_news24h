# Phase 7 v6 — camera có kiểu, truyền nguyên nghĩa tới keyframe, prompt video và Three.js (release moto-cinematic-3s-v22)

Bản triển khai của "Bản final đề xuất — sửa cấu trúc camera Phase 7" (28 mục + phụ lục 8 điểm). Mọi giá trị dưới
đây lấy từ code và test (`tests/Unit/MotoShotsCameraTest.php`, `tests/Unit/Moto3DCameraCompilerTest.php`,
`tests/Unit/Moto3DCameraWiringTest.php`, `tests/Feature/MotoLocationsV16FlowTest.php` — test `test_v22_…`).

**Trạng thái: đã code và kiểm cục bộ + API giả. Chưa seed DB thật, chưa chuyển dự án thật, chưa gọi API thật —
provider chưa xác nhận biên dịch được MotoShots 6.0.0, chất lượng quay của AI chưa được đo. Mục tiêu giảm 50% dung
lượng CHƯA ĐẠT (mục 11).** Hợp đồng v20/v21 (rev24/rev25, MotoShots 4.0.0/5.0.0, input v15/v16, handoff v1,
Moto3DShotPlan 1.0.0, input 3D v2) giữ nguyên, không bị ghi đè.

## 1. Tên hợp đồng

| Thành phần | Giá trị |
|---|---|
| Release | `moto-cinematic-3s-v22`, kế thừa v21, chỉ đổi Phase 7 |
| Input gửi AI | `moto-shots-input-v17` (`MotoShotFilmInput::buildCamera()`) |
| Câu trả lời của AI | `moto-shots-v6`, schema `MotoShots 6.0.0` (`resources/ai/moto/releases/moto-cinematic-3s-v22/`) |
| Prompt | phase-7 revision 26 (`phase-7-rev26.md`, 5.325 byte, LF, không BOM, sha256 `2d269386…`), based_on rev25 |
| Catalog camera | `moto-camera-catalog-v1` 1.0.0 (`MotoCameraCatalog-1.0.0.json`, đọc bằng `MotoCameraCatalog`) |
| Bộ giải | `moto-shots-compact-codec-v2` (`MotoShotsCameraCodec`) |
| Cấu trúc nội bộ | `moto-shots-canonical-v1` |
| Kiểm camera | `moto-shots-camera-check-v1` (`MotoShotsCameraCheck`), hệ quy chiếu `moto-shots-frame-resolver-v1` |
| Handoff | `moto-shots-handoff-v2` (`MotoShotFilmPlanner::VERSION_CAMERA`), khung hình `moto-shots-frames-v1` giữ nguyên |
| Input Three.js | `moto-3d-film-input-v3`, hợp đồng `resources/ai/moto/schemas/Moto3DFilmInput-3.0.0.schema.json` |
| Kế hoạch shot 3D | `Moto3DShotPlan 1.1.0` cho shot có camera kiểu mới (1.0.0 giữ nguyên cho shot handoff v1) |
| Kế hoạch camera 3D | `moto-3d-camera-plan-v1`, hợp đồng `moto/Moto3DCameraPlan@1.0.0` (`resources/ai/moto/3d/Moto3DCameraPlan-1.0.0.schema.json`) |
| Bộ biên dịch | `moto-3d-camera-compiler-v1` (`Moto3DCameraCompiler`, PHP) ≡ `public/assets/js/moto3d/camera-plan.js` (runtime) |
| Đọc binding | `moto-3d-camera-bindings-v1` (`Moto3DCameraBindings` + `scripts/moto3d/camera-bindings.mjs`) |
| Seeder | `database/seeders/data/ai_phases_moto_cinematic_3s_v22.php` |
| Mẫu | `docs/video/moto-phase7-shots-v6/ok.json` (câu trả lời hợp lệ), `handoff-v2-camera.json` (camera của handoff) |

```text
raw_response → document v6 (kiểm MotoShots 6.0.0)
             → MotoShotsCameraCodec::decode (giải chặt, không ép kiểu)
             → MotoShotsScheduleCheck (lịch use / action / shot, như v5)
             → MotoShotsCameraCodec::canonical → moto-shots-canonical-v1
             → MotoShotsFilmCheck + MotoShotsCameraCheck → MotoShotFilmPlanner (handoff v2)
             → Reference / keyframe / clip / màn Shot / Moto3DFilmShotSource (input 3D v3)
             → Moto3DShotDraft (1.1.0) → planner 3D → Moto3DCameraBindings → Moto3DCameraCompiler → runtime / capture
```

Context ghim của lượt v6 thêm so với v5: `canonical_format`, `codec_version` = codec v2, `planner_version` = handoff
v2, `camera_check_version`, `frame_resolver_version`, `camera_catalog` (nguyên nội dung) và
`sources.camera_catalog` = `{format, version, sha256, file, file_sha256}`.

## 2. Input v17

Giữ nguyên thứ tự và nội dung mọi khoá của v16; chỉ `input_format` và `policy` đổi. `policy` thêm:

- `camera`: phép chiếu của catalog đã ghim — `techniques[]` (16 mục, mỗi mục `id, behavior, directions,
  path_shapes, look_modes, easings, params_required, params_allowed, refs_required`), `params` (đơn vị, khoảng) và
  `motion_limits` (`linear_speed_m_s` 3, `angular_speed_deg_s` 90, `linear_acceleration_m_s2` 6 — giới hạn của camera
  như khung hình thấy, tính cả effect, mà bản dựng 3D giữ). Ngưỡng nối 3D (`profile.joins`) không gửi AI.
- `results`: `{read_ms: 200, hero_read_ms: 400, hero_refs: [...], level: "warning"}` — chỉ là cảnh báo chất lượng.

## 3. Câu trả lời v6

Bảng lịch, shot, composition, results, cut… như v5. Thay đổi duy nhất: mỗi shot có ba trường camera có kiểu.

| Trường | Nội dung |
|---|---|
| `camera` (object) | `pose_mode` (spherical/rig), `target_ref`, `framing_ref`, `frame_ref`, `scale`, `lens_mm`, `distance_m`, `azimuth_deg`, `vertical_mode` (height/elevation), `vertical_value`, `focus_ref`, `aperture_f` |
| `camera_path[]` | `end_ms` (tuyệt đối), `technique`, `framing`, `framing_ref`, `look_mode`, `look_at_ref`, `direction`, `path_shape`, `easing`, `join` (continue/settle/cut), `params[{key, value}]`, `refs[{role, ref}]`, `description` |
| `camera_effects[]` | `start_ms`, `end_ms`, `technique` (rack_focus/zoom/handheld), `direction`, `easing`, `params`, `refs`, `description` |

Trường không áp dụng là `null` (ví dụ spherical-only khi `pose_mode = rig`). Câu mô tả không bao giờ lọt vào enum:
mọi lựa chọn rời rạc là enum của schema, mô tả nằm riêng ở `description`. Object `camera`, đoạn và effect được đọc
theo tên trường: đúng tập trường là đủ, thứ tự khoá không thuộc hợp đồng (đảo thứ tự → cùng canonical, cùng handoff);
bảng hàng/cột (`uses`, `actions`, `must_show`…) vẫn đúng thứ tự cột.

Chuyển động khả thi (prompt rev26 nói với model, 3D kiểm): smooth đi A trong T giây từ nghỉ tới nghỉ đạt đỉnh 1,5A/T và
gia tốc 6A/T²; `linear` chạy A/T từ frame đầu tới frame cuối nên chỉ mở shot hoặc đi sau `continue`; `continue` chỉ nối
cùng kỹ thuật và hướng với nhịp A/T lệch không quá 3 lần (linear: cùng nhịp), đổi hướng thì `settle` trước; đoạn di
chuyển có `settle` phải `smooth` hoặc bám mục tiêu dừng ở đó; tracking/follow cần mục tiêu di chuyển trong chính đoạn;
handheld ≥ 600 ms, `amplitude_m` ≤ 0,008, `amplitude_deg` ≤ 2, `frequency_hz` ≤ 3 (mục 13).

## 4. Catalog `moto-camera-catalog-v1` — 16 kỹ thuật

| Kỹ thuật | Điều khiển | Hướng | Đường | Look mode | Tham số bắt buộc | Ref bắt buộc |
|---|---|---|---|---|---|---|
| static | none | none | hold | fixed | — | — |
| pan | look | left/right | hold | transition | angle_deg | — |
| tilt | look | up/down | hold | transition | angle_deg | — |
| dolly | position | in/out | line | fixed/lock/transition | travel_m | — |
| truck | position | left/right | line | fixed/lock/transition | travel_m | — |
| pedestal | position | up/down | line | fixed/lock/transition | travel_m | — |
| orbit | position | clockwise/counterclockwise | orbit | lock | angle_deg | — |
| tracking | position | none | rig | lock | — | — (cần quỹ đạo của target) |
| crane | position | forward/backward | curve | fixed/lock/transition | travel_m, end_height_m, curve_bulge_m | — |
| follow | position | none | rig | lock | — | — (cần quỹ đạo + heading) |
| pov | position | none | rig | rig | — | rig |
| macro_slide | position | left/right | line | fixed/lock/transition | travel_m | — |
| rack_focus | focus (effect) | none | hold | fixed | — | focus_from, focus_to |
| handheld | noise (effect) | none | hold | fixed | frequency_hz (+ amplitude_m / amplitude_deg, ít nhất một > 0) | — |
| zoom | lens (effect) | in/out | hold | fixed | end_lens_mm | — |
| drone | position | forward/backward/left/right | line/curve | fixed/lock/transition | travel_m, end_height_m (curve_bulge_m chỉ với curve) | — |

Easing: `linear`/`smooth` (tracking, follow, pov chỉ `linear` — chạy theo thời gian của nguồn). Lệnh cũ chỉ đọc:
push → dolly in, pull → dolly out, slide → truck, track → đọc theo hợp đồng lượt đã ghim. Phạm vi mở đầu: lens 8–400
mm, distance 0,05–500 m, azimuth 0–359,99°, height 0–150 m, elevation −90…90°, aperture f/0,7–64.

Profile `moto-camera-profile-v1`: nối `position_m` 0,0001 m, `look_deg` 0,1°, `linear_velocity_m_s` 0,05 m/s,
`angular_velocity_deg_s` 1°/s; chuyển động `linear_speed_m_s` 3, `angular_speed_deg_s` 90,
`linear_acceleration_m_s2` 6; chất lượng `result_read_ms` 200, `hero_read_ms` 400, `static_share_warning` 0,2 (mức
warning). Thứ tự effect: camera nền → focus và tiêu cự → handheld cộng sau cùng; đường bao handheld
`moto-camera-handheld-envelope-v1` (150 ms hoặc 25% độ dài, về 0 ở hai đầu).

## 5. Mã lỗi

Phase 7 (`MotoShotsCameraCheck.*`, bước `camera`, nguồn `moto-camera-catalog-v1@1.0.0`): `camera.open.1` pose/scale,
`open.2` target/framing không thuộc in_frame/location/zone của shot, `open.3` số ngoài phạm vi, `open.4` frame_ref
không xác định được lúc mở shot, `open.5` rig khai trường spherical hoặc đoạn đầu không phải pov, `open.6`
focus_ref/aperture_f không cùng null hoặc cùng hợp lệ; `camera.path.1` kỹ thuật lạ, `path.2` framing, `path.3`
hướng/đường/look/easing ngoài catalog của kỹ thuật, `path.4` look_at_ref, `path.5` tham số (thiếu, lặp, thừa, ngoài
khoảng, handheld không có biên độ), `path.6` luật riêng của kỹ thuật (macro_slide close/macro, curve_bulge_m chỉ với
curve), `path.7` refs/role, `path.8` join (đoạn giữa continue/settle, đoạn cuối settle/cut); `camera.effect.1` effect
lạ, `effect.2` khoảng ngoài shot, `effect.3` hai thành phần cùng điều khiển một thuộc tính; `camera.lens.1` zoom sai
chiều so với tiêu cự đang dùng; `camera.focus.1` rack focus không bắt đầu từ điểm nét đang dùng. Cảnh báo (không bao giờ là lỗi):
`camera.quality.static_share`, `static_run`, `result_read`. Mỗi lỗi có `code, subject (shot/segment/effect), path,
expected, actual, step, source`. Test `test_every_camera_error_code_has_an_invalid_answer_…` có ít nhất một câu trả
lời sai cho từng mã.

3D (bước `3d_camera_compile` và kiểm camera 3D): `camera.source`, `camera.binding_missing` (nêu đúng ref),
`camera.pose_unsolvable`, `camera.path_degenerate`, `camera.pitch_limit`, `camera.look_target_missed`,
`camera.join_incompatible`, `camera.motion_limit`, `camera.optics_state`, `camera.focus_depths_indistinct`,
`camera.framing_out_of_view`, `camera.plan_missing`, `camera.plan_invalid`, `camera.source_changed`,
`planner.engine_error` (node không chạy được). Bộ biên dịch **không bao giờ** uốn đường, chèn đoạn, kéo dài hay đổi
`join` để có kế hoạch: lỗi trả về, không có kế hoạch. `camera.motion_limit` đo camera như khung hình thấy (sau zoom,
focus, handheld); `camera.path_degenerate` cả khi target của tracking/follow đứng yên trên mọi frame đoạn hiện ra
(`start_frame` … `end_frame − 1`), kể cả khi nó chỉ di chuyển ở chính frame `end_frame` (frame đó thuộc đoạn sau hoặc
đã hết shot). Cổng kiểm camera 3D (`Moto3DCameraCheck::check`) biên dịch lại camera từ shot đã duyệt, binding và catalog kế
hoạch đã ghim cùng seed: lỗi của lần biên dịch lại là lỗi của kế hoạch; camera biên dịch khác bản biên dịch lại ở bất
kỳ giá trị nào → `camera.source_changed` tại đúng đường dẫn (vd. `/camera/plan/opening/focal_mm`), dù vẫn mang đúng
`camera_intent_hash`; thiếu camera nguồn → `camera.plan_invalid`. `camera-check.js` báo `camera.motion_limit` trên cùng
phép đo (`cameraPlanMotion`).

## 6. Canonical v1 và handoff v2 — nguồn, suy ra, runtime

| Loại | Trường | Ai đặt |
|---|---|---|
| Nguồn (AI) | 12 trường `camera`, mỗi đoạn `technique, direction, path_shape, look_mode, look_at_ref, easing, join, params, refs, framing, framing_ref, description`, mỗi effect `technique, direction, easing, params, refs, description` | AI, chép nguyên |
| Suy ra (PHP) | `id` SEGnn/EFFnn, thời gian cục bộ + phim, `start_frame/end_frame`, `derived.lens` (tiêu cự đang dùng theo zoom), `derived.focus` (điểm nét theo rack focus), `bindings[{ref, kind, roles, needs, by}]`, `intent_hash`; plan `camera_intent_hash`, `versions.camera_catalog` | PHP, tất định |
| Runtime (3D) | `tracks`, `opening`, `segments` (geometry + slope Hermite), `lens`, `focus`, `handheld` (seed), `joins` | `Moto3DCameraCompiler`, chỉ trong `camera.plan` của kế hoạch 3D |

`intent_hash` băm đúng các trường nguồn của camera; đổi một quyết định quay → hash đổi → input 3D đổi
`semantic_fingerprint` → bản dựng 3D cũ hết hạn (`camera.source_changed`). Đổi ảnh chỉ đổi `asset_fingerprint`.

## 7. Hợp đồng binding

Chuỗi: **ref → nguồn → node/vùng/transform → trạng thái → hash**. Mọi ref của camera vào dependency closure: target,
framing, frame, focus, look_at, rig, hai đầu rack focus — không chỉ `in_frame`.

| kind | Nguồn | Node | Thiếu khi |
|---|---|---|---|
| vehicle | Mô hình Moto 3D đang dùng | gốc xe | chưa có model |
| part | node của part trong model | node của part | part không có node |
| character | người nộm của shot | `head` khi cần `rig_transform` (POV), còn lại `chest` | — |
| location | hệ trục bối cảnh | id địa điểm | shot không có dữ liệu địa điểm |
| prop / object | — | — | luôn thiếu cho tới khi có profile/converter hình học |
| feature / zone | — | — | chưa có binding toạ độ |

`needs`: `position, bounds, transform, focus_distance, trajectory, heading, rig_transform`. Ref thiếu được báo đúng
tên (`camera_binding` trong `capabilities`, `camera.binding_missing` khi biên dịch); không bao giờ thay bằng tâm xe
hay tâm địa điểm. Lúc biên dịch, vị trí từng ref trên frame 0…frame_count được đọc từ runtime thuần
(`camera-bindings.mjs`, cùng `stateAt` mà trang dựng dùng).

## 8. Đặc tả bộ biên dịch

- Thời gian: kế hoạch viết trên frame của shot; frame n hiện lúc n/fps giây. Không làm tròn từng đoạn rồi cộng
  (16.000 ms @30 fps = 480 frame, @24 fps = 384 frame).
- Camera mở đầu: spherical đặt máy quanh target theo `distance_m`, `azimuth_deg` (+ heading của `frame_ref`) và
  `height` (cao độ tuyệt đối; |cao − cao target| ≥ khoảng cách → `pose_unsolvable`) hoặc `elevation`; rig lấy vị trí
  và hướng nhìn từ binding rig.
- Hình học đoạn: dolly dọc hướng nhìn; truck/macro_slide dọc trục phải ngang; pedestal theo trục đứng; crane/drone
  theo hướng ngang tới cao độ `end_height_m`, curve = Bézier bậc 2 với điểm giữa nâng `curve_bulge_m`, tham số hoá
  theo độ dài cung (64 dây cung); orbit quay offset quanh trục đứng qua target; tracking giữ offset theo trục thế
  giới; follow giữ offset quay theo heading; pov theo rig; pan/tilt quét yaw/pitch (tilt trong ±90°); `lock` nhìn
  target từng frame; `transition` quay hướng nhìn bằng slerp tới ref cuối đoạn.
- Easing và mối nối: tiến độ Hermite với độ dốc m0/m1. `linear` giữ tốc độ đều; `smooth` bắt đầu/dừng ở 0 tại đầu
  chuỗi và tại `settle`, mang vận tốc chung qua `continue` (độ dốc = tổng quãng / tổng thời gian của hai đoạn cùng đơn
  vị), để tự do ở `cut`; độ dốc ngoài 0–3 (đường lùi hoặc vượt điểm cuối) → `join_incompatible`.
- Kiểm mối nối (đo, không sửa): khe vị trí ≤ 0,0001 m, khe hướng nhìn ≤ 0,1°; `continue` khe vận tốc ≤ 0,05 m/s và ≤
  1°/s; `settle` vận tốc còn lại trong cùng ngưỡng.
- Giới hạn chuyển động trên mọi frame xuất, đo trên camera cuối cùng (camera nền + zoom/focus + handheld; sai phân hữu
  hạn; tương đối với target khi tracking/follow, với rig khi pov): ≤ 3 m/s, ≤ 90°/s, ≤ 6 m/s² → vượt là
  `motion_limit`. PHP `limits()` ≡ JS `cameraPlanMotion()` (sai khác ≤ 1e-4).
- tracking/follow: quãng target đi trên các frame đoạn hiện ra `[start_frame, end_frame)` phải > 0,0001 m, không lấy
  quỹ đạo của cả shot, không tính bước sang frame `end_frame`; lỗi ghi `target_travel_m`, `start_frame`,
  `last_shown_frame`. Phép kiểm tư thế ở mối nối (frame `end_frame`) vẫn riêng.
- Effect: zoom nội suy tiêu cự từ tiêu cự đang dùng; rack focus nội suy khoảng nét giữa hai ref (cần aperture và bắt
  đầu từ điểm nét đang dùng — `optics_state`), hai độ sâu phải tách được: đĩa nhoè ≥ 0,03 mm trên khổ 36 mm ở đầu và
  cuối (`focus_depths_indistinct`); handheld cộng sau cùng: nhiễu tất định theo seed của shot, biên độ vị trí/góc
  nhân đường bao, roll theo nhiễu tối đa ½ biên độ góc — tái hiện được, không triệt tiêu đường máy nền.
- Khung hình: ref đang `framing_ref` phải nằm trong khung (sau effect) ở frame đầu và frame cuối mỗi đoạn.
- PHP `stateAtFrame` ≡ JS `camera-plan.js` (sai khác ≤ 1e-6 mọi frame, ở 24 và 30 fps).

## 9. Three.js: kế hoạch 1.1.0, 24/30 fps, export

- Shot có camera kiểu mới: draft `Moto3DShotPlan 1.1.0`, `output.fps = fps gốc của phim`, `camera.plan` (null lúc
  draft, bắt buộc có trước khi lưu — thiếu là `camera.plan_missing`), một hàm camera tĩnh cũ phủ shot chỉ để bộ xếp
  bố cục ước lượng; camera thật là `camera.plan` đã biên dịch và được cổng kiểm trên mọi frame.
- Shot handoff v1: 1.0.0, 24 fps, 15 kiểu camera cũ — không đổi.
- Preset: 24 fps giữ `video.moto3d.preset`; 30 fps `moto3d-9x16-1080p30-v1` (dung sai 17 ms). Yêu cầu render, kiểm
  file lô, ghép timeline, manifest phim và màn "Tham chiếu 3D" dùng preset theo fps của kế hoạch/phim.
- `capabilities.level` blocked / layout_only / full chỉ là năng lực 3D; không bao giờ đổi verdict của Phase 7.

## 10. Ma trận tương thích

| Lượt / dữ liệu | Đọc bằng | Handoff | Input 3D | Kế hoạch 3D |
|---|---|---|---|---|
| v4 (rev24, input v15) | bộ kiểm v4 | v1 | v2 | 1.0.0, 24 fps |
| v5 (rev25, input v16) | codec v1 + lịch + kiểm v4 | v1 | v2 | 1.0.0, 24 fps |
| v6 (rev26, input v17) | codec v2 + lịch + kiểm camera | v2 | v3 | 1.1.0 + `Moto3DCameraPlan 1.0.0`, 24 hoặc 30 fps |

Mỗi lượt được đọc theo hợp đồng nó ghim, không theo release hiện tại của dự án: dự án ở v22 vẫn đọc lượt v4/v5 đang
chọn; quay lui về v21 vẫn đọc lượt v6.

## 11. Báo cáo dung lượng (UTF-8, LF, không BOM, schema compact)

| Thành phần | v20 (baseline) | v21 | v22 |
|---|---:|---:|---:|
| Prompt | 8.822 | 3.722 | 5.325 |
| — trong đó phần camera | — | — | 2.380 (701 là chuyển động khả thi) |
| — trong đó luật giữ từ v21 | — | — | 2.945 |
| Schema | 1.580 | 1.465 | 4.467 (enum 746) |
| Prompt + schema | **10.402** | 5.187 | **9.792** (−5,9%) |
| Catalog chiếu vào input (`policy.camera`, kèm `motion_limits`) | — | — | 5.961 |
| Chính sách kết quả (`policy.results`) | — | — | 102 |
| Input fixture Stormtrooper | — | 89.097 | 95.181 |

**Mục tiêu ≤ 5.201 byte: CHƯA ĐẠT.** Token/chi phí/tỷ lệ kế hoạch dùng được: chưa có lượt thật. Test
`test_the_size_report_measures_…` ghi lại đúng các số dưới đây.

### 11.1 Thiết kế tối ưu (bổ sung cho §25 — số đo trên bản dựng thật, không ước lượng)

Bước tối ưu không bỏ nội dung:

| Bước | Prompt | Schema | Prompt + schema | Mất gì | Trạng thái |
|---|---:|---:|---:|---|---|
| Trước đợt này | 5.754 | 4.493 | 10.247 | — | — |
| Viết gọn prompt, giữ đủ luật | 5.325 (−429) | | | không | **Đã áp dụng** |
| Bỏ `title` của schema (không code nào đọc) | | 4.467 (−26) | **9.792** | không | **Đã áp dụng** |
| Đổi tên `$defs` thành một chữ cái | | 4.285 (−182) | 9.610 | không về ràng buộc; schema khó đọc ở màn admin; `MotoShotsCameraCodec::schemaProblem` phải tìm định nghĩa theo đường dẫn thay vì theo tên | Chờ quyết |
| Bỏ `type` đứng cạnh `enum`/`const` | | 4.052 (−233 nữa) | 9.377 | tập câu trả lời được nhận y hệt (giá trị enum tự xác định kiểu); trái chữ "đủ kiểu" của phụ lục 8; chưa có bằng chứng provider | Chờ quyết |

Cách chứng minh: hai biến thể schema được kiểm bằng cách bung mọi `$ref` rồi so cây ràng buộc với bản gốc, kết quả
trùng hoàn toàn (với biến thể bỏ `type`: trùng sau khi kiểm mọi giá trị enum đúng kiểu bị bỏ). Prompt gọn được đối chiếu
từng luật với bản trước, không luật nào bị bỏ. Phần thay đổi: gộp câu nguồn/ID/thời gian; shot, use, action mỗi loại một
câu; "Never repeat an action" nằm trong "every action once"; bỏ liệt kê tên hiệu ứng vì schema đã có enum. Sửa hai
chỗ cho khỏi lệch nghĩa: "throughout their interval", "spherical states one". Hai dòng đầu giữ nguyên vì code kiểm dấu
`Input format`. Quyết định quay, khả năng kiểm lỗi và cấu trúc vẫn được giữ: mọi test Phase 7 và 3D chạy lại đều qua
(câu trả lời hợp lệ PASS, mỗi mã lỗi có ca sai, 16 kỹ thuật biên dịch ở 24/30 fps). Chất lượng đầu ra chỉ chứng minh được
bằng lượt thật.

Ngân sách để tới 5.201:

- Giới hạn dưới của **mọi** schema giữ đủ các object đóng, tên required và enum hiện tại, chỉ đếm mỗi tên trường hai lần,
  mỗi giá trị enum và mỗi khoá đóng (không tính cú pháp nào khác), là **2.196 byte**. Khi đó prompt còn tối đa **3.005
  byte** (test ghi lại).
- Với schema nhỏ nhất thực sự dựng được: 4.285 → prompt ≤ **916**; 4.052 → prompt ≤ **1.149**. Prompt hiện tại là 5.325,
  trong đó luật v21 là 2.945 và camera là 2.380; §24 bắt prompt nói rõ 6 điểm.
- Vậy nếu không bỏ nội dung, chỉ giảm được khoảng 6–10%. Muốn tới 5.201 phải bớt thêm khoảng 4.200–4.400 byte khỏi
  prompt (80–83% prompt).

Cách lấp phần còn lại, mỗi cách đều đụng một điều khoản của bản final nên cần chủ bản final quyết:

- **H1 — Chuyển luật sang input** (ý nghĩa trường camera vào catalog, cột bảng vào `policy`): prompt + schema có thể
  ≤ 5.201, nhưng payload tăng tương ứng. §25 cấm tính việc chuyển chỗ là "nhẹ hơn", và §24 bắt prompt nói rõ ý nghĩa camera.
- **H2 — Cắt luật mà PHP đã kiểm**, để AI học qua FAIL: trái §25 "không cắt nguồn cần thiết". Mỗi FAIL là một lượt có phí
  người dùng phải bấm chạy lại.
- **H3 — PHP điền trường mà catalog đã cố định**: ví dụ `path_shape` chỉ có một giá trị ở 15/16 kỹ thuật (≈ 90 byte
  schema). Cách này đổi hợp đồng raw v6, mỗi trường chỉ được vài chục byte, không tự lấp được khoảng thiếu.
- **H4 — Đổi mục tiêu**: giữ ≤ 50% cho phần v21 (v21 = 5.187, đạt) và đặt ngân sách riêng có số đo cho phần camera mới.
  Cần sửa chữ §25.

## 12. Bảng nghiệm thu

| Nhóm | Yêu cầu | Test | Kết quả | Giới hạn |
|---|---|---|---|---|
| Phase 7 | Hợp đồng v22 không ghi đè v21; seed khớp file | `test_release_v22_pins_…` | Đạt | chưa seed DB thật |
| Phase 7 | 16 kỹ thuật, schema = từ vựng catalog | `test_the_catalog_names_sixteen_…` | Đạt | — |
| Phase 7 | Input v17 chỉ thêm `policy.camera`, `policy.results` | `test_input_v17_adds_…` | Đạt | — |
| Phase 7 | Câu trả lời hợp lệ PASS, handoff v2 giữ mọi quyết định quay; đảo thứ tự khoá camera/đoạn/effect/shot → cùng PASS, cùng handoff | `test_a_valid_answer_passes_…` | Đạt | — |
| Phase 7 | Mỗi mã lỗi có câu trả lời sai, lỗi nêu bước và nguồn | `test_every_camera_error_code_…` | Đạt | — |
| Phase 7 | Hệ quy chiếu theo trạng thái lúc mở shot (P13 trên bàn / trên xe) | `test_a_frame_of_reference_follows_…` | Đạt | — |
| Phase 7 | Kết quả trước hoàn tất 33 ms vẫn FAIL, theo ms và frame | `test_a_result_shown_before_…` | Đạt | — |
| Phase 7 | Lượt thật a3665693 vẫn đúng 26 lỗi theo hợp đồng v21 | `test_the_failed_real_run_of_v21_…` | Đạt | — |
| Phase 7 | Màn Shot, prompt clip/keyframe, reference giữ camera kiểu mới | `test_the_shot_screen_…`, `MotoShotFilmConsumersTest` | Đạt | — |
| Phase 7 | 400 không gửi lại; FAIL giữ raw/lỗi/token/chi phí, không duyệt, không thay bản đang dùng; PASS ghim đủ hợp đồng; 4 màn; replay không gọi AI; rollback v22 → v21 | `test_v22_answers_once_as_v6_…` (feature, API giả) | Đạt | chưa có lượt API thật |
| 3D | Input v3, binding thiếu nêu đúng ref, 24/30 fps | `test_the_3d_input_v3_…` | Đạt | — |
| 3D | 16 kỹ thuật qua schema → PHP → compiler → runtime | `test_sixteen_techniques_pass_…`, `test_the_runtime_evaluator_plays_…` | Đạt | hình học kiểm thử, không phải xe thật |
| 3D | Công thức từng kỹ thuật, mối nối, effect, lỗi không tạo kế hoạch; handheld 0,05 m/3°/10 Hz → `motion_limit`; tracking khi target đứng yên trong đoạn → `path_degenerate`; tracking/follow ở 24/30 fps: target đứng yên trên mọi frame hiện ra, chỉ đi ở frame `end_frame` → `path_degenerate`, đi tới frame hiện ra cuối → không lỗi | 5 test còn lại của `Moto3DCameraCompilerTest` | Đạt | — |
| 3D | Phép đo chuyển động sau effect: PHP ≡ JS trên 16 kỹ thuật ở 24/30 fps và một camera rung vượt giới hạn | `test_the_runtime_evaluator_plays_…` | Đạt | — |
| 3D | Draft 1.1.0 theo fps phim; kiểm camera đọc kế hoạch biên dịch; stale theo intent; biên dịch lại từ shot đã duyệt (lens 35 → 300 cùng intent → `source_changed` tại `/camera/plan/opening/focal_mm`); `camera-check.js` báo `motion_limit` sau rung | `Moto3DCameraWiringTest` (5 test) | Đạt | `planByCode` với shot thật chưa chạy (cần DB + đủ hình học) |
| 3D | Binding đọc từ runtime → compile → runtime phát trùng từng frame | `test_bindings_read_from_the_runtime_…` | Đạt | — |
| 3D | blocked / layout_only / full không đổi verdict Phase 7 | `test_v22_…` (`forExecution` → blocked, `film_profile` ready ở 30 fps) | Đạt | shot Stormtrooper thật phần lớn blocked (prop/object/feature/zone chưa có hình học) |
| Export | Preset 24/30, 480 frame @30 | `test_render_presets_follow_…` | Đạt | chưa chạy capture Chrome + FFmpeg thật ở 30 fps |
| Chất lượng | Provider nhận MotoShots 6.0.0 | lượt thật a366f610 | **Không đạt** — HTTP 400 enum cạnh `type` mảng | §15 |
| Chất lượng | Provider nhận MotoShots 6.0.1 | probe Sonnet55 07/12 | **Không đạt** — HTTP 400 grammar quá lớn | §15 |
| Chất lượng | Chất lượng quay của AI | — | **Chưa kiểm** | cần lượt thật |
| Dung lượng | ≤ 50% baseline | `test_the_size_report_…` | **Chưa đạt** | mục 11 |

Hồi quy đã chạy lại xanh: `MotoShotsCompactTest`, `MotoShotsFilmTest`, `MotoShotFilmHandoffTest`,
`MotoShotFilmConsumersTest`, `Moto3DExportRunnerSeekCheckTest`, `Moto3DSeekCheckArtifactTest`.

## 13. Phát hiện cần quyết

- Những nước đi Phase 7 nhận nhưng 3D từ chối đúng luật (truck → dolly `continue`, đoạn di chuyển `linear` +
  `settle`, drone 3 m trong 1,4 s) nay được prompt rev26 nói rõ điều kiện; Phase 7 vẫn chỉ kiểm cấu trúc, phép đo cần
  hình học/thời gian vẫn ở 3D. Mẫu `ok.json` đã sinh lại từ bộ camera mà compiler dựng được (9/9 shot ở 24 và 30 fps
  trên hình học kiểm thử); fixture Phase 7 cũ giữ nguyên để test mã lỗi.
- Handheld qua hay không giới hạn 6 m/s² phụ thuộc biên độ, tần số, độ dài, đường bao, chuyển động nền **và seed**
  (seed do code đặt theo shot, AI không chọn). Đo trên `SC01_SH02` (truck nền, rung 1,4 s), 300 seed mỗi ca:
  0,05 m/0,1 Hz qua 188/300 ở 24 fps và 150/300 ở 30 fps (seed 1 ở 30 fps: 3,54 m/s²; seed xấu nhất 11,46 m/s²);
  0,05 m/3°/10 Hz qua 0/300; 0,02 m/2°/3 Hz qua 299/300 và 295/300; vùng prompt ghi (≤ 0,008 m, ≤ 2°, ≤ 3 Hz, ≥ 600
  ms) qua 300/300 ở cả hai fps, gia tốc lớn nhất 2,79 m/s². Vậy trên ≈ 0,02 m kết quả tuỳ seed chứ không phải "không
  bao giờ qua" như bản trước ghi. Không có căn cứ hạ khoảng của catalog; prompt chỉ ghi vùng đã đo là qua với mọi seed
  thử. Catalog giữ nguyên.

## 14. Phát hành và quay lui

1. `php artisan db:seed --class=AiPhaseSeeder` (thêm schema MotoShots 6.0.0, phase-7 rev26, 2 liên kết).
2. Preview: `php artisan video:moto-release <project> --to=moto-cinematic-3s-v22 --reason="…"`; ghi với `--apply`.
   Chỉ chuyển từ v21 (bản kế trước); kế hoạch đang chọn không bị thay.
3. Quay lui: `php artisan video:moto-release-rollback <project> --to=moto-cinematic-3s-v21
   --expected-shot-version=<n> --reason="…"` (preview), thêm `--apply`; mọi lượt, quyết định duyệt, tài nguyên và
   chi phí được giữ.

## 15. Bản vá HTTP 400 — MotoShots 6.0.1 + rev27 (candidate, chưa kích hoạt)

Lỗi gốc: lượt a366f610 (rev26 + 6.0.0) bị từ chối `HTTP 400 invalid_request_error` tại
`#/$defs/camera/properties/vertical_mode` (`type: ["string","null"]` kèm `enum`), gửi 1 lần, 0 token. Fixture:
`tests/Fixtures/moto/stormtrooper_shots_v6_run_a366f610_http400.json`.

Bản vá (đã code + test, chưa seed, config vẫn ghim rev26 + 6.0.0):

- Schema `moto/MotoShots@6.0.1` (`cd676751-…`, sha `f3f46677…`): chỉ `vertical_mode` đổi sang
  `anyOf [string enum height/elevation, null]`. Prompt `phase-7` rev27 (`aa4c6d5f-…`) trùng byte rev26. Liên kết
  `f033eeb4-…` (output/shots) và `f619bf64-…` (input/api_output_template).
- `AnthropicSchemaCompatibility` chặn ở hai chốt (trước khi tạo lượt, trước transport), thông báo "chưa gửi API".
- Seeder báo xung đột khi schema, liên kết hoặc prompt đã lưu khác file data (kể cả chữ prompt đổi mà giữ hash).
- Số đo: schema compact 4.481, prompt + schema 9.806 (mục tiêu 5.201 chưa đạt), nút 93 → 95, union 8 → 8, optional 0.

Probe Sonnet55 (07/12, script dev, đi qua `ShotWriterService::$llm`, gửi nguyên file 6.0.1, `max_tokens` 2048,
thinking adaptive, effort medium, 1 lần gửi):

| Bằng chứng | Kết quả |
|---|---|
| Schema | 6.0.1, sha `f3f46677d86f445884cd13c4f5bf251c7d6e2ae295a8faf406e35e216a03ee0c`; schema trong body trùng file |
| Request | `claude-sonnet-5-5`, API `2023-06-01`, `output_config.format` json_schema, stream |
| Transport | HTTP 400, `req_011Chn41aJ4afSrYpJNZ4twe`, gửi 1 lần |
| Phản hồi | `invalid_request_error`: "The compiled grammar is too large, which would cause performance issues. Simplify your tool schemas or reduce the number of strict tools." |
| Validation / usage | không có đầu ra; usage null — provider không trả usage với HTTP 400 |

Kết luận: **provider từ chối 6.0.1 → chưa đạt.** Theo bản final, bản vá giữ ở trạng thái candidate: không seed, không
kích hoạt, không hạ ràng buộc, không quay lại 6.0.0. Lỗi 400 của 6.0.0 dừng ở bước kiểm enum nên không cho biết 6.0.0
có qua bước biên dịch grammar hay không. Trong lúc này, nút "Tạo kế hoạch shot" của dự án v22 bị bộ kiểm chặn trước
khi gọi API (không phí).

## 16. Schema A — MotoShots 7.0.0, release v23 (candidate, chưa kích hoạt)

Hợp đồng ghim: release `moto-cinematic-3s-v23` (kế thừa v22, chỉ Phase 7), phase-7 rev28
`d87c8fc8-7d2e-41ad-91b2-3bcb60688124` (based_on rev27), schema `moto/MotoShots@7.0.0`
`e34bd14d-05bc-4f51-a32b-75611255af70`, liên kết `b51cf757-ded7-43f8-b46b-3172aa9643f0` (output/shots) và
`f41afa30-4d23-48d5-8181-9e5ade1c76a0` (input/api_output_template), raw `moto-shots-v7`, codec
`moto-shots-compact-codec-v3`.

Đã làm (bước 1–3 của thứ tự bắt buộc):

- File `resources/ai/moto/releases/moto-cinematic-3s-v23/MotoShots-7.0.0.schema.json`: 13.030 byte, sha
  `abf6bb3f…`; compact 4.590 byte, sha `aef26c45…`. Tám trường nullable camera thành slot `[]` / `[value]`.
  Số đo: 101 nút, 0 union, 0 optional.
- `MotoContract::SHOTS_FORMAT_V7`; `MotoShotsCameraCodec::decode($document, $wireFormat, $catalog)` chọn cách đọc
  theo format ghim; slot sai báo `slot.type` / `slot.cardinality` / `slot.item`, không lấy phần tử đầu, không ép
  kiểu, không điền mặc định.
- Test `MotoShotsCameraTest` 16/16.

Chưa làm (chỉ làm khi probe đạt): prompt rev28, schemaProblem v7, dispatch/check/derive trong `MotoShots`,
`ShotWriterService`, config v23, seed, rollback v23→v22.

Probe Sonnet55 (07/12, user duyệt riêng, script dev đi qua `ShotWriterService::$llm`, gửi nguyên file 7.0.0,
`max_tokens` 2048, thinking adaptive, effort medium, 1 lần gửi):

| Bằng chứng | Kết quả |
|---|---|
| Schema | 7.0.0, file sha `abf6bb3f0973c33fdae8eeee8fdf34f7d0558e244f30a55fbf10fa6fdf93ab70`; schema trong body = compact `aef26c450127be2cc1b0831b4da0a3237d515bbf716a12d6942a1eb4c441c2b5`; bộ kiểm tương thích không báo lỗi |
| Request | `claude-sonnet-5-5`, API `2023-06-01`, `output_config.format` json_schema, stream |
| Transport | HTTP 400, `req_011Chn7t3KFe62PXSaWTk5nN`, gửi 1 lần, 0,7 s |
| Phản hồi | `invalid_request_error`: "The compiled grammar is too large, which would cause performance issues. Simplify your tool schemas or reduce the number of strict tools." |
| Validation / usage | không có đầu ra; usage null — provider không trả usage với HTTP 400 |

Kết luận: **provider từ chối 7.0.0 → schema A chưa đạt.** Bỏ union không đủ để qua bước biên dịch grammar. Theo bản
final: giữ candidate, dừng kích hoạt; không tích hợp, không seed; không tự chuyển sang dạng hàng chuỗi, không bỏ enum,
không tắt Structured Outputs, không gửi lại.

## 17. Probe ứng viên D (07/12, user yêu cầu gửi)

Ứng viên D chỉ là bản đo, chưa có trong repo và chưa có hợp đồng. Các trường enum vẫn có kiểu (pose_mode, scale,
technique, framing, look_mode, direction, path_shape, easing, join). `vertical_mode` là mảng enum, `param_keys` là
mảng enum tên tham số. Mọi giá trị còn lại của camera, đoạn và effect nằm trong mảng chuỗi `cells`. Các trường khác của
shot dùng `strings` / `rows`. File 10.726 byte, sha `fbf1f4d31ce9ec70dfb37f98b9ac0b0ee7812ff9e553bb9b9963b8108b33db1d`;
compact 3.616 byte, sha `d36523240edc3b4345f262b90c9649ed67334aa990cb82000cbabba8e4517d0c`. Số đo: 72 nút, 6 object,
42 thuộc tính, 0 union. Hằng `format` trong file là `moto-shots-v7`, trùng tên raw của A.

| Bằng chứng | Kết quả |
|---|---|
| Request | `claude-sonnet-5-5`, API `2023-06-01`, `output_config.format` json_schema, stream, effort medium, `max_tokens` 2048, 1 lần gửi |
| Transport | HTTP 200, `req_011Chn8JeZUfricqQhX27Zbr`, kết thúc `message_stop`, 4,7 s |
| Phản hồi | `end_turn`, đúng nguyên probe object |
| Validation | parse được, 0 lỗi schema D |
| Usage | in 2.800, out 69, thinking 0, đủ usage, $0,00629 |

Kết luận: **provider nhận grammar của D.** Probe chỉ chứng minh schema biên dịch được. Phản hồi có `shots: []`, nên chưa
chứng minh camera được sinh, giải mã và truyền đúng qua canonical → handoff → Three.js; mục tiêu prompt + schema
≤ 5.201 byte cũng chưa được chứng minh. D chưa có prompt, codec, tên phiên bản hay quy tắc đọc `cells`; muốn dùng phải
có bản thiết kế được duyệt.

## 18. Hợp đồng D — release v24, MotoShots 8.0.0 (bản final 07/12)

| Thành phần | Giá trị chốt |
|---|---|
| Release | `moto-cinematic-3s-v24`, kế thừa trực tiếp `moto-cinematic-3s-v22` (v23 của A không nằm trên đường nâng cấp) |
| Workflow / action / phase | `harley_custom_v1` / `spec.shots` / `phase-7` |
| Prompt | revision 29, ID `319203b0-7adb-46f4-b282-869657b55269`, `based_on_id` rev26 `c0bee867-b46e-4593-9aaa-e813f9dfc58b` |
| Schema | `moto/MotoShots@8.0.0`, ID `6e42bfbd-fb6d-4fa5-a0a2-710689cb2416` |
| Link | output/shots `9d9c2dd4-659c-4728-952d-458fe11579fb`; input/api_output_template `b8cd4ef4-a1e5-42f0-b33b-bd61cee30605` |
| Raw / codec | `moto-shots-v8` / `moto-shots-compact-codec-v4` |
| Giữ nguyên | input `moto-shots-input-v17`, canonical `moto-shots-canonical-v1`, handoff `moto-shots-handoff-v2`, catalog `moto-camera-catalog-v1` 1.0.0, 3D input `moto-3d-film-input-v3` |
| File | `resources/ai/moto/releases/moto-cinematic-3s-v24/MotoShots-8.0.0.schema.json`, `phase-7-rev29.md` |

Schema 8.0.0 là candidate D, chỉ đổi `format.const` `moto-shots-v7` → `moto-shots-v8`. File UTF-8 không BOM, LF
10.726 byte, sha `7abd93f6114475aaf721dc5c84352c21fe0ee557664ab372629eb8b9a4c1f2a5`; compact/body 3.616 byte, sha
`8f062c566feefb72ab11685abf8ca50916034fde748c034908cf684419b96805`. Seed khoá hash file; probe ghi hash schema trong body.

**Camera mở shot** — `pose_mode`, `scale`, `vertical_mode`, `cells` (đúng 9 string):

| Ô | Trường sau giải mã | Kiểu |
|---:|---|---|
| 0 | `target_ref` | ref bắt buộc |
| 1 | `framing_ref` | ref bắt buộc |
| 2 | `lens_mm` | số bắt buộc |
| 3 | `frame_ref` | ref hoặc null |
| 4 | `distance_m` | số hoặc null |
| 5 | `azimuth_deg` | số hoặc null |
| 6 | `vertical_value` | số hoặc null |
| 7 | `focus_ref` | ref hoặc null |
| 8 | `aperture_f` | số hoặc null |

`vertical_mode`: `[]` → null, `["height"]` → height, `["elevation"]` → elevation; hai phần tử, phần tử sai kiểu hoặc
enum khác là lỗi. spherical: ô 3–6 có giá trị, `vertical_mode` đúng một phần tử; rig: ô 3–6 đều `""`,
`vertical_mode=[]`, đoạn đầu `pov`; ô 7–8 cùng rỗng hoặc cùng có giá trị. Giải mã ra đủ 12 trường camera v6.

**Đoạn camera** — `technique, framing, look_mode, direction, path_shape, easing, join, param_keys, cells`;
`cells = [end_ms, framing_ref, look_at_ref?, description, ...giá trị tham số theo param_keys, ...ref theo refs.required]`,
số ô = 4 + |param_keys| + |ref bắt buộc|. Giải mã ra đủ 13 trường đoạn v6.

**Effect** — `technique, direction, easing, param_keys, cells`;
`cells = [start_ms, end_ms, description, ...tham số, ...ref]`, số ô = 3 + |param_keys| + |ref bắt buộc|.

**Ref theo catalog đã ghim**: `pov` → `rig`; `rack_focus` → `focus_from`, `focus_to`; kỹ thuật khác không có. Catalog
ghim có `refs.allowed` không rỗng là lỗi cấu hình trước API.

**Đọc ô**: thời gian theo luật `MotoShotsCompactCodec::time()` (chữ số ASCII, không 0 thừa đầu, ≤ 9 chữ số); số theo
`\A-?(0|[1-9][0-9]*)(\.[0-9]+)?\z`, thứ tự string → cú pháp → chuyển số → hữu hạn → số khác 0 thành 0 → khoảng/luật
nghiệp vụ; ref giữ nguyên văn; description có nội dung, khác `-`; `""` là null chỉ ở ô nullable. Không sửa helper số của
v5/v6.

**Lỗi codec** có code, shot, raw path, tên trường sau giải mã, expected, actual. Nhóm mã: `object.fields`,
`cells.count`, `cells.time`, `cells.number`, `cells.ref`, `cells.text`, `vertical_mode.type`,
`vertical_mode.cardinality`, `vertical_mode.item`, `param_keys.type`, `param_keys.duplicate`,
`param_keys.unsupported`, `param_keys.missing`.

**Luồng**: kiểm nguồn và hợp đồng → snapshot → API → giữ raw → parse giữ object/array → kiểm toàn bộ schema đã ghim
(gồm enum) trên object gốc → codec v4 → kiểm lịch → canonical v1 → kiểm camera → handoff v2 → consumer. Lỗi dựng/chạy
validator là `SCHEMA_CONFIG`/UNSCORED. Schema/codec chọn theo bundle và context đã ghim, không theo `format` trong câu
trả lời. Raw không bị ghi lại thành v6; `CanonicalJson` không đổi.

**Dùng được** theo chính sách v6: đúng schema và giải mã được, RULE PASS, không còn requirements, status theo cơ chế
hiện tại (v8 thêm vào nhánh status của v6).

**Dung lượng**: mục tiêu prompt + schema ≤ 5.201 byte (với schema compact 3.616 byte, instruction ≤ 1.585 byte) là
hạng mục nghiệm thu riêng, đo và báo riêng.

**Quay lui**: v24 → v22 bằng snapshot và selection version.

Preflight offline (07/12): đúng hai hash; body mang đúng schema compact; bộ kiểm tương thích 0 lỗi; 15 enum khớp catalog
1.0.0; không kỹ thuật nào có `refs.allowed`; `cells` là mảng chuỗi; 6/6 object đóng; probe object hợp lệ.

Probe chính thức MotoShots 8.0.0 (07/12, một lần gửi qua `ShotWriterService::$llm`):

| Bằng chứng | Kết quả |
|---|---|
| Schema | file sha `7abd93f6…`, body sha `8f062c56…` (đúng compact) |
| Request | `claude-sonnet-5-5`, API `2023-06-01`, thinking adaptive, effort medium, `max_tokens` 2048, `output_config.format` json_schema, stream, timeout 300 s |
| Transport | HTTP 200, `req_011ChnHKzSeCzqxBEwKKbQMq`, gửi 1 lần, `message_stop`, 8,7 s |
| Phản hồi | `end_turn`, đúng nguyên probe object `moto-shots-v8` |
| Validation | parse được, 0 lỗi schema 8.0.0, so cấu trúc bằng nhau |
| Usage | in 2.800, out 69, thinking 0, đủ usage, $0,00629 |

Kết luận: **provider nhận grammar của MotoShots 8.0.0.** Chưa chứng minh kế hoạch dùng được, camera hay consumer.

## 19. Triển khai D — bước 4–11 (07/12)

**Code.** `MotoContract::SHOTS_FORMAT_V8`; `MotoShotsCameraCodec` thêm `CELLS_VERSION`, `CELL_FIELDS`, `CELLS`,
`decode(…, V8, $catalog)` → `decodeCells()` và `schemaProblem($content, $catalog, V8)` → `cellSchemaProblem()` (v2/v3
giữ nguyên); `MotoShots` chọn codec theo context ghim, kiểm toàn bộ schema 8.0.x trên object gốc (lỗi validator →
`SCHEMA_CONFIG`), context 8.0.x riêng; `MotoPipelineRelease::CINEMATIC_V24` + `cellShots()`; `ShotWriterService`,
`ShotSourceService` thêm v8 vào nhánh compact/status của v6; config v24 (chỉ phase-7, policy = v22 với `format` v8);
rollback v24 → v22. Ngoài các mã tối thiểu, codec có thêm `field.type` (trường enum không phải chuỗi) và
`technique.unsupported` (kỹ thuật ngoài catalog) — chỉ gặp khi schema chưa chặn.

**Feed seed.** v22 bỏ 6.0.1, rev27 và hai link `f033eeb4…`, `f619bf64…`; file của chúng giữ làm bằng chứng. File
`ai_phases_moto_cinematic_3s_v24.php` thêm 8.0.0, rev29, hai link.

**Test (chỉ phần đã sửa).**

| File | Kết quả | Nội dung v8 |
|---|---|---|
| `tests/Unit/MotoShotsCameraTest.php` | 25/25 đạt | schema = D chỉ đổi const (hash), 72 nút/0 union/0 optional, enum = catalog, 11 ca phá schema; roundtrip v6→v8 cả fixture và 16 kỹ thuật trên path + 3 effect (giữ giá trị và kiểu, `"0"`→0, `""`→null, ref nguyên văn); 41 ca lỗi ô có code/subject/path/field (`data.shots.0.camera.cells.4` → `distance_m`), số tràn/underflow; v6 dưới v8 và v8 dưới v6 bị từ chối; không catalog hoặc `refs.allowed` → lỗi cấu hình; schema đầy đủ trên object gốc (`{}`≠`[]`, enum, đảo khoá), lỗi validator → `SCHEMA_CONFIG`; check/handoff/3D input/3D shot/clip/keyframe input của v8 = v6 trừ `versions.codec`, `versions.wire_format`, intent hash; 24/30 fps; context @8; báo cáo dung lượng |
| `tests/Unit/Moto3DCameraCompilerTest.php` | 8/8 đạt | 16 kỹ thuật viết bằng v8 đạt kiểm Phase 7 và biên dịch ra đúng camera plan của v6 ở 24/30 fps |
| `tests/Feature/AiPhaseSeederTest.php` | 10 đạt, 2 skip | seed v24 đúng ID/hash/link, một current rev29, không có 6.0.1/rev27/7.0.0, resolver v24 → rev29/8.0.0 và v22 → rev26/6.0.0, lệch version là mismatch, chạy lần hai không đổi; 7 ca xung đột dừng seed và không ghi gì. 2 skip có sẵn: gói `database/releases/` nằm ngoài git |
| `tests/Feature/MotoLocationsV16FlowTest.php` | 16/16 đạt | v22 chặn pin rev26/6.0.0 trước HTTP; preview rồi apply lên v24; HTTP 400 gửi 1 lần; `travel_m "0"` → FAIL `camera.path.5`, không duyệt; câu trả lời v8 hợp lệ: system = rev29, schema 8.0.0 qua `output_config.format`, raw giữ nguyên, context ghim v8/codec v4; duyệt, consumer đọc được, 3D chặn vì thiếu model, replay không gọi model; rollback v24 → v22 khôi phục selection, run v8 vẫn đọc được; job hàng đợi ghim rev26 hoặc snapshot hỏng dừng trước HTTP, job v24 gửi 8.0.0 một lần |
| Unit liên quan khác | đạt | StructuredOutputRequest 17, AnthropicSchemaCompatibility 10, ShotsCompact 17, ShotsFilm 12, ShotFilmConsumers 6, 3DCameraWiring 5, Scenes/Locations/Script/Design 70 |

**Seed local (bước 7).** Trước seed chụp ba bảng (128/275/307 dòng) ra JSON trong scratchpad; kế hoạch khô trên 63 file
feed chỉ thêm 4 dòng D. Seed: 129/276/309 (+1 schema, +1 phase, +2 link). Kiểm sau seed 13/13 đạt: nội dung + hash schema
và prompt bằng file, `based_on_id` rev26, hai link đúng, một current phase-7 = rev29, rev26 giữ (không current), không có
6.0.1/rev27, resolver v24 → rev29/`moto/MotoShots@8.0.0`, v22 → rev26/`moto/MotoShots@6.0.0`. Seed lần hai không tạo gì.

**Bước 8–10.** Config không cache, không có queue worker (async tắt, queue `sync`). Stormtrooper
`a35cf7dc-45c6-4685-b247-4453bcf7ec38`: preview v22 → v24 chỉ đổi phase-7, DNA `a35ec5bc…` giữ; `--apply` lúc
2026-12-07T12:00:42Z, lịch sử ghi lý do "Pilot Phase 7 schema D". Lượt cũ (rev25 FAIL 26 lỗi, rev26 lỗi 400) giữ nguyên.

**Bước 11 — một lượt thật** (`ShotWriterService::run`, operation `91abb7da-570a-4d14-be36-f6e72c5449de`): sonnet55,
effort medium, max_tokens 128 000, timeout 1 200 s, gửi 1 lần, không tự gửi lại. Run `a3676642-22fe-42c3-b1e7-ea6361af9ec9`
(planning_revision 3), 151,8 s, `end_turn`, in 44 963 / out 21 523 token, $0,305156.

## 20. Nghiệm thu D (07/12)

| Hạng mục | Kết quả |
|---|---|
| Schema / grammar | **Đạt.** Provider nhận MotoShots 8.0.0 (probe + lượt thật). Snapshot: system = rev29 đúng 6 401 B sha `9799afe3…`, không nhúng schema; `output_schema` sha `7abd93f6…` (compact 3 616 B); api_output ghi id `6e42bfbd…`, label `moto/MotoShots@8.0.0`, template = schema. 0 lỗi schema đầy đủ |
| Kế hoạch (lượt thật) | **FAIL — chưa dùng được.** Codec v4 đọc hết cells, kiểm lịch đạt, bộ kiểm camera 0 lỗi; 1 lỗi ngữ nghĩa `MotoShotsFilmCheck.relations.3`: SC04_SH02 `data.shots.7.in_frame.6` = `feature:F1`. PHP chỉ nhận vehicle/character/part/prop/object trong in_frame (`FRAME_KINDS`), còn rev29 (câu luật giống rev26) viết "in_frame lists shown refs" mà không định nghĩa "shown refs", rồi lại cho `feature:Fx` làm điểm ngắm camera ("Aims: shown refs, … or feature:Fx"). Hai miền tham chiếu không được tách rõ: lỗi mơ hồ nằm ở prompt phía ta, sửa ở rev30 (§21). 2 cảnh báo `static_share` (SC04_SH01 600/2 400 ms, SC05_SH03 500/1 400 ms). Raw giữ nguyên, không sửa, không xoá `feature:F1`, không duyệt; selection vẫn null |
| Camera / consumer | **Đạt về đường truyền dữ liệu, chưa nghiệm thu Three.js.** Derived handoff v2 dựng được từ v8: 11 shot, 480 khung @30 fps, versions wire `moto-shots-v8` codec v4, catalog 1.0.0; kỹ thuật dolly 5, truck 3, static 2, macro_slide 1, crane 1, tracking 1; effect zoom 1. Phần 3D chỉ là **khảo sát thiếu binding / tương thích**: script gọi `Moto3DFilmShotSource::inputs` với `assets=[]` và fingerprint giả (`sha256:000…`, `aaa…`, `bbb…`), kết quả 11/11 `blocked`, mỗi shot liệt kê ref thiếu (ví dụ `prop:PR01`, `object:LOC01/O02`, `feature:F1`, `zone:LOC02/Z01`). Dự án Stormtrooper chưa có model 3D; compiler và runtime Three.js mới được kiểm trên fixture (`Moto3DCameraCompilerTest`). **Chưa dựng video Three.js nào từ lượt thật** |
| Dung lượng | **Chưa đạt.** prompt 6 401 + schema 3 616 = 10 017 B so với mục tiêu 5 201 B (dư 4 816 B). rev30 thêm 144 B (10 161 B, §21). Kết luận: phần kỹ thuật D đạt, tối ưu dung lượng chưa hoàn thành |
| Quay lui | v24 → v22 bằng snapshot + selection version (test feature đạt); chưa dùng trên Stormtrooper |
| Còn treo | Lượt kiểm thật với rev30 chờ duyệt chi phí; hướng giảm dung lượng chờ quyết định; dọn candidate A/6.0.1 là đợt riêng; chưa commit |

**Kết luận.** Đã tích hợp D và vượt qua lỗi schema/grammar ở hai lần kiểm thực tế; kế hoạch dùng được và mục tiêu dung
lượng vẫn chưa đạt.

## 21. Phase 7 revision 30 — tách hai miền tham chiếu (07/12)

**Vì sao.** Lượt thật `a3676642` FAIL vì rev29 không định nghĩa "shown refs" mà vẫn cho `feature:Fx` làm điểm ngắm
(§20). Luật chặn PHP đúng thiết kế và giữ nguyên; câu trả lời của lượt đó giữ nguyên.

**Thay đổi.** `phase-7-rev30.md` = rev29, chỉ viết lại hai đoạn mâu thuẫn, không nối thêm câu vá:

| Đoạn | rev29 | rev30 |
|---|---|---|
| Ref hiển thị (dòng 23–27) | "in_frame lists shown refs; … must_show refs stay present …" | "Shown refs are vehicle, character:, part:, prop: and object: only; show a feature:Fx by its design parts. in_frame lists shown refs; … must_show and result must_show_refs take in_frame refs present …" |
| Điểm ngắm (dòng 83) | "Aims: shown refs, location:LOCxx, zone:LOCxx/Zxx or feature:Fx." | "Aims: in_frame refs, location:LOCxx, zone:LOCxx/Zxx or feature:Fx." |

Hai miền khớp đúng code: ref hiển thị = `MotoShotsFilmCheck::FRAME_KINDS` (in_frame `relations.3`, off_frame `relations.6`,
must_show `relations.8`, result `results.2`); điểm ngắm = `AIM_KINDS` (`camera.1`). rev30: 6 545 B (+144), sha
`152ab486966623457fe85be8c11725ddd28ea782a4f79c83db21c8f2c5e53b71`, LF, không BOM.

**Dữ liệu.** rev30 `7c67f081-7756-4a2d-9608-5e8160954b68`, `based_on_id` rev29; link output/shots `b07f0fae…`,
input/api_output_template `d2ea6c73…` → schema 8.0.0 `6e42bfbd…` (schema không đổi). Config v24 liệt kê rev29 và rev30
theo id + sha; resolver chọn bản mới nhất có trong danh mục → rev30. rev29 giữ làm lịch sử (không current); run
`a3676642` vẫn ghim `phase-7@rev29`.

**Test (chỉ phần đã sửa).** `MotoShotsCameraTest` 26/26 (thêm 1 test: rev30 = rev29 với đúng hai đoạn thay thế; danh sách
ref hiển thị trong prompt = `FRAME_KINDS`, phần điểm ngắm thêm = `AIM_KINDS − FRAME_KINDS` = location/zone/feature; trên
SC04_SH02: camera ngắm `feature:F1` với 5 part của F1 trong in_frame → 0 lỗi; thêm `feature:F1` vào in_frame → đúng 1 lỗi
`relations.3` tại `data.shots.5.in_frame.6`, không dùng được; `feature:F1` trong must_show → đúng 1 lỗi `relations.8`; báo
cáo dung lượng 10 161 B). `Moto3DCameraCompilerTest` 8/8. `AiPhaseSeederTest` + `MotoLocationsV16FlowTest` 26 đạt, 2 skip có
sẵn (rev29 không current, rev30 current, 6 link, resolver v24 → rev30, thêm ca xung đột link/text của rev30; luồng v24 gửi
rev30).

**Seed local.** Snapshot trước seed 129/276/309 dòng (`before_seed_rev30_ai_phases.json`, scratchpad); kế hoạch khô đúng 3
dòng mới; seed → 129/277/311; kiểm sau seed 14/14 đạt; seed lặp không đổi. Chưa gọi API với rev30.
