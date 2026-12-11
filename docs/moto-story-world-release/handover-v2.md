# Release `moto-current-db-20261210-story-world-v2` — bàn giao

Ngày: 2026-12-10 · Trạng thái: **đã code, đã seed DB `test`, chưa commit, `default_release` không đổi, chưa gọi AI thật.** Sau review, Dune Crest đã chuyển tiếp sang **v3** (xem mục 9). Các mục 1–8 mô tả v2 như khi bàn giao.

## 1. Phạm vi

Phát hành prompt và schema mới cho hai bước Phase 4 để AI tạo lại cả ý tưởng lẫn kịch bản. Không sửa tay JSON, không vá rev 2, không đổi `ScriptRevision`. PHP chỉ kiểm cấu trúc, id và nguồn; không kiểm ngữ nghĩa.

## 2. Phiên bản và file

| Thành phần | v1 | v2 | Id · sha256 |
|---|---|---|---|
| Prompt ý tưởng | phase-4-ideas rev 3 | **rev 4** | `5e1a0ef0-…` · `ddc09f17…e12f8ab5` |
| Schema ý tưởng | MotoScriptIdeas@1.1.0 | **@1.1.1** (chỉ mô tả) | `a5cfa7c8-…` |
| Prompt kịch bản | phase-4 rev 24 | **rev 25** | `0cae681a-…` · `16b114b8…575bc3fee` |
| Schema kịch bản | MotoScript@4.3.0 | **@4.3.1** (chỉ mô tả) | `90750c92-…` |
| Phase 5 | rev 11, MotoLocations@6.0.1 | giữ nguyên | |
| Input format | `moto-script-ideas-input-v3`, `moto-script-input-v10` | giữ nguyên | |

Release v2 kế thừa trực tiếp v1. Nó chỉ đổi pin `phase-4-ideas`, `phase-4` và hai action `spec.script_ideas`, `spec.script`. Mọi policy (lịch sử, story_context, word budget, Phase 5) giống v1.

File đã thêm hoặc sửa:

- **Thêm:**
  - `resources/ai/moto/releases/moto-current-db-20261210-story-world-v2/` (2 prompt, 2 schema);
  - `database/seeders/data/ai_phases_moto_story_world_v2.php`;
  - `database/seeders/MotoStoryWorldV2Seeder.php`.
- **Sửa:**
  - `config/video.php`: khai release v2;
  - `app/Video/Moto/MotoPipelineRelease.php`: hằng `CURRENT_DB_STORY_WORLD_V2`, và `keepsRestartedPhases()` cho `activeRestart()`;
  - `app/Services/Video/MotoReleaseTransitionService.php`: thông báo undo DNA;
  - `app/Services/Video/Script/ScriptInputBuilder.php`: `ideasRewriteProblem()`, `storedIdeasRun()`, `pinned_from`;
  - `app/Services/Video/Script/ScriptPanel.php`;
  - `resources/views/video-projects/partials/script-panel.blade.php`: hai dòng thông báo.
- **Test (local, không commit):**
  - `tests/Feature/MotoStoryWorldV2ReleaseTest.php`;
  - `tests/Support/story_world_v2_chain_check.php`.

## 3. Hành vi kỹ thuật

- **Kiểm tương thích dùng chung.**
  - Panel và server dùng chung phép so `input_hash`: bước ý tưởng được dựng lại bằng chính lịch sử mà lượt ý tưởng đã ghim. Phép so phủ nguồn, brief, lịch sử, prompt, schema, model và cấu hình.
  - Server vẫn kiểm trong `writerRun()` trước khi mở lượt; câu báo lỗi giữ nguyên.
  - Trong một request, mỗi bộ ý tưởng chỉ được kiểm một lần. Bộ mới nhất dùng lại run mà trang đã dựng (`pinned_from`), không dựng lại lần hai.
