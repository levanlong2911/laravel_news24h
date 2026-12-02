# Moto 3D — thư viện động tác, bản nháp execution và bộ biên dịch (B2)

## Local Three.js motion clips (engine 1.5.0)

### CCD IK and camera controls (engine 1.6.0)

The local Three.js r160 `CCDIKSolver` addon now runs on the actual skinned render bones after `applySkinPose()`.
`character-ik.js` builds four chains (both arms and legs), with unweighted target bones and bounded rotation around the
anatomical seed pose. Every frame resets local matrices from the timestamp's pose before solving. CCD may reduce contact
error; a correction that worsens it is rolled back. Root travel, effector positions and wrist/ankle directions remain the
timeline/IK targets. The skin report identifies `CCDIKSolver-r160`; the mannequin's analytical solver remains the base pose
and contact planner. The addon is pinned at the same r160 as the local core in `CCDIKSolver.VENDOR.json` (MIT).

`camera-controls` 2.10.1 (MIT, peer Three.js >= 0.126.1) is vendored under `public/assets/vendor/camera-controls/`, with
the npm archive integrity, file hashes and licence in `VENDOR.json`. `applyCameraState()` uses it for the shot camera in
both preview and capture. Export uses absolute `setLookAt(..., false)` and `update(0)` rather than wall-clock damping;
azimuth is reset before each sample, roll is reapplied from the shot, and exact vertical views keep their authored pose.
The source camera functions, lens, framing, easing and timing are not rewritten by the controller.

The interactive model viewer also uses camera-controls for orbit, dolly and truck with damping. It advances via an on-demand
animation loop; the shot camera has its own non-interactive controller. Stage/viewer disposal releases both. No account,
network access, migration, seed, AI call or change to ShotPlan/Execution contracts is required during rendering.

`tests/js/moto3d/ik-camera-libraries.test.mjs` exercises real CCD correction on both GLB bodies, independent instances,
frame-order determinism, exact render-camera placement including roll and poles, and smooth interactive transitions.

The existing character assets now have version 1.1.0 copies, `characters/neutral_male.motion.glb` and
`characters/neutral_female.motion.glb`, with matching `.motion.rig.json` files. Their five local, code-authored clips
are `idle`, `walk`, `sit_down`, `stand_up` and `seated_work`. They are basic motion-reference clips, not motion capture
or a complete stock acting library. The original `.glb` and `.rig.json` files remain in place for old file pins.

`character-animation.js` reads the verified GLB clips through the existing asset loader. Every actor has an independent
AnimationMixer. Clip time is sampled absolutely, not accumulated with wall-clock deltas. Walk phase follows the distance
travelled by the timeline, scaled to the actor's height; clips never move the character root. Idle and seated clips supply
torso motion, while the existing seat geometry, transitions, effector tracks, hand contacts, foot locks and IK keep their
authority. The same provider runs before contact/IK solving in preview, capture, sequence stages and the offline Node check.
Newly pinned renders select these files through the existing character catalogue bindings. No migration, seed, account,
Internet request or AI call is needed. Existing rendered videos are not changed; render a new candidate to use the new clips.

The `motion_reference` extras of the GLB scene declare `format: moto-effector-clips-v1`, the source `height_m` and
`stride_m`, five target node names (`pelvis`, `hand_l`, `hand_r`, `foot_l`, `foot_r`) and the torso `pitch` node. Clips animate
only these target positions and the pitch quaternion, with root motion removed. Unknown rigs, absent nodes, incompatible
tracks and kept root motion are refused as `asset.animation_unsupported`; arbitrary skeletal FBX/GLB clips need an explicit
conversion to this target rig. Characters without clips retain their previous procedural evaluation.

To reproduce the bundled clips after rebuilding/copying the original neutral GLBs, run
`node scripts/moto3d/assets/build_motion_clips.mjs`. The script bakes samples from the existing local pose library, writes
the new GLB/rig copies, and refreshes the catalogue's file hashes, clip metadata and source build script. It does not download
anything. Asset hashes and compatibility are checked by `Moto3DAssetCatalog` and the runtime loader as before.

`stage.raycast()` uses the existing three-mesh-bvh adapter for camera-ray geometry diagnostics on render measurement frames.
Skinned/morphed geometry keeps Three.js's live raycast; static geometry gets a BVH. The render report labels these rays
`diagnostic_only`. GPU pixel masks continue to decide visibility; no thresholds, errors or approval rules are relaxed.

Regression coverage is in `tests/js/moto3d/character-animation.test.mjs` and `character-skin.test.mjs`: actual GLB loading,
independent actors, reverse/shuffled time sampling, height scaling, root travel, old characters, invalid clips, offline checks,
and the BVH diagnostic alongside the pixel mask. Use the existing `procedural-preview.mjs` exporter for a local video proof;
`--verify-existing --verify-seek=true` compares every exported frame in reverse and shuffled order.

Phần này bổ sung cho `docs/video/moto-3d-execution.md` (B1: hợp đồng dữ liệu execution). Nó mô tả thư viện động tác
`resources/ai/moto/3d/Moto3DBehaviorCatalog-1.0.0.json` (format `moto-3d-behavior-catalog-v1`, đọc qua
`App\Video\Moto3D\Moto3DBehaviorCatalog`), bản nháp `Moto3DExecutionDraft`, bộ biên dịch `Moto3DBehaviorCompiler`
(VERSION `moto-3d-behavior-compiler-v2`) và bộ fixture nghiệm thu Razor trong `tests/Fixtures/moto3d-razor/`.

Compiler v2 thử tư thế cúi sâu từ hông trước khi chuyển sang ngồi xổm; runtime giảm tư thế làm việc trong chặng
đi thực sự và đưa lại tư thế tiếp xúc khi đến nơi. Phân bổ thời gian cân theo nhu cầu của các chặng di chuyển,
giữ nguyên biên step và mọi giới hạn tốc độ. `carry_place.policy_version = 2` thêm chặng `hold` sau khi tay rời vật;
kết quả được đọc từ `release.end`, tối thiểu 6 frame. Mức tối thiểu khi cầm sẵn là 1255 ms, khi phải lấy vật là
1400 ms. Đây là chính sách của thư viện, không phải kết luận nguồn sai.

Khi mang bằng hai tay, compiler giữ đường đi của tay chính và lấy mẫu tay phụ theo cung quay của điểm cầm trên từng
khung xuất. Không nội suy tay phụ thành dây cung giữa hai đầu, không tăng dung sai tiếp xúc để cho qua.

