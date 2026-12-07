# Phase 6 v4 — dàn dựng phim theo thao tác (release moto-cinematic-3s-v18, v19)

> Release `moto-cinematic-3s-v19` (mục 7) đổi đầu vào sang cả bản thiết kế: một lượt sonnet55 effort high, tự duyệt
> theo kiểm cấu trúc như v18. Mục 1–6 mô tả v18; mọi điều không nêu ở mục 7 giữ như v18.

Bộ bàn giao cho dev: hợp đồng đã code trong release `moto-cinematic-3s-v18`. Mọi giá trị, mẫu và mã lỗi dưới đây lấy
từ code và test hiện có (`tests/Unit/MotoScenesFilmTest.php`, `tests/Feature/MotoLocationsV16FlowTest.php`).

**Trạng thái tích hợp: Đã tạo đầu ra bàn giao Phase 6; chưa tích hợp Phase 7 và Three.js đọc đầu ra này.**

Hai phần này tách riêng:

- **Bàn giao dữ liệu (đã làm)**: Phase 6 lưu, kiểm và duyệt bản dàn dựng, rồi dựng `moto-scenes-handoff-v1`. Dữ liệu
  đọc được qua `SceneSourceService::approvedHandoff()`.
- **Tích hợp thực thi 3D (chưa làm)**: chưa có bước nào đọc bản bàn giao. Phase 7 và các bước sau từ chối
  `moto-scenes-v4`. Chưa có bộ chuyển tham chiếu nào (mục 3, "Gắn vai sang behavior 3D").

## 1. Phạm vi và tiêu chí nghiệm thu

**Trong phạm vi**

- PHP đọc nguồn và dựng đầu vào `moto-scenes-input-v9`: kịch bản `moto-script-v4` đã duyệt, bản thiết kế mà kịch bản đó
  ghim, chữ bộ địa điểm `moto-locations-v6` đang dùng (không đọc ảnh nền).
- Prompt phase-6 rev 17, schema `MotoScenes 4.0.0` gửi qua Structured Outputs, bộ giải mã hàng gọn, bộ kiểm cấu trúc
  `moto-scenes-check-v12`.
- Catalog thao tác có phiên bản `MotoSceneOperations 1.0.0` cùng từ vựng, ghim theo version và sha256 trong release.
- Lưu lượt, tự duyệt RULE PASS, dựng đầu ra bàn giao `moto-scenes-handoff-v1` kèm bảng dẫn chứng của chính lượt đó.
- Sửa tay bản v4 theo đúng hàng gọn của schema, kiểm lại bằng schema và bộ kiểm trên nguồn lượt gốc đã ghim.
- Các bước sau Phase 6 từ chối rõ ràng bản `moto-scenes-v4` trước khi tạo lượt hay gọi API.

**Ngoài phạm vi**

- Phase 7 và Three.js đọc bản bàn giao.
- Bộ chuyển tham chiếu (`converter`) cho `mount_point`, `part_from_prop`, `vehicle_surface_part`, `tool_from_object`.
- Hành vi phay (milling).
- Hình học, rig, camera và toạ độ.
- Lịch thời gian trong beat.
- Render phim.

**Tiêu chí nghiệm thu**

| # | Tiêu chí | Trạng thái |
|---|---|---|
| 1 | Đầu vào chỉ chứa trường đã chọn, giá trị chép nguyên văn, ID ổn định khi dựng lại | Đạt (unit) |
| 2 | Schema gửi API đúng là schema PHP kiểm (label, sha256, nội dung) | Đạt (feature) |
| 3 | Câu trả lời lưu nguyên văn, không sửa, không tự điền giá trị mặc định | Đạt (unit + feature) |
| 4 | Lỗi cấu trúc / ID / vai / trạng thái bị chặn với mã lỗi riêng | Đạt (unit) |
| 5 | RULE PASS chỉ xác nhận kiểm PHP: `judge: not_run`, `semantic_review: not_run` | Đạt |
| 6 | Bàn giao giữ `source_action_id`, operation, vai, tham chiếu; thời lượng, overlay, nhạc do PHP gắn từ kịch bản | Đạt (unit) |
| 7 | Chọn / render lại ảnh nền không làm cũ; đổi chữ địa điểm làm cũ | Đạt (feature) |
| 8 | Phase 7 và các bước sau từ chối `moto-scenes-v4` trước API | Đạt (feature) |
| 9 | API biên dịch được schema (không lỗi 400) | Đạt (lượt thật `a36393bc`, 05/12: HTTP 200, PASS, status ok, 0 lỗi, $0,177) |
| 10 | Bàn giao không bao giờ đưa cho behavior một tham chiếu khác loại nó nhận; loại cần chuyển đổi được ghi là thiếu | Đạt (unit) |
| 11 | Chặn liên kết tự gắn, vòng cha–con và sai số người thực hiện | Đạt (unit) |
| 12 | Sửa tay v4 theo hàng gọn, kiểm lại schema và bộ kiểm, giữ nguồn ghim, không gọi model | Đạt (feature) |
| 13 | Bàn giao mang bảng dẫn chứng (id, path, value) của đúng lượt đã ghim | Đạt (unit + feature) |

**Các quyết định khi đặc tả không nói rõ**

- Thứ tự `uses`: theo vị trí beat trong kịch bản, rồi `sequence`, rồi **id nền**. Phase 5 cho phép một phần beat do hai
  nền phục vụ, nên mỗi nền là một use riêng. Chỉ trùng đúng bộ (beat, sequence, nền) hoặc thiếu trường mới là lỗi.
- Phần beat `unplated` của Phase 5 cũng thành use, với `background`, `location` và `zone` rỗng.
- Catalog có thêm `ride_through` (chưa có behavior 3D) và `hold_state` (chỉ giữ trạng thái).
- Phase 6 v4 chỉ đọc bộ địa điểm `moto-locations-v6`.
- Bản v4 chỉ được duyệt khi `status = ok`: `partial` nghĩa là còn xung đột chặn nên không bàn giao.
- Màn scene và luồng bàn giao đọc qua `approvedHandoff()`. `approvedSource()` (Phase 7, 3D, …) từ chối v4.
- Sửa tay bản v4 dùng luồng sửa tay sẵn có (`video:scenes-revise`), thay nguyên từng bảng của scene theo hàng gọn
  (mục 5, "Sửa tay bản v4").
- Mỗi operation có đúng `actor_count` người hoặc xe thực hiện: 1, riêng `hold_state` là 0. Người thứ hai phải có action
  riêng hoặc một vai nhận loại đó.
- Một placement giữ nguyên tới khi một thời điểm sau của scene đặt lại chính subject đó. Thứ tự thời điểm là `start`,
  rồi `before:` và `after:` của từng action theo thứ tự trong scene, rồi `end`.
- Bảng dẫn chứng trong bàn giao chỉ gồm các id mà bản dàn dựng trích, theo thứ tự chỉ mục của lượt.
- Dự án mới vẫn mặc định ở v17. Chuyển dự án sang v18 bằng `video:moto-release --apply`.

## 2. Đầu vào — nguồn từng trường và mẫu đầy đủ

Code: `App\Video\Moto\MotoSceneFilmInput::build()`, gọi từ `MotoScenes::filmInputs()`.

| Trường payload | Nguồn | Quy tắc |
|---|---|---|
| `input_format` | hằng `MotoContract::SCENES_INPUT_V9` | `moto-scenes-input-v9` |
| `variables.aspect_ratio` | payload đã ghim của lượt kịch bản (`variables.aspect_ratio`) | nguyên văn |
| `variables.actual_duration_ms` | `derived.total_duration_ms` của kịch bản | nguyên văn, không lấy mức tối đa |
| `story` | `data.story` của kịch bản: `main_idea, logline, hero_beat, final_payoff` | nguyên văn |
| `characters[]` | `data.characters`: `id, role_id, description` | nguyên văn |
| `beats[]` | `data.beats`: `id, act, duration_ms, purpose, visual_intent, action, result, character_ids, part_refs, feature_refs, transition_intent` | `sound_intent`, `overlay_text` và `music_brief` không gửi model; PHP giữ trong context để bàn giao |
| `design.coordinate_system` | `data.motorcycle.coordinate_system` của bản thiết kế kịch bản ghim (`metadata.source.design_stage_id`, kiểm `design_raw_sha256`, giải mã bằng `MotoDesign::decodedRows`) | nguyên văn |
| `design.parts[]` | `data.parts`: `id, kind, name, description, extent` | lọc theo 4 bước bên dưới; không có bề mặt / màu / vật liệu |
| `design.features[]` | `data.features`: `id, name, purpose, visible_expression, parts` | chỉ feature mà beat nhắc |
| `design.connections[]` | `data.connections`: `id, kind, between, description` | chỉ connection chạm part của bước 1–2 |
| `locations[]` | chữ bộ địa điểm v6 đang dùng, giải mã bằng `MotoLocationPlanner::compactData` | `id, name, setting, space, architecture, zones[id,name,purpose,description]`, `objects[]` có `ref` |
| `locations[].objects[].ref` | PHP dựng | `object:<LOC>/<O>`, ví dụ `object:LOC01/O02` |
| `backgrounds[]` | `backgrounds` của chữ địa điểm | `id, name, location, uses (id U), time_of_day, lighting, weather, ground, visible_objects (ref), set_changes (ref + các trường còn lại)` |
| `uses[]` | phân công beat / phần beat của các nền và `unplated` | `id, beat, portion, sequence, background, location, zone`; đánh số `U001…` theo thứ tự ở mục 1 |
| `operations` | catalog release ghim, `MotoSceneOperations::forModel()` | `version, ref_kinds, vocabulary, parent_relations, operations[id, description, actor_kinds, actor_role, actor_count, staging_roles, detail_unknown_allowed]`; không gửi phần thực thi; xem mục 3 |
| `evidence[]` | PHP lập chỉ mục | `id = SRC_` + id các bậc của đường dẫn viết hoa nối `_`; `path` gọi bản ghi theo id; `value` chép nguyên văn; text rỗng không lập chỉ mục |