- **Panel.**
  - Bộ ý tưởng cũ vẫn hiện PASS theo lượt chạy cũ, kèm dòng "Không còn phù hợp để viết lại dưới cấu hình hiện tại".
  - Nút "Viết lại từ bộ ý tưởng rev N" ẩn khi bộ đó không còn phù hợp.
  - "Tiếp tục bước lỗi" không đề nghị viết kịch bản từ bộ không còn phù hợp.
  - Nhãn và hộp xác nhận của "Tạo hướng ý tưởng mới (tính phí)" giữ nguyên.
- **Chuyển release thường (`video:moto-release --to`).**
  - Giữ các lựa chọn mà lần restart story đã lưu. `keptStorySelections()` vốn đã bỏ qua lần chuyển thường; điều này đã kiểm.
  - **Đã sửa:** trước đây một lần chuyển thường làm `activeRestart()` trả `null`, tức mất khóa thiết kế của lần restart DNA. Nay một lần chuyển sang release kế tiếp trực tiếp mà giữ nguyên pin phase-2/phase-3 không làm mất restart đó.
  - Lần chuyển về pin khác, hoặc sang release không khai rõ phase, vẫn kết thúc restart như trước.
  - `--restart-dna --undo` sau một lần chuyển thường báo đúng lý do.
- **Không đổi:** builder `story_context`, lịch sử chống lặp, đường truyền `world`, `ScriptRevision`, dữ liệu rev 2.

## 4. Prompt: độ dài trước/sau

| File | Từ | Byte |
|---|---|---|
| phase-4-ideas rev 3 → rev 4 | 1.283 → **1.283** | 8.100 → 7.998 |
| phase-4 rev 24 → rev 25 | 1.574 → **1.573** | 10.116 → 9.843 |
| MotoScriptIdeas 1.1.0 → 1.1.1 | 411 → 483 | 3.959 → 4.375 |
| MotoScript 4.3.0 → 4.3.1 | 536 → 619 | 5.109 → 5.576 |

- Prompt không dài hơn bản cũ.
- Schema dài thêm 416 và 467 byte do phần mô tả trường mà bản final yêu cầu.
- Tính cả prompt và schema, mỗi request dài hơn khoảng 314 byte (bước ý tưởng) và 194 byte (bước kịch bản).

### Đã gộp hoặc bỏ — rev 4 (so với rev 3)

- §3 đổi thành "Sources and creative freedom":
  - thêm ba nhóm: được sáng tạo, phải giữ (gồm điều kiện của khoảnh khắc hero đang dùng), không được tự khẳng định;
  - chuyển phần đọc visual rule từ §7 lên đây;
  - bỏ mục 5 (lịch sử), vì đã viết lại ở §8.
- §4:
  - thêm đoạn "câu chuyện đủ nhỏ", "lược công đoạn giữa hai hình ảnh", "kết không dựa vào chuỗi thao tác";
  - bỏ danh sách trường, vì trách nhiệm từng trường nay nằm trong mô tả của schema 1.1.1; giữ quy tắc mỗi thông tin chỉ viết một lần.
- §5:
  - gộp ba bước thành một đoạn;
  - bỏ danh sách năm trường `world`, vì schema đã mô tả;
  - bỏ "Never change the identity…", vì §3 đã có.
- §6: bỏ câu "Replacing one default ending…", vì trùng với "khác về phát triển và kết"; thêm "ba địa điểm khác nhau chưa phải ba hướng".
- §8: thay bằng câu "Historical scripts and locations are examples…" và câu chống lặp cách kể. Câu chống lặp nói rõ vẽ, quan sát, lắp ráp vẫn được dùng, và giữ bốn hồi không bị coi là lặp.
- §9: rút gọn ví dụ trong `risks`.
- §10: checklist còn sáu mục.
- §1: bỏ "Do not add material merely to fill…", vì đã được "câu chuyện đủ nhỏ" bao.

### Đã gộp hoặc bỏ — rev 25 (so với rev 24)