`source_off_frame` lấy từ `shot.off_frame` được ghim cùng ngữ cảnh áp dụng. Đèn thuộc danh sách này được kiểm trạng
thái; nếu nguồn đòi ánh hắt mà runtime chưa dựng và đo được, compiler trả `execution.effect_unsupported`. Không đổi
camera để đưa đèn vào hình và không coi yêu cầu ánh sáng đã đạt. Bộ đo ảnh dùng riêng mặt kính phát sáng được tách
từ các tam giác hiện có, tối thiểu 16 pixel và giữ ngưỡng che 25%; không đo cả vỏ đèn. Yêu cầu đọc hình vòng/chi tiết
vẫn cần tiêu chí bố cục riêng.

## 1. Mục của thư viện

Mỗi động tác có đúng các khoá của CONTRACT §9: `id, version, title_vi, actor_kinds, objects, parameters, stages,
duration_ms, writes, blend, compiles_to, tolerances, results, conflicts, fits`, và khoá tuỳ chọn `results_when`.

- **objects**: vai → `{kinds: [vehicle|part|object|tool|character|point], required, prop_ids?}`. Vai kiểu `tool`
  có `prop_ids` thì resource phải dựng từ một trong các mục đó của thư viện đạo cụ (D).
- **parameters**: tập con JSON Schema (`type, properties, required, enum, minimum, maximum, items, minItems, maxItems,
  additionalProperties:false, default`). Đơn vị nằm trong tên: `_m` mét, `_deg` độ, `_ms` mili giây, `_mps` m/s.
  Toạ độ `[x, y, z]` nằm trong hệ của đối tượng tham số nói tới (vd `path` của `draw_stroke` trong hệ của vai `surface`).
  `stand_azimuth_deg` / `stand_distance_m`: người đứng cách điểm làm việc `stand_distance_m` (ngang), ở phương vị
  `stand_azimuth_deg` quanh điểm đó trong hệ của đối tượng (0 = +Z của hệ; hệ xe: 0 trước xe, 90 bên trái người lái),
  mặt hướng vào điểm. Giá trị mặc định chỉ dùng khi biên dịch, không ghi ngược vào binding.
- **stages**: các chặng chơi theo đúng thứ tự, binding chơi mọi chặng. Phân bổ (`Moto3DBehaviorCatalog::allocate()`):
  mỗi chặng nhận `share_min / Σshare_min` của bước; nếu sau chặng mà kết quả hiện từ đó (`readStage()`) còn ít hơn thời
  gian đọc (`result.min_frames` khung = 250 ms ở 24 fps), thời gian được chuyển sang các chặng sau (mỗi chặng tới
  `share_max`) lấy từ chính chặng đó rồi các chặng trước (muộn trước, mỗi chặng tới `share_min`). Biên làm tròn ms;
  mốc bước không bao giờ dời. Không đủ → `execution.duration_conflict` có số.
- **writes**: mẫu khoá thuộc tính chỉ dùng `{actor}` và `{objects.<vai>}` (đúng cách B1 mở rộng). Mẫu nêu vai binding
  không có thì bỏ. `binding.writes` = đúng tập mở rộng (`Moto3DBehaviorCatalog::writes()`), sắp xếp. Vì mẫu không phụ
  thuộc tham số, động tác tay khai cả hai tay (`hand_l`, `hand_r`).
- **compiles_to**: `core` (actions, tracks, contacts, attachments, vehicle_motion), `execution` (danh sách sinh ra),
  `action` (`default`, `low: {below_m, kind}` khi điểm làm việc thấp hơn → `crouch_inspect`, `by_role`, `by_parameter`)
  và `plan_keys` (thuộc tính plan không có khoá execution: khớp `joint:Pnn.<khớp>.value`, `vehicle_motion.lean_keys`) —
  bộ biên dịch tự kiểm xung đột cho chúng.
- **results** luôn phải có; **results_when** chỉ khi `when.roles` có đủ / `when.parameters` khớp. `from:
  <chặng>.start|end` là lúc muộn nhất kết quả hiện; chỗ giữ chỗ trong `value` do bộ biên dịch điền: `{item:<tên>}` id
  một mục của binding, `{parent:<vai>}` cha mà part nhận ở điểm lắp, `{actor.hand}` tay đang giữ vật (receive_object),
  `{parameters.<tên>}`, `{stop}`, `{vehicle_position}`, `{pose:portion}`. Giá trị dài hơn một chỗ giữ chỗ (vd
  `"{actor}.hand_l"` của hold_upright) được điền `{parameters.<tên>}` rồi `{actor}`/`{objects.<vai>}`; chỗ nào không có giá
  trị → `execution.parameter_invalid`, không ghi kết quả có chữ `{`.
- **held** (tuỳ chọn, W3): `{roles, skip, stage_min_ms, unheld_min_ms}` — xem §2.1.
- **compiles_to.carry_speed** (tuỳ chọn, W3): `{light_max_extent_m, light_mps, bulky_mps}` — giới hạn tốc độ mang theo
  tải, xem §2.2.
- **fits**: `operations, part_kinds, start_status, end_status` (hoặc null) — chỉ để xếp hạng ứng viên, không quyết định.

## 2. Danh sách động tác, thời lượng tối thiểu và căn cứ

Tối thiểu = bước ngắn nhất mà phân bổ của thư viện cho mỗi chặng đủ thời lượng vật lý của nó (cột căn cứ) và kết quả
đọc được ≥ 6 khung. `Moto3DBehaviorCompilerTest::test_every_behavior_plays_its_shortest_step_and_not_one_millisecond_less`
biên dịch mỗi động tác (một binding thật của Razor) ở đúng tối thiểu → không có xung đột thời lượng, đủ chặng, kết quả
đủ khung; ở tối thiểu − 1 ms → `execution.duration_conflict`. Không có một con số chung cho mọi thao tác tay.

