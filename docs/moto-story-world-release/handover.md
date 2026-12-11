# Release `moto-current-db-20261210-story-world-v1` — bàn giao

Ngày: 2026-12-10 · Trạng thái: **đã code, đã seed DB `test`, chưa commit, `default_release` chưa đổi**.

## 1. Mục tiêu

Đồng bộ Ý tưởng → Kịch bản → Địa điểm, bổ sung dữ liệu đang bị mất giữa các bước (bối cảnh câu chuyện, thế giới của phim, lịch sử bối cảnh) và rút gọn prompt ảnh nền bằng cách bỏ thông tin lặp — **không** lấy số ký tự làm tiêu chí chất lượng. PHP chỉ kiểm cấu trúc, id và nguồn; không kiểm ngữ nghĩa.

## 2. Phiên bản

| Mục | Phiên bản | Id · sha256 |
|---|---|---|
| Prompt ý tưởng | phase-4-ideas rev 3 (`moto-script-ideas-input-v3`) | `11515349-…` · `ca06b2a4…3ea3be0` |
| Schema ý tưởng | MotoScriptIdeas@1.1.0 (format `moto-script-ideas-v1`) | |
| Prompt kịch bản | phase-4 rev 24 (`moto-script-input-v10`) | `8879c71f-…` · `7503ae6f…5e7ba2` |
| Schema kịch bản | MotoScript@4.3.0 (format `moto-script-v4`) | |
| Prompt địa điểm | phase-5 rev 11 (`moto-locations-input-v7`) | `2132e4b9-…` · `485f64d8…8d265` |
| Schema địa điểm | MotoLocations@6.0.1 (chỉ thêm mô tả; format `moto-locations-v6`) | |
| Planner ảnh nền | `moto-locations-plan-v6` | |
| Bộ ghép prompt | `phase5-background-prompt-v4` | |

Release kế thừa `moto-current-db-20261210-cruiser-v1`; chỉ đổi pin của phase-4-ideas, phase-4, phase-5, ba action `spec.script_ideas`, `spec.script`, `spec.locations`, và policy `script`, `locations`. Mỗi lượt chạy ghim schema id + hash như cũ.

## 3. Dữ liệu mới và đường đi

- **`story_context`** (cả hai bước Phase 4): `design_concept` = `data.motorcycle.concept`; `dna_hero_moment` = `/dna/hero_moment` của **đúng lượt DNA mà thiết kế ghi trong `dna_stage_id`** (chuỗi rỗng nếu DNA không có); `design_hero_moments` = các `signature_moments` có `hero: true`. Chép nguyên văn. DNA thiếu/thuộc dự án khác → lỗi nguồn, không lấy DNA mới nhất. Nguồn ghim `dna_stage_id` + `dna_raw_sha256`, context ghim version + sha256.
- **`world`** (5 chuỗi: design_place, assembly_place, reveal_place, ride_place, design_connection): `idea.world` → lưu trong lượt ý tưởng → `idea_candidates` (không chiếu bỏ trường nào) → `story.world` → kịch bản được duyệt → `ScriptSourceService` → whitelist của `MotoLocations` → payload Phase 5. Không có world mặc định trong PHP; content hash của kịch bản bao gồm world.
- **`location_history`**: cùng chủ sở hữu + workflow, tối đa 6 dự án, mỗi dự án ~1200 ký tự. Lượt ý tưởng dựng và ghim (input: version/scope/sha256/sources; metadata: các mục); bước viết kịch bản dùng lại đúng bản ghim; Phase 5 nhận bản mà kịch bản đã duyệt ghim. Dự án khác thay đổi sau đó không làm mất hiệu lực bản đã ghim.
  - **Cách chia ngân sách (sửa sau review):** tên và loại địa điểm không bao giờ bị cắt, nhưng vẫn tính vào ngân sách. Phần còn lại chia theo vòng: mỗi vòng, mỗi trường của mỗi địa điểm nhận thêm một câu (kiến trúc nhận thêm một mục ngăn bằng `;`). Thứ tự trong vòng là địa điểm của reveal (hero beat), rồi ending (beat cuối), opening (beat đầu), sau đó các địa điểm còn lại theo thứ tự câu trả lời. Trong mỗi địa điểm, thứ tự trường là space, ánh sáng đầu tiên, kiến trúc, các ánh sáng còn lại. Câu không vừa thì trường đó dừng; vẫn cắt ở cuối câu và vẫn có cờ `truncated`. Đo trên dữ liệu thật: nội dung ≤ 1200 ký tự mỗi dự án; địa điểm reveal/ending của cả 3 dự án đều giữ space + ánh sáng.
  - **Bản cũ của chính dự án sau restart (sửa sau review):** khi lần chuyển gần nhất còn hiệu lực là `restart_story` (chưa undo), lịch sử đặt trước tiên một mục của chính dự án. Mục này đọc kịch bản và bối cảnh qua các id trong `selections` đã lưu trong entry restart, rồi kiểm lượt chạy thuộc đúng dự án, content hash khớp hash đã lưu, và kết quả kiểm tra đạt. Nó được đánh dấu `superseded_by: restart_story` và tính vào giới hạn 6 dự án. Mục này có ở cả `story_history` lẫn `location_history`, và được ghim như mọi mục khác. Nó **không** khôi phục lựa chọn: `script_selection` và `backgrounds_selection` vẫn rỗng. Nguồn không khớp thì bỏ mục đó, không lấy bản khác thay thế.