- §1: bỏ dòng "Tell: design → …" (§6 đã liệt kê bốn hồi) và "Calculate both subtotals" (§10 đã kiểm).
- §2/§3:
  - "Use the supplied appearance…" và "Use only the supplied part and feature references" chuyển vào nhóm "phải giữ";
  - "Do not invent…" gộp vào nhóm "không được tự khẳng định";
  - thêm câu về lịch sử; bỏ mục 5 của thứ tự nguồn.
- §4: năm câu hỏi chọn ý tưởng gộp thành một câu; điều kiện fail gộp xuống §10.
- §5: thêm "môi trường không lập nguồn gốc thiết kế khác".
- §6:
  - thay phần pacing bằng: một hành động chính hoặc một hình giữ, năm bước xử lý khi vượt thời gian, "viết ngắn lại không làm giảm thao tác", hình giữ xe đứng yên là hợp lệ;
  - bỏ câu lặp về cuộc họp/bàn giao (§5 đã có).
- §7: dòng chống lặp nhân vật giữ lại; dòng về số đo và ergonomics bỏ, vì §3 đã có.
- §8: thêm câu chống lặp cách kể; rút gọn danh sách Three.js; đoạn chạy ngắn chỉ là một phần hành trình; câu về silhouette chuyển vào đây.
- §9:
  - bỏ danh sách trường của beat, vì schema đã có;
  - thêm: một trọng tâm hình ảnh; không lướt camera qua cả bánh, máy, bình, yên và đuôi; hình, hành động, kết quả, âm thanh và chuyển cảnh kể cùng một diễn biến; âm thanh nối cảnh ghi rõ thuộc beat nào; không giấu thao tác trong âm thanh hay chuyển cảnh; câu về trạng thái máy và đèn (đúng nguyên văn bản final);
  - gộp phần overlay.
- §10: checklist rút còn năm mục; gộp điều kiện fail.

Prompt chung không chứa tên hay chi tiết Dune Crest (test kiểm "Dune", "quarry", "Strata", "M1").

## 5. Kiểm thử (không gọi AI, không có HTTP)

- **`MotoStoryWorldV2ReleaseTest`: 8/8 đạt.** Các test kiểm:
  - seed chạy lần 2 không ghi gì;
  - v2 chỉ khác v1 ở 2 phase và 2 action, policy giống hệt, default không đổi;
  - bundle resolve đúng id, hash và một schema 1.1.1/4.3.1;
  - cấu trúc schema giống v1 sau khi bỏ `description`/`title`;
  - độ dài prompt và các câu quy tắc, mỗi câu xuất hiện đúng một lần;
  - chuyển thường v1 → v2 chỉ đổi Phase 4 và giữ lựa chọn đã lưu cùng restart DNA;
  - chuyển bị chặn khi đang có lựa chọn kịch bản hoặc có lượt chờ;
  - chuyển về pin khác thì kết thúc restart;
  - thông báo undo DNA đúng lý do.
- **Hồi quy Phase 4/5 và chuyển release (10 file, 94 test):** còn 3 lỗi, đều có từ trước: `ScriptFlowTest` ×1 (snapshot panel cũ) và `MotoDesignRevisionTest` ×2 (kỳ vọng default v5).
- `AiPhaseSeederTest` lỗi phase 8 "23 ≠ 11" cũng có từ trước: tạm bỏ file dữ liệu v2 ra vẫn lỗi y hệt.
- **Toàn chuỗi qua service thật, trên Dune Crest, rollback:** `php tests/Support/story_world_v2_chain_check.php a3508cf0-2a06-4761-9c50-a090749dbd1f` → **31/31 PASS**. Chuỗi chạy:
  1. chuyển thường v1 → v2;
  2. trang hiện "Prompt phase-4-ideas revision 4", bộ ý tưởng cũ không còn được viết lại, `continue` không đề nghị;
  3. `rewrite_script` từ bộ cũ bị chặn trước khi gọi model, không mở lượt;
  4. `new_ideas` gọi 2 lượt (rev4 với MotoScriptIdeas 1.1.1, rev25 với MotoScript 4.3.1), có `story_context` và có bản cũ của Dune Crest trong cả hai lịch sử;
  5. gửi lại cùng `operation_id` không gọi thêm, không mở lượt;
  6. duyệt kịch bản, rồi Phase 5 nhận `story.world` và lịch sử đã ghim của kịch bản mới;
  7. kịch bản v1 vẫn đọc được với đúng hash.