| Động tác | Tối thiểu (ms) | Phân bổ ở tối thiểu (ms) | Căn cứ chặng (ms) |
|---|---:|---|---|
| `draw_stroke` | 800 | approach 150 · operate 400 · finish 250 | hạ bút từ 3 cm 150; nét ngắn nhất đọc được 300; đọc 250 |
| `screen_gesture` | 750 | approach 200 · operate 300 · finish 250 | đưa tay ~0,3 m 200; một lần kéo/xoay 300; đọc 250 |
| `walk_to` | 550 | travel 300 · finish 250 | một bước chân 300; dừng + đọc 250; tốc độ ≤ `max_speed_mps` (1,8) |
| `observe` | 650 | approach 150 · hold 500 | quay đầu 150; nhìn đọc được 250 |
| `slide_object` | 1100 | approach 244 · grasp 109 · operate 497 · release 250 | với 200; áp tay 100; đẩy 400; buông + đọc 250; vật ≤ 1 m/s |
| `receive_object` | 750 | approach 363 · grasp 137 · hold 250 | với ~0,45 m 300; nắm 120; giữ đọc 250 |
| `roll_sheet` | 1150 | approach 102 · grasp 102 · operate 696 · finish 250 | tới 100; nắm 100; ≥ 2 lượt 0,3 m ở 1 m/s 600; đọc 250 |
| `machine_groove` | 1000 | approach 156 · operate 594 · finish 250 | tay tới vô lăng 150; ≥ 250 mỗi chi tiết, 2 chi tiết 500; đọc 250 |
| `bend_tube` | 900 | approach 120 · grasp 120 · operate 410 · finish 250 | tới 100; nắm 100; kéo cần 90° ~0,4 m 400; đọc 250 |
| `lift_transfer` | 1250 | approach 234 · grasp 157 · operate 609 · release 250 | tới 200; nắm 150; nhấc + hạ 300 + mang tối thiểu 300; đọc 250; mang ≤ 1,2 m/s |
| `fasten` | 750 cầm sẵn (phải lấy dụng cụ: 979; có cả bút dấu: 1228) | grasp 38 (bỏ) · approach 62 · operate 250 · finish 150 · hold 250 (lấy dụng cụ ở 979: grasp 300 · approach 100 · operate 294 · finish 167 · hold 118) | với 200 + nắm 100 khi phải lấy (X2); đặt dụng cụ 100; ≥ 1 nhịp siết 250; rút dụng cụ / vạch dấu 150; đọc 250 |
| `fit_part` | 1000 (cầm sẵn: 1000) | approach 200 · grasp 100 · travel 150 · operate 300 · release 250 | với 200; nắm 100; mang tối thiểu 150; lắp 2 chi tiết 300; đọc 250; đi ≤ 1,8, mang ≤ 1,5 m/s |
| `wipe_surface` | 800 cầm sẵn (phải lấy khăn: 1400) | grasp 40 (bỏ) · approach 110 · operate 400 · finish 250 (lấy khăn ở 1400: grasp 300 · approach 150 · operate 700 · finish 250) | với 200 + nắm 100 khi phải lấy (X2); áp khăn 150; một lượt ≥ 0,3 m ở 1 m/s 300; đọc 250 |
| `sew_stitch` | 850 | approach 132 · operate 468 · finish 250 | đặt kim 120; ≥ 1 lần kéo chỉ 400; đọc 250 |
| `plug_connector` | 1000 | approach 385 · grasp 153 · operate 212 · release 250 | tới + với 200; nắm 100; căn + cắm 200; đọc 250 |
| `carry_place` | 1400 (cầm sẵn: 1113) | approach 253 · grasp 169 · travel 476 · operate 252 · release 250 (cầm sẵn ở 1113: approach 167 · grasp 112 · travel 334 · operate 250 · release 250) | tới 200; nắm hai tay 150; mang 300; hạ 0,1 m 250; đọc 250; mang theo tải §2.2 |
| `press_switch` | 650 | approach 279 · operate 121 · finish 250 | ngón tới nút 200; bấm 100; đọc 250 |
| `mount_vehicle` | 900 | approach 240 · operate 410 · finish 250 | bước cạnh xe 200; vung chân qua yên 400; tay chân vào vị trí + đọc 250 |
| `hold_upright` | 800 | approach 200 · hold 600 | hạ chân 200; giữ đọc 250 |
| `pull_stand` | 1000 | approach 333 · grasp 117 · operate 300 · release 250 | cúi tới tay kéo 250; nắm 100; kéo 300; đọc 250; giá ≤ 1 m/s; `handle`: `end` (đầu −X của giá, mặc định) hoặc `nearest` (điểm trên mép mặt trên giá gần người nhất lúc bước bắt đầu) |
| `don_gear` | 1700 (cầm sẵn: 1350) | grasp 195 · operate 1051 · finish 204 · hold 250 (cầm sẵn ở 1350: grasp 135 · operate 765 · finish 200 · hold 250) | cầm mũ 150; đội mũ 400 + 2 găng × 250 = 900; tay về ghi đông 200; đọc 250 |
| `ride_off` | 800 | operate 150 · travel 650 | vặn ga 150; xe lăn bánh 400 |
| `ride_in_stop` | 1000 | travel 429 · operate 321 · finish 250 | chạy vào 300; phanh 300; chống chân + đọc 250 |
| `deploy_sidestand` | 700 | approach 200 · operate 250 · finish 250 | chân tới chống 200; đá chống 250; nghiêng + đọc 250 |
| `turn_bars` | 550 | operate 300 · finish 250 | quay lái 300; đọc 250 |
| `dismount_walk` | 1000 | operate 450 · travel 300 · finish 250 | vung chân xuống 450; bước ra 300; đọc 250 |
| `vehicle_hold` | 250 | hold 250 | đọc 250 |

Ngoài độ dài bước, bộ biên dịch còn kiểm tốc độ theo quãng đường thật (đường thẳng giữa các vị trí — cận dưới, không
tính đi vòng vật cản): đi bộ ≤ 1,8 m/s (`walk_to.max_speed_mps`; đi tới chỗ làm việc của mọi động tác khác cũng 1,8 —
`max_speed_mps` của slide_object/wipe_surface là tốc độ của vật/khăn, không phải bước đi), mang vật theo tải (§2.2),
`fit_part` ≤ 1,5, `lift_transfer` ≤ 1,2, đầu bút ≤ 0,6, khăn ≤ 1,2, kim chỉ ≤ 1,5, phôi qua máy lăn ≤ 1,5, dao tiện ≤ 0,5,
giá chống ≤ 1,0 m/s; hai chi tiết cầm cùng lúc cách nhau ≤ 0,6 m. Mỗi vi phạm là `execution.duration_conflict` với
`expected {max_mps, min_ms}` và `actual {distance_m, ms, mps}`.