**Lọc part**

1. Lấy `part_refs` của các beat.
2. Thêm part của các feature trong `feature_refs`.
3. Thêm đầu kia của mỗi connection chạm part ở bước 1–2. Chỉ một bước, không đệ quy.
4. Giữ thứ tự theo thiết kế; `extent` giữ nguyên đơn vị.

**Trường được lập chỉ mục dẫn chứng**

- `story`: `main_idea`, `logline`, `final_payoff`.
- Mỗi nhân vật: `description`.
- Mỗi beat: `purpose`, `visual_intent`, `action`, `result`, `transition_intent`.
- Mỗi part: `description`, `extent`.
- Mỗi feature: `purpose`, `visible_expression`.
- Mỗi connection: `description`.
- Mỗi location: `space`, `architecture`.
- Mỗi zone: `purpose`, `description`.
- Mỗi object: `description`, `position`, `condition`, `present`.
- Mỗi nền: `time_of_day`, `lighting`, `weather`, `ground`, `visible_objects` và từng `set_changes`.
- Mỗi use: `portion`.

**Lỗi dừng trước khi tạo lượt** (đều có chữ "không gọi model")

- Beat nhắc part hoặc feature mà thiết kế không có.
- Use nhắc beat không có, thiếu tên phần, hoặc `sequence` không nguyên dương.
- Hai use trùng (beat, sequence, nền).
- Hai dẫn chứng trùng id.
- Kịch bản không phải v4, bộ địa điểm không phải v6, hoặc sha thiết kế lệch.

**Mẫu đầu vào** (fixture của test; `operations` rút gọn):

```json
{
  "input_format": "moto-scenes-input-v9",
  "variables": {"aspect_ratio":"9:16","actual_duration_ms":15000},
  "story": {"main_idea":"A headlamp drawn, made and ridden","logline":"One line becomes a road light","hero_beat":"B03","final_payoff":"The lamp leads the ride"},
  "characters": [{"id":"CH01","role_id":"ROLE01","description":"The designer"},{"id":"CH02","role_id":"ROLE04","description":"The rider"}],
  "beats": [
    {"id":"B01","act":"design","duration_ms":4000,"purpose":"Purpose of B01","visual_intent":"The study under the lamp","action":"Action of B01","result":"Result of B01","character_ids":["CH01"],"part_refs":["P13"],"feature_refs":[],"transition_intent":"Match the sketch line to the tank"},
    {"id":"B02","act":"assembly","duration_ms":5000,"purpose":"Purpose of B02","visual_intent":"Visual of B02","action":"Action of B02","result":"Result of B02","character_ids":["CH01"],"part_refs":["P02"],"feature_refs":["F1"],"transition_intent":""},
    {"id":"B03","act":"ride","duration_ms":6000,"purpose":"Purpose of B03","visual_intent":"Visual of B03","action":"Action of B03","result":"Result of B03","character_ids":["CH02"],"part_refs":[],"feature_refs":[],"transition_intent":""}
  ],
  "design": {
    "coordinate_system": {"x":"forward","unit":"mm"},
    "parts": [
      {"id":"P01","kind":"body","name":"Frame","description":"Frame of the bike","extent":{"length":1400,"unit":"mm"}},
      {"id":"P02","kind":"body","name":"Tank","description":"Tank of the bike","extent":{"length":410,"unit":"mm"}},
      {"id":"P10","kind":"body","name":"Fork","description":"Fork of the bike","extent":{"length":760,"unit":"mm"}},
      {"id":"P13","kind":"body","name":"Headlamp shell","description":"Headlamp shell of the bike","extent":{"length":180,"unit":"mm"}}
    ],
    "features": [{"id":"F1","name":"Front line","purpose":"Carry the eye forward","visible_expression":"Raked fork","parts":["P10"]}],
    "connections": [
      {"id":"C01","kind":"bolted","between":["P02","P01"],"description":"The tank bolts to the frame"},
      {"id":"C03","kind":"pressed","between":["P10","P01"],"description":"The fork presses into the head tube"}
    ]
  },
  "locations": [
    {"id":"LOC01","name":"Studio","setting":"interior","space":"A brick studio","architecture":"Tall windows",
     "zones":[{"id":"Z1","name":"Desk","purpose":"Drawing and fitting","description":"The desk and bench"}],
     "objects":[
       {"ref":"object:LOC01/O01","id":"O01","name":"Drawing desk","zone":"Z1","description":"Drawing desk of the set","material":"Steel","position":"Under the window","condition":"In use","present":true},
       {"ref":"object:LOC01/O02","id":"O02","name":"Bench vise","zone":"Z1","description":"Bench vise of the set","material":"Steel","position":"Against the north wall","condition":"In use","present":true}]},
    {"id":"LOC02","name":"Road","setting":"exterior","space":"A coast road","architecture":"Low stone wall",
     "zones":[{"id":"Z1","name":"Lane","purpose":"Riding","description":"The near lane"}],
     "objects":[
       {"ref":"object:LOC02/O02","id":"O02","name":"Barrier","zone":"Z1","description":"Barrier of the set","material":"Steel","position":"At the bend","condition":"In use","present":true}]}
  ],
  "backgrounds": [
    {"id":"BG01","name":"View BG01","location":"LOC01","uses":["U001"],"time_of_day":"Late morning","lighting":"Soft window light","weather":"Dry","ground":"Concrete","visible_objects":["object:LOC01/O01"],"set_changes":[]},
    {"id":"BG02","name":"View BG02","location":"LOC01","uses":["U002"],"time_of_day":"Late morning","lighting":"Soft window light","weather":"Dry","ground":"Concrete","visible_objects":["object:LOC01/O02"],"set_changes":[{"ref":"object:LOC01/O02","condition":"The tank clamped in the vise"}]},
    {"id":"BG03","name":"View BG03","location":"LOC02","uses":["U003","U004"],"time_of_day":"Late morning","lighting":"Soft window light","weather":"Dry","ground":"Concrete","visible_objects":["object:LOC02/O02"],"set_changes":[]},
    {"id":"BG04","name":"View BG04","location":"LOC02","uses":["U005"],"time_of_day":"Late morning","lighting":"Soft window light","weather":"Dry","ground":"Concrete","visible_objects":["object:LOC02/O02"],"set_changes":[]}
  ],
  "uses": [
    {"id":"U001","beat":"B01","portion":"whole","sequence":1,"background":"BG01","location":"LOC01","zone":"Z1"},
    {"id":"U002","beat":"B02","portion":"whole","sequence":1,"background":"BG02","location":"LOC01","zone":"Z1"},
    {"id":"U003","beat":"B03","portion":"approach","sequence":1,"background":"BG03","location":"LOC02","zone":"Z1"},
    {"id":"U004","beat":"B03","portion":"pass","sequence":2,"background":"BG03","location":"LOC02","zone":"Z1"},
    {"id":"U005","beat":"B03","portion":"pass","sequence":2,"background":"BG04","location":"LOC02","zone":"Z1"}
  ],
  "operations": "(MotoSceneOperations::forModel(catalog) — xem mục 3)",
  "evidence": [
    {"id":"SRC_STORY_MAIN_IDEA","path":"story.main_idea","value":"A headlamp drawn, made and ridden"},
    {"id":"SRC_CH01_DESCRIPTION","path":"characters.CH01.description","value":"The designer"},
    {"id":"SRC_B01_ACTION","path":"beats.B01.action","value":"Action of B01"},
    {"id":"SRC_B01_TRANSITION_INTENT","path":"beats.B01.transition_intent","value":"Match the sketch line to the tank"},
    {"id":"SRC_P02_EXTENT","path":"design.parts.P02.extent","value":{"length":410,"unit":"mm"}},
    {"id":"SRC_F1_VISIBLE_EXPRESSION","path":"design.features.F1.visible_expression","value":"Raked fork"},
    {"id":"SRC_C01_DESCRIPTION","path":"design.connections.C01.description","value":"The tank bolts to the frame"},
    {"id":"SRC_LOC01_Z1_PURPOSE","path":"locations.LOC01.zones.Z1.purpose","value":"Drawing and fitting"},
    {"id":"SRC_LOC01_O02_POSITION","path":"locations.LOC01.objects.O02.position","value":"Against the north wall"},
    {"id":"SRC_LOC02_O02_POSITION","path":"locations.LOC02.objects.O02.position","value":"At the bend"},
    {"id":"SRC_LOC01_O01_PRESENT","path":"locations.LOC01.objects.O01.present","value":true},
    {"id":"SRC_BG02_VISIBLE_OBJECTS","path":"backgrounds.BG02.visible_objects","value":["object:LOC01/O02"]},
    {"id":"SRC_BG02_CHANGE_O02","path":"backgrounds.BG02.set_changes.O02","value":{"ref":"object:LOC01/O02","condition":"The tank clamped in the vise"}},
    {"id":"SRC_U004_PORTION","path":"uses.U004.portion","value":"pass"}
  ]
}
```