- Sau khi chạy, số lượt chạy vẫn là 16 (đã rollback sạch).

## 6. Trạng thái DB `test` và Dune Crest

1. Sao lưu: `D:\4. Project web\db-backups\test-before-story-world-v2-20261210.sql` (trước khi seed và chuyển).
2. Đã seed `MotoStoryWorldV2Seeder`: thêm 2 prompt, 2 schema, 4 liên kết; chạy lần 2 không ghi gì.
3. Dune Crest (a3508cf0) đã chuyển v1 → v2 bằng `video:moto-release --to --apply`:
   - đổi phase-4-ideas và phase-4;
   - mọi stage, ảnh, file và nguồn Phase 1–3 giữ nguyên;
   - lựa chọn vẫn rỗng; restart DNA vẫn còn hiệu lực; lựa chọn đã lưu từ restart story vẫn có.
4. Màn hình (render partial thật):
   - hiện "Prompt phase-4-ideas revision 4";
   - bộ ý tưởng rev 2 hiện PASS kèm "Không còn phù hợp để viết lại dưới cấu hình hiện tại";
   - không còn nút "Viết lại từ bộ ý tưởng rev 2".

## 7. Người dùng làm gì tiếp

- Bấm **"Tạo hướng ý tưởng mới (tính phí)"**: 2 lượt AI, Haiku 5.5 viết ý tưởng rồi Sonnet 5.5 viết kịch bản; dự toán trên trang khoảng $0.135.
- Kết quả không tự được duyệt. Nghiệm thu theo 8 câu hỏi ở mục 13 của bản final, rồi mới duyệt và chạy Phase 5.
- `default_release` chỉ đổi sau khi nghiệm thu đạt.

## 8. Chưa được xác nhận

- API thật chưa nhận MotoScriptIdeas 1.1.1 và MotoScript 4.3.1. Cấu trúc giống hệt 1.1.0/4.3.0 (đã được API chấp nhận), chỉ khác mô tả; lượt bấm đầu tiên sẽ xác nhận. Không retry trả phí nếu lỗi.
- Chất lượng nội dung chưa kiểm: mật độ hành động, trọng tâm hình ảnh, ánh sáng hero, độ dài ý tưởng 180–260 từ. Kiểm thử kỹ thuật không đánh giá được những điều này.
- Phase 5 rev 11 vẫn nhận lịch sử có câu "no desert scenery features" của bản cũ. Bản final giữ Phase 5 nguyên trạng; cần xem kết quả thật.
- **Quay về release cũ theo từng dự án: chưa có lệnh.** Lệnh chuyển thường chỉ đi sang release kế tiếp. `--restart-story --undo` chỉ gỡ lần restart story, và chỉ khi đó là lần chuyển gần nhất.
  - Bản sao lưu ở mục 6 là bản chụp **toàn DB `test`** tại thời điểm trước khi seed. Khôi phục nó sẽ đưa mọi dự án và mọi dữ liệu phát sinh sau đó về thời điểm sao lưu, nên **không phải cách rollback một dự án**.
  - Không mặc định restore toàn DB. Khi cần quay một dự án về release cũ, phải lập phương án riêng theo dữ liệu đã phát sinh: lượt chạy, lựa chọn và phê duyệt mới, cùng lịch sử chuyển release. Phương án đó cần được duyệt trước khi làm.

## 9. Bản v3 sau review (2026-12-10)