### 2.1 Vật đã ở trong tay khi bước bắt đầu (`held`, W3)

`held: {roles, skip, stage_min_ms, unheld_min_ms, unheld_stage_min_ms?}` có ở `fit_part` (`part`, `part_2`; bỏ approach + grasp), `carry_place`
(`part`; bỏ approach + grasp), `don_gear` (`helmet`, `glove_l`, `glove_r`; bỏ grasp) và (X2) `fasten` (`tool`, `marker`;
bỏ grasp) và `wipe_surface` (`tool`; bỏ grasp). X2: hai động tác dụng cụ này có chặng `grasp` đầu tiên; khi dụng cụ
không ở tay làm việc lúc bước bắt đầu, binding **lấy** nó ở chỗ nguồn/fill đặt (`fetchTool`: không với tới từ chỗ đứng
thì bước tới chỗ đứng làm việc nếu từ đó với tới, không thì đứng cách dụng cụ `PICK_DISTANCE_M`; cổ tay tới điểm grip của
đạo cụ ở `FETCH_REACH_SHARE` 0,67 của chặng, dụng cụ treo trên tay từ cuối chặng, hand_action giữ nó từ lúc tay chạm), và
phân bổ không cầm sẵn dùng cùng thuật toán với `unheld_stage_min_ms` (không chặng nào bỏ) — bước không đủ thì
`execution.duration_conflict` (`expected.min` = `unheld_min_ms`, hoặc `expected.stage_min_ms` khi có thêm bút dấu). Một binding **cầm sẵn** khi mọi vật
của `roles` mà nó cho đều treo trên một tay của chính actor lúc bước bắt đầu — theo `initial_state.parts` của plan (part),
`resources[].parent_at_start` (đạo cụ) và các binding trước nó trong shot (`hand:CHnn.l|r`). Trạng thái của shot trước
được ghi vào plan bằng chính các giá trị đó (vd SC05_SH02 P13 `parent: hand:CH04.r`).

X4 (`fetchAhead`): khi binding kế tiếp của cùng người có luật `held` và dụng cụ của nó (vai `tool` → tay `hand`, vai
`marker` → tay `mark_hand`) còn nằm ngoài tay, thì tay mà binding hiện tại để rảnh (binding không đặt khoá cổ tay, không
có hand_action cho tay đó, không có dụng cụ trong tay đó, và `writes` của nó có `effector:…position` + `hand:…grip` của
tay đó) lấy dụng cụ ngay trong binding hiện tại: với tới điểm grip ở `FETCH_REACH_SHARE` của `unheld_stage_min_ms.grasp`
(300 ms), dụng cụ treo trên tay ở cuối 300 ms đó, rồi tay về tư thế lean trong `leaveMs` cuối binding — binding sau bắt
đầu cầm sẵn. Không lấy khi điểm grip ngoài tầm tay từ chỗ người đang đứng (người không rời việc đang làm để đi lấy), khi
binding ngắn hơn 300 ms + `leaveMs`; khi đó binding sau tự lấy trong chặng grasp của nó hoặc báo vì sao không đủ thời gian.

- Phân bổ (`Moto3DBehaviorCatalog::allocate(..., held: true)`, ms nguyên): chặng trong `skip` giữ đúng
  `ceil(share_min × bước)` — hợp đồng chơi mọi chặng và kiểm của B1 không cho chặng nào dưới share_min — và không có
  chuyển động riêng: chuyển động của chặng kế (mang vật / nhấc mũ) bắt đầu ngay từ đầu bước. Mỗi chặng còn diễn nhận ít
  nhất `share_min` và `stage_min_ms` trừ thời gian bỏ ngay trước nó; các chặng sau chặng đọc giữ đủ thời gian đọc
  (250 ms); phần dư chia theo `share_min` (tối đa `share_max`). Không vừa → dùng phân bổ thường và báo bước quá ngắn.
- Tối thiểu: `duration_ms.min` là bước ngắn nhất của binding cầm sẵn (kiểm thực thi của B1 cũng dùng số này), 
  `unheld_min_ms` là bước ngắn nhất khi phải với và cầm trước — bộ biên dịch báo `execution.duration_conflict` với
  `expected.min` = số đúng trường hợp. `carry_place` 1113 / 1400, `don_gear` 1350 / 1700, `fit_part` 1000 / 1000.
- Căn cứ: `don_gear` cầm sẵn = đội mũ 400 + 2 găng × 250 + tay về ghi đông 200 + đọc 250 = 1350 (V: ≥ 1350); grasp vẫn
  có 135 ms (share_min 0,1) nhưng thời gian đó là phần đầu của động tác nhấc mũ. `carry_place` cầm sẵn = chặng
  approach + grasp ở share_min (25 % bước) + mang ≥ share_min 30 % + hạ 250 + đọc 250 → 1113 ms. `fit_part`: tổng các
  share_min đã là 1000 ms nên cầm sẵn không ngắn hơn, chỉ cho thêm thời gian mang.
- Recipe: carry_place cầm sẵn đặt vật ở tư thế bê trước ngực (`CARRY_AT` = [0, 0,6 h, 0,2 h] — giữa hai tay của
  `poseTargets('carry')`), giữ từ khung 0 khi chưa binding nào trước đó điều khiển cổ tay; không gắn vật vào tay (đã ở
  đó); cuối travel vật ở trên chỗ lắp `lower_m`, cuối operate đúng tư thế nghỉ của part ở chỗ lắp (cổ tay = gốc part −
  R(hướng thân)·vị trí của part trong tay), rồi buông. fit_part làm như vậy với từng chi tiết (cách `approach_offset_m`
  trước chỗ lắp ở cuối travel). don_gear cầm sẵn: hai tay ở vành mũ từ khung 0, không gắn mũ/găng vào tay; găng đã ở một
  tay của actor thì không chuyển sang tay kéo.

### 2.2 Tốc độ mang theo tải (`carry_speed`, W3)