Fixture đầy đủ có 76 dẫn chứng; ở đây chỉ trích một dòng cho mỗi loại đường dẫn.

**Context lưu cùng lượt** (để kiểm lại không sinh bộ ID khác):

- `beats` (id), `characters`, `parts`, `features`.
- `locations` gồm `{LOC: {zones, objects}}`.
- `uses`, `evidence` (id → `{path, value}`), `operations` (catalog đầy đủ).
- `script{beats (id, act, duration_ms, visual_intent, transition_intent, sound_intent, overlay_text), music_brief, total_ms}`.
- `format`, `release`, `input_format`, `check_version`, `planner_version`.

**Nguồn ghim** (`metadata.source`):

- `script`: token của kịch bản.
- `design`: `{design_stage_id, design_raw_sha256}`.
- `locations`: `{version: locations-text-source-v1, stage_id, content_hash, source_fingerprint}`, chỉ của lượt chữ.
- `operations`: `{version, sha256}`.

Chọn hoặc render ảnh nền và catalog mới hơn đều không làm cũ. Đổi kịch bản, thiết kế hoặc chữ địa điểm thì làm cũ.

## 3. Catalog operation và từ vựng

File `resources/ai/moto/releases/moto-cinematic-3s-v18/MotoSceneOperations-1.0.0.json`, format `moto-scene-operations-v1`,
sha256 `1476f93aa8e3e8380b8c6cb895b8fa872c1729c3dbcbca3aed9d2f43e8b1a596`. Release ghim tại `policy.scenes.operations`.
`MotoPipelineRelease::sceneOperations()` chuẩn hoá xuống dòng LF, kiểm sha và version, sai thì dừng.
`MotoSceneOperations::problems()` kiểm cấu trúc.

**Dạng tham chiếu**

| Loại | Dạng | Kind khi chạy 3D |
|---|---|---|
| character | `character:CH01` | character |
| vehicle | `vehicle` | vehicle |
| part | `part:P13` | part |
| object | `object:LOC01/O02` (O02 luôn đi kèm location) | object |
| prop | `prop:PR01` (khai trong `resources` trước khi dùng) | tool, chỉ khi đã có hồ sơ prop |

Prop là vật thể riêng. `design_ref = P13` chỉ là quan hệ tham khảo: prop không thừa hưởng hình học, kích thước hay trạng
thái lắp của P13. Chưa có hồ sơ prop thì bước thực thi báo thiếu asset. Đồ vật đã có ở Phase 5 dùng `object:…`, không
khai thêm prop trùng.

**Operation**

Mọi operation có đúng `actor_count = 1` người hoặc xe thực hiện, riêng `hold_state` là 0.

| id | Người / xe thực hiện (`actor_role`) | Vai dàn dựng (* bắt buộc, ? được `unknown`) | behavior 3D | support_status |
|---|---|---|---|---|
| observe | character (actor) | actor*, target* | observe | mapped_unverified |
| wipe_surface | character (actor) | actor*, surface*, tool*? | wipe_surface | mapped_unverified |
| draw_stroke | character (actor) | actor*, surface*, tool*? | draw_stroke | mapped_unverified |
| machine_groove | character (actor) | actor*, machine*, workpiece*, tool? | machine_groove | mapped_mechanism_limited (tiện, không phải phay) |
| fit_part | character (actor) | actor*, part*, mount* | fit_part | mapped_unverified |
| fasten | character (actor) | actor*, target*, tool*? | fasten | mapped_unverified |
| ride_in_stop | character (rider) | rider*, vehicle* | ride_in_stop (grip, seat, peg lấy từ execution_geometry) | mapped_unverified |
| ride_through | character (rider) | rider*, vehicle* | — | no_behavior |
| vehicle_hold | vehicle (vehicle) | vehicle* | vehicle_hold (engine, light lấy từ states) | mapped_unverified |
| hold_state | — | subject* | — | state_only (scene_state) |

- `hand`: operation có người thì nhận `left`, `right`, `both` hoặc `none`. Được `unknown` vì
  `detail_unknown_allowed = ["hand"]`. Operation không có người thì để `""`.
- `start_condition`, `end_condition` và `result` không được rỗng hay `unknown`.
- `execution_requirements.bindings` ánh xạ vai sang object của behavior 3D. Các nguồn: `role:x`, `states:x`,
  `execution_geometry`. Binding có `needs: prop_profile` cần hồ sơ prop.
- `supplied_later` liệt kê thứ bước thực thi phải tự lập: đường đi, điểm tiếp xúc, thời điểm trong beat.

**Gắn vai sang behavior 3D (`accepts` và chuyển đổi)**

Mỗi binding lấy từ `role:x` khai `accepts`, gồm đủ mọi loại tham chiếu của vai đó. Mỗi loại nhận một trong hai giá trị:

- `direct`: behavior nhận đúng loại đó (theo `runtime_kind`).
- Một id trong `reference_conversions`: bước thực thi phải chuyển tham chiếu dàn dựng thành loại behavior nhận.

Không bao giờ đưa tham chiếu dàn dựng thẳng cho một vai behavior không nhận loại của nó. Phase 6 không tạo toạ độ.
Test unit so từng `direct` và từng `to_kinds` với `kinds` của `Moto3DBehaviorCatalog`.

| Operation · vai behavior ← vai dàn dựng | direct | Chuyển đổi |
|---|---|---|
| wipe_surface · surface ← surface | part, prop, object | vehicle → `vehicle_surface_part` |
| machine_groove · tool ← tool | prop | object → `tool_from_object` |
| fit_part · part ← part | part | prop → `part_from_prop` |
| fit_part · mount ← mount | part | object, vehicle, prop → `mount_point` |
| Các binding `role:` còn lại | mọi loại của vai | — |

| Chuyển đổi | Thành loại | Ý nghĩa | converter |
|---|---|---|---|
| `mount_point` | point | Điểm lắp trên vật, xe hoặc prop được tham chiếu; bước thực thi tự đặt điểm | `null` (chưa có) |
| `part_from_prop` | part | Prop được lắp như một part: cần mô hình part dựng từ hồ sơ prop | `null` |
| `vehicle_surface_part` | part | Bề mặt của cả xe: bước thực thi chỉ ra part mang bề mặt đó | `null` |
| `tool_from_object` | tool | Vật trong bối cảnh dùng làm dao cắt: cần hồ sơ tool | `null` |

Trong bàn giao, mỗi binding có `status`:

| status | Khi nào | `ref` |
|---|---|---|
| `bound` | Loại tham chiếu là `direct` | tham chiếu dàn dựng |
| `needs_conversion` | Loại tham chiếu cần chuyển đổi; kèm `conversion`, `to_kinds`, `converter` | `null` |
| `unresolved` | Vai ghi `unknown` | `null` |
| `absent` | Vai không bắt buộc và action không khai | `null` |
| `supplied_later` | Binding không lấy từ vai (`execution_geometry`, `states:x`) | `null` |

`staging_ref` luôn giữ tham chiếu Phase 6 đã ghi. `execution.missing` liệt kê các binding `needs_conversion`,
`unresolved` và `absent`. Action có `missing` khác rỗng, hoặc `support_status` khác `mapped_unverified` và
`state_only`, nằm trong `execution_gaps`.