**Lý do.** Rev4/rev25 có câu "You must not assert an origin, event or design property the sources do not state." Chữ *event* quá rộng: model có thể hiểu là cấm cả hành động hư cấu mà phim cần. Rev4/rev25 đã seed và được v2 ghim, nên không sửa đè mà ra revision mới.

| Thành phần | v2 | v3 | Id · sha256 |
|---|---|---|---|
| Prompt ý tưởng | rev 4 | **rev 5** | `9cbbd543-…` · `c8f11e92…650a8dd5` |
| Prompt kịch bản | rev 25 | **rev 26** | `bec35482-…` · `a1bb3880…f4527353` |
| Schema | MotoScriptIdeas 1.1.1, MotoScript 4.3.1 | dùng lại, không thêm schema | |
| Action, policy, Phase 5 | | giống v2 | |

- **Thay câu** (cả hai prompt) bằng nguyên văn review: "Create fictional story actions within the approved design and production constraints. Do not invent the motorcycle's provenance, technical properties or claims of real-world events."
  - Rev26 giữ giới hạn trong câu kế tiếp: "Do not invent a component, feature, control or performance figure, or infer rider measurements, control positions or operating procedures absent from the input."
  - Rev5 giữ câu giới hạn ở §7.
- **Để không dài thêm, bỏ các câu đã nói ở chỗ khác:**
  - rev5: "Later steps design the places.", "The writer does that later.";
  - rev26: "Write no scores, comparison or reasoning into the answer." (phần trả kết quả đã có "no explanation, draft").
- **Độ dài:** ý tưởng 1.283 → **1.282** từ; kịch bản 1.573 → **1.573** từ. Ngoài các câu trên, không dòng nào khác đổi (test kiểm).
- **File:**
  - `resources/ai/moto/releases/moto-current-db-20261210-story-world-v3/`;
  - `database/seeders/data/ai_phases_moto_story_world_v3.php`, `MotoStoryWorldV3Seeder`;
  - `config/video.php` (release v3 kế thừa v2);
  - `MotoPipelineRelease::CURRENT_DB_STORY_WORLD_V3`;
  - test `tests/Feature/MotoStoryWorldV3ReleaseTest.php` (local).
- **Script kiểm chuỗi đã tổng quát hóa:** `php tests/Support/story_world_v2_chain_check.php <project-id> [target-release]`. Release xuất phát lấy theo `extends` của release đích, nên chạy được với dự án đang ở v2.
- **Kiểm thử:**
  - `MotoStoryWorldV3ReleaseTest` 4/4 và `MotoStoryWorldV2ReleaseTest` 8/8;
  - hồi quy 11 file, 98 test: còn 3 lỗi có từ trước (`ScriptFlowTest` ×1, `MotoDesignRevisionTest` ×2);
  - toàn chuỗi v2 → v3 trên Dune Crest, model giả, rollback: **31/31 PASS**, gồm cả việc request gửi đúng nguyên văn prompt rev5/rev26 đã seed.
  - Đây vẫn là kiểm bằng model giả, **không** chứng minh API thật chấp nhận schema.
- **DB `test`:**
  - sao lưu `D:\4. Project web\db-backups\test-before-story-world-v3-20261210.sql`;
  - seed v3: 2 prompt, 4 liên kết; chạy lần 2 không ghi gì;
  - Dune Crest chuyển thường v2 → v3: lựa chọn vẫn rỗng, restart DNA và lựa chọn đã lưu từ restart story vẫn giữ;
  - màn hình hiện "Prompt phase-4-ideas revision 5".
- **Người dùng:** bấm "Tạo hướng ý tưởng mới (tính phí)" (2 lượt AI, khoảng $0.135), rồi nghiệm thu nội dung trước khi duyệt.

## 10. Chỉ dẫn render ảnh biến thể (2026-12-11)

**Phạm vi:** chỉ sửa chỉ dẫn gửi kèm ảnh tham chiếu khi render ảnh bối cảnh dựng từ ảnh chuẩn, áp dụng cho mọi dự án dùng `moto-locations-v5/v6`.