`carry_place.compiles_to.carry_speed = {light_max_extent_m: 0.6, light_mps: 1.8, bulky_mps: 1.2}`: tải có cỡ lớn nhất
(extent thiết kế của part; `size_m` × scale của đạo cụ) ≤ 0,6 m là **nhẹ, cầm tay** → ≤ 1,8 m/s (đi nhanh, bằng giới hạn
đi bộ của thư viện); lớn hơn → ≤ 1,2 m/s. `max_carry_speed_mps` của binding (mặc định 1,8, tối đa 1,8) chỉ hạ được giới
hạn. Căn cứ: tốc độ đi tự chọn của người lớn khoảng 1,3–1,4 m/s, đi nhanh khoảng 1,8 m/s; một vật nhỏ, nhẹ ôm trước
ngực (yên 0,31 × 0,30 × 0,06 m) không buộc đổi dáng đi nên giữ được nhịp đi nhanh; vật dài hơn khoảng một sải vai
(0,6 m) phải dang hai tay, che tầm nhìn xuống sàn → chậm lại cỡ 1,0–1,2 m/s. Khung xe có động cơ (`lift_transfer`) giữ
1,2 m/s.

## 3. Bản nháp execution (`Moto3DExecutionDraft::build($shot, $planDraft, $model, $sources)`)

`$sources = {design: {parts, connections}, timeline: [các shot của kế hoạch đã duyệt theo thứ tự], source_fingerprint}`.
Trả `{document, fixed, fill, compiled, coverage, points, gaps}`:

- `document`: pins (plan null, model, nguồn, ba thư viện, compiler, checker) và một binding cho mỗi (step, actor) — mỗi
  người của bước, hoặc `vehicle` khi bước không có người; `behavior_id`, `phase`… là null/rỗng chờ điền.
- `fixed`: giá trị và mục mà câu trả lời phải giữ nguyên (`Moto3DStructure::fixedErrors`): binding_id, step_id, actor,
  event_ids, start_ms, end_ms, continues.
- `continues` (trên binding đi trước): khi cùng sự kiện và cùng actor chạy tiếp ở **shot kế tiếp** của timeline:
  `{shot_id, binding_id, progress_from}`, progress_from = phần thời gian của sự kiện + actor đó đã diễn tới hết binding
  này (vd EV16 CH04: SC05_SH02 1500 ms rồi SC05_SH03 900 ms → 0,625).
- `points`: mọi điểm tương tác `Moto3DInteractionPoints::fromDesign()` (D) cho; câu trả lời chỉ chọn trong đó.
- `coverage`: mỗi binding với nguồn (`/action_timeline/i`, action, result nguyên văn) và ứng viên xếp theo số chiều
  `fits` mà công việc của shot khớp (rồi theo thứ tự thư viện), `fits_duration` cho biết bước có nằm trong khoảng thời
  lượng không. Chỉ là dữ liệu tham khảo.
- `fill` / `compiled`: phần mô hình điền (behavior, phase duy nhất cho mỗi sự kiện trong cả phim, objects, parameters,
  evidence, resources có evidence + assumption, interaction_points, assumptions) và phần bộ biên dịch ghi (segments,
  writes, mọi danh sách sinh ra).

## 4. Bộ biên dịch (`Moto3DBehaviorCompiler::compile($plan, $execution, $model, $context)`)

Trả `{plan, execution, problems}` (problem theo §4 của CONTRACT, `Moto3DExecutionCheck::problem`). `$context`:
`previous_execution` (execution mà plan đã được biên dịch từ đó, để nhận ra phần nó sinh ra), `tolerances`.

- **Thứ tự**: binding theo `start_ms`. Mỗi binding: có trong thư viện + đúng version + đúng loại actor
  (`execution.unsupported_behavior`), tham số qua schema (`Moto3DExecutionCheck::parameterErrors`, B1;
  `execution.parameter_invalid`), vai đủ + đúng loại + tham chiếu có (`execution.ref_missing`) — sai thì không sinh gì
  cho binding đó. Rồi độ dài bước, phân bổ chặng, recipe của động tác, kết quả.
- **Ghi vào plan (core)**: kind/object/contacts của action của (step, actor); track `character:` (vị trí, hướng),
  `effector:` (cổ tay, bàn chân, `head.look_at`), `vehicle.position` / `engine`, `part:.light`, `joint:` (chống
  nghiêng, lái); attachments (keep_world); `vehicle_motion.lean_keys` (chống nghiêng). Nội suy: vị trí/hướng linear,
  khớp smooth, trạng thái step. Track cổ tay của cùng một tay qua nhiều binding được nối bằng khoá ở tư thế nghiêng
  (lean) theo thân người trong khoảng trống.
- **Quy ước cổ tay (C2)**: mục tiêu của tay là cổ tay; dụng cụ cầm treo trên khung cổ tay quay theo hướng thân. Bộ biên
  dịch đặt cổ tay = đầu dụng cụ mong muốn − R(hướng thân)·(vị trí đầu dụng cụ trong khung cổ tay, từ resource và điểm
  `tool_tip` của đạo cụ). Dụng cụ phải ở trong tay làm việc khi bước bắt đầu (`execution.ref_missing` nếu không).
- **Ghi vào execution**: segments, writes, hand_actions (dáng cầm của điểm grip của đạo cụ), surface_events,
  deformations, mechanisms (khớp đạo cụ của D: `upper_spin/lower_spin`, `die_angle`, `carriage/cross/handwheel`, `spin`,
  `toggle`, `turn`; vị trí `object:`/`tool:`), constraints (contact, support, two_hand_hold, handover, foot_lock với
  target null = khoá tại chỗ chân đứng lúc bắt đầu, wear, joint_limit), expected_results. Mọi danh sách được thay nguyên.
- **Xung đột** (`execution.write_conflict`): track của plan không do bộ biên dịch tạo mà binding cũng điều khiển (giữ
  track của plan, bỏ phần biên dịch); attachment của plan cho vật mà binding đổi cha; `vehicle_motion` có đường/tốc độ
  khi binding điều khiển vị trí xe; lean_keys của plan khi binding chống nghiêng; hai binding chồng thời gian cùng ghi
  một khoá (không blend). **Thời lượng** (`execution.duration_conflict`): bước ngoài `duration_ms`, chặng không đủ thời
  gian đọc, tốc độ vượt giới hạn, kết quả < `min_frames` khung xuất trong bước, khoá trạng thái hoặc attachment sau khung
  cuối. Không bao giờ dời mốc bước, tăng tốc hay bỏ chặng: chuyển động vẫn được dựng trong thời gian nguồn và lỗi ghi rõ
  số để sửa ShotSpec. `execution.contact_lost`: đầu dao tiện không với tới đường rãnh (độ cao, hành trình khớp).