**Quan hệ cha–con** (`parent_relations`): on, in, held_by, clamped_in, mounted_on, seated_on, worn_by. Với các quan hệ này,
anchor là cha của subject. `beside` và `standing_at` không tạo quan hệ cha–con.

**Từ vựng**

| Danh sách | Giá trị |
|---|---|
| `basis` | source (phải có `evidence_ref`), staging_assumption |
| `paces` | slow, steady, brisk |
| `resource_kinds` | study_piece, hand_tool, material, cloth, wearable |
| `relations` | on, in, held_by, clamped_in, mounted_on, beside, seated_on, standing_at, worn_by |
| `poses` | standing, seated, crouching, kneeling, riding, upright, leaning, lying, face_up, face_down |
| `presence` | present, absent |
| `connection_changes` | attach, detach |
| `transition_kinds` | opening, cut, match_cut, continuous |
| `blocking` | "true", "false" |
| `moments` | start, end, before:ACxx, after:ACxx |

**Thuộc tính trạng thái**

| Thuộc tính | Giá trị | Áp cho |
|---|---|---|
| engine | off, idling, running | vehicle |
| light | off, on | part, vehicle |
| motion | stationary, moving | vehicle, character, part, prop |
| machine | off, running | object |
| surface | clean, wiped, marked, machined, inlaid | part, prop, object |
| completion | in_progress, finished | part, prop, vehicle |
| side_stand | up, down | vehicle |

**Thời điểm và trạng thái**

- `start` và `end` là đầu và cuối scene.
- `before:AC01` và `after:AC01` là ngay trước và ngay sau action đó.
- Thứ tự action trong mảng là thứ tự dàn dựng, không phải lịch thời gian; action chưa có timing không được hiểu là chạy
  song song.
- Trạng thái không khai không có nghĩa là `off`, `false` hay `absent`.
- `unknown` không bao giờ đổi thành giá trị mặc định.
- Mâu thuẫn cấu trúc gồm:
  - hai hàng cùng scene, cùng moment, cùng subject (và cùng property với states);
  - một subject lấy chính nó làm anchor;
  - các placement theo `parent_relations` tạo vòng tại một thời điểm;
  - connection có `child_ref` trùng `parent_ref`;
  - các hàng attach, đọc theo thứ tự action, biến một vật thành tổ tiên của chính nó.

## 4. Prompt, schema và bảng cột compact

| Thành phần | Giá trị |
|---|---|
| Prompt | `resources/ai/moto/releases/moto-cinematic-3s-v18/phase-6-rev17.md`, phase-6 rev 17, id `704e3f11-99e4-419a-aed4-21f66ce4cfc2`, sha256 `9d9c3e19bc50799a1fabcfd61f0dd781f465cc26d1cc337aa74b7690fe69294f`, dựa trên `64b44bf3-55d3-4e5e-b981-bb871d7c4133` |
| Schema | `MotoScenes-4.0.0.schema.json`, id `4b5b2fcb-f18b-4ed4-ba8a-7b975475fe58`, liên kết `output/scenes` và `input/api_output_template` |
| Seeder | `database/seeders/data/ai_phases_moto_cinematic_3s_v18.php` |
| Config | `config/video.php` → release v18: `extends` v17; chỉ đổi Phase 6; `structured_output.actions` có `spec.scenes`; `policy.scenes = {format: moto-scenes-v4, operations: {version, file, sha256}}` |

Schema có 4 khoá trên cùng: `format` (const `moto-scenes-v4`), `status` (`ok|partial|fail`), `data`, `flags`. Mọi object
đóng khoá và mọi khoá đều bắt buộc. Không dùng `pattern`, `minItems`, `uniqueItems` hay union. Ô là chuỗi: `""` là
không áp dụng, `"unknown"` là cần nhưng chưa xác định.

Thước đo cục bộ (bung `$ref`) cho 52 nút, ngang `MotoLocations 6.0.0` (52) và `MotoDesignApiOutput 3.0.0` (53), hai
schema đã qua API thật. Đây không phải ngưỡng của Anthropic.

**Bảng cột** (`MotoScenesFilmCheck::COLUMNS`; prompt liệt kê đúng thứ tự này, test so từng dòng):

| Bảng | Ô |
|---|---|
| `resources` — 6 | `id, name, kind, design_ref, evidence_ref, basis` |
| `staging` — 6, đúng một hàng | `purpose, pace, emotion_start, emotion_end, set_brief, blocking` |
| `detail` — 5, đúng một hàng | `operation, hand, start_condition, end_condition, result` |
| `roles` — 3 | `role, ref, basis` |
| `placements` — 11 | `moment, subject_ref, location, zone, anchor_ref, relation, pose, presence, condition, evidence_ref, basis` |
| `states` — 6 | `moment, subject_ref, property, value, evidence_ref, basis` |
| `connections` — 6 | `action, child_ref, parent_ref, change, evidence_ref, basis` |
| `transition` — 4, đúng một hàng | `from_scene, kind, description, evidence_ref` |
| `conflicts` — 6 | `scene, beat, action, blocking, evidence_ref, note` |

**Khi đổi bất kỳ thành phần nào**: tạo release mới với prompt revision, schema và catalog mới. Không sửa file đã seed.
Cập nhật sha trong config và chạy lại `MotoScenesFilmTest`. Đợt sửa theo review ngày 05/12 sửa prompt rev 17 và
catalog 1.0.0 tại chỗ khi v18 còn chưa seed, rồi tính lại sha trong config. Từ 05/12 v18 đã seed ở DB local (phase-6
rev 17, MotoScenes 4.0.0 và hai liên kết schema), nên không còn ngoại lệ: mọi thay đổi cần release mới.

## 5. Mẫu output, mẫu lỗi, sửa tay và JSON bàn giao

**Output hợp lệ** (PASS, `status ok`, dùng được):

```json
{
  "format": "moto-scenes-v4",
  "status": "ok",
  "data": {
    "resources": [["PR01","Headlamp study","study_piece","P13","SRC_B01_ACTION","source"]],
    "scenes": [
      {"id":"SC01","beats":["B01"],
       "staging":[["The designer studies the headlamp","slow","curious","certain","The desk with the study","CH01 seated at the desk"]],
       "actions":[
         {"id":"AC01","beat":"B01","use_ids":["U001"],"actor_refs":["character:CH01"],"subject_refs":["prop:PR01"],"evidence_refs":["SRC_B01_ACTION"],
          "detail":[["observe","none","CH01 seated at the desk","CH01 looks at the study","The shape is understood"]],
          "roles":[["actor","character:CH01","source"],["target","prop:PR01","source"]]},
         {"id":"AC02","beat":"B01","use_ids":["U001"],"actor_refs":["character:CH01"],"subject_refs":["prop:PR01"],"evidence_refs":["SRC_B01_ACTION","SRC_B01_RESULT"],
          "detail":[["draw_stroke","right","The pencil on the study","The line is drawn","The study carries the line"]],
          "roles":[["actor","character:CH01","source"],["surface","prop:PR01","source"],["tool","unknown","staging_assumption"]]}],
       "placements":[["start","character:CH01","LOC01","Z1","object:LOC01/O01","beside","seated","present","","SRC_LOC01_O01_POSITION","source"]],
       "states":[["after:AC02","prop:PR01","surface","marked","","staging_assumption"]],
       "connections":[],
       "transition":[["","opening","Open on the desk",""]],
       "assumptions":[]},
      {"id":"SC02","beats":["B02"],
       "staging":[["The tank meets the frame","steady","focused","satisfied","The bench with the vise","CH01 standing at the bench"]],
       "actions":[
         {"id":"AC03","beat":"B02","use_ids":["U002"],"actor_refs":["character:CH01"],"subject_refs":["part:P02","object:LOC01/O02"],"evidence_refs":["SRC_B02_ACTION"],
          "detail":[["fit_part","both","The tank in the vise","The tank sits on the frame","The tank is fitted"]],
          "roles":[["actor","character:CH01","source"],["part","part:P02","source"],["mount","object:LOC01/O02","source"]]},
         {"id":"AC04","beat":"B02","use_ids":["U002"],"actor_refs":["character:CH01"],"subject_refs":["object:LOC01/O02","part:P10"],"evidence_refs":["SRC_B02_RESULT"],
          "detail":[["machine_groove","both","The fork in the vise","The groove is cut","The fork carries its groove"]],
          "roles":[["actor","character:CH01","source"],["machine","object:LOC01/O02","staging_assumption"],["workpiece","part:P10","source"]]}],
       "placements":[["before:AC03","part:P02","LOC01","Z1","object:LOC01/O02","clamped_in","","present","","SRC_LOC01_O02_POSITION","source"]],
       "states":[],
       "connections":[["AC03","part:P02","part:P01","attach","SRC_C01_DESCRIPTION","source"]],
       "transition":[["SC01","cut","Cut from the line to the tank","SRC_B01_TRANSITION_INTENT"]],
       "assumptions":[]},
      {"id":"SC03","beats":["B03"],
       "staging":[["The lamp leads the ride","brisk","free","proud","The coast road at the bend","CH02 riding the near lane"]],
       "actions":[
         {"id":"AC05","beat":"B03","use_ids":["U003"],"actor_refs":["character:CH02"],"subject_refs":["vehicle"],"evidence_refs":["SRC_B03_ACTION"],
          "detail":[["ride_through","both","CH02 riding into frame","CH02 passes the bend","The road is crossed"]],
          "roles":[["rider","character:CH02","source"],["vehicle","vehicle","source"]]},
         {"id":"AC06","beat":"B03","use_ids":["U004","U005"],"actor_refs":["character:CH02"],"subject_refs":["vehicle"],"evidence_refs":["SRC_B03_ACTION","SRC_U004_PORTION"],
          "detail":[["ride_in_stop","both","CH02 riding at the bend","The bike stops by the barrier","The rider is at rest"]],
          "roles":[["rider","character:CH02","source"],["vehicle","vehicle","source"]]},
         {"id":"AC07","beat":"B03","use_ids":["U005"],"actor_refs":["vehicle"],"subject_refs":[],"evidence_refs":["SRC_B03_RESULT"],
          "detail":[["vehicle_hold","","The bike at rest","The bike idles","The lamp glows"]],
          "roles":[["vehicle","vehicle","source"]]}],
       "placements":[
         ["start","character:CH02","LOC02","Z1","vehicle","seated_on","riding","present","","","staging_assumption"],
         ["start","object:LOC02/O02","LOC02","Z1","","","","present","","SRC_LOC02_O02_POSITION","source"]],
       "states":[
         ["start","vehicle","engine","running","SRC_B03_ACTION","source"],
         ["after:AC06","vehicle","engine","idling","","staging_assumption"],
         ["end","vehicle","side_stand","unknown","","staging_assumption"]],
       "connections":[],
       "transition":[["SC02","match_cut","From the tank to the road",""]],
       "assumptions":[]}
    ],
    "conflicts": []
  },
  "flags": []
}
```

