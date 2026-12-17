# FINAL 1.3 · Dựng 3D từ kế hoạch shot Moto và bàn giao video tham chiếu cho Phase 10

**Ngày chốt đặc tả 13/12/2026 · Trạng thái bàn giao cho dev, chưa triển khai.** Tài liệu này cập nhật [FINAL 1.2](phase7-camera-rev31-final-1.2.md). Dùng thứ tự và tiêu chí dưới đây khi hai bản khác nhau. Giữ các mẫu và số đo gốc để đối chiếu.

**Thứ tự ưu tiên sau khi thử bộ lập kế hoạch.** Đầu tiên ghi mốc cả hai phim theo bước 4. Sau đó làm bước 1–3, gồm cả 3C, rồi chạy lại C theo bước 7 ngay khi có thể. Không đợi xong việc tối ưu tìm máy của bộ mẫu mới kiểm C. Đo hình và sửa theo bước 5–6 trên từng tập riêng. Chỉ sang bước 8–10 với các đầu vào đủ điều kiện. Khóa API hoặc quyết định có phí chưa có vẫn làm được kiểm nội bộ và test HTTP giả.

**Cách tái hiện trên môi trường dev.** Dùng bản sao dữ liệu đã bỏ thông tin riêng, giữ ID, quan hệ, model và thời gian. Chụp mốc trước sửa, mốc sau sửa fallback và mốc sau sửa từng nguyên nhân. Với mỗi mốc chạy lần lượt `forExecutions()` → `Moto3DFilmShotAdapter::shot()` và `actionMap()` → `groupFrom()` và `continuityFrom()` khi có plan trước hợp lệ → `codePlan()` → gate → kiểm render. Tách cột `ready`, `gaps`, `native_unplaced`, `unknown_actors`, `blocked`, `content` và coverage. Khi cô lập shot để chẩn đoán phải ghi rõ thiếu đầu vào nào. Không dùng kết quả cô lập để ký nhận cả phim.

## 1. Đích đến và phạm vi

**Giữ kế hoạch shot Radical rev31 đã duyệt.** Mục tiêu đầu tiên là đọc được cả 8 shot, dựng đúng hành động và camera, xuất được phim tham chiếu 18 giây rồi kiểm đúng gói ảnh + video gửi cho từng shot. Tạo lại kế hoạch chuyển động 3D đã hết hiệu lực khi cần. Không chạy lại Phase 3–7, sửa prompt sinh shot, nâng release hay viết lại shot bằng AI để vượt lỗi 3D.

Áp dụng cho dự án Moto dùng cùng hợp đồng phim. Dùng ID trong tài liệu làm dữ liệu kiểm thử. Logic sản phẩm dựa trên kiểu nguồn, operation, vai trò, profile, thời gian và khả năng thực thi. Chủ đề khác cần adapter và mẫu nghiệm thu tương ứng trước khi công bố hỗ trợ.

### Mốc đã xác minh, cần kiểm lại nếu dữ liệu đổi

| Tập | Mốc ngày kiểm | Mục đích |
|---|---|---|
| Radical C, project `a372ba2d-4471-4a89-9e02-8cb4c49c134b` | Phase 7 rev31, shot plan revision 2, stage `a3736883-d36d-4f17-9dcd-57f597488e39`, đã duyệt. Model 3D revision 1 đã chọn. 8 shot, 9 đoạn máy, 0 hiệu ứng, 540 khung | Nghiệm thu sản phẩm thực. Batch `a37382da…` failed khi chuẩn bị, chưa có plan 3D |
| [A](phase7-camera-rev31-baseline.json) và [B](phase7-camera-rev31-example.json) | 7 shot mỗi bản, 540 khung. A có 7 đoạn. B có 14 đoạn và 3 hiệu ứng | So sánh thay đổi camera trong môi trường thử |
| Mẫu `a35cf7dc…`, model rev2 | [18 mục trên 8/10 shot](phase7-camera-3d-acceptance-baseline-20261213.json), 480 khung | Giữ đối chứng lịch sử và kiểm khả năng phát hiện lỗi |
| Cùng mẫu, [model rev4](../../tests/Fixtures/Moto3DFilm/acceptance-model-rev4/model.json) | Model `a36cbd91…` được chọn và duyệt. 12 mục trên 7/10 shot. Ba shot SC05 sạch ở bước kiểm runtime | Mốc đang dùng để sửa và nghiệm thu bộ mẫu 10 shot |

**Đơn vị.** Các bảng dùng khung đánh số từ 0, hai đầu đều tính. Khoảng thời gian và chỉ số `end_frame` trong dữ liệu dùng đầu đóng, cuối mở. Dùng khung đã lượng tử hóa của nguồn, 30 fps cho hai phim. Tách số lỗi, số yêu cầu chưa đạt, số shot liên quan và nguyên nhân gốc.

### Giới hạn thay đổi

- Dùng lại class, route, màn hình, hàng đợi, schema và cơ chế duyệt hiện có. Không dự kiến thêm class sản phẩm, bảng DB, thư viện, API hay giao diện. Ưu tiên hàm nhỏ trong class chịu trách nhiệm. Nếu buộc phải tách class, ghi nơi gọi, lý do class hiện tại không đáp ứng, hợp đồng tối thiểu và test chứng minh trước khi mở rộng.
- Tách phần sửa code, dữ liệu catalog có phiên bản và dữ liệu dự án. Không sửa tại chỗ bản đã phát hành hoặc đã duyệt. Không tự thay camera, nguồn, model, asset, policy hay trạng thái duyệt. Giữ lịch sử batch lỗi. Không tự gọi dịch vụ tính phí.
- Một shot đọc được nguồn, lập được plan, qua kiểm runtime, có MP4, đạt hình và đủ điều kiện Phase 10 là các kết quả riêng. Báo cáo mỗi bước bằng **đạt / chưa đạt / chưa chạy** cùng nguyên nhân. Đây là nhãn báo cáo, không thêm enum DB.

## 2. Bước 1 — Ghi mốc và mở lại đường đọc nguồn Radical

**Mục tiêu** — Loại bỏ exception khi có vật thể không khớp thư viện. Đặt test tái hiện trước khi sửa. Dùng [Video3DSourceService::forExecutions()](../../app/Services/Video/Video3DSourceService.php) cho toàn timeline. Đối chiếu riêng `forExecution()` khi cần truy lỗi.