- **Tầm với (W3)**: với người đứng, mọi khoá cổ tay của binding trong lúc tư thế của action đã vào hẳn (sau
  `POSE_BLEND_MS` 250 ms từ đầu, trước 250 ms cuối, hoặc 1/3 bước nếu ngắn hơn) phải nằm trong tầm tay từ vai
  (`character-rig.js`: chiều cao 1,75 m, vai từ pelvis + cột sống nghiêng 0,4 × pitch + ngực nghiêng pitch; lean: pelvis
  [0, 0,512 h, −0,03 h], pitch 20°; crouch: [0, 0,3 h, −0,06 h], pitch 32°; tay 0,186 h + 0,146 h = 0,581 m). Lean không với
  tới mà crouch với tới → action thành `crouch_inspect`; cả hai không tới → `execution.contact_lost` với `expected
  {reach_m}` và `actual {distance_m, miss_m, effector, pose}`. Lean với thấp nhất tới 0,80 m, crouch tới 0,41 m.
- **Recipe sửa theo runtime (W3)**: fasten giữ đầu dụng cụ trên chi tiết suốt operate (dụng cụ treo cứng trên khung cổ
  tay nên xoay cổ tay sẽ kéo đầu dụng cụ đi — vòng quay hiện bằng khớp `turn` của đai ốc), tiếp xúc đầu dụng cụ là với
  `fastener` khi có; slide_object đứng ở giữa đường đẩy, cổ tay cách mặt vật `PALM_M` 0,012 m (runtime đo cổ tay, dung sai
  hand_grip 0,015); bend_tube đi theo tay cần quanh khuôn (đi ≤ 1,8 m/s), tay trái chỉ giữ ống khi với tới; sew_stitch
  hiện đường chỉ dọc đường may không có đầu vẽ (`drawn_by: null`, kim ra vào da), kim nằm ở lỗ đầu suốt khoảng kiểm
  tiếp xúc; đi tới chỗ làm việc ≤ 1,8 m/s.
- **Recipe sửa theo runtime (W4)**: slide_object đặt cổ tay cách mép sau của vật (mép phía người đẩy, theo hộp
  `size_m` của đạo cụ) `PUSH_EDGE_M` 0,05 m thay vì giữa mặt vật, và nhấc tay thẳng lên từ chỗ đẩy — mặt vật không bị bàn
  tay che lúc đọc kết quả. machine_groove với 2 chi tiết: mỗi rãnh có khoảng cắt riêng (không còn khoá đầu rãnh sau đè
  khoá cuối rãnh trước — trước đây đầu dao trượt 0,35 m dọc băng máy suốt rãnh 1), giữa hai rãnh và sau rãnh cuối có một
  khoảng chạy dao không cắt (`GROOVE_TRANSFER_SHARE` 0,15 của operate, chia đều), cuối operate dao lùi 0,15 m dọc băng và
  0,05 m ra khỏi mặt cắt (`GROOVE_BACK_OFF_M`) để mặt tiện có vòng rãnh không bị dao che khi đọc kết quả; tiếp xúc đầu dao
  là với từng chi tiết trong khoảng cắt của nó (`tip`, `tip_2`).
- **Camera của fill Razor (W4)**: `azimuth_deg` của nguồn (và hướng fill khi nguồn để null) là hướng thế giới của
  camera − look_at cộng heading xe (CONTRACT §4: 0 = +Z, camera đứng phía nam điểm nhìn); look_at được chọn để camera
  mở đầu và cuối đường đi đứng trong vùng camera của địa điểm. Camera `tracking` nhìn đúng điểm nó bám (camera-rig.js:
  vehicle = tâm hộp nghỉ, part = tâm extent) và offset = camera.start − điểm đó.
- **X2 (30/11)**:
  - Tầm với: crouch của rig hạ sâu dần tới ngồi xổm hẳn (`character-rig.js` `CROUCH` → `DEEP_CROUCH`: pelvis 0,2 h,
    pitch 45°; `crouchDepth()` = độ sâu nhỏ nhất để mọi cổ tay binding điều khiển nằm trong tầm tay, chia đôi tới 1e-4)
    khi có execution; khi người vừa đi vừa ngồi xổm (kéo giá), pelvis giữ độ cao của crouch thay vì dáng đi. reach() của
    compiler đo thêm `deep_crouch`; với tới được → `crouch_inspect`. pull_stand `handle: nearest`: hai tay trên cùng một
    cạnh viền giá (`sideCentre`, `PULL_HAND_SPREAD_M` 0,12), đứng thẳng trước cạnh đó.
  - carry_place: `attach` (`mount` mặc định | `rest`): `rest` hạ vật đúng tư thế nghỉ ở chỗ lắp nhưng để cha là `world`
    (đặt vào, chưa bắt vít); mang một tay mà tay kia đang cầm dụng cụ thì tay kia giữ dụng cụ ở tư thế lean suốt bước
    (hand_action giữ nó) — bước sau làm việc với dụng cụ đó bắt đầu đúng chỗ ấy.
  - screen_gesture: ngón tay rời màn hình trước cuối operate (`leaveMs` = min(200 ms, 1/3 chặng)); machine_groove: rãnh
    nằm trên mặt extent mà pháp tuyến chỉ ra (`faceDepth`), cắt từ tâm về phía dao tới (`grooveRadial`); deploy_sidestand:
    chân đá rời chân chống trước cuối operate về điểm sàn cạnh yên (`floorBeside`, `foot_spread_m` như ride_in_stop).
- **X4 (30/11) — tay rời vật trước khung đọc kết quả** (cùng `leaveMs`; kết quả vẫn đọc từ cuối operate như thư viện):
  - slide_object: cú đẩy xong `leaveMs` trước cuối operate (vật đặt lên mặt đỡ lúc đó, tiếp xúc lòng bàn tay tới lúc đó,
    tốc độ đo trên quãng ngắn hơn), cuối operate cổ tay đã về tư thế lean.
  - roll_sheet: lượt cuối qua máy lăn xong `leaveMs` trước cuối operate (biến dạng tới 1, giữ hai tay tới lúc đó); hai tay
    rời mép tấm ra ngoài `LEAVE_OUT_M` 0,08 m và xuống `LEAVE_DROP_M` 0,15 m (tư thế lean rơi đúng lên tấm cắp ngang hông).
  - plug_connector: giắc cắm xong `leaveMs` trước cuối operate, tay về lean ở cuối operate. Điểm cắm nằm trong hộp extent
    của part (vd điểm bracket J31 ở giữa module) được dời ngược theo `insert_axis` tới mặt hộp mà giắc đi vào
    (`entryFace`), và tiếp xúc `plugged` đo tới part đó (mặt ngoài của nó) thay vì tới điểm bên trong.
  - Đo trên lớp render (X1) của Razor: tập hồ sơ SC02_SH02 /0 31 % → 0–2 %; tấm bình xăng SC03_SH01 35 % → 10,7–21 %;
    giắc SC05_SH02 39 % → 0 %.