**Mẫu lỗi**

Lỗi 1 — thiếu ô: `staging` của SC01 chỉ có 5 ô. Kết quả là `FAIL`, không dùng được, `schema`:

```text
data.scenes.0.staging.0: cần đúng 6 ô chuỗi (purpose, pace, emotion_start, emotion_end, set_brief, blocking).
```

Lỗi 2 — ID đúng dạng JSON nhưng sai tham chiếu. Câu trả lời có ba chỗ sai:

- beat `B1` thay vì `B01`;
- thiếu vai `mount` của AC03;
- hai hàng `engine` của `vehicle` tại `start`.

Kết quả: RULE vẫn `PASS` (không phải lượt của dự án khác) nhưng không dùng được, với các requirement:

```text
MotoScenesFilmCheck.12  SC01 nhắc beat B1, không có trong kịch bản.
MotoScenesFilmCheck.36  SC01.AC01: use U001 thuộc B01, không thuộc B1.
MotoScenesFilmCheck.36  SC01.AC02: use U001 thuộc B01, không thuộc B1.
MotoScenesFilmCheck.82  SC02.AC03: thiếu role bắt buộc mount của fit_part.
MotoScenesFilmCheck.67  SC03: hai hàng states cùng khai engine của vehicle tại start.
MotoScenesFilmCheck.15  Beat B01 không nằm trong scene nào.
```

**Nhóm mã lỗi** (đều là requirement, trừ 81)

| Mã | Nội dung kiểm |
|---|---|
| 1–6 | resources |
| 10–18 | id scene, beat, phủ đủ beat, thứ tự, use được phục vụ |
| 20–25 | staging và transition |
| 30–40 | id action, beat và thứ tự, use, dẫn chứng, trùng lặp, subject_refs |
| 41–49 | operation, hand, điều kiện, actor_refs, vai |
| 79 | ref của một vai không có trong actor_refs hay subject_refs |
| 82 | thiếu vai bắt buộc |
| 83 | ref của vai người thực hiện không có trong actor_refs |
| 85 | số actor_refs khác `actor_count` của operation (ví dụ thêm người thứ hai không có vai) |
| 50–61 | placements |
| 86 | placement lấy chính subject làm anchor, hoặc các placement theo `parent_relations` tạo vòng tại một thời điểm (ví dụ hai vật `on` lẫn nhau) |
| 62–67 | states |
| 68–69, 76–78 | connections |
| 84 | connection có `child_ref` trùng `parent_ref` |
| 87 | các hàng attach của scene, đọc theo thứ tự action, biến một vật thành tổ tiên của chính nó |
| 70–75 | conflicts |
| 80 | `status ok` nhưng còn xung đột chặn |
| 81 | `partial` nhưng không còn xung đột chặn (note) |

**Xử lý theo tình trạng**

| Tình trạng | Xử lý |
|---|---|
| Sai schema, thiếu ô, tham chiếu không có | Lưu để xem; `derived` null; không bàn giao |
| `status = fail` | Lưu để xem lỗi |
| Còn conflict `blocking = "true"` (`partial`) | Đọc và hiện được nhưng không tự duyệt và không bàn giao |
| `status = ok`, kiểm đạt | Tự duyệt RULE PASS. Metadata: `basis: rule_pass`, `structural_check: passed`, `semantic_review: not_run` |
| Dàn dựng đủ, behavior chưa hỗ trợ hoặc binding cần chuyển đổi | Vẫn bàn giao; liệt kê trong `execution_gaps` kèm `missing` |

**Sửa tay bản v4**

Dùng luồng sửa tay sẵn có: `SceneWriterService::revise()`, hoặc lệnh console.

```text
php artisan video:scenes-revise {project} {stage} patch.json
php artisan video:scenes-revise {project} {stage} patch.json --apply --expected={patch_hash}
```

Lệnh đầu chỉ xem trước. Lệnh sau lưu bản sửa, với `patch_hash` lấy từ bản xem trước.

Patch thay nguyên từng bảng của scene, viết đúng dạng hàng gọn như schema:

- Bảng của scene sửa được: `staging`, `actions`, `placements`, `states`, `connections`, `transition`, `assumptions`.
- `resources` (cả bảng) của câu trả lời.
- `remove_conflicts` và `remove_flags`: danh sách chỉ số.

```json
{
  "reason": "The set is stated in the location text",
  "scenes": {"SC01": {"staging": [["Staging of the first beat","slow","calm","resolved","The bench under the lamp","The bike at the centre"]]}},
  "resources": [["PR01","Shop rag","cloth","","","staging_assumption"]],
  "remove_conflicts": [0]
}
```

Quy tắc:

- Chỉ sửa được khi kịch bản, thiết kế và chữ địa điểm của lượt gốc vẫn là nguồn đang dùng. Nếu nguồn đã đổi, bản sửa
  bị từ chối; bản sửa không chuyển kế hoạch sang nguồn khác.
- Nguồn hiện hành chỉ dùng để xác định lượt gốc còn hợp lệ. Bản sửa không dựng lại hợp đồng hiện hành (`prepare()`).
  Bản sửa đọc manifest, context kiểm (catalog, chỉ mục dẫn chứng), nguồn và input từ bản ghi của lượt gốc
  (`SceneWriterService::pinnedRun()`), rồi kiểm và lưu trên đúng các thứ đó.
- Release đổi catalog hay prompt revision sau lượt chạy thì bản sửa vẫn giữ catalog 1.0.0, `bundle_hash`, `phase_id` và
  `prompt_sha256` của lượt gốc. Test hồi quy: `test_a_v18_hand_revision_keeps_the_catalog_and_the_contract_its_run_pinned…`.
- Bản sửa chạy lại schema `MotoScenes 4.0.0` và `MotoScenesFilmCheck` theo hợp đồng ghim đó. Hàng thiếu ô, sai mã hay sai
  số người thực hiện đều bị chặn, không tự sửa.
- Gỡ xung đột thì `status` tính lại từ các hàng còn lại: còn hàng có ô `blocking = "true"` thì `partial`, không thì
  `ok`. Patch không được khai `status`.
- Không thêm `prompt_version` (schema v4 không có khoá này).
- Không gọi model. Bản đạt với `status ok` được tự duyệt RULE PASS như một lượt bình thường. Lượt gốc giữ nguyên.
- Không dùng bộ sửa tay kiểu cũ (`work`, `continuity_*`) cho bản v4: khoá cũ bị từ chối và lệnh báo đúng danh sách bảng
  sửa được.

