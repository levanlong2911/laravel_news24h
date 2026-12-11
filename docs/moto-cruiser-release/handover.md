# Bàn giao: release `moto-current-db-20261210-cruiser-v1` và chuyển DNA có kiểm soát

Ngày 2026-12-10. Chưa commit. Không gọi AI ở bất kỳ bước nào.

## 1. Trạng thái nghiệm thu

| Hạng mục | Trạng thái |
|---|---|
| Prompt Phase 2 rev8, Phase 3 rev23, schema, release | Xong |
| Service + lệnh `--restart-dna` (preview/apply theo hash) | Xong, đã sửa P1–P3 của review |
| Test tranh chấp hai apply | Xong (hai tiến trình thật) |
| Chuyển project a3508cf0 trên DB `test` | Xong |
| **Default release cho project mới** | **Chưa đổi — bước rollout còn mở (mục 8)** |
| Rollback | Lệnh `--restart-dna --undo` trong cùng service: xem trước, hash, khóa, xác minh hợp đồng, lịch sử (mục 9) |
| Nghiệm thu thiết kế (ảnh thật) | Chờ người dùng chạy DNA → thiết kế → model sheet (có tính phí) |

Chưa thể kết luận "mọi project mới đều dùng hướng cruiser" cho tới khi đóng mục 8.

## 2. Prompt

Thư mục `resources/ai/moto/releases/moto-current-db-20261210-cruiser-v1/`.

- `phase-2-rev8.md` (từ `moto-cinematic-3s-v11/phase-2-rev7.md`): thay tại chỗ các đoạn 4.1–4.7 — câu ưu tiên (brief trước, rồi định hướng cruiser của release; tính mới và lịch sử không được ghi đè), họ hình dáng cruiser dài/thấp/cơ bắp, so ≥ 3 hướng trong họ này, lốp sau 240–280 mm là mục tiêu concept, `must_avoid` chỉ cấm trọn tổ hợp, departures không thu nhỏ bánh/nâng đuôi, dòng tự kiểm cho phép trùng tỷ lệ chung. 9383 → 9672 byte (+3,1%).
- `phase-3-rev23.md` (từ `moto-cinematic-3s-v12/phase-3-rev22.md`): đúng 2 câu (5.1 kích thước chọn độc lập có basis; 5.2 giữ phạm vi hạn chế của DNA, tổ hợp cấm vẫn là tổ hợp, tỷ lệ nhất quán). Số dòng không đổi.

Diff đầy đủ: `git diff --no-index --word-diff=plain <rev cũ> <rev mới>`.

## 3. ID, hash, liên kết schema

| Phase | ID | sha256 nội dung | Liên kết |
|---|---|---|---|
| Phase 2 rev8 | `b4817178-5006-49cd-8366-9eaaf59ed919` | `b348f362461bde087d4c8240ee8a6388e10c248e36ece9687887ffda2fadaec0` | input → MotoDnaApiOutput 1.0.0 `65896df5-4568-4cc4-aa90-5b1c0e08da82`; output `dna` → MotoDna 2.0.0 `c8514b0c-c340-4d94-bbd0-eaced2c9f259` |
| Phase 3 rev23 | `bdfd3227-dc6a-49f6-ab2a-db43dc909ee8` | `7ce5251e33a09ebc3a0d4c02c9563c0990c2d5e6e42a1435ea0401b8f27c8054` | input và output `design` → MotoDesign 4.1.0 `9756381d-19ac-458d-80d8-201cebedbc88` |

`is_current` = 0; schema và Structured Output không đổi. Seeder `MotoCruiserStyleSeeder` (dữ liệu `database/seeders/data/ai_phases_moto_cruiser_style_v1.php`).

## 4. Release

`config/video.php`: `moto-current-db-20261210-cruiser-v1` = cấu hình của `moto-current-db-20261209` + `extends`, chỉ đổi pin phase-2 và phase-3. Đã so trên cấu hình resolve: 17 phase, actions, policy, design_format trùng baseline.

## 5. Chuyển dự án

`php artisan video:moto-release <project> --to=moto-current-db-20261210-cruiser-v1 --restart-dna --reason="…"` (xem trước), rồi thêm `--apply --expected-plan=<hash>`.

`app/Services/Video/MotoReleaseTransitionService.php`: apply khóa project, dựng lại kế hoạch, so hash, lưu nguyên hợp đồng Phase 2 cũ vào `moto_pipeline_release_history`, đổi release, bỏ ghim — một transaction.

Sửa theo review (2026-12-10):

- **P1** `DesignApprovalLock::restartProblem()` — khi lần chuyển gần nhất là restart, thiết kế chỉ là nguồn nếu thiết kế ghim Phase 3 rev23 và DNA của nó ghim Phase 2 rev8 (so ID). Kiểm lúc chuẩn bị (`ModelSheetSource::context()`) và trong transaction duyệt (`sourceProblem()`). Thiết kế, master, lịch sử cũ vẫn xem được. Project chưa restart giữ luật cũ.
- **P2** hash kế hoạch gồm dấu vân tay từng stage nguồn: ID, revision, trạng thái, input hash, sha256 nội dung đọc được (input, raw response, output, output hash).
- **P3** hợp đồng sau khi chuyển chỉ "hợp lệ" khi `DesignDnaService::contractFrom()` đọc lại đúng nó từ lượt DNA nguồn (tồn tại, thuộc project, đạt kiểm, manifest trùng, bundle hash dựng lại khớp); sai trả `inconsistent`, không tự sửa.
- Render "đang chạy" chỉ tính dòng có `request_hash` (dòng sổ ghi sau của ảnh thiết kế giữ `execution_status` mặc định `queued`).