- **Idempotent**: phần plan sinh ra được nhận ra vì nó đúng bằng cái execution sinh ra (và cái `previous_execution` sinh
  ra), nên `compile(compile(x)) == compile(x)` (kể cả problems). Plan 1.0.0 không có chỗ ghi binding vào track, nên
  quyền sở hữu là theo khoá (writes + plan_keys) và theo so khớp nguyên văn.

## 5. Razor (fixture nghiệm thu)

- `sources.json`: snapshot chỉ-đọc ngày 29/11 (`Moto3DShotSource::approved()`, `Video3DSourceService::forShots()`,
  `forModel()` thiết kế; mô hình a35705d0 approved, manifest không kèm validation). Sinh bằng script trong scratchpad
  `moto3d/exec/b2/` (`snapshot_probe.php` qua `tinker --execute`, `make_sources_fixture.php`).
- `bindings.json`: 36 binding (behavior, phase, objects, parameters, evidence trỏ vào nguồn), resources + điểm dùng, và
  `expected_conflicts` — các xung đột nguồn thật. `plan-fill.json`: giá trị plan mà mô hình điền (vị trí người, hướng xe,
  camera giữ số nguồn, part ngoài xe, màn hình OB04/OB05 không có footprint trong nguồn — có assumption).
- Kiểm độc lập (V, `VERIFY-CONFLICTS.md`) và sửa thư viện (W3): SC05_SH02 nay cầm yên sẵn trong tay (khung đầu), mang
  1,498 m trong 906 ms (1,65 m/s ≤ 1,8 tải nhẹ) — hết xung đột; SC06_SH01 nắm thanh phía nam của giá (`handle: nearest`,
  góc đông-nam cách CH03 0,65 m) — hết xung đột thời lượng; SC04_SH01 STEP03 CH02 đứng phía bắc đuôi xe (nguồn); SC07_SH01
  mũ, găng sẵn trong tay. Khoảng đứng của người được đặt gần hơn ở 12 binding để cánh tay với tới (kiểm tầm với ở §4).
- X4: SC05_SH03 khăn đặt trên bình xăng ở cuối dải (cạnh yên, cách vai trái 0,527 m ≤ tay 0,581 m; đầu dải 0,66 m) —
  tay trái rảnh của CH04 lấy khăn trong STEP01 (`fetchAhead`), STEP02 cầm sẵn: hết xung đột 1000 < 1400 ms. SC02_SH02
  CH02 nhận tập hồ sơ bằng tay phải ở mép đông (mép không quay về camera phía tây; nguồn không nói số tay). SC05_SH02
  giắc vào mặt trái module (`insert_axis` [−1, 0, 0], hướng mặt cắm của giắc). SC08_SH01 / SC09_SH01: mũ đội sẵn trên đầu
  CH05 ngồi trên xe (`parent_at_start: vehicle`), không còn nằm trong tay phải.
- Xung đột còn lại (5 binding; số do bộ biên dịch tính):

| Shot / binding | Bước | Xung đột | Nguồn |
|---|---|---|---|
| SC03_SH02 STEP02.CH03 `lift_transfer` | 1300–3000 | khung xe từ gá OB01 tới bàn nâng OB02 cách 4,264 m; chặng mang 551 ms → 7,74 m/s (tối đa 1,2) — cần ≥ 3554 ms | `/locations/LOC02/set_design/objects/0,1/footprint`; kế hoạch đã duyệt tự ghi `blocking` |
| SC04_SH01 STEP02.CH03 `fit_part` | 1000–2000 | tới bàn linh kiện 2,575 m trong 200 ms (12,87 m/s, cần ≥ 1431 ms); mang về đầu xe 2,435 m trong 150 ms (16,23 m/s, cần ≥ 1624 ms) | `/shots/6/continuity_start/placement` (vỏ đèn trên bàn ở Z03), `/scenes/SC04/blocking` |
| SC04_SH01 STEP03.CH02 `fit_part` | 2000–3000 | mang đèn hậu + xi-nhan từ bàn tới đuôi xe 1,743 m trong 150 ms (11,62 m/s, cần ≥ 1162 ms) | như trên; CH02 ở phía bắc đuôi xe |
| SC05_SH01 STEP02.CH04 `walk_to` | 1200–1700 | bước 500 ms < tối thiểu 550 ms; từ nắp P08 tới bàn bọc yên 3,44 m trong 250 ms (cần ≥ 1912 ms ở 1,8 m/s) | `/shots/7/action_timeline/1`, `/locations/LOC04/set_design/objects/2/footprint` |
| SC07_SH01 STEP01.CH05 `don_gear` | 0–1000 | bước 1000 ms < 1350 ms ngay cả khi mũ, găng đã trong tay; chặng đọc chỉ còn 230 ms (< 250) | `/shots/11/action_timeline/0` 0–1000 ms |

- Xung đột camera (W4; số camera giữ đúng nguồn, kiểm bằng `Moto3DCameraCheck` + camera-check.js):

| Shot | Xung đột | Nguồn |
|---|---|---|
| SC05_SH03 | cao 1,1 / xa 1,6 / ngẩng 20° đặt điểm nhìn ở y 0,553; ghế P13 (điểm bám của tracking) ở y 0,934 → camera cao 1,481 (lệch 0,381 > 0,02); camera ở [6,296, 1,481, −1,437]: 0,296 m phía đông và 0,237 m phía bắc vùng Z04 (x 2–6, z −1,2…−0,2); xe đứng yên trên giá nên `tracking` không đưa camera ra sau đuôi | `/shots/9/camera`, `/locations/LOC04/zones/Z04`, giá OB01 |
| SC06_SH01 | azimuth 135 (sau-trái) cách đai ốc trục sau 3 m → camera ở x 7,306: qua mặt trong WALL_E 0,773 m, ngoài Z02 (x ≤ 5,4) 2,323 m; muốn trong Z02 điểm nhìn phải ở x ≤ 3,29 (bánh trước), đai ốc ở x 5,19 thì ra khỏi khung | `/shots/10/camera`, `/locations/LOC05/zones/Z02`, giá OB01 |
| SC09_SH02 | đường crane từ Z04 (z −5…−3) lùi về Z05 (z −2…−0,4) đi qua 1 m sàn không thuộc vùng camera nào (khung 18–36, cách biên 0,402 m) | `/shots/14/camera/path/0`, `/locations/LOC07/zones` |