**JSON bàn giao** (`moto-scenes-handoff-v1`, `MotoScenePlanner::film()`, đọc qua `SceneSourceService::approvedHandoff()`).
Trích: một beat, một use, một scene, hai action và bảng dẫn chứng. Chưa có bước nào đọc dữ liệu này.

```json
{
  "version": "moto-scenes-handoff-v1",
  "format": "moto-scenes-v4",
  "operations": {"version": "1.0.0"},
  "total_ms": 15000,
  "music_brief": "Low pulse, rising",
  "beats": [{"id":"B02","act":"assembly","duration_ms":5000,"visual_intent":"Visual of B02","transition_intent":"","sound_intent":"Wrench clicks","overlay_text":"","start_ms":4000,"end_ms":9000}],
  "uses": [{"id":"U002","beat":"B02","portion":"whole","sequence":1,"background":"BG02","location":"LOC01","zone":"Z1"}],
  "resources": [{"ref":"prop:PR01","id":"PR01","name":"Headlamp study","kind":"study_piece","design_ref":"P13","evidence_ref":"SRC_B01_ACTION","basis":"source"}],
  "scenes": [{
    "id": "SC02", "beats": ["B02"], "start_ms": 4000, "end_ms": 9000, "duration_ms": 5000,
    "staging": {"purpose":"The tank meets the frame","pace":"steady","emotion_start":"focused","emotion_end":"satisfied","set_brief":"The bench with the vise","blocking":"CH01 standing at the bench"},
    "transition": {"from_scene":"SC01","kind":"cut","description":"Cut from the line to the tank","evidence_ref":"SRC_B01_TRANSITION_INTENT"},
    "placements": ["…"], "states": [], "connections": ["…"],
    "assumptions": [], "action_ids": ["AC03","AC04"], "conflicts": []
  }],
  "actions": [
    {
      "scene_id": "SC02", "source_beat_ids": ["B02"], "source_action_id": "AC03", "operation": "fit_part",
      "execution": {
        "execution_kind": "behavior", "behavior_id": "fit_part", "support_status": "mapped_unverified", "limits": [],
        "bindings": [
          {"behavior_role":"part","from":"role:part","needs":null,"staging_ref":"part:P02","status":"bound","ref":"part:P02","conversion":null,"to_kinds":null,"converter":null},
          {"behavior_role":"mount","from":"role:mount","needs":null,"staging_ref":"object:LOC01/O02","status":"needs_conversion","ref":null,"conversion":"mount_point","to_kinds":["point"],"converter":null}
        ],
        "missing": [{"behavior_role":"mount","from":"role:mount","staging_ref":"object:LOC01/O02","status":"needs_conversion","conversion":"mount_point"}],
        "supplied_later": ["mount points","fitting path","attachment"]
      },
      "actor_refs": ["character:CH01"], "subject_refs": ["part:P02","object:LOC01/O02"],
      "roles": [{"role":"actor","ref":"character:CH01","basis":"source"},{"role":"part","ref":"part:P02","basis":"source"},{"role":"mount","ref":"object:LOC01/O02","basis":"source"}],
      "use_ids": ["U002"], "evidence_refs": ["SRC_B02_ACTION"], "hand": "both",
      "start_condition": "The tank in the vise", "end_condition": "The tank sits on the frame", "result": "The tank is fitted",
      "placements": [{"moment":"before:AC03","subject_ref":"part:P02","location":"LOC01","zone":"Z1","anchor_ref":"object:LOC01/O02","relation":"clamped_in","pose":"","presence":"present","condition":"","evidence_ref":"SRC_LOC01_O02_POSITION","basis":"source"}],
      "states": [],
      "connection_changes": [{"action":"AC03","child_ref":"part:P02","parent_ref":"part:P01","change":"attach","evidence_ref":"SRC_C01_DESCRIPTION","basis":"source"}],
      "assumptions": []
    },
    {
      "scene_id": "SC03", "source_beat_ids": ["B03"], "source_action_id": "AC05", "operation": "ride_through",
      "execution": {
        "execution_kind": "behavior", "behavior_id": null, "support_status": "no_behavior",
        "limits": ["No behavior of the 3D behavior catalog 1.0.0 rides along a path without stopping: ride_in_stop ends at a stop and ride_off starts from rest."],
        "bindings": [], "missing": [], "supplied_later": ["riding path","speed","lean","body contact"]
      },
      "actor_refs": ["character:CH02"], "subject_refs": ["vehicle"],
      "roles": [{"role":"rider","ref":"character:CH02","basis":"source"},{"role":"vehicle","ref":"vehicle","basis":"source"}],
      "use_ids": ["U003"], "evidence_refs": ["SRC_B03_ACTION"], "hand": "both",
      "start_condition": "CH02 riding into frame", "end_condition": "CH02 passes the bend", "result": "The road is crossed",
      "placements": [], "states": [], "connection_changes": [], "assumptions": []
    }
  ],
  "conflicts": [],
  "blocking": false,
  "execution_gaps": [
    {"source_action_id":"AC02","operation":"draw_stroke","behavior_id":"draw_stroke","support_status":"mapped_unverified","limits":[],"missing":[{"behavior_role":"tool","from":"role:tool","staging_ref":"unknown","status":"unresolved","conversion":null}]},
    {"source_action_id":"AC03","operation":"fit_part","behavior_id":"fit_part","support_status":"mapped_unverified","limits":[],"missing":[{"behavior_role":"mount","from":"role:mount","staging_ref":"object:LOC01/O02","status":"needs_conversion","conversion":"mount_point"}]},
    {"source_action_id":"AC04","operation":"machine_groove","behavior_id":"machine_groove","support_status":"mapped_mechanism_limited","limits":["The behavior machine_groove plays a lathe groove: the workpiece turns in a lathe chuck under a lathe tool. A milling cut on a formed panel is not played by it."],"missing":[{"behavior_role":"tool","from":"role:tool","staging_ref":null,"status":"absent","conversion":null}]},
    {"source_action_id":"AC05","operation":"ride_through","behavior_id":null,"support_status":"no_behavior","limits":["No behavior of the 3D behavior catalog 1.0.0 rides along a path without stopping: ride_in_stop ends at a stop and ride_off starts from rest."],"missing":[]}
  ],
  "evidence": [
    {"id":"SRC_B01_ACTION","path":"beats.B01.action","value":"Action of B01"},
    {"id":"SRC_B01_RESULT","path":"beats.B01.result","value":"Result of B01"},
    {"id":"SRC_B01_TRANSITION_INTENT","path":"beats.B01.transition_intent","value":"Match the sketch line to the tank"},
    {"id":"SRC_B02_ACTION","path":"beats.B02.action","value":"Action of B02"},
    {"id":"SRC_B02_RESULT","path":"beats.B02.result","value":"Result of B02"},
    {"id":"SRC_B03_ACTION","path":"beats.B03.action","value":"Action of B03"},
    {"id":"SRC_B03_RESULT","path":"beats.B03.result","value":"Result of B03"},
    {"id":"SRC_C01_DESCRIPTION","path":"design.connections.C01.description","value":"The tank bolts to the frame"},
    {"id":"SRC_LOC01_O01_POSITION","path":"locations.LOC01.objects.O01.position","value":"Under the window"},
    {"id":"SRC_LOC01_O02_POSITION","path":"locations.LOC01.objects.O02.position","value":"Against the north wall"},
    {"id":"SRC_LOC02_O02_POSITION","path":"locations.LOC02.objects.O02.position","value":"At the bend"},
    {"id":"SRC_U004_PORTION","path":"uses.U004.portion","value":"pass"}
  ]
}
```

**Tra dẫn chứng của đúng lượt đã ghim**

Mọi `evidence_ref` / `evidence_refs` trong bàn giao (ví dụ `SRC_B01_ACTION`) tra trong `plan.evidence` của chính bản
bàn giao:

```php
$handoff = app(SceneSourceService::class)->approvedHandoff($projectId);
$evidence = array_column($handoff['plan']['evidence'], null, 'id');
$evidence['SRC_B01_ACTION']; // ['id' => 'SRC_B01_ACTION', 'path' => 'beats.B01.action', 'value' => '…']
```

- `plan.evidence` lấy từ context lưu cùng lượt (`context.evidence`, id → `{path, value}`). Đó là chỉ mục đã gửi model,
  không dựng lại.
- Bảng gồm mọi id bản dàn dựng trích, theo thứ tự chỉ mục. Test kiểm mọi `evidence_refs` của action đều tra được.
- Không dev nào dựng lại id `SRC_…` từ nguồn hiện hành. Nguồn có thể đã đổi sau lượt chạy; id dựng lại có thể trỏ sang
  giá trị khác hoặc không còn.
- Một bản sửa tay dùng lại đúng các nguồn của lượt gốc, nên bảng dẫn chứng của nó giống lượt gốc.

**Quy tắc cho Phase 7 / Three.js khi tích hợp (chưa làm)**