- **Phase 5 (input v7)** chỉ nhận `variables`, `story` (main_idea, hero_beat, final_payoff, world), `beats`, `location_history`. Không gửi DNA hay thiết kế.

## 4. Bộ ghép prompt ảnh nền (cơ học)

Chỉ áp cho bộ địa điểm mới chạy dưới release này (context ghim `planner_version = moto-locations-plan-v6`):
- bỏ dấu câu thừa ở chỗ nối ("grain., asphalt" → "grain, asphalt");
- phần rỗng không để lại nhãn;
- `Weather: indoor` bị bỏ, `dry` giữ;
- yêu cầu "môi trường trống" chỉ nêu một lần (ở hậu tố).

Bộ cũ giữ nguyên planner, composer v3, prompt và hash. `LocationSourceService::prompts()` và hand-off ghi đúng composer thực tế đã dùng.

## 5. Lệnh `--restart-story`

```
php artisan video:moto-release <project> --restart-story --to=moto-current-db-20261210-story-world-v1 --reason="..."
php artisan video:moto-release <project> --restart-story --to=... --reason="..." --apply --expected-plan=<hash>
php artisan video:moto-release <project> --restart-story --undo --reason="..."  [--apply --expected-plan=<hash>]
```

- **Preview** in ra: from/to; các phase, action và policy đổi; revision mới; lựa chọn kịch bản và bối cảnh hiện tại; những lựa chọn sẽ lưu vào lịch sử; nguồn; điều kiện chặn; hash kế hoạch.
- **Apply** khóa dự án, dựng lại kế hoạch và so hash. Sau đó lưu release cũ cùng `script_selection` và `backgrounds_selection` vào `moto_pipeline_release_history`, rồi bỏ hai lựa chọn đó.
  - Giữ nguyên: DNA, thiết kế, model sheet, mọi lượt chạy, phê duyệt, ảnh và file.
  - Không gọi model.
- **Bị chặn khi:**
  - có dữ liệu Phase 6 trở đi (lựa chọn, hoặc bất kỳ lượt chạy nào ở trạng thái nào);
  - có job đang chờ hoặc đang chạy;
  - nguồn hoặc lựa chọn đã đổi so với preview.
- **Undo** đặt lại release và hai lựa chọn chỉ khi chưa có lượt ý tưởng, kịch bản hay bối cảnh nào theo revision mới (ở bất kỳ trạng thái nào) và chưa có lựa chọn mới. Ngược lại undo từ chối kèm lý do, không trộn hai nhánh.
- **Undo của `--restart-dna`:** khi lần chuyển gần nhất là restart-story, phải chạy `--restart-story --undo` trước.

## 6. Đã kiểm (kỹ thuật, không gọi AI)