**Giữ nguyên:**
- prompt Phase 5, schema, dữ liệu location và background;
- prompt bối cảnh đã duyệt và hash của nó;
- ảnh đã lưu và ảnh đã duyệt;
- cách chọn ảnh nguồn;
- kích thước mặc định của form.

Không seed, không tạo release, không gọi AI hay render.

**Thay đổi:**
- `config/video.php`, chỉ nhánh `video.moto.locations.shared_reference.film.instruction`:
  - viết lại `keep`, `keep_light`, `frame`;
  - đổi `target` thành `TARGET BACKGROUND:`;
  - thêm câu tùy chọn `camera`;
  - bỏ hai câu "Preserve all other details supported by the reference." và "Do not add or rearrange anything merely to improve composition.";
  - cấu hình cấp ngoài (format cũ), `changes`, `unstated`, `separator` giữ nguyên.
- `MotoLocationImagePlan::instruction()`: câu `camera` chỉ được chèn khi `$free` có `camera` **và** cấu hình có câu đó. Vị trí là ngay sau "Allowed changes", trước "Lighting". Câu này không nằm trong `SENTENCES`.
- Các hàm `sharedReference()`, `requestPrompt()`, `requestProblem()` và `compose()` dùng nguyên trạng.

**Kiểm thử:** `tests/Feature/MotoLocationSharedReferenceInstructionTest.php` (local), 12/12 đạt.
- Chỉ dẫn của format cũ giống hệt trước khi sửa (so hash).
- Ô render cũ mang chỉ dẫn cũ bị chặn khi gửi lại; ảnh đã lưu vẫn giữ kết quả kiểm cũ; ảnh chuẩn không nhận chỉ dẫn hay ảnh nguồn.

**Dựng thử request BG05 của Dune Crest (chỉ đọc, không gửi):**
- hash prompt đã duyệt không đổi (`sha256:f5ea9e85…`);
- ảnh nguồn vẫn là BG04 (`a36f225d-…`, sha `1a3848b5…`);
- chỉ có `instruction_sha256` đổi: `3acd194e…` → `704a55d8…`.

**Giới hạn:**
- Lần sửa này giúp model hiểu quyền đổi phối cảnh, nhưng không bổ sung ý đồ còn thiếu của bối cảnh: BG06 chưa yêu cầu cận cảnh thì vẫn không thành cận cảnh.
- Kích thước vẫn do form quyết định; 1024×1536 là khổ dọc 2:3, không phải 9:16.
- Test PHP đạt không chứng minh model đã đổi góc đúng; phải nghiệm thu bằng lượt render mới, không tự render trả phí.
- Không bảo đảm mọi lượt render đều đúng, và không có vòng tự thử lại.
- Request đã gửi tới provider trước lần sửa không thể sửa hồi tố.

**Thử trên Dune Crest:** giữ bộ rev 3 và ảnh chuẩn BG04. Bấm Render Plate cho **BG05 trước**, kiểm spec của lượt mới (prompt, ảnh nguồn BG04, chỉ dẫn mới, thiết lập), đánh giá ảnh rồi mới tới BG06.

**Kết quả lượt thử BG05 (2026-12-11 09:11, ô `a36f3510-…`):**
- Spec đúng: chỉ dẫn mới `704a55d8…`, ảnh nguồn BG04 `a36f225d-…`, prompt `d41d1aa2…`, 1536×1024 (theo form).
- Ảnh gần như trùng BG05 cũ (`a36f23ba-…`): cùng hướng nhìn, cùng đường chéo về chân trời bên trái, cùng sống đồi cát.
- **Góc "nhìn dọc đường" chưa được thực hiện.** Theo bản final: ghi nhận, không thêm luật vào location/bối cảnh, không tự render lại.

## 11. Camera đích dẫn đầu chỉ dẫn ảnh biến thể (2026-12-11, lần 2)