- Chỉ dùng `binding.ref` khi `status = bound`. Không bao giờ đưa `staging_ref` thẳng cho behavior.
- `needs_conversion` cần bộ chuyển của `conversion`. Hiện `converter` đều là `null`, nên bước thực thi phải báo thiếu
  năng lực, không tự đoán toạ độ.
- `unresolved` và `absent` là thiếu yêu cầu thực thi, không phải lỗi dàn dựng.
- Một action chia thành nhiều đoạn shot thì mọi đoạn giữ cùng `source_action_id` và có chỉ số đoạn.
- Không đổi `operation` khi đổi câu mô tả shot; không làm mất tham chiếu.
- Lập lịch trong `duration_ms` của beat đã duyệt, không chia đều cho các action.
- Overlay, âm thanh, nhạc và thời lượng lấy từ `beats` và `music_brief` của bản bàn giao (PHP gắn từ kịch bản).
- Không ép dữ liệu mới vào cấu trúc cũ: không tạo event giả hay build state giả.
- Cho đến khi Phase 7 đọc v4, `SceneSourceService::approvedSource()` báo "Bản chia scene đã duyệt theo định dạng
  moto-scenes-v4 … các bước sau Phase 6 chưa hỗ trợ định dạng này; không tạo lượt, không gọi model."

## 6. Ma trận kiểm thử và danh sách file

**Ma trận** (đặc tả §9)

| Trường hợp | Kết quả yêu cầu | Test |
|---|---|---|
| Chưa chọn đủ ảnh BG | Phase 6 vẫn chuẩn bị được nếu chữ đủ điều kiện | Feature `test_v18_stages_the_film…` (chưa render ảnh nào) |
| Render / chọn lại ảnh BG | Phase 6 không bị cũ | Feature `test_a_v18_staging_stays_current…` (render và chọn BG01) |
| Đổi chữ địa điểm | Phase 6 bị cũ | Feature, cùng test trên |
| Đổi prompt / schema ở release mới | Lượt cũ đọc theo hợp đồng ghim | Cơ chế sẵn có (manifest và context ghim theo lượt); unit `test_release_v18_reads_film_staging…` xác nhận v17 giữ hợp đồng cũ và v18 chỉ đổi Phase 6 |
| O02 có ở hai location | Phân biệt theo location | Unit, kiểm đầu vào và mã 59 |
| Study tham khảo P13 | Vẫn là prop riêng | Unit, `resources` và `prop:PR01` |
| Beat có hai phần BG | Cả hai use được phục vụ | Unit (B03 trên BG03 và BG04) và mã 18 |
| Thiếu vai dàn dựng bắt buộc | Bị chặn | Unit, mã 82 |
| Thiếu đường chuyển động 3D | Không là lỗi cấu trúc | Unit (mẫu hợp lệ không có đường đi; đường đi nằm trong `supplied_later`) |
| Operation engine chưa hỗ trợ | Báo giới hạn, giữ câu chuyện | Unit, `execution_gaps` |
| fit_part gắn vào object / xe / prop | Không đưa tham chiếu khác loại cho behavior; ghi `mount_point` là thiếu | Unit (AC03 `needs_conversion`, `missing`); unit so mọi `accepts` với `Moto3DBehaviorCatalog` |
| Liên kết tự gắn | Bị chặn | Unit, mã 84 |
| Người thứ hai không có vai | Bị chặn | Unit, mã 85; feature (bản sửa tay có hai actor_refs) |
| Hai vật `on` / `in` lẫn nhau, tự làm anchor | Bị chặn | Unit, mã 86 (cùng thời điểm, và vòng hình thành ở thời điểm sau khi placement đầu còn giữ) |
| Đặt lại subject sang chỗ khác | Không coi là vòng | Unit (subject đặt lại rời anchor cũ, kiểm đạt) |
| Attach làm vật thành tổ tiên của chính nó | Bị chặn | Unit, mã 87 |
| Sửa tay v4 | Hàng sai bị chặn; gỡ xung đột tính lại status; lưu, tự duyệt, giữ nguồn ghim, không gọi model | Feature `test_a_v18_staging_is_revised_by_hand…` |
| Release đổi catalog / prompt sau lượt chạy, rồi sửa tay | Bản sửa giữ catalog, manifest, context và nguồn của lượt gốc | Feature `test_a_v18_hand_revision_keeps_the_catalog_and_the_contract_its_run_pinned…` |
| Tra dẫn chứng của lượt | Bàn giao mang id, path, value của lượt ghim | Unit (bảng dẫn chứng) và feature (bản sửa tay) |
| Hai giá trị trạng thái cùng khoá và thời điểm | Bị chặn | Unit, mã 67 |
| Sai ý nhưng ID hợp lệ | PHP không nhận đã kiểm ngữ nghĩa | Unit: PASS với `judge: not_run` |
| Schema gửi API trùng schema ghim | Đúng label, sha và nội dung | Feature (so `output_config.format.schema`) |
| API biên dịch schema (lỗi 400) | Có một lượt gọi thật | **Chưa chạy** — cần duyệt chi phí |

Chạy test:

```text
php vendor/bin/phpunit tests/Unit/MotoScenesFilmTest.php
php vendor/bin/phpunit tests/Feature/MotoLocationsV16FlowTest.php
php vendor/bin/phpunit tests/Feature/AiPhaseSeederTest.php
```

Test feature dùng DB testing. Chạy từng file một, có khoá `DBTEST.lock`.

**File mới**

- `resources/ai/moto/releases/moto-cinematic-3s-v18/phase-6-rev17.md`
- `resources/ai/moto/releases/moto-cinematic-3s-v18/MotoScenes-4.0.0.schema.json`
- `resources/ai/moto/releases/moto-cinematic-3s-v18/MotoSceneOperations-1.0.0.json`
- `database/seeders/data/ai_phases_moto_cinematic_3s_v18.php`
- `app/Video/Moto/MotoSceneOperations.php`: đọc và kiểm catalog
- `app/Video/Moto/MotoSceneFilmInput.php`: dựng đầu vào
- `app/Video/Moto/MotoScenesFilmCheck.php`: giải mã và kiểm
- `docs/video/moto-phase6-scenes-v4.md`
- Test (ngoài git): `tests/Unit/MotoScenesFilmTest.php`; thêm bốn test vào `tests/Feature/MotoLocationsV16FlowTest.php`

**File sửa**

- `app/Video/Moto/MotoContract.php`: `SCENES_INPUT_V9`, `SCENES_FORMAT_V4`.
- `app/Video/Moto/MotoPipelineRelease.php`: `CINEMATIC_V18`, `filmScenes()`, `sceneOperations()`.
- `config/video.php`: release v18.
- `app/Video/Moto/MotoScenes.php`: nhánh film (`filmInputs`, `filmDesign`, `filmSourceProblem`), phiên bản định dạng,
  check và planner.
- `app/Video/Moto/MotoScenePlanner.php`: `film()`, `binding()`, `FILM_VERSION`.
- `app/Services/Video/Script/ScriptSourceService.php`: `approvedForScenes()`.
- `app/Services/Video/SceneSourceService.php`: `approvedHandoff()`, từ chối v4 trong `approvedSource()`, metadata duyệt.
- `app/Services/Video/SceneWriterService.php`:
  - Structured Outputs (`singleSchema`, `output_schema`, `apiOutputInput`);
  - panel đọc qua `approvedHandoff()`;
  - sửa tay v4 (`FILM_REVISABLE`, `resources`, tính lại status từ ô `blocking`) trên hợp đồng ghim của lượt gốc
    (`pinnedRun()`); `output()` lấy `format` theo context ghim.
- `app/Console/Commands/VideoScenesRevise.php`: mô tả patch v4.
- `resources/views/video-projects/partials/scenes-panel.blade.php`: nhánh hiển thị v4 trong khung cũ. Hiện đủ mọi ô
  đã lưu:
  - dòng thời gian, đạo cụ, xung đột;
  - thao tác thiếu hành vi, kèm `missing`;
  - bảng dẫn chứng của lượt;
  - lưới 3 cột (scene / beat · nền · thao tác / vị trí · trạng thái · liên kết), mỗi action có dòng gắn vai hành vi
    với `status` và chuyển đổi.

## 7. Release moto-cinematic-3s-v19 — dàn dựng từ cả bản thiết kế, một lượt gọi

**Vì sao có v19.** Đầu vào `moto-scenes-input-v9` chỉ gửi các part mà beat nhắc trong `part_refs`/feature, cộng một
bước theo connection. Một part chỉ được nhắc bằng chữ trong `action` (ví dụ đèn pha mà beat không ghi vào `part_refs`)
không tới model, nên model ghi thành xung đột không chặn rồi vẫn trả `ok`. v19 gửi đủ bản thiết kế.