## 6. Test

- `tests/Feature/MotoCruiserStyleReleaseTest.php` 5/5; `tests/Feature/MotoReleaseTransitionTest.php` 22/22 (gồm hai tiến trình cùng apply rồi cùng undo, `tests/Support/restart_dna_apply.php`; các case undo ở mục 9).
- Hồi quy Phase 2/3 (13 file DNA, thiết kế, model sheet): 0 case hỏng thêm so với baseline (121 đạt / 11 fail / 18 error có sẵn).

## 7. Triển khai trên DB `test`

- Sao lưu: `D:\4. Project web\db-backups\test-before-cruiser-release-20261210.sql`.
- Seed: phase 273 → 275, link 306 → 310, schema 126 không đổi.
- a3508cf0: apply 2026-12-10T03:28:52Z, plan `sha256:1290468a37c1d28406810a1450d0ebf09160ea3dc122da897eecaf2630f45189`. Metadata đổi đúng 3 key; hợp đồng rev7 cũ (DNA `a36c961d-4f56-4d54-abac-01ec046f5b3b`) lưu nguyên trong lịch sử. Thiết kế cũ `a36c97b9-…` bị từ chối render/duyệt model sheet mới; trang anchor 200.

## 8. Rollout còn mở: default release

`config/video.php` → `default_release` vẫn là `moto-current-db-20261209`: project mới chưa dùng hướng cruiser. Bản final đặt bước này **sau nghiệm thu**, nên chưa đổi. Khi nghiệm thu xong: đổi một dòng thành `\App\Video\Moto\MotoPipelineRelease::CURRENT_DB_CRUISER`, chạy lại `MotoCruiserStyleReleaseTest` (đang khẳng định default chưa đổi — sửa assertion đó cùng lúc).

## 9. Rollback một project về release trước restart

Dùng lệnh, không dùng SQL tay hay sửa metadata tay. Thủ tục SQL bản trước đã bỏ: `START TRANSACTION` commit ngầm transaction đang mở của phiên, và SQL không xác minh được hợp đồng (không replay được manifest).

```
php artisan video:moto-release <project> --restart-dna --undo --reason="<lý do>"
php artisan video:moto-release <project> --restart-dna --undo --reason="<lý do>" --apply --expected-plan=<hash>
```

Áp dụng cho mọi project đang trong một lần restart còn hiệu lực (lần chuyển gần nhất là `--restart-dna` và project vẫn ghim release đích của nó), không riêng a3508cf0. `--to` không bắt buộc; nếu có thì phải là release quay về.

`MotoReleaseTransitionService::previewUndo()` / `applyUndo()`:

- Từ chối khi: không có restart còn hiệu lực; project đã ghim hợp đồng mới; đã có lượt DNA/thiết kế thành công ghim revision của release đích (nguồn mới); có lượt pending/running, render chưa kết thúc, ảnh đang xếp hàng/render, lựa chọn downstream, thiết kế đã khóa — cùng bộ kiểm với restart.
- Hợp đồng lưu trong lịch sử phải đọc lại được qua `DesignDnaService::contractFrom()`: lượt DNA tồn tại, thuộc project, succeeded, đạt kiểm; manifest replay được và bằng manifest đã lưu; bundle hash, `phase_revision` khớp; phase thuộc release quay về. Sai một điểm → từ chối toàn bộ, không ghi.
- Apply: một `DB::transaction` riêng, khóa dòng project, dựng lại kế hoạch dưới khóa, so `--expected-plan`; rồi trong cùng transaction: release về release trước, ghim lại đúng hợp đồng đã xác minh, thêm dòng lịch sử `{from, to, reason, actor, at, selection_snapshot, undo_restart_dna: {plan_hash, restart_plan_hash, restart_at, phases}}`. Gọi bên trong transaction của bên gọi thì chạy như savepoint, không bao giờ commit transaction đó.
- Chạy lặp sau khi đã quay về → `already`, không ghi thêm. Sau khi quay về, project có thể restart lại bằng `--restart-dna`.

Test (`MotoReleaseTransitionTest`): quay về đúng hợp đồng và chạy lặp; hợp đồng hỏng — `{"unexpected": "not a valid DNA contract"}`, chuỗi, bundle hash sai, DNA không còn, DNA của project khác, manifest khác, revision sai, thiếu khóa hợp đồng, DNA không còn đạt kiểm — đều bị từ chối, metadata không đổi; nguồn đổi sau xem trước, lượt pending, DNA rev8 thành công, hợp đồng mới đã ghim đều bị từ chối; undo trong transaction của bên gọi không commit nó; lệnh CLI; hai tiến trình cùng undo → một lần quay về, một dòng lịch sử, key ghi chen giữa không mất.

Trên a3508cf0 (chỉ xem trước, không ghi): `ready`, hợp đồng ghim lại rev7 `85674279-…`, DNA `a36c961d-4f56-4d54-abac-01ec046f5b3b`.

Khôi phục toàn DB từ bản sao lưu ở mục 7 chỉ dùng khi chấp nhận mất mọi thay đổi sau thời điểm sao lưu.