- Seed `MotoStoryWorldSeeder` trên DB `test`: tạo 3 prompt, 3 schema, 6 liên kết; chạy lần 2 không ghi gì. Backup trước khi seed: `D:\4. Project web\db-backups\test-before-story-world-release-20261210.sql`.
- Release resolve đủ 3 action, đúng revision, đúng một schema gửi API.
- Test local (không commit): `MotoStoryWorldReleaseTest` (16) + `MotoStoryRestartTest` (10) — 26/26 đạt. Hai test mới: fixture 5 địa điểm (reveal/ending giữ space + ánh sáng, địa điểm đầu không còn chiếm hết ngân sách), và `keptStorySelections` (restart → có, undo sau đó → không).
- Regression Phase 4/5 + chuyển release (9 file, 86 test): 3 lỗi có từ trước, không liên quan. `MotoDesignRevisionTest` (2 test) vẫn kỳ vọng default v5; `ScriptFlowTest` dùng snapshot panel cũ.
- **Kiểm toàn chuỗi qua service thật, không gọi AI:** `php tests/Support/story_world_chain_check.php <project-id>` (file local, chỉ chạy khi DB là `test`, transaction rollback, LLM giả, `Http::fake`). Chuỗi chạy: restart-story apply → lượt ý tưởng theo release mới (answer giả có world) → kịch bản từ lượt ý tưởng đó → duyệt kịch bản (`ScriptApproval`) → chuẩn bị Phase 5 thật. Script kiểm payload có world và lịch sử ghim; đổi dự án khác thì bản ghim không đổi; bản cũ của chính dự án có trong lịch sử. Kết quả trên a3508cf0: **29/29 PASS**, 3 request giả, 0 HTTP; số lượt chạy sau rollback không đổi.
- Fixture trên DB `test` (transaction rollback, 0 HTTP request):
  - 3 bộ bối cảnh cũ (a326e4aa, a33d62d2, a3508cf0) ghép lại cho **cùng prompts_hash** đã duyệt.
  - Payload ý tưởng của a3508cf0 có `story_context` (lấy từ DNA `a36cca89`) và `location_history` (2 dự án, có cắt).
  - Dựng lại từ bản ghim cho cùng input hash.
  - Phase 5 v7 chỉ có các khóa đúng spec.
  - Prompt mới: 0 chỗ ".,", không còn "Weather: indoor", "Empty environment" xuất hiện 1 lần.
- Preview `--restart-story` trên Dune Crest (a3508cf0): **READY**. Hash `sha256:afc08699…a47b` có thể đổi nếu dữ liệu đổi, nên chạy preview lại trước khi apply. **Chưa apply.**

**Chưa kiểm được:** API có chấp nhận schema mới hay không. Cần theo dõi lượt API thật đầu tiên; không retry trả phí.

## 7. Quyết định triển khai cần người dùng xem lại (ý kiến của người làm, không phải yêu cầu spec)

1. Restart chặn mọi job đang chờ/chạy của dự án, rộng hơn mức "các bước bị ảnh hưởng" mà spec nêu, vì job ảnh nền và render không tách được theo bước.
2. Nhãn `Composition and the space left empty:` đổi thành `Composition:` trong composer mới, để chữ "empty" chỉ xuất hiện ở yêu cầu môi trường trống.
3. Kịch bản viết trước release này (không có world, không ghim lịch sử) vẫn đọc được: Phase 5 v7 gửi `story` không có `world` và `location_history: []`, không điền mặc định. Review gợi ý thêm vào prompt Phase 5 câu "thiếu world thì beats là nguồn môi trường"; việc này cần revision prompt mới, hash mới và seed lại, nên **chưa làm** và chờ người dùng quyết.

## 8. Việc còn lại (người dùng)

1. Apply restart trên Dune Crest (preview lại để lấy hash mới), rồi tự chạy ý tưởng → kịch bản → bối cảnh và nghiệm thu nội dung.
2. Chỉ đổi `default_release` sau khi nghiệm thu đạt.
3. Commit khi được yêu cầu: `tests/` và file .sql không commit.