## Shared furniture interactions (2026-12-01)

- `swing_joint` and `slide_joint` retain absolute joint values, initial door opening and eased peak-speed limits.
- `sit_down` and `stand_up` use the support point of a seat of the set. The person faces the way the seat component faces (a chair has its back behind them); `heading_deg` turns a person on a stool and is a `parameter_invalid` on a chair unless it is the chair's own heading. A support constraint records transition times as `[start_ms,end_ms]` and the seat object it stands on, stays seated until standing up, and never applies a future posture to an earlier action. Standing up from another seat than the one the person sits on, or with no seat, is `ref_missing`.
- The planner keeps the seat the text names (its id, else most words of its name), for standing up the seat the person sits on, else a seat nobody else sits on; seats still alike are `planner.ambiguous_binding`.
- A shot that ends seated hands the seat over: `continuity_in.characters[].support` (Video3DShotService::continuityState with the execution of the shot before, same set only) becomes a `carried` seated support of the next shot from 0 ms, which a `stand_up` ends. ShotPlan poses stay 1.0.0 (no chair pose): sitting on a seat is kept in the execution. A carried seat the next set does not have is a reference problem.
- Jointed GLBs use the existing asset loader and joint handles. Records map moving nodes, parent-frame pivots, axes, limits and node-local grip points. Mismatches refuse export. Only uniform fitting is supported.
- Environment catalogue 1.0.0 remains unchanged. Release 1.1.0 is selected only when a present Phase 5 set object of kind `prop` or `other` with a footprint is named by a rule of its `named_objects` (stool, chair, a hinged door — not a roller, shutter, sliding, garage, revolving or folding door). It turns to the compass facing of the location (`Moto3DCoordinates::compassDeg`, shared with the planner); its footprint is kept at 90°/270°. Another facing is a gap and an assumption (0°). A chair's seat height is an assumption (the location gives the height to the top of its back); a door stands closed with its hinge on its -X edge (assumption). A template that builds no door keeps the object as a plain obstacle and says so. A plan resolves its catalogue by its pinned hash, including preview and export.
- Configuration-only examples are in `themes/interactions`: two prop models and two layouts, each with hinge, drawer, pick/place and sit/stand. `php scripts/moto3d/proof-interactions.php <theme>` plans with the runtime check and pins the `strict` render policy (a hidden result blocks the export, never a warning), then uses the normal capture/export engine with the seek check over every frame.
- Rebuild the original CC0 GLBs with `node scripts/moto3d-assets/build-mechanism-glbs.mjs`. This uses the already-vendored Three.js exporter, not an AI provider or a paid asset service.
- Preview and sequence export resolve the catalogue of each shot separately, so releases 1.0.0 and 1.1.0 may appear on one timeline. Unknown or mismatched pins are refused. This extends the internal runtime payload; the ShotPlan and execution schemas remain 1.0.0.
- The new door/seat mapping requires a measured source object. A door of `set_design.architecture` has only a position in words (no footprint, height or hinge side) and is never converted into an invented door: a step that needs to open it is `planner.role_missing` naming that door and what it lacks.
- Proof exports are in `storage/app/exports/moto3d-wave8-strict-20261201/index.html` (strict: 0 problems, 0 warnings in the four scenes; reverse and shuffled seeks identical on 664/664 frames). `procedural-preview.mjs` keeps `--verify-seek=keyframes` (every reported keyframe plus 25 uniform frames) as its default for quick runs; the proof script passes `--verify-seek=true`. `VIDEO_3D_PROOF_ANGLE=d3d11` can use the local Windows GPU for this harness; production flags are unchanged. Nested moving joints and non-uniformly scaled joint parents are explicitly unsupported.
- Both new exports and `--verify-existing` use `export.mjs`, including its normal plan gates, CDP timeouts and browser cleanup. There is no separate seek-check browser client. Environment releases are read and decoded once per process; runtime serialization resolves each row's catalogue once. Restart long-running workers after deploying changed release files, as with the previous catalogue cache.

## 6. Giới hạn đã biết

- Quãng đường là đường thẳng (không tránh xe, bàn); tầm với của tay không kiểm ở PHP (C1 báo khi IK không tới).
- Chạm ngón tay (screen_gesture) đặt cổ tay sát điểm chạm; mark đo không có `drawn_by` (quy ước cổ tay của C2 sẽ báo lệch
  đầu ngón).
- `dismount_walk`, `mount_vehicle`: runtime ngồi/đứng dậy theo cả khoảng của action, không theo chặng.
- Đồ bảo hộ đội từ shot trước được khai bằng vai `worn_head / worn_glove_l / worn_glove_r` của động tác người lái
  (ride_in_stop, deploy_sidestand, turn_bars, dismount_walk).
- Kết quả `part_at` của `vehicle_hold` (subject `vehicle`) do runtime đọc từ wave 2 (W1).
- Kiểm tầm với của bộ biên dịch chỉ đo khi tư thế action đã vào hẳn; lúc vừa dừng chân (chân còn bước, pelvis chưa vào
  tư thế) runtime có thể lệch thêm vài mm–cm. Người ngồi trên xe không được đo (vai theo yên, ghi đông của thiết kế).
- Vật mang không cầm sẵn: hướng của vật trong tay là hướng lúc nhặt (cha là khung cổ tay quay theo thân, plan không có
  khoá xoay part), nên chỉ vật cầm sẵn — mà fill cho đúng hướng tư thế nghỉ ở chỗ lắp — mới đặt đúng hướng.
- Giá chống SC06: kéo về tây 0,3 m khi xe đã hạ xuống sàn (khoá vehicle.position hạ ở 2630 ms) làm đầu tây của giá (x 3,60)
  lấn 0,24 m vào bánh trước (trục x 3,4975, bán kính 0,345 → chiếm x 3,155–3,840 ở độ cao 0,3 m); trước khi xe hạ thì
  lốp ở trên mặt giá, hở 0,016 m. PHP không kiểm va chạm; hướng "west" là của nguồn.