**Không đổi:** schema `MotoScenes 4.0.0`, catalog thao tác 1.0.0, check `MotoScenesFilmCheck`, planner, hợp đồng bàn
giao, mã lỗi, cách duyệt. Lượt cũ (v18 trở về trước) đọc, sửa tay và duyệt theo hợp đồng chúng đã ghim. Danh sách part
đã ghim của lượt cũ không bị vá. Muốn có P23/J12 thì phải chạy một lượt mới dưới v19.

### 7.0 Lịch sử 06/12 — kiểm nội dung bằng AI đã gỡ

v19 từng có thêm một lượt AI kiểm nội dung độc lập (phase-6-review rev1, `MotoScenesReview 1.0.0`) và tối đa 1 vòng tự
sửa. Lượt thật đầu tiên (Stormtrooper, $0,52, 4 lượt gọi) không hội tụ: review lần 2 nêu một điểm mới mà review lần 1 đã
cho qua. Người dùng chọn gỡ cả prompt lẫn code kiểm nội dung và tự sửa:

- Release v19 chỉ còn `phase-6` (rev18, nay ghim rev19) và action `spec.scenes`; không còn `phase-6-review`, `spec.scenes_review`,
  `policy.scenes.review`, `video.moto.scenes_review`, stage `scenes_review`, class `MotoScenesReview`.
- `video.moto.scenes.effort` mặc định `high` (model vẫn `sonnet55`), dùng chung cho mọi release moto
  (`MOTO_SCENES_EFFORT` trong `.env` vẫn ghi đè được).
- "Tạo scene" = 1 lượt gọi tính phí. Đạt kiểm cấu trúc và status `ok` thì tự duyệt (`semantic_review: not_run`), như
  v18. Bản `partial` giữ để xem.
- Trong DB vẫn còn các dòng đã seed (phase-6-review rev1, schema `MotoScenesReview 1.0.0`, 2 liên kết) và 2 lượt
  `scenes_review` của Stormtrooper; code không đọc chúng. Khoá `content_review` mà r2 `a3648786`, r3 `a3648813` ghim
  trong context không còn tác dụng: hai lượt này được đọc và chọn như mọi lượt khác.

### 7.1 Đầu vào `moto-scenes-input-v10`

`MotoSceneFilmInput::build(..., MotoContract::SCENES_INPUT_V10)`. Chỉ phần `design` (và các dòng dẫn chứng của nó) khác
v9:

- Gửi mọi part và mọi connection của bản thiết kế mà kịch bản ghim, theo thứ tự trong thiết kế, dù beat có nhắc hay
  không. Mỗi part có `id, kind, name, description, extent` (kèm đơn vị) đúng như thiết kế. Không gửi surface hay
  material.
- Feature: vẫn gửi những feature mà beat nhắc.
- Kiểm connection trước khi gọi model: `between` rỗng hoặc nhắc part không có trong thiết kế thì ném lỗi
  ("… không gọi model").
- Không viết cứng số lượng, không xử lý riêng P23.

Release chọn đầu vào qua `policy.scenes.input_format` (`MotoPipelineRelease::sceneInputFormat()`). Lượt chạy ghim giá
trị này vào `inputs_version`.

### 7.2 Prompt phase-6 rev19 (v19 ghim; rev18 giữ làm lịch sử)

File `resources/ai/moto/releases/moto-cinematic-3s-v19/phase-6-rev19.md` (id `9404b108…`, sha256 `f02d7bbb…`, dựa
trên rev18 `9625bf2b…`), 1.737 từ / 10.850 byte (rev18: 1.853 / 11.411; đếm sau khi đổi CRLF thành LF). Bảng cột
compact, input v10, `MotoScenes 4.0.0`, catalog 1.0.0 và kiểm cấu trúc giữ nguyên. Các lượt cũ của Stormtrooper giữ
revision đã ghim: r1 `a36393bc` ghim rev17, r2 `a3648786` và r3 `a3648813` ghim rev18.

- Bỏ đoạn giới thiệu repair và mục REPAIR: một lần gọi, không review, không tự sửa.
- Trạng thái động cơ/đèn chỉ khai khi nguồn nói rõ trạng thái vật lý. Tín hiệu âm thanh, kể cả trong
  `transition_intent` (ví dụ tiếng idle tăng), không đủ căn cứ. Quy tắc riêng về máy gia công giữ nguyên.
- Một operation có thể gộp các bước liên quan khi thứ tự, điều kiện và kết quả vẫn rõ. Conflict chỉ ghi vấn đề nguồn
  chưa giải quyết, không giải thích lựa chọn dàn dựng; lựa chọn không được nêu ghi `staging_assumption`.
- Phần mềm thực thi thao tác thuộc thông tin thực thi (cùng nhóm với tọa độ, mount point, đường chuyển động).
- SELF-REVIEW đối chiếu từng beat với action, điều kiện, kết quả, trạng thái/connection; yêu cầu chỉ nằm trong
  assumptions, conflicts hay flags thì chưa được dựng.
- Giới hạn đã chấp nhận: catalog 1.0.0 vẫn cho `blocking "false"` (định nghĩa là ghi chú không chặn), nên schema và
  checker vẫn nhận conflict không chặn. Nếu AI dùng nó để giải thích một lựa chọn dàn dựng hợp lệ thì đó vẫn là lỗi
  đầu ra theo prompt; checker không có nhiệm vụ phát hiện lỗi ngữ nghĩa này.
- Nhãn PASS + status `ok` chỉ xác nhận điều kiện kỹ thuật. Độ đúng nội dung nghiệm thu bằng các trường hợp đối chứng
  trên đầu ra thật.

### 7.3 Màn scene (khung cũ, chỉ thay chữ)

Hộp xác nhận "Tạo scene" ghi: gọi model (effort) một lần — 1 lượt gọi, tính tiền; tự duyệt khi đạt kiểm cấu trúc và
status ok; không đạt thì giữ để xem, không tự sửa.

### 7.4 Chưa làm — thực thi 3D (việc riêng)

Bản dàn dựng đạt kiểm cấu trúc không có nghĩa là dựng được 3D. Còn bốn thiếu hụt hành vi, chưa triển khai và chưa kiểm:

| Vấn đề | Việc còn thiếu |
|---|---|
| `draw_stroke` thiếu tool | Xác định dụng cụ vẽ, có asset/profile |
| `machine_groove` đang dùng cơ chế tiện | Cơ chế phay và dao cắt phù hợp |
| Dải inox cần `part_from_prop` | Bộ chuyển đổi và mô hình bộ phận |
| `ride_through` chưa có behavior | Chạy theo đường, không tự dừng xe |

Phase 7 và Three.js vẫn chưa đọc `moto-scenes-handoff-v1`. `approvedSource()` vẫn từ chối `moto-scenes-v4`.

### 7.5 Triển khai và file

Triển khai:

1. Chạy `php artisan db:seed --class=AiPhaseSeeder` để seed `ai_phases_moto_cinematic_3s_v19.php`: phase-6 rev18 (dựa
   trên rev17) và rev19 (dựa trên rev18), mỗi revision 2 liên kết tới `MotoScenes 4.0.0`. Hoàn tác: ghim lại id/sha
   rev18 trong `config/video.php`; lịch sử, snapshot và selection giữ nguyên.
2. Release mặc định của dự án mới vẫn là v17. Muốn dự án dùng v19 thì phải chuyển release riêng, sau đó tạo một lượt
   scene mới.

File mới:

- `resources/ai/moto/releases/moto-cinematic-3s-v19/phase-6-rev18.md`
- `resources/ai/moto/releases/moto-cinematic-3s-v19/phase-6-rev19.md`
- `database/seeders/data/ai_phases_moto_cinematic_3s_v19.php`

File sửa:

- `app/Video/Moto/MotoContract.php`: `SCENES_INPUT_V10`.
- `app/Video/Moto/MotoSceneFilmInput.php`: `INPUT_FORMATS`, `build(..., $inputFormat)`, `designInput(..., $whole)`.
- `app/Video/Moto/MotoPipelineRelease.php`: `CINEMATIC_V19`, `sceneInputFormat()`.
- `config/video.php`: release v19, `video.moto.scenes.effort` mặc định `high`.
- `resources/views/video-projects/partials/scenes-panel.blade.php`: chữ hộp xác nhận "Tạo scene".

Test (ngoài git):

- `tests/Unit/MotoScenesFilmTest.php`: test v19 về đầu vào v10, release (chỉ đổi Phase 6, effort high) và hợp đồng
  seed/prompt.
- `tests/Feature/MotoLocationsV16FlowTest.php`: một test luồng v19 (cả bản thiết kế, 1 lượt gọi effort high, `partial`
  giữ để xem, đạt và ok thì tự duyệt).