**Lý do:** lượt BG05 với chỉ dẫn mục 10 vẫn nhìn ngang qua đường. Lần này đưa camera và composition của ảnh đích lên đầu request. Phạm vi vẫn chỉ là chỉ dẫn gửi model.

**Thay đổi:**
- `config/video.php`, `shared_reference.film.instruction.camera`: thay **toàn bộ** câu camera chung bằng mẫu `TARGET CAMERA :target_camera / TARGET COMPOSITION :target_composition / VIEWPOINT PRIORITY …`. Không có ví dụ riêng về đường hay lối đi.
- `MotoLocationImagePlan::instruction()`:
  - thêm tham số `array $targetParts = []`;
  - hàm riêng `targetCameraInstruction()` chỉ trả khối khi `$free` có `camera` và cấu hình có câu `camera`;
  - lấy **đúng một** phần `camera` và **đúng một** phần `composition` theo khóa, `text` là chuỗi không rỗng, thay bằng `strtr()`; thiếu, trùng hoặc sai kiểu thì báo lỗi và không gửi;
  - khối đứng **đầu**; vị trí chèn cũ sau "Allowed changes" đã bỏ.
- `LocationReferenceService::instruction()`: lấy dòng kế hoạch ảnh đích bằng `LocationSourceService::request($text, $requestId)` có sẵn và truyền `prompt_parts`; không có dòng thì báo lỗi. Không thêm truy vấn DB.
- Không sửa: `OpenAiImageClient`, `DesignImageDirectRenderer`, bộ ghép prompt đã duyệt, DB, giao diện. Không thêm vai trò `view`.

**Kiểm thử:** `MotoLocationSharedReferenceInstructionTest` 16/16; hồi quy 54 test liên quan đạt; lint và `git diff --check` sạch.

**Request BG05 dựng thử (chỉ đọc, chưa gửi provider):**

| | Lượt trước (`a36f3510-…`) | Request mới |
|---|---|---|
| prompt_sha256 | `d41d1aa2…` | `d41d1aa2…` (giữ nguyên) |
| Ảnh nguồn | BG04 `a36f225d-…` / `1a3848b5…` | giữ nguyên |
| instruction_sha256 | `704a55d8…` | `88a23f1e…` |
| request_sha256 | `fcb27826…` | `40bdf2fd…` |

- Khối đầu chỉ dẫn lấy nguyên văn camera và composition của BG05, không phải BG04.
- Hash bộ prompt đã duyệt vẫn `sha256:f5ea9e85…`.

**Trạng thái:** **đã nghiệm thu code, chờ nghiệm thu ảnh.**
- Render thử một lượt BG05, giữ 1536×1024 và cùng model/chất lượng, để đánh giá riêng tác dụng của prompt.
- Nếu vẫn chưa đạt: dừng, không gửi lại cùng request, không tự thêm luật, không đổi model, không bỏ ảnh tham chiếu.

**Kết quả lượt thử BG05 (2026-12-11 09:53, ô `a36f4414-…`):**
- Spec đúng: chỉ dẫn `88a23f1e…` bắt đầu bằng `TARGET CAMERA` lấy nguyên văn của BG05; request `40bdf2fd…` khớp bản dựng thử; prompt `d41d1aa2…` và ảnh nguồn BG04 giữ nguyên; 1536×1024, high, gpt-image-2.6-flare.
- Ảnh **vẫn gần như trùng** hai lượt BG05 trước và BG04: đường chạy chéo về chân trời bên trái, dãy đồi nằm ngang phía sau, máy vẫn nhìn ngang qua đường.
- **Không đạt tiêu chí "đường thể hiện rõ chiều sâu chạy xa khỏi camera".**
- Trạng thái: **đã nghiệm thu code, chưa nghiệm thu được ảnh.** Theo §14 của bản final: dừng gửi lại cùng request; không tự thêm luật, đổi model, bỏ ảnh tham chiếu hay làm vai trò `view`.