1. Đọc lựa chọn hiện hành qua `ShotSourceService::selection()`. Ghi stage, content hash, approval, model ID/hash, design, phiên bản catalog, planner, renderer và preset. Hash C tại lúc kiểm là `sha256:21c893f266db361f42f02e5c32dc31f33ee8624d763aa999e32acddf952e7263`. Nếu đổi, tách báo cáo mới và tính lại số liệu. Không lấy lại bản cũ bằng cách ghi DB.
2. Tái hiện trong [Moto3DFilmProductionTest](../../tests/Unit/Moto3DFilmProductionTest.php) với ít nhất hai vật cùng location. Một vật dùng profile thường, vật còn lại vào `generic_block`. Đảo thứ tự, thêm tên được nhắc trong mô tả vị trí. Kiểm trường hợp không có tên trùng. Ví dụ Radical có Daylight slot, Stone bollard, Steel ladder và Marker pillar.
3. Trong [Moto3DFilmSet::objectProfile() và relation()](../../app/Video/Moto3D/Moto3DFilmSet.php#L1622), profile dự phòng trong [rules 1.3.0](../../resources/ai/moto/3d/Moto3DFilmSetRules-1.3.0.json) thiếu `words`. Chuẩn hóa khóa thiếu của fallback thành danh sách trống lúc sử dụng, vẫn ghép token tên vật. Giữ nguyên cách tính điểm, loại chính vật đang xét và xử lý tường, zone, trên/dưới. Không dùng từ khóa rỗng để ghép bừa.
4. Kiểm profile thường có danh sách từ khóa đúng kiểu ở bước nạp hoặc kiểm catalog một lần. Báo rõ đường dẫn cấu hình nếu sai kiểu. Không che lỗi catalog hoặc biến vật cần điểm cầm, mặt đỡ, tiếp xúc, đích camera cụ thể thành khối đạt giả. Chỉ cấp khả năng mà hình học thực có.
5. Chạy lại tập C và so kết quả đọc đơn với đọc cả phim. Đo query và thời gian. Chỉ lưu bản đọc thử đã loại dữ liệu nhạy cảm.

**Điều kiện qua bước** — Không còn exception ở 8/8 shot. Trong mô phỏng chỉ bổ sung `words=[]` ở bộ nhớ, 8/8 có `ready=true`, `missing` và `execution_missing` rỗng. Hai `gaps` vẫn hiện ở AC01 và AC07. Dev phải tái hiện mốc này trước bước 3. Nếu có lỗi khác, ghi đúng lỗi đầu tiên của từng shot.

## 3. Bước 2 — Sửa kiểm ID và chẩn đoán an toàn

**Mục tiêu** — Nguồn lỗi có kết quả xác định, không phát sinh lỗi PHP hoặc tạo bản sửa sai.

1. [MotoShotFilmInput::idFaults()](../../app/Video/Moto/MotoShotFilmInput.php#L455) kiểm bản ghi, khóa và kiểu chuỗi trước khi dùng ID. Phải có ký tự ngoài khoảng trắng Unicode. Kiểm UTF-8 lỗi theo nhánh dữ liệu không hợp lệ. Không ép kiểu, tự trim rồi ghi lại hay thay ID. Giữ quy tắc định dạng từng miền.
2. Duyệt `ID_LISTS` và danh sách lồng. Zone và object so trong cùng location. Configuration và lighting giữ phạm vi bảng tra của chúng. Qua [MotoShotsScheduleCheck](../../app/Video/Moto/MotoShotsScheduleCheck.php), trả `source.1` cho thiếu/sai và `source.2` cho trùng, kèm đường dẫn từng bản ghi.
3. Trong [MotoShots::candidateOf()](../../app/Video/Moto/MotoShots.php#L485) kiểm nguồn trước khi gọi `array_column(..., null, 'id')`. Đưa `canonicalOf()` lên trước và bảo vệ cả nhánh codec dừng sớm. Với nguồn lỗi trả `errors`, `candidate=null`, `changes=[]`, giữ `missing_evidence` nếu đọc an toàn. Sửa docblock. Giữ khả năng đề xuất sửa cut/evidence khi chỉ phần trả lời sai.
4. [VideoMotoShotCoverage](../../app/Console/Commands/VideoMotoShotCoverage.php) trả `eligible=false`, exit khác 0, không ghi ứng viên khi nguồn sai, cả văn bản và JSON. Giữ tạo file độc quyền, không ghi đè, dọn đúng file do lượt đó tạo nếu ghi thiếu byte.

**Test bắt buộc** trong [MotoShotsCameraTest](../../tests/Unit/MotoShotsCameraTest.php) và [MotoLocationsV16FlowTest](../../tests/Feature/MotoLocationsV16FlowTest.php)

| Ca | Kỳ vọng |
|---|---|
| Thiếu khóa, null, số 0, false, mảng, object, chuỗi rỗng, dấu cách, tab, CR/LF, NBSP | Nguồn sai, không TypeError, không sinh file |
| Trùng scene/action/use/beat hoặc ID con, hai zone cùng ID ở hai location | Đúng phạm vi, chỉ trường hợp trùng thật bị từ chối |
| ID dạng mảng đồng thời sai cut hoặc camera | Không sập, không đề xuất sửa trên nguồn mơ hồ |
| Rev30 lỗi cũ với nguồn hợp lệ | Bản gốc FAIL, vẫn đề xuất đúng 2 cut và 7 evidence trên bản sao |
| Hai tiến trình ghi cùng tên, luồng giả ghi 2/6 byte | Không ghi đè, báo `incomplete` khi thiếu byte, không xóa file có từ trước |
| A/B/C hợp lệ | Verdict và hash nguồn không đổi do kiểm ID |

## 4. Bước 3 — Xử lý hành động, trạng thái và linh kiện khung đầu trên Radical

### 3A. Dụng cụ vẽ bằng than và một nét liên tục

**Nguồn C** — AC01 dùng `draw_stroke`, người CH01, `tool=prop:PR01` là Charcoal stick, `surface=prop:PR02` là mẫu toàn cỡ chưa sơn. Tay ghi `unknown`. Không đổi vai giữa dụng cụ và mẫu.

1. [Moto3DFilmSet::propProfile()](../../app/Video/Moto3D/Moto3DFilmSet.php) nhận dạng dụng cụ theo loại và tên, phân biệt than vẽ với mô tả màu charcoal. Trong [Moto3DPropCatalog](../../app/Video/Moto3D/Moto3DPropCatalog.php) dùng hình cơ bản đã hỗ trợ, vật liệu tối mờ, kích thước mét và trục dọc. Dùng số nguồn nếu có, nếu thiếu ghi rõ giả định thư viện. Không thay ID bằng pencil hoặc pen.
2. Đặt điểm cầm và `tool_tip` đúng hai vị trí chức năng, kiểm quay, tỷ lệ và tọa độ sau transform. Kiểm [quy tắc cầm](../../resources/ai/moto/3d/Moto3DPropHolds-1.0.0.json) và cách compiler đặt tay. Chỉ thêm cấu hình cầm khi cần. Nếu nguồn chưa chỉ tay, chọn theo khả năng với tới và continuity, ghi quyết định ở plan.
3. [Behavior 1.7.0](../../resources/ai/moto/3d/Moto3DBehaviorCatalog-1.7.0.json) giới hạn `draw_stroke.objects.tool.prop_ids` ở pencil, pen và paint_pen. Bổ sung đúng ID than vẽ trong bản catalog mới, giữ giới hạn cho loại khác. Kiểm đồng thời mapping, role, hold, schema, compiler và renderer. Chỉ thêm profile sẽ chưa đủ.
4. Tái sử dụng [Moto3DSketchPath](../../app/Video/Moto3D/Moto3DSketchPath.php), [Moto3DShotPlanner](../../app/Video/Moto3D/Moto3DShotPlanner.php) và [compileDrawStroke()](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php#L1003). Tính đường trong hệ PR02, chuyển sang thế giới đúng một lần. Nét đi từ đỉnh bình qua đầu yên tới cuối mép sau. Hiển thị theo đầu than và tiến độ. Không thêm xoắn, vỏ, nét thứ hai hay để nét hoàn tất ngay khung đầu.
5. Nếu PR02 chưa cung cấp đúng mặt và đường đi, báo thiếu hình học cụ thể. Không vẽ trong không khí. Đo tiếp xúc trong pha vẽ theo dung sai ghim. Kiểm tay hụt, đầu than lệch, sai vật, nét đứt, nét xuất hiện trước chuyển động và mất nét sau khi rút dụng cụ.

**Đạt** khi 0–53 thấy tay và than di chuyển theo yêu cầu, mẫu hiện đúng trong 0–74, nét hoàn chỉnh đọc được trong 54–74. Xác nhận bằng hình thật và so cả ba dụng cụ cũ.

### 3B. Giữ trạng thái sau cú cắt lược thời gian

**Nguồn C** — AC07 có `operation=hold_state`, `execution_kind=scene_state`, `support_status=state_only`, `behavior_id=null`, `actor_refs=[]`. Vai subject là CH03, chủ thể gồm CH03 và P12. Đây là dữ liệu trạng thái hợp lệ cần được biểu diễn.

1. Đọc [Moto3DFilmShotAdapter::actionMap()](../../app/Video/Moto3D/Moto3DFilmShotAdapter.php#L124), [Moto3DFilmShotSource](../../app/Video/Moto3D/Moto3DFilmShotSource.php#L355) và [planner](../../app/Video/Moto3D/Moto3DShotPlanner.php#L438) cùng lúc. Adapter hiện ghi `unknown_actors` khi actor trống, bộ đọc kiểm behavior, planner còn kiểm `native_unknown_actors`. Chỉ sửa thông báo thiếu behavior sẽ bỏ sót luồng sau.
2. Nhận diện hẹp theo operation, loại thực thi, vai và trạng thái có thể dựng. Dùng cùng một kết quả phân giải trong adapter, requirements, planner và coverage. Giữ `actor_refs` gốc. Với trạng thái có chủ thể người xác định duy nhất, dùng vai subject làm căn cứ tạo ràng buộc thực thi có ghi nguồn. Nếu hợp đồng đòi actor thực thi, ghi riêng phép ánh xạ này ở lớp 3D. Không suy actor cho action động thiếu người hoặc chọn tùy tiện giữa nhiều chủ thể.
3. Ưu tiên [Moto3DFirstFrameState](../../app/Video/Moto3D/Moto3DFirstFrameState.php) và cơ chế giữ tư thế, điểm tiếp xúc, trạng thái đèn hiện có. `vehicle_hold` chỉ nhận vehicle. `observe` không tự bảo đảm tay chạm yên. Nếu thiếu khả năng, bổ sung nhánh giữ trạng thái tối thiểu trong catalog và compiler hiện có, kèm kiểm trạng thái thật. Không dùng hành vi rỗng để tăng coverage.
4. Cú cắt đã lược thời gian. Khung đầu có xe dừng trên chân chống, CH03 đứng cạnh xe và tay đeo găng trên yên. Giữ ngoại hình, cấu hình lắp và đèn đúng nguồn. Không mang vận tốc và tư thế đang lái của shot trước vào khung đầu. Không tự diễn phanh, xuống xe, đi bộ. Camera dolly độc lập, không đóng băng toàn ảnh.
5. Ghi bằng chứng cho action 0–800 ms và kết quả 800–2000 ms. Giữ timeline cùng ID gốc, không bỏ action khỏi mẫu số kiểm. Xác minh cả trường hợp có chủ thể nhưng thiếu điểm chạm, sai tư thế, đèn tắt, chủ thể mơ hồ và action động thiếu actor đều bị phát hiện.

**Đạt** khi khung cục bộ 0–59 giữ tay, yên P12 và đỉnh bình P11. Trong 24–59 thấy đúng các tham chiếu kết quả gồm xe, P11, P12, P22 và khe đỏ P17 sáng. Có bằng chứng đo trạng thái và hình. Sau 3A và 3B kiểm lại hai shot tương ứng. Hoàn tất 3C rồi chạy đủ C và ghi mọi chặn mới ngay cả khi `gaps` đã rỗng.

**Kiểm bắt buộc ở batch.** [filmCoverage()](../../app/Services/Video/Video3DBatchService.php#L2010) gọi lại `actionMap()` từ hàng nguồn. Vì vậy cần phân giải vai ở đường dùng chung, không chỉ chỉnh bản sao đưa vào planner. Với đúng C, AC07 phải có binding thực thi của CH03, cùng ID từ adapter tới compiler, segment có thời lượng dương trong 0–800 ms và bằng chứng duy trì trạng thái sau đó. Kiểm các nhánh `unmapped`, `unbound`, `no_effect`, `not_performed`, `contact_lost` đều không được tính đạt. Cả C có 7 action, 7 đoạn action trên 8 shot. Cần 7/7 được thực hiện, không có action bị bỏ sót hoặc không đọc được, 8/8 shot được bao phủ. Nếu đổi nguồn, tính lại từ nguồn.

### 3C. Xác định trạng thái mở đầu cho bốn shot lắp ráp

**Lý do bổ sung.** Sau khi chỉ cấp `words=[]` cho fallback trong bộ nhớ, `forExecutions()` đọc được 8 shot. Trên dữ liệu C, `Moto3DFilmShotAdapter::shot()` vẫn điền `native_unplaced` cho cả bốn shot SC02. Khi thử `codePlan()` riêng từng shot, có xét nhóm nhưng không có execution hợp lệ của shot trước, `preflight()` trả `planner.sources_not_ready`. Đây là mốc chẩn đoán từng shot, cần kiểm lại trong lượt đầy đủ sau khi AC01 chạy được.

| Shot | Mốc `native_unplaced` | Nguồn cần đối chiếu | Kết quả cần thấy |
|---|---|---|---|
| SC02_SH01 | P11 | AC02, CH02, vai part=P11, mount=P01, khung đầu tay đang giữ bình | Bình ở tay trước thao tác, chỉ gắn vào khung sau khi lắp |
| SC02_SH02 | P12 | AC03 và kết quả AC02 | Bình đã gắn, yên đang được giữ rồi mới đặt lên xe |
| SC02_SH03 | P17, P22, P27 | AC04 lắp P22. Design ghi P17 và P27 có parent P22. Scene mô tả cụm đèn đi cùng dè | Cụm di chuyển như một khối khi đủ chứng cứ. Không tạo thêm hai thao tác lắp, không vẽ hai bản đèn |
| SC02_SH04 | 18 part, gồm P02, P03, P05 và P06 | `in_frame` gồm vehicle. Đèn P17, P27 tắt sau AC04. `completion=finished` của xe chỉ xuất hiện tại `end` của scene | Toàn xe hiện đúng trong 30 khung, không thêm hành động. Thiếu căn cứ về thời điểm hoàn tất thì giữ chặn có giải thích |

**Trình tự xử lý**

1. Trong [adapter](../../app/Video/Moto3D/Moto3DFilmShotAdapter.php#L49), đọc `states.frames.first` hoặc `states.before` theo hợp đồng hiện tại. Kiểm `placements`, `connections`, `states`, [inheritedState()](../../app/Video/Moto3D/Moto3DFilmShotSource.php#L93) và quan hệ chuyển cảnh. Ghi từng ref chưa giải, trường đã đọc, mốc hiệu lực và lý do. Hai dữ kiện cùng hiệu lực nhưng trái nhau phải báo xung đột.
2. Với `fit_part` bắt đầu ở khung 0, kiểm actor, part, mount, bằng chứng đang cầm trong khung mở và điều kiện đầu. Tận dụng [Moto3DFirstFrameState::extract()](../../app/Video/Moto3D/Moto3DFirstFrameState.php) với đúng tên và ID từ nguồn. Nếu thiếu dạng câu thì mở rộng luật nhận dạng có phiên bản và test độc lập. Chỉ nhận trạng thái cầm khi xác định duy nhất ai cầm vật gì và không trái khai báo. Không mặc định mọi `fit_part` đều bắt đầu ở tay. Không suy đã lắp từ `design.parent`.
3. Với bộ phận con, yêu cầu cả quan hệ parent phù hợp và bằng chứng cụm tồn tại khi thao tác. Ghi rõ giả định dàn dựng, không xem giả định là số đo. Nếu không đủ căn cứ, báo ref còn thiếu. Đảm bảo [planner](../../app/Video/Moto3D/Moto3DShotPlanner.php#L454), draft, solver và compiler dùng cùng trạng thái đã xác định, gồm parent, transform, tay và mốc chuyển. Không chỉ xóa `native_unplaced`.
4. Riêng SH04, so trạng thái ngay sau AC04, khung đầu SH04 và cuối cảnh. `vehicle` trong hình chỉ xác định đối tượng cần thấy. Không lấy `finished` cuối cảnh gán ngược đầu shot. Nếu không chứng minh được xe đã hoàn chỉnh bằng dữ kiện đúng thời điểm, trình đúng một đề xuất xác nhận trạng thái sau AC04 hoặc ở đầu SH04 qua luồng nguồn có thẩm quyền. Không tự sửa DB hoặc tái sinh cả kế hoạch.
5. Kiểm các ca đối chứng gồm linh kiện đặt trên bàn, đã lắp, vắng mặt, hai người cùng có thể cầm, parent đúng nhưng con chưa lắp và xe chỉ hoàn thành cuối shot. Sau sửa chạy từ SC01 qua SC02 theo timeline. So khung cuối và đầu qua từng cut, kiểm không nhảy vị trí và không lặp hành động. Với SH04 không có action, cần plan hợp lệ cùng bằng chứng hình, không tạo step giả.

**Đạt** khi cả bốn shot giải được trạng thái có căn cứ, không còn lỗi bắt buộc ở bước mở cảnh và không phát sinh action ngoài nguồn. Nếu chưa đủ bằng chứng, bàn giao đúng danh sách ref, thời điểm, lý do và quyết định cần có. 23 lần thiếu trạng thái ở bảng trên không đồng nghĩa 23 lỗi độc lập của nguồn.

**Phiên bản** — Gom thay đổi tương thích của mỗi catalog vào một phiên bản mới theo quy ước repo. Kiểm `FILM_FILE`, `RELEASES`, `filmSha256()`, danh sách behavior và schema thực dùng ở PHP/JS. Với FilmSet kiểm `FILE`, `VERSION`, `pin()` và cách xử lý hash cũ. Cùng một lượt phải ghim đúng bộ phiên bản. Đọc lại bản cũ hoặc yêu cầu lập lại khi thật sự không tương thích. Không chạy bản cũ với luật mới dưới cùng một hash.

**Tương thích giữa các phiên bản.** [Bộ đọc yêu cầu](../../app/Video/Moto3D/Moto3DFilmShotSource.php#L353) đang gọi `Moto3DBehaviorCatalog::ids()` không truyền hash. Trong lần kiểm, danh sách mặc định thiếu `mill_recess`, `fit_material` và `ride_through` so với bản film. AC06 đi qua recipe `ride_through_path`. Kiểm ID đích của recipe và nhánh trực tiếp theo đúng catalog của execution trước khi báo sẵn sàng. Tránh đổi mặc định toàn hệ thống. [Bộ kiểm catalog](../../app/Video/Moto3D/Moto3DBehaviorCatalog.php#L685) còn chọn danh sách đạo cụ theo phiên bản behavior. Test lại cặp film 1.6.0 và 1.7.0 với đạo cụ tương ứng, cặp mới có than, cặp sai hash và bản cũ không biết than. Không làm rơi phiên bản cũ khi dịch hai hằng `PREVIOUS_FILM_FILE` và `FILM_FILE`.

## 5. Bước 4 — Báo cáo đủ lỗi trước và sau sửa

**Thực hiện lần ghi mốc đầu trước khi đổi code.** Hoàn thiện cách thu thập và so sánh tại bước này.

1. Dùng [Moto3DFilmFixture](../../tests/Support/Moto3DFilmFixture.php) với `acceptance()` và `acceptanceOn('acceptance-model-rev4')`. Thêm nhánh chọn bộ mẫu trong test hiện có. Giữ riêng khóa cache, reset trạng thái trước mỗi phim. Một lần lập mỗi phim cho mỗi cấu hình. Không lấy mẫu rev4 thay nội dung rev2.
2. `acceptanceOn()` dựng lại dữ liệu đọc. Khi kết luận khác biệt do model, dẫn xuất lại cả hai cùng cách, so hash handoff, design, plate, mốc thời gian, bộ luật và solver. Giải thích sai khác trước khi gán nguyên nhân. Không ghi đè mốc cũ nếu code hoặc đầu vào đã đổi.
3. Trong `Moto3DFilmProductionTest::film()` và test kiểm toàn phim, so danh sách ID có thứ tự, số shot, số khung, fps, trạng thái plan, gate, part, placement, coverage. Thu đủ `code.problems`, `code.content`, `verdict.problems`, `verdict.content` rồi assert tổng hợp cuối vòng. Ghi riêng lỗi kỹ thuật, nội dung, cảnh báo và phép kiểm chưa chạy. Không đọc plan null. Nếu thiếu continuity thì ghi phụ thuộc bị chặn, không tạo giả trạng thái trước.
4. Báo cáo từng mục gồm bộ mẫu, ID shot, mã lỗi, đường dẫn, requirement/result, actor hoặc binding, chủ thể, cửa sổ, ngưỡng, số khung đạt, số khung cần, giá trị xấu nhất, frame mẫu, tầng phát hiện và hash. Giữ bản ghi gốc khi gộp lỗi lặp giữa các tầng. Không gộp theo mã lỗi đơn thuần.
5. Trước sửa phải giải thích đủ 18 mục rev2 và 12 mục rev4 hoặc chỉ ra nguyên nhân mốc khác. Sau sửa kiểm yêu cầu gốc, không viết test buộc luôn có đúng 12 lỗi. Tách test đối chứng phát hiện lỗi và test nghiệm thu phim. Một đối chứng âm chạy đúng không chứng minh phim đạt.

## 6. Bước 5 — Tìm nguyên nhân của từng mục trên rev4

Dùng số thứ tự của [bảng gốc 1.2](phase7-camera-rev31-final-1.2.md#L73). Các con số là của mẫu này. Code phải đọc ngưỡng từ nguồn và policy. Hàng có nhiều yêu cầu phải đạt đồng thời trong cùng một plan.

| Mục | Shot và khung cục bộ | Mốc runtime rev4 | Kiểm đầu tiên và đích cần đạt |
|---|---|---|---|
| 01 | SC01_SH01 · 0–59 | PR01 đạt 30/60, che tới 74% | So mask người, tay và dụng cụ, kiểm điểm lau. Đạt 60/60, che tối đa 25% theo luật hiện hành |
| 02 | SC01_SH02 · 0–65 | PR01 đạt 35/66, có khung che 100% | So tư thế và khăn qua cut. Đạt 66/66. Thử hai cấu hình ở bước 6 |
| 03 | SC02_SH01 · 18–26 | Rãnh P13 chưa có khung đạt | Đối chiếu mesh, điểm chiếu, thời điểm xuất hiện dấu. Cần tối thiểu 50% điểm, 24 px và 6/9 khung |
| 04 | SC02_SH01 · 0–26 | Đầu máy 24/27 | Kiểm offset tới vùng làm việc và biên chuyển động. Cần 27/27 cùng với 03 |
| 05 | SC02_SH02 · 0–32 | P13 đạt từng khung 33/33, hợp điểm vẫn thiếu | Bảo toàn ID mẫu theo vật. Hợp điểm khác nhau ít nhất 50%, vẫn đạt 33/33 |
| 06 | SC02_SH02 · 0–32 | PR05 đạt 23/33 | Kiểm biên khuôn hình cho cả dụng cụ và P13. Cần 33/33 |
| 07 | SC02_SH02 · 0–20 | AC04 có 5 khung đạt, cần 6 | Tách tiếp cận và tiếp xúc. Xác minh tay, dụng cụ, điểm chạm cùng hiện trong ít nhất 6 khung |
| 11 | SC03_SH01 · 0–53 | P13 đạt 50/54 | Kiểm biên vùng nhìn theo đường máy và mô hình lắp. Cần 54/54 |
| 13 | SC03_SH01 · 36–53 | P24 đạt 0/18, có lúc che 100% | So mặt kính, pháp tuyến, vỏ và góc nhìn. Cần 18/18. Mục 10 đã sạch vẫn phải giữ |
| 14 | SC04_SH01 · 48–71 | P12 đạt 0 khung, che tới 65% | Tách che bởi P04 với ra ngoài khung. Cần ít nhất 12/24 |
| 15 | SC04_SH01 · 48–71 | Xe chưa đạt vùng an toàn | Đo cả bốn mép khung dọc. Cần đủ vùng yêu cầu 24/24, giữ 14 |
| 16 | SC04_SH02 · 30–47 | P24 đạt 0/18 | Kiểm trạng thái và tọa độ ảnh trước độ sáng. Cần 18/18 |
| 08, 09, 10, 12 | SC03_SH01 | Không tái hiện trên rev4 | Giữ các kiểm P14, P24 riêng theo cửa sổ cũ, chưa sửa thêm hình học khi chưa có bằng chứng |
| 17, 18 | SC05_SH03 | Không tái hiện trên rev4 | Giữ cả hai kiểm P14. Bảo toàn ba shot SC05, hướng chạy và vận tốc qua cut |

### Điều tra theo năm tầng, dừng ở sai lệch đầu tiên

1. **Nguồn và thời gian.** Truy về `must_show`, `results`, `in_frame`, `off_frame`, `primary_focus`, cỡ cảnh và luật tương tác có phiên bản. Ưu tiên `at_ms` và `until_ms` khi có. Dùng `MotoShotFilmPlanner::boundaryFrame` trên đồng hồ phim rồi trừ khung bắt đầu shot. Chỉ suy cửa sổ thiếu theo luật đã ghim. Không tự kéo đến cuối shot. Không sinh yêu cầu nhìn thấy từ `expected_results` kỹ thuật hoặc từ văn xuôi chưa có luật.
2. **Hình học và ràng buộc.** Kiểm ID, parent, anchor, mặt làm việc, tư thế, tiếp xúc, vật đỡ, vùng sàn và trạng thái lắp ở đúng frame. Dùng `Moto3DCoordinates`, +Y lên, đầu xe +Z, bên trái người lái +X trong hệ xe. Đổi mm sang m một lần. Kiểm số hữu hạn, kích thước dương và ma trận thế giới. Tách vật bị che với việc lấy sai vùng đo.
3. **Biên dịch camera.** Từ `Moto3DFilmShotSource` qua `Moto3DCameraBindings`, `Moto3DCameraCompiler` và `Moto3DCameraCheck` so pose mở, khung tham chiếu, target, look-at, lens, easing, hướng, nối đoạn và hiệu ứng. Không thay đích thiếu bằng tâm địa điểm. Kiểm vị trí, vận tốc, gia tốc và giật ở điểm nối theo luật đã ghim.
4. **Runtime và phép đo.** Đối chiếu PHP với JS ở cùng frame, aspect, độ phân giải, ma trận chiếu, điểm lấy mẫu và độ sâu. Ghi rõ ngoài khung, che, quá nhỏ hay không có hình học. Hợp điểm theo thời gian chỉ dùng cho yêu cầu quét đã được phân loại. Nếu phải thấy đồng thời, kiểm cùng frame. Tiếp xúc hụt ngoài dung sai không được tính đã thực hiện.
5. **Hình render.** So khung màu và bản đồ ID vật thể của cùng cảnh ở độ phân giải xuất. So ít nhất một khung lỗi, khung đạt lân cận nếu có và khung sau sửa tại đúng mốc. Nếu trượt cả cửa sổ, lấy đầu, giữa, cuối. Ảnh mẫu dùng giải thích, máy vẫn kiểm đủ khung. Đối chứng để lộ, che kín, ngoài khung, sai mặt kính, hụt tiếp xúc và sát biên ngưỡng phải phân biệt được.

**Quyết định** — Sai phép chuyển thì sửa đúng hàm và thêm test trước/sau. Thiếu profile thì bổ sung catalog theo nhu cầu chung. Khi các tầng đều bám nguồn mà mục tiêu vẫn xung đột, trình bằng chứng và revision tối thiểu. Nếu chỉ hết lượt tìm, ghi chưa tìm được phương án. Không kết luận vô nghiệm, hạ ngưỡng hoặc bỏ yêu cầu.

## 7. Bước 6 — Tìm góc máy hiệu quả, giới hạn chi phí tính toán

**Điểm sửa** — [Video3DShotService::cameraOptions()](../../app/Services/Video/Video3DShotService.php#L945), `cameraSearchSteps()`, `cameraSteps()`, kiểm bằng `codePlan()` và `executionGate()`. Dùng [VideoShotsCameraRevision](../../app/Console/Commands/VideoShotsCameraRevision.php) để trình thay đổi hợp lệ.

**Vì sao cần sửa thuật toán** — Ngân sách mặc định 12. Bản hiện tại thử từng trường rồi lấy một giá trị tốt nhất mỗi trường để ghép cặp. Bốn trường chỉ tạo tối đa 6 cặp. SC02_SH01 có 13 lượt đơn và 6 cặp. Sáu shot còn lại có 14 lượt đơn và 6 cặp. Kết quả lưu ngày 10/12 đã thử đủ 19 hoặc 20 trên các đầu vào đó. Tăng trần đơn thuần không tạo thêm ứng viên.

1. Giữ đường chạy thường và giới hạn hiện hành. Không tự bật tìm mở rộng khi người dùng mở màn hình hoặc chuẩn bị cả phim. Chỉ tìm khi có lỗi camera còn tồn tại và đã xác nhận dữ liệu đo đúng.
2. Đọc kết quả cũ làm gợi ý. Chỉ tái sử dụng kết quả tính khi khớp nguồn, model, tài nguyên, policy, bộ luật, planner, renderer, phiên bản tìm, continuity và nhóm shot. Thiếu hash thì đo lại. Không đọc lẫn hai phim. Không cần thêm cache DB.
3. Chuẩn hóa bộ số theo miền của `MotoShotsFilmCheck::CAMERA_RANGES`. Dùng giá trị số tại runtime, giữ đúng kiểu file patch khi xuất. Loại bộ trùng và bộ bằng gốc trước khi gọi planner. Không tự đổi đơn vị hay lẫn góc cao với chiều cao. Đếm riêng lần đọc gốc, lượt thử mới và lượt tái sử dụng.
4. Thử đơn theo thứ tự đan xen hiện tại. Giữ cách xếp hạng, ưu tiên phương án lập được, không thêm lỗi bắt buộc, rồi số lỗi còn lại và yêu cầu yếu nhất. Thử cặp tốt nhất như hiện tại. Nếu vẫn trượt và còn ngân sách, giữ tối đa **hai giá trị khác nhau mỗi trường** làm cấu hình thử ban đầu. Ghép chéo các giá trị chưa thử giữa hai trường khác nhau. Ưu tiên phương vị và độ cao khi bị che, khoảng cách và lens khi vượt biên. Dùng thứ tự ổn định khi bằng điểm.
5. Với bốn trường có đủ hai giá trị, tối đa 24 cặp gồm cả 6 cặp cũ. Mẫu có 14 lượt đơn sẽ có tối đa 38 lượt trước loại trùng. Đây là giới hạn đề xuất của thuật toán hai giá trị, không cam kết tìm thấy góc đạt. Chỉ bật trần mở rộng khi chạy chẩn đoán có chủ đích. Không dùng tích Descartes bốn trường. Dừng khi có phương án sạch phù hợp mục đích tìm hoặc hết ngân sách. Giữ báo cáo giới hạn khi chưa đạt.
6. Mỗi ứng viên kiểm cả lỗi ngoài camera, gồm tiếp xúc, coverage, vùng máy, chủ thể và động tác. Kiểm lại shot chịu ảnh hưởng sau cut và cả nhóm có liên kết. Khi ghép nhiều đề xuất, chạy lại toàn timeline từ đầu trên bản sao. Phương án tốt nhất từng shot chưa chắc dùng được cùng nhau.
7. Lưu số ứng viên duy nhất, số lượt compile, thời gian, kết quả trước/sau, lỗi mới và cảnh báo. Test budget nhỏ, hết miền, trùng số, đổi thứ tự, đồng điểm, sai continuity, phương án hết lỗi camera nhưng mất tiếp xúc và trường hợp chỉ cặp xếp thứ hai đạt. Cùng đầu vào phải cho cùng thứ tự.
8. Lệnh `--search` có thể ghi file patch. Dùng đường dẫn mới từng lượt, kiểm tồn tại trước, không tự `--apply`. File có thể chỉ giảm lỗi. Giữ `render_verified=false` cho đến khi có kết quả đo hình. Chỉ trình bản đã đối chiếu với nguồn và ghi rõ mọi mục còn trượt.

**Cách giới hạn triển khai.** Dùng `--budget` hiện có. Chỉ sinh thêm cặp khi đã thử hết tập cũ mà chưa có phương án sạch và vẫn còn ngân sách. Không thêm cờ, lệnh, bảng cache hay tiến trình nền. Phân biệt ngân sách số pose camera với ngân sách tìm bố cục bên trong mỗi `codePlan()`. Nếu khâu bố cục chưa đặt được xe thì điều tra khâu đó trước. Bổ sung kiểm tại [Moto3DCameraWiringTest](../../tests/Unit/Moto3DCameraWiringTest.php#L337).

### Hai ứng viên cần kiểm hình trước cho SC01_SH02 của mẫu 10 shot

| Biến thể | Phương vị | Lens | Khoảng cách | Kết quả đã kiểm |
|---|---:|---:|---:|---|
| Nguồn | 0° | 50 mm | 0,7 m | Còn mục 02 |
| Thử 1 | 90° | 35 mm | 0,7 m | 0 lỗi bắt buộc runtime |
| Thử 2 | 90° | 50 mm | 0,875 m | 0 lỗi bắt buộc runtime |

Giữ góc cao 45°, đường truck, đích và thời lượng nguồn. Cả hai còn cảnh báo `timing.compressed` và `planner.best_effort`. So khung đầu, giữa, cuối, khung bị che nhất, hướng qua cut, độ rõ nét và cảm giác chuyển động. Không tự chọn theo số lỗi. Nếu đổi kỹ thuật, hướng ngắm hoặc nhịp, dùng revision hỗ trợ đúng loại thay đổi, không ép vào patch pose mở.

## 8. Bước 7 — Lập và kiểm 8 shot của Radical C

1. Đọc lại đúng stage và model đang chọn. Dùng `Moto3DFilmShotSource::inputs()` theo timeline. Chạy `continuityFrom()`, `groupRun()`, `groupFrom()`, `codePlan()` và kiểm execution theo vòng lập phim hiện hành. Lưu cặp actor–step, trạng thái, hành động chưa diễn, event, camera path, effects, báo cáo kiểm hình. Kiểm riêng yêu cầu trạng thái không có actor nguồn ở bước 3B.
2. Khi nguồn thay đổi, chỉ tái sử dụng plan nếu khóa đầu vào, trạng thái trước và nhóm còn khớp. Tính lại shot bị ảnh hưởng và các shot phụ thuộc đến khi trạng thái nối khớp. Đối chiếu với một lần chạy sạch từ đầu trước khi nghiệm thu.
3. Kiểm nội dung bằng bảng sau. Cửa sổ ở cột cuối dùng giây cục bộ. Ngoài bảng vẫn kiểm mọi yêu cầu nguồn.

| Shot C | Khung phim | Camera nguồn | Hình cần nhận |
|---|---:|---|---|
| SC01_SH01 | 0–74 | Wide 28 mm, dolly | Một nét than liên tục trên mẫu sáng. Đọc được toàn nét từ 1,8 đến 2,5 s |
| SC02_SH01 | 75–134 | Medium 40 mm, dolly | Bình hạ đúng vị trí, thấy đường phân màu và chi tiết trong vùng sáng từ 1,3 đến 2 s |
| SC02_SH02 | 135–194 | Medium 35 mm, truck | Trượt ngang, thấy điểm nối bình và yên từ 1,3 đến 2 s. Không tự thêm đổi nét từ B |
| SC02_SH03 | 195–239 | Medium 40 mm, dolly | Lắp dè một lần trong 1,5 s. Kiểm trạng thái cuối và bàn giao, không tự thêm result |
| SC02_SH04 | 240–269 | Wide 28 mm, dolly ra | Dè, bình, yên đã lắp, đủ xe và đèn chưa sáng trong 1 s. Không lặp thao tác. Đánh giá nhịp đổi hướng máy qua cut |
| SC03_SH01 | 270–389 | Wide 35 mm, dolly rồi orbit | Dolly 0–2 s, orbit 2–4 s, kiểm khung 329/330/331. Xe đứng yên. Thấy hình nghiêng, hai bánh và khe đỏ từ 3 đến 4 s |
| SC03_SH02 | 390–479 | Wide 35 mm, tracking + lock | Xe đang lăn từ đầu và đi ngang khung, còn chuyển động từ 2,3 đến 3 s, cắt khi đang chạy |
| SC03_SH03 | 480–539 | Medium 28 mm, dolly | Sau lược thời gian, người đứng cạnh xe, tay trên yên. Đường thân khép và khe đỏ sáng từ 0,8 đến 2 s |

### Mốc thử nhóm SC03 trên C sau khi mô phỏng sửa fallback

Mốc dưới đây dùng nguồn đã chọn, `groupFrom()` với cả bộ đọc và `continuityFrom()` từ SC03_SH01 sang SC03_SH02. Đo tại `codePlan()` trên đoạn phim, chưa có đầy đủ chuỗi trước SC03, chưa qua nghiệm thu hình render. Tách các số này khỏi 12 mục của mẫu rev4.

| Shot | Kết quả chẩn đoán | Việc phải kiểm lại |
|---|---|---|
| SC03_SH01 | `full` nhưng xe đủ vùng an toàn 19/120 khung. P16 đạt 0/120. P17 đạt 27/30. P03 bị P05 che, yêu cầu chi tiết đạt 0/30, kết quả đạt 0 khung, cần ít nhất 12 | Kiểm vị trí và hướng xe, vùng chiếu ở hai đoạn máy, mặt kính P16, P17 và bánh P03. Tách từng yêu cầu, đo bằng ID và khung màu. Giữ khoảng cách nguồn 5 m, cao 1 m, phương vị 90° khi tái hiện |
| SC03_SH02 | `full` khi có nhóm và continuity, xe đủ vùng an toàn 0/90 khung. Thử rời không truyền hai đầu vào này từng trả `camera.distance` | Tái hiện với 4,5 m, cao 0,9 m, phương vị 90°. Xác minh vị trí, phép chiếu và bốn mép vùng an toàn trên 90 khung, rồi kiểm dịch chuyển AC06. Không sửa số nguồn theo lỗi của phép thử rời |

Cần giữ cả khung và chuyển động tương đối trong cùng phương án. Nếu không đạt, dùng năm tầng ở bước 5 trước khi tìm pose. Nếu thay đổi nguồn là cần thiết, trình ảnh so sánh, frame lỗi, thông số trước/sau và phần còn ảnh hưởng.

### Kiểm đặc biệt AC06

- Xác minh actor CH03, xe, hướng, vận tốc, đường chạy và đủ binding theo luật thực dùng. Phân biệt ghi chú thiếu behavior từ lần sinh nguồn cũ với kết quả phân giải hiện tại.
- Trong 90 khung lưu vị trí xe và camera trong thế giới, tiếp xúc bánh, tâm hai bánh chiếu lên ảnh, độ rộng xe, vùng an toàn và che. Đặt `u = x_px / width_px` với x là trung điểm hai tâm bánh, gốc ảnh ở trái. Tính `Δu = median(u[84..89]) − median(u[0..5])`. Báo độ dịch theo chiều rộng ảnh, theo chiều dài xe chiếu và đường u theo thời gian. Đi sang trái cần u giảm rõ trên hình. Thiếu điểm đo thì ghi thiếu bằng chứng.
- Kiểm khung cục bộ 68–70 và 21 khung kết quả 69–89. Chuyển động nền riêng chưa chứng minh xe đi qua khung. Nếu máy bám tâm, báo xung đột và trình ảnh mở, giữa, cuối. Không đặt ngưỡng tùy ý để tự duyệt.
- Chỉ khi cần, thử trên bản sao máy di chuyển chậm hơn xe hoặc giữ điểm ngắm cố định. Giữ hướng, thời gian, khoảng trống trước xe và điểm cắt. Thay tracking hoặc lock cần quyết định revision đường máy. Không sửa lén trong renderer.

**Điều kiện chuyển sang xuất chính thức** — Đủ 8 plan, đúng 540 khung, đúng phiên bản, đủ hành động và trạng thái, không lỗi bắt buộc. Có thể xuất riêng bản chẩn đoán theo cơ chế hiện có khi cần bằng chứng hình.

## 9. Bước 8 — Dựng A/B, kiểm C và nghiệm thu MP4

### Tổ chức chạy thử

1. Kiểm môi trường bằng [Moto3DExportRunner](../../app/Video/Moto3D/Moto3DExportRunner.php), PHP, Node, Chromium, trình điều khiển đồ họa, FFmpeg, ffprobe, thư mục tạm, dung lượng và worker. Dựng thử một khung. Phân loại lỗi môi trường riêng. Dùng model Radical đã duyệt nếu đúng fingerprint, không dựng lại model chỉ vì có bản đặc tả mới.
2. Trong DB test cô lập, dùng adapter ghim cho A và B, kiểm schema, `check()`, `derive()` và tái tạo đúng nguồn theo [cách dựng fixture](../../tests/Support/Moto3DFilmFixture.php). Cùng model, bối cảnh, asset, preset, phiên bản và trạng thái đầu. Đặt lại continuity giữa các lần. Nếu chưa có lối đưa fixture tới capture thì bổ sung hàm trợ giúp trong bộ thử, không thêm route nhập JSON tự do hoặc tạo giả bản duyệt.
3. Trước so A/B, so hash dữ liệu đã loại riêng phần camera và trường dẫn xuất phụ thuộc. So từng action, thời lượng, ID, kết quả, điểm cắt. Đưa ra bảng sai khác nếu còn biến khác. Thử một shot có điểm nối máy, sau đó xuất đủ 7 + 7 khi đường dựng hoạt động.
4. Đánh giá theo từng shot và cùng PTS. Ghi chủ thể có rõ hơn, điểm tiếp xúc, hướng trục, chuyển động liên tục, nhịp dừng, che, đổi nét và độ ổn định. Bắt lỗi dolly bị thay bằng zoom, orbit thành xe tự xoay và đổi nét che thao tác. Đánh dấu A tốt hơn, B tốt hơn, tương đương hoặc chưa đủ bằng chứng, kèm frame. Không bắt B phải thắng hay ép mọi shot dùng nhiều kỹ thuật.
5. C có 8 shot, tách SC02_SH03 của mẫu ở giây 8 và thay đổi một số mốc action. So C theo sự kiện và thời gian. Khi đánh giá riêng một thay đổi camera trên C, tạo cặp thử cùng lịch 8 shot, chỉ đổi yếu tố cần đo. Không áp B lên C.

### Chạy C và kiểm file

Dùng màn motion-reference hoặc lệnh [Video3DFilm](../../app/Console/Commands/Video3DFilm.php). Các lệnh dưới là hướng dẫn sau khi sửa. Chạy từng lệnh với biến đã xác nhận. `--prepare` tạo lượt mới và có thể ghi plan 3D. Không chạy lại batch failed cũ để thay cho phép thử mới.

```powershell
php artisan video:3d-film $project --prepare
# Gán $batch đúng UUID của lượt vừa tạo
php artisan video:3d-film $project --status --batch=$batch
```

Chỉ khi người có thẩm quyền đã xem và duyệt đúng tập plan, chạy bước duyệt và xuất. Kiểm lại ID, lock version, hash plan và execution trước đó. Dùng `--resume` theo luồng hiện hành cho lượt còn đủ điều kiện nếu worker bị gián đoạn.

```powershell
php artisan video:3d-film $project --approve-and-export --batch=$batch
php artisan video:3d-film $project --status --batch=$batch
ffprobe -v error -count_frames -select_streams v:0 -show_entries stream=codec_name,width,height,avg_frame_rate,nb_read_frames,duration:format=duration -of json $file
Get-FileHash -Algorithm SHA256 -LiteralPath $file
```

- Mỗi shot và phim ghép phải giải mã được, khớp preset dọc 1080×1920, H.264, 30 fps của lượt C, số frame, PTS và thời lượng. Xem hai phía mỗi cut. Không chèn khung đen, nhân khung hoặc giảm chất lượng để vượt kiểm. Đo pixel cuối trên bản xuất thật.
- Theo [Video3DBatchService](../../app/Services/Video/Video3DBatchService.php), lỗi kỹ thuật giữ trạng thái lỗi thích hợp. Nếu còn lỗi nội dung bắt buộc sau xuất chẩn đoán, batch kết thúc `blocked`, giữ file và nhãn chưa đạt nội dung. Không gắn file chẩn đoán vào Phase 10. Chỉ nhận `succeeded` khi đủ kiểm bắt buộc. Kiểm cả báo cáo từng shot và timeline.
- Thư mục bằng chứng tách theo tập, hash plan, model và renderer. Lưu MP4, SHA-256, metadata, báo cáo kiểm và ảnh mốc. Không lưu mọi khung trung gian sau khi đối chiếu nếu không cần.

## 10. Bước 9 — Đồng bộ Image + Video Reference-to-Video

**Mục tiêu** — Từng shot dùng đúng video 3D được chọn và ảnh ngoại hình tương ứng. Dùng [hợp đồng Phase 10](phase10-image-video-reference-final.md). Tách kiểm cục bộ, tính khả dụng của model và chất lượng video sinh thật.

1. Hiện preview C có 8 `keyframe`, gồm 7 `keyframe_missing` và 1 `duration_unsupported`. Sau khi có nguồn đạt, dùng luồng chọn hiện có cho `input_mode=video_3d`. Qua `MotoClipPlanService::preview()` kiểm `render.mode` và `render.task` là `reference_to_video`, `source_video.send_as=reference_video`. Nếu còn `image_to_video` hoặc `video_edit`, dừng ở chọn mode/offer. Không tạo keyframe Phase 9 chỉ để xử lý mode cũ.
2. [MotoClipVideo3DService::reference()](../../app/Services/Video/MotoClipVideo3DService.php) kiểm nghiêm project, stage, shot, model 3D, plan, execution, trạng thái duyệt, render, báo cáo, file, MIME, hash, số khung, kích thước, fps và thời lượng. Dung sai hiện hành ±50 ms không thay cho kiểm số frame. Không chọn theo tên hoặc thời gian file gần nhất.
3. Dùng `MotoClipSourceService`, `MotoClipSelectionService` và `MotoClipPlanBuilder` chốt danh sách sau lọc. Mỗi yêu cầu có đúng 1 video và ít nhất 1 ảnh hợp lệ trong giới hạn offer. Ghi thứ tự, vai trò, ID và hash. Thiếu, sai thứ tự, xung đột vai trò hoặc nguồn cũ thì chặn. Không gửi riêng ảnh khi video thiếu.
4. [MotoShotFilmPrompt::clip()](../../app/Video/Moto/MotoShotFilmPrompt.php) và `MotoClipPrompt` lấy cùng action, kết quả, trạng thái đầu/cuối, continuity, camera path, effects, âm thanh và thời lượng. Video hướng dẫn hành động, nhịp, bố cục và camera. Ảnh hướng dẫn người, xe, vật liệu, địa điểm và ánh sáng. Đánh số ảnh theo danh sách thực gửi. Kiểm C đủ 8 prompt, 9 đoạn Camera và 0 hiệu ứng thêm. B kiểm 14 đoạn, 3 hiệu ứng, không lặp hiệu ứng qua ranh giới.
5. Dùng HTTP giả kiểm [GeminiOmniVideoClient](../../app/Video/Media/GeminiOmniVideoClient.php) gửi video, ảnh theo thứ tự, text và thời lượng. [SandMagiVideoClient](../../app/Video/Media/SandMagiVideoClient.php) có text, một `reference_video` và các `reference_image`. Kiểm hash trước upload và quan hệ với ID media sau upload. Không log khóa, URL ký hoặc base64.
6. Đổi một nguồn sau preview phải làm mất hiệu lực lựa chọn cũ. Kiểm thay byte, sai shot, video chẩn đoán, thiếu ảnh, model không khả dụng, quá thời lượng, worker chạy lặp và nhấn hai lần. Lỗi tiền kiểm phải có 0 request thật. Chống gửi trùng qua cơ chế hiện tại.

### Bảng thời lượng của C theo cấu hình cục bộ đã kiểm

T là độ dài nội dung, R là video tham chiếu đã chuẩn bị gửi, G là thời lượng yêu cầu sinh. Đơn vị giây. Kiểm lại `MotoClipPlanBuilder::capability()` và registry trên web lẫn worker trước gửi. Đây là mốc cấu hình dự án, không hardcode bảng vào logic model.

| Shot C | T | Omni 720p R / G | MAGI-2 1080p R / G | Giữ hình cuối cho R của MAGI-2 |
|---|---:|---|---|---:|
| SC01_SH01 | 2,5 | 2,5 / 3 | 4 / 4 | 1,5 |
| SC02_SH01 | 2 | 2 / 3 | 4 / 4 | 2 |
| SC02_SH02 | 2 | 2 / 3 | 4 / 4 | 2 |
| SC02_SH03 | 1,5 | 1,5 / 3 | 4 / 4 | 2,5 |
| SC02_SH04 | 1 | 1 / 3 | 4 / 4 | 3 |
| SC03_SH01 | 4 | Chặn tại cấu hình 3 s | 4 / 4 | 0 |
| SC03_SH02 | 3 | 3 / 3 | 4 / 4 | 1 |
| SC03_SH03 | 2 | 2 / 3 | 4 / 4 | 2 |

- Omni có 7/8 shot phù hợp riêng về thời lượng. MAGI-2 hiện chưa khả dụng trong cấu hình đã kiểm. Kiểm cấu hình khi được phép. Giữ SC03_SH01 đủ 4 s liên tục, không tự cắt, tăng tốc, tách shot, đổi model hoặc bỏ orbit. Khi chưa có lựa chọn hỗ trợ, chỉ đánh dấu chặn phần gửi liên quan.
- Giữ video gốc. Khi cần dùng `ffmpeg-hold-last-frame-v1` trên bản gửi riêng, kiểm PTS, phần giữ hình và hash cả hai bản. Không kéo chậm diễn biến trong [0,T). Lưu nguyên file nhà cung cấp trả về, ghi thời lượng thực và phần dùng trong timeline riêng.
- Muốn thử có phí phải trình shot, model, số lượt, ảnh, T/R/G và dự toán trước. Ưu tiên một shot phù hợp để kiểm AC06, sau đó cú máy 4 s khi khả dụng. So theo PTS, tiếp xúc, số lần thao tác, nét, hướng, nhịp, hình đầu/cuối, vật liệu và ngoại hình. Nếu sai, ghi thời điểm lệch đầu tiên từ 3D tới prompt, request và đầu ra. Dừng trước khi nhân rộng. HTTP giả đạt chưa chứng minh video sinh thật đạt.

## 11. Bước 10 — Kiểm hồi quy, hiệu suất và bàn giao

### Chạy test theo nhóm

Dùng DB kiểm thử tách biệt, chặn HTTP thật. Không dùng DB dự án thật để chạy test có ghi. Chạy từng nhóm sau sửa, lưu mã thoát, số ca đạt, lỗi, bỏ qua và lý do. Bổ sung ca vào file gần chức năng nhất. Lệnh dưới đây dành cho dev, chưa chạy trong lần lập đặc tả.

```powershell
$groups = [ordered]@{
    Source = @('MotoShotsCameraTest','MotoShotsCompactTest','MotoShotsFilmTest','MotoLocationsFilmTest','MotoScenesFilmTest')
    Film = @('Moto3DFilmProductionTest','Moto3DFilmCoverageTest','Moto3DProblemGateTest','Moto3DPlanningKeyTest')
    Camera = @('Moto3DCameraCompilerTest','Moto3DCameraWiringTest','Moto3DContinuousTransitionTest','Moto3DPartGeometryBindingsTest','Moto3DExportRunnerSeekCheckTest','Moto3DSeekCheckArtifactTest')
    Reference = @('MotoClipVideo3DReferenceTest','OmniReferenceVideoProbeTest','SandMagiPhase10Test','SandMagiVideoClientTest')
}
foreach ($group in $groups.Keys) {
    $files = @($groups[$group] | ForEach-Object { "tests/Unit/$_.php" })
    php vendor/bin/phpunit --do-not-cache-result --display-skipped @files
    Write-Output "$group exit=$LASTEXITCODE"
}
php vendor/bin/phpunit --do-not-cache-result --display-skipped tests/Feature/MotoLocationsV16FlowTest.php tests/Feature/Moto3DFilmOperationsTest.php tests/Feature/Moto3DGeometryBindingFlowTest.php tests/Feature/SandMagiRenderFlowTest.php
```

- Ghi mã thoát nhóm Feature ngay sau lệnh. Chạy các test liên quan bổ sung nếu thay catalog, schema hoặc JS. Kiểm release cũ, đổi toàn bộ ID, đổi tỷ lệ xe, đổi thứ tự vật, nhiều location cùng mã zone, shot ngắn, cắt giữa hành động, 24/30 fps, thiếu công cụ và file ghi dở. Kiểm seek thẳng tới frame giữa/cuối với chạy tuần tự. Không biến test bị bỏ qua thành kết quả đạt.
- Ca âm tối thiểu gồm generic block không có anchor cần thiết, tay rời dụng cụ, đầu bút lệch 20 mm, đầu máy lệch 2,5 mm khi cho phép 2 mm, bề mặt bị che kín, vật chưa lắp, state_only mơ hồ, camera mất target, kết quả ngoài cửa sổ và request cũ. Không hợp thức hóa sai lệch bằng cách hạ mức vấn đề.

### Hiệu suất có số đo

| Phần | Cách đo trên cùng máy và cùng đầu vào | Yêu cầu |
|---|---|---|
| Đọc nguồn và kiểm PHP | Làm nóng 1 lần, đo 10 lần. Ghi trung vị, giá trị lớn nhất, query và bộ nhớ đỉnh. Tách cache lạnh và nóng | 0 query DB cho fixture thuần. Không truy vấn, đọc file, phân tích catalog hoặc mở trình duyệt mới theo từng frame |
| Lập phim | Ghi thời gian mỗi shot, tổng, số compile, tỷ lệ dùng lại và lý do tính lại | Một lần lập mỗi bộ cho mỗi cấu hình test. Không dùng kết quả sai hash. Lần chạy nóng và sạch phải cùng kết quả nội dung |
| Tìm máy | So chế độ thường và mở rộng riêng. Đếm phương án duy nhất, trùng bị loại, số đạt, thời gian và lượt thực thi | 0 lần tính lại bộ số trùng trong cùng ngữ cảnh. Lượt thử không vượt budget. Không làm chậm luồng thường bằng tìm mở rộng tự động |
| Capture và encode | Ghi thời gian chuẩn bị, capture, kiểm hình, encode, ghép, dung lượng tạm, bộ nhớ và số khung giải mã | Đủ khung, không hạ độ phân giải hoặc bỏ phép kiểm để tăng tốc. Tách số liệu preview khỏi xuất thật |
| Phase 10 | Đếm lần chuẩn bị file, upload, gửi, retry và số request bị chặn | 0 gửi khi thiếu điều kiện, 0 gửi trùng. Không tái sử dụng file đệm khác hash |

Báo trước/sau và chênh lệch trên cùng khối lượng công việc. Khi bản cũ sập, ghi lỗi và mốc thời gian tới lỗi, không công bố hệ số tăng tốc. Đo hiệu suất so với bản chạy được trên cùng môi trường. Nếu chậm hơn, khoanh vùng bằng số liệu và giải thích phần chi phí kiểm thêm trước khi chấp nhận. Không tối ưu bằng cache chung giữa các project.

### Điều kiện ký nhận riêng từng phần

| Hạng mục | Bằng chứng đạt | Khi còn thiếu |
|---|---|---|
| Sửa code | Có ca tái hiện trước và qua sau sửa, đối chứng âm còn bắt lỗi, không hồi quy, có số đo | Ghi đúng bước còn hỏng. Chưa rõ nguyên nhân thì chưa xếp vào lỗi nguồn |
| Mẫu 10 shot rev4 | 10/10, 480 khung, 0 lỗi bắt buộc, không rơi yêu cầu, có báo cáo runtime và render | Giữ chưa đạt nếu còn xung đột. Có thể bàn giao riêng phần code đã chứng minh |
| A/B | Đủ 7 + 7 shot, mỗi bản 540 khung, cùng điều kiện, có bảng và hình so sánh | Ghi rõ shot chưa đo, không suy ra kết luận cho C |
| Radical C | Đủ 8/8 MP4 và timeline 540 khung, AC01/06/07 đạt, nối máy đúng, không lỗi bắt buộc | Giữ bản chẩn đoán riêng. Quyết định camera nếu có xung đột |
| Tích hợp Phase 10 | Kiểm đủ 8 trường hợp, đúng payload giả khi hợp lệ và chặn đúng khi không hợp lệ | Nêu model và shot còn chặn. Không phụ thuộc khóa API để ký nhận riêng 3D |
| Video AI thực | Ghi từng lượt thật đã duyệt và từng tiêu chí hình, thời gian, nội dung đã kiểm | Chưa gửi thì ghi chưa thử. Không lấy một clip đạt để ký nhận toàn bộ phim |

### Cách giao thay đổi và khôi phục

1. Tách nhóm sửa fallback, ID, đạo cụ, trạng thái, đo lỗi, tìm camera và tích hợp. Mỗi nhóm ghi file, nguyên nhân, test và kết quả. Phần đã đúng chỉ bổ sung kiểm cần thiết. Không gộp chỉnh giao diện, refactor rộng hoặc dọn code ngoài phạm vi.
2. Trước triển khai, lưu phiên bản phát hành, hash catalog, model, stage, plan, execution, preset và worker. Khi hồi quy, ngừng tạo lượt mới bị ảnh hưởng, khôi phục đúng nhóm thay đổi và bộ phiên bản tương thích. Khởi động lại worker theo quy trình triển khai. Không sửa nguồn, xóa file đã duyệt hoặc gán lại hash cũ cho dữ liệu mới.
3. Bàn giao danh sách file, lệnh và kết quả test, báo cáo mốc trước/sau, bảng 18 mục, ảnh cùng thời điểm, A/B, C, hash MP4 và bảng Phase 10 đã ẩn dữ liệu nhạy cảm. Mỗi mục chưa đạt ghi bằng chứng, nguyên nhân đã biết hoặc chưa biết, thử nghiệm tiếp theo và quyết định cần thiết.
4. Chỉ trình chủ dự án khi phải đổi nội dung hoặc camera đã duyệt, duyệt và xuất đúng lượt, chọn nguồn và model cho clip thật, hoặc phát sinh phí. Không biến việc thiếu quyết định ở một shot thành lý do ngừng các phép kiểm độc lập còn lại.

**Quy tắc kết thúc** — Đạt code, đạt phim 3D và đạt clip AI là ba kết luận riêng. Không tạo lại kế hoạch shot Radical theo mặc định. Chỉ đề xuất revision tối thiểu khi bằng chứng đã loại trừ lỗi chuyển đổi.
