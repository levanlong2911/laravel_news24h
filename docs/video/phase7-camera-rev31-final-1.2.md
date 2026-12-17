# FINAL 1.2 · Sửa kiểm tra ID, camera 3D và bàn giao sang Phase 10

**13/12/2026 · Bản giao dev để duyệt · Phạm vi mục 2–7**  
[Đặc tả 1.1](phase7-camera-rev31-final.md) · [Số đo gốc của 10 shot và 18 mục](phase7-camera-3d-acceptance-baseline-20261213.json) · [Mẫu A](phase7-camera-rev31-baseline.json) · [Mẫu B](phase7-camera-rev31-example.json) · [Hợp đồng Phase 10](phase10-image-video-reference-final.md)

## 1. Quyết định thực hiện và dữ liệu đã xác minh

**Đích cuối** là video dọc thể hiện đúng hành động, trạng thái, camera và thời điểm theo kế hoạch được duyệt. Dev phải chứng minh từng lớp bằng dữ liệu, hình và video. Bản 1.2 này cập nhật trạng thái và thứ tự thực hiện của bản 1.1. Giữ nguyên các quy tắc nguồn và schema của bản trước. Tài liệu không cấp quyền gọi dịch vụ tính phí, thay dữ liệu hay duyệt thay người dùng.

| Bộ dữ liệu | Mốc gốc | Dùng để kết luận |
|---|---|---|
| Bộ mẫu 3D `acceptance`, dự án gốc `a35cf7dc…` | 10 shot, 16 s, 480 khung. Đọc lại đủ 10 shot còn 18 mục chưa đạt trên 8 shot | Hồi quy bộ chuyển đổi và đo hình. Không lấy 18 mục này gán cho Radical |
| Radical A và B, hai file JSON trong tài liệu | 7 shot mỗi bản, 18 s, 540 khung. Cả hai qua kiểm PHP. A có 7 đoạn, B có 14 đoạn và 3 hiệu ứng | So tác dụng của việc phối máy trên cùng lịch, trong môi trường thử tách biệt |
| Radical thực tế, gọi là C trong tài liệu | Rev31 đã chạy, PASS, đang được chọn. 8 shot, 18 s, 540 khung, 9 đoạn, 0 hiệu ứng. Chưa có model và plan 3D trong DB | Nghiệm thu đúng video có thể dùng ở Phase 10. Không dùng hash, lịch hay số shot của A/B để thay C |

### 1.1. Phân việc và thứ tự

| Việc | Đầu ra dev giao | Điều kiện chuyển bước |
|---|---|---|
| 2 · ID | Bản sửa nhỏ và test âm, dương | Đầu vào sai trả lỗi có đường dẫn. Không exception. Dữ liệu hợp lệ giữ nguyên hash |
| 3 · Báo cáo 3D | Test liệt kê hết lỗi và báo cáo trước sửa | Tái hiện 18 mục trên đúng bộ mẫu hoặc giải thích chênh lệch bằng hash và phiên bản |
| 4 · Sửa camera | Bảng nguyên nhân, thay đổi, phép đo lại cho từng mục | Mọi lỗi chuyển đổi được sửa và có hồi quy. Xung đột nguồn phải có quyết định riêng, giữ trạng thái chưa đạt khi chưa giải quyết |
| 5 · Rev31 | Biên bản kiểm lượt C đã có | Đọc đúng nguồn và biết những rủi ro cần xem trên hình. Không chạy AI lại chỉ vì thiếu hiệu ứng |
| 6 · Dựng | Hai bản A/B thử nghiệm, một bản C đúng kế hoạch hiện hành, báo cáo riêng từng bản | C đủ video từng shot và đạt kiểm hình, chuyển động, liên tục, file. A/B có kết luận riêng |
| 7 · Phase 10 | Bảng đối chiếu nguồn, prompt, file gửi và clip | Đạt riêng cho từng model và từng shot được thử. Giữ rõ phạm vi chưa thử |

Mục 5 đã có thể kiểm ngay trong khi xử lý 2–4. Chuẩn bị model của C và test HTTP giả có thể làm song song khi triển khai. Lỗi của một bộ mẫu chỉ chặn nghiệm thu tương ứng. Nếu phát hiện lỗi dùng chung, kiểm lại mọi bản dùng cùng đoạn code.

**Giới hạn thay đổi.** Dùng lại lớp, route, giao diện, kho phiên bản và thư viện hiện có. Giữ `moto-shots-input-v17`, `moto-shots-v8`, `MotoShots@8.0.0`, catalog camera 1.0.0. Không thêm bảng, API nhập JSON hoặc bộ dựng thứ hai. Không rẽ nhánh nghiệp vụ theo project, tên xe, mã shot, P13 hay P24. Các mã cụ thể phía dưới chỉ thuộc dữ liệu kiểm thử. Áp dụng cho workflow Moto tương thích. Không suy rộng kết quả sang chủ đề khác chưa thử.

## 2. Hoàn thiện việc kiểm ID

### 2.1. Hai lỗi đã tái hiện trên bản sao trong bộ nhớ

1. Thêm vào danh sách nhân vật một bản ghi hợp lệ khác có `id` gồm ba khoảng trắng. Bộ kiểm hiện trả PASS. Cùng loại lỗi từng xuất hiện ở prop và part.
2. Gán `scene_plan.scenes[1].id` thành mảng chứa `SC02`. Bộ kiểm lịch trả `MotoShotsScheduleCheck.source.1` nhưng `candidateOf()` phát sinh `TypeError: Illegal offset type` tại bước lập bảng scene. Lỗi này có thể khiến lệnh chẩn đoán dừng trước khi in lý do.

### 2.2. Cách sửa nhỏ nhất

1. Tại [MotoShotFilmInput::idFaults()](../../app/Video/Moto/MotoShotFilmInput.php#L455), kiểm bản ghi là mảng, có trường `id` và giá trị thật sự là chuỗi. Chỉ sau khi qua kiểm kiểu mới kiểm khoảng trắng. Chuỗi rỗng, toàn dấu cách, tab, xuống dòng hoặc khoảng trắng Unicode như U+00A0 phải bị từ chối. Có thể kiểm có ít nhất một ký tự khác khoảng trắng bằng biểu thức Unicode. Không ép kiểu số, bool, object hay mảng thành chuỗi. Không ghi giá trị đã trim trở lại nguồn. Mã có khoảng trắng ở biên cần tuân theo định dạng ID của miền đó, không tự đổi tham chiếu.
2. Giữ quy tắc ID hiện hành cho tất cả danh sách đã khai báo trong `ID_LISTS` và danh sách con. Zone và object so trong cùng location. Configuration và lighting so theo phạm vi bảng tra hiện tại. Tránh bắt nhầm hai zone cùng mã ở hai địa điểm khác nhau. Giữ `source.1` cho ID thiếu hoặc sai và `source.2` cho trùng ID. Trả vị trí cụ thể của từng bản ghi có vấn đề, không ghi toàn bộ payload.
3. Giữ [MotoShotsScheduleCheck::evaluate()](../../app/Video/Moto/MotoShotsScheduleCheck.php#L35) làm nơi kết luận lỗi nguồn. Trong [MotoShots::candidateOf()](../../app/Video/Moto/MotoShots.php#L485), chuyển bước `canonicalOf()` lên trước khi lập bảng theo ID. Khi có lỗi nguồn, không dùng `array_column(..., null, 'id')` trên danh sách lỗi. Trả đúng cấu trúc hiện có với `errors`, `changes=[]`, `candidate=null`. Giữ danh sách `missing_evidence` nếu đọc an toàn như test hiện có yêu cầu. Không đề xuất sửa cut hoặc evidence cho nguồn không hợp lệ.
4. Khi cả đầu vào và câu trả lời đều hỏng, codec có thể dừng sớm. Trên nhánh chưa có lịch hợp lệ, kiểm nguồn an toàn trước khi dò ID để chẩn đoán cut. Không trả sớm cho mọi lỗi lịch vì sẽ làm mất chức năng đề xuất sửa hai cut hợp lệ. Chỉ tạo bảng tra sau khi xác nhận kiểu dữ liệu. Không bắt và nuốt mọi exception.
5. Tại [VideoMotoShotCoverage](../../app/Console/Commands/VideoMotoShotCoverage.php#L140), kiểm cả văn bản lẫn `--json`. Nguồn mơ hồ phải có `eligible=false`, mã thoát khác 0, không xuất candidate hay báo cáo camera như kế hoạch dùng được. Giữ nguyên cách tạo file độc quyền `xb` đã sửa.

### 2.3. Test bắt buộc trước khi đóng mục 2

| Đầu vào | Kết quả |
|---|---|
| Thiếu id, null, 0, false, [], object, chuỗi rỗng, khoảng trắng, tab, CR/LF, NBSP | `source.1`, không lỗi PHP, không ghi file |
| Trùng scene, action, use, beat dù evidence không chỉ trực tiếp tới danh sách | `source.2`, nêu đủ vị trí, không đề xuất sửa |
| Trùng zone cùng location và cùng mã ở hai location khác nhau | Chỉ trường hợp cùng location trượt vì trùng |
| Sai ID cùng lúc sai cut hoặc thiếu ô camera | Không sập. Giữ chẩn đoán đúng tầng và không tạo ứng viên trên nguồn lỗi |
| Rev30 cũ với nguồn hợp lệ và câu trả lời sai | Bản gốc vẫn FAIL, đề xuất 2 cut + 7 evidence qua kiểm, không tự ghi hoặc duyệt |
| A, B, C và các lượt cũ có kết quả lưu | So verdict, hash nội dung và hash chuẩn hóa khi tồn tại. Nêu riêng lượt không có kết quả đối chiếu |

Mở rộng [MotoShotsCameraTest](../../tests/Unit/MotoShotsCameraTest.php#L1619) và [test lệnh chẩn đoán](../../tests/Feature/MotoLocationsV16FlowTest.php#L1113). Giữ test nhiều tiến trình cùng ghi một tên. Có thể dùng luồng ghi giả trong bộ test để mô phỏng ghi 2/6 byte, khẳng định trả `incomplete` và dọn bản ghi dở. Không mô phỏng lỗi bằng cách làm đầy ổ đĩa.

## 3. Báo cáo đủ mọi lỗi của phim 3D

### 3.1. Cách tái hiện và sửa test

Bộ dữ liệu [Moto3DFilmFixture::acceptance()](../../tests/Support/Moto3DFilmFixture.php#L37) gồm design, handoff, model và sources. Tệp [JSON số đo](phase7-camera-3d-acceptance-baseline-20261213.json) lưu hash bốn file, fps, thời lượng, đường dẫn, yêu cầu, giá trị đo và thông báo gốc. Kiểm hash trước khi so sánh. Nếu khác, lưu một mốc mới song song, giải thích khác biệt thay vì ghi đè.

1. Trong [Moto3DFilmProductionTest](../../tests/Unit/Moto3DFilmProductionTest.php#L66), giữ cách lập phim bằng `film('acceptance')` một lần theo timeline. Hiện vòng lặp kiểm `assertSame([] …)` dừng ở lỗi đầu của shot đầu. Chuyển sang thu thập chênh lệch rồi assert chung **sau** vòng lặp. Tránh gọi lại bộ lập phim trong từng ca test.
2. So tập ID có thứ tự với `reads` trước. Thu cả shot bị thiếu, thừa, trùng, bị chặn, trạng thái, kết quả gate, fps, số khung, tổng thời gian, part rời và placement đang được test. Khi bị chặn, ghi nguyên nhân và đánh dấu các phép đo phụ thuộc chưa chạy. Không đọc plan null hay coi shot bị thiếu là đạt.
3. Thu `code.problems`, `code.content`, `verdict.problems`, `verdict.content` và lý do gate từ chối khi có. Đếm riêng lỗi kỹ thuật, lỗi nội dung và cảnh báo. Giữ phân loại của bộ kiểm. Không biến cảnh báo thành lỗi mới. Nếu planner ném lỗi cho cả phim trước khi trả mảng, báo shot đang lập, lỗi gốc và shot phụ thuộc chưa đo. Không tự chế trạng thái tiếp nối để hoàn tất báo cáo.
4. Mỗi mục có shot, lớp phát hiện, mã, đường dẫn, ID yêu cầu/kết quả, đối tượng, frame mẫu, thời gian, cửa sổ, `expected`, `actual`, vật che, mức độ và thông báo. Lưu cả bản gốc từng lớp. Khi tổng hợp trùng giữa hai lớp, chỉ gộp cùng shot, mã, đường dẫn, ID yêu cầu, đối tượng và cửa sổ. Giữ hai yêu cầu khác nhau dù cùng part. Không dùng mỗi mã lỗi để loại trùng.
5. In bảng ngắn, in từng mục có số thứ tự, xuất JSON vào thư mục kết quả test của lượt nếu được cấu hình. Khi không ghi được tệp, vẫn in đủ chẩn đoán. Chỉ cho test thành công khi đủ tập shot và mọi điều kiện bắt buộc đều đạt. Không dùng con số 18 làm ngưỡng cho phép.

**Mốc trước sửa** — Đã đo đủ 10 shot tại 30 fps. Tất cả `status=full` và `gate=true`. 18 mục đều ở `code.content`, gồm 9 `camera.obstructed`, 8 `camera.detail_unreadable`, 1 `camera.subject_unreadable`. SC05_SH01 và SC05_SH02 đang sạch. Đây là phép kiểm của bộ dựng trước xuất MP4. Số mục chưa đạt không đồng nghĩa với số nguyên nhân gốc.

### 3.2. Bảng xử lý bắt buộc cho 18 mục

Các chỉ số khung trong bảng tính từ 0 trong từng shot và gồm hai đầu. Cột đo là số khung đạt so với số khung cần, trừ phép đo vùng quét. Cột cuối là thí nghiệm ưu tiên, chưa phải khẳng định lỗi nằm ở đâu. Số thứ tự tương ứng `findings[].number` trong JSON.

| # | Shot · khung | Phép đo trước sửa | Việc kiểm đầu tiên và điều kiện đạt |
|---|---|---|---|
| 01 | SC01_SH01 · 0–59 | PR01 bị CH01 che tới 74%, 30/60 | So mask tay, thân, dụng cụ và điểm đang thao tác ở khung 1 cùng các khung bị che. Xác minh tay cầm đúng nguồn, thử độ cao và phương vị phía nhìn thấy dụng cụ. Cần 60/60 với che ≤25% |
| 02 | SC01_SH02 · 0–65 | PR01 bị CH01 che tới 100%, 35/66 | Đọc tư thế kế thừa và tay bận ở điểm cắt, kiểm từ khung 0. So hướng nhìn cùng phía với shot trước. Cần 66/66, không đổi tay hoặc làm biến mất khăn |
| 03 | SC02_SH01 · 18–26 | Dấu rãnh trên P13 đạt 0/6. Cả 9 khung có dưới 50% điểm trong hình dù số đo kích thước đã đủ | So điểm mẫu của vùng rãnh với mesh thật. Nếu đúng vùng, mở khung hoặc chỉnh hướng để thấy ≥50% điểm, ≥24 px và đủ 6/9 khung. Không tăng zoom khi đang cắt mất vùng |
| 04 | SC02_SH01 · 0–26 | Vùng làm việc `tool:mill_head` của `object:OO04` rời khung 3 lần đo, 24/27 | Xác minh offset từ thân máy tới điểm làm việc, lấy biên chuyển động của đầu máy và rãnh cùng lúc. Cần 27/27, giữ tiếp xúc đã khai và không làm hỏng 03 |
| 05 | SC02_SH02 · 0–32 | P13 đạt kiểm từng khung 33/33 nhưng tổng điểm khác nhau từng thấy chỉ 39,0625% | Xác minh các điểm được đánh số ổn định theo vật. Thử đổi biên độ quét hoặc hướng. Cần hợp điểm ≥50% và vẫn đạt 33/33, không cộng lặp một điểm |
| 06 | SC02_SH02 · 0–32 | PR05 ra ngoài 10 khung, 23/33 | Dùng đường đi thật của PR05 và phần P13 cần thấy để kiểm hai biên khuôn hình. Cần 33/33, cùng đạt 05 và 07 |
| 07 | SC02_SH02 · 0–20 | AC04 cần 6 khung cùng thấy tiếp xúc, đạt 5. Có 15 khung chưa chạm và 1 khung ra ngoài | Tách pha tiếp cận khỏi thời gian phải chạm. Kiểm đúng 6 khung có tiếp xúc, tìm phần mất khỏi ảnh. Tay, đầu dụng cụ và điểm chạm phải cùng hiện ≥6 khung theo luật. Không kéo dài động tác hay nới dung sai |
| 08 | SC03_SH01 · 45–53 | Kết quả cuối P14 bị P13 che 34%, 0/6 | Kiểm trạng thái sau lắp, vùng P14 và góc thấy phần lộ ra. Cần ≥6/9 khung đọc được |
| 09 | SC03_SH01 · 18–23 | Kết quả lắp P14 bị P13 che 34%, 0/6 | Xác nhận parent và transform ở khung 17/18. Phải thấy đúng vùng ở 6/6 khung. Không dùng cửa sổ 08 thay thế |
| 10 | SC03_SH01 · 36–41 | P24 chỉ khoảng 13,31 px, 0/6 | Kiểm đúng vùng chi tiết và độ phân giải đo. Thử hướng nhìn và cỡ khung sau khi xử lý 13. Cần ≥24 px và 6/6 khung |
| 11 | SC03_SH01 · 0–53 | P13 ra ngoài 4 khung, 50/54 | So điểm chiếu P13 trước và sau chuyển động. Chọn khung đủ bao phủ cả đường đi, đạt 54/54 |
| 12 | SC03_SH01 · 18–53 | P14 bị P13 che 38%, 0/36 | Đối chiếu vùng đo theo binding và mẫu tiếp xúc trên mô hình. Cần 36/36 với che ≤25%, đồng thời đạt 08 và 09 |
| 13 | SC03_SH01 · 36–53 | Mặt kính P24 quay khỏi camera, vỏ đèn che tới 100%, 0/18 | Kiểm pháp tuyến, transform lắp, mặt kính và vỏ bằng góc đối chứng. Sửa transform nếu sai, nếu đúng thì thử góc nhìn mặt kính. Cần 18/18, không miễn che cho cả đèn |
| 14 | SC04_SH01 · 48–71 | P12 bị P04 che 65%, 0/12 | Kiểm vùng cần đọc của P12 và khoảng cách chiếu giữa hai part. Thử nâng máy hoặc đổi phương vị trong miền hợp lệ, đạt ≥12/24 |
| 15 | SC04_SH01 · 48–71 | Toàn xe chỉ nằm trong vùng an toàn tối thiểu 93,87%, 0/24 | Kiểm khung dọc, biên an toàn và đỉnh xe theo từng khung. Lùi máy hoặc chọn lens rộng hơn nếu được duyệt. Đủ 100% vùng yêu cầu trong 24/24 và vẫn đạt 14 |
| 16 | SC04_SH02 · 30–47 | P24 ngoài hình suốt 18 khung, 0/18 | Kiểm P24 đã hiện đúng trạng thái, điểm nhìn cuối và chuyển hướng. Cần 18/18. Không giải quyết bằng tăng sáng đèn khi đèn nằm ngoài ảnh |
| 17 | SC05_SH03 · 24–41 | Kết quả P14 bị P13 che 42%, 0/12 | Kiểm vùng P14 sau khi xe nhận trạng thái từ shot trước. Thử hướng nhìn thấy vùng cần thiết, đạt ≥12/18 |
| 18 | SC05_SH03 · 24–41 | `must_show` P14 bị P13 che 42%, 0/18 | Dùng cùng phương án với 17 nhưng kiểm riêng 18/18. Không làm đổi vận tốc qua điểm cắt hoặc phá hai shot SC05 đã đạt |

Các phép đo vẫn phải qua đầy đủ luật khác của bộ kiểm, kể cả những luật bảng chưa nhắc lại. Các số trên là giá trị của bộ mẫu đã ghim. Ở dự án khác phải đọc ngưỡng từ dữ liệu và policy tương ứng.

## 4. Xác định và sửa đúng tầng chuyển đổi camera

### 4.1. Trình tự điều tra từng lỗi

| Tầng | Đọc ở đâu | Phép đối chiếu và hành động |
|---|---|---|
| 1. Nguồn | [Moto3DFilmShotSource::visibility()](../../app/Video/Moto3D/Moto3DFilmShotSource.php#L428), [Moto3DFilmShotAdapter](../../app/Video/Moto3D/Moto3DFilmShotAdapter.php) | Ghi rõ nguồn phát sinh yêu cầu, đối tượng, ID vùng, action, mốc đầu/cuối và số khung. Tìm dòng đầu tiên sai giữa JSON gốc, plan chuẩn hóa và yêu cầu 3D. Nếu lỗi xuất hiện tại ánh xạ, sửa ánh xạ |
| 2. Hình học và tương tác | [Moto3DCameraBindings](../../app/Video/Moto3D/Moto3DCameraBindings.php), [Moto3DPartGeometryBindings](../../app/Video/Moto3D/Moto3DPartGeometryBindings.php), [Moto3DShotLayoutSolver](../../app/Video/Moto3D/Moto3DShotLayoutSolver.php), [Moto3DBehaviorCompiler](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php) | So mesh, điểm neo, parent, rig, hướng mặt, tọa độ và tư thế tại cùng frame. Nếu điểm đo lệch khỏi mesh hoặc gắn nhầm vật thì sửa binding, template hoặc thời điểm đổi parent. Không dịch vật đã duyệt để tránh che |
| 3. Quỹ đạo | [Moto3DCameraCompiler](../../app/Video/Moto3D/Moto3DCameraCompiler.php#L60), [Moto3DCameraCheck](../../app/Video/Moto3D/Moto3DCameraCheck.php), [timeline-evaluator.js](../../public/assets/js/moto3d/timeline-evaluator.js) | So pose mở, target, điểm ngắm, hướng, FOV, focus, zoom và vị trí được tính trên PHP với JS. Nếu cùng đầu vào cho hai kết quả khác nhau, sửa công thức đầu tiên sai. Giữ nguyên camera nguồn |
| 4. Kiểm ảnh | [camera-check.js](../../public/assets/js/moto3d/camera-check.js#L2735), [render-passes.js](../../public/assets/js/moto3d/render-passes.js) | So điểm mẫu runtime, ảnh màu, lớp mã đối tượng khi render và vùng ảnh được yêu cầu. Nếu đo sai vùng, sai mẫu số hoặc nhầm vật che thì sửa phép đo, có test dương và âm. Không tự bỏ qua cảnh báo lệch giữa hai lớp |
| 5. Ý đồ camera | [Video3DShotService::cameraOptionsForFilm()](../../app/Services/Video/Video3DShotService.php#L868), [cameraOptions()](../../app/Services/Video/Video3DShotService.php#L945) | Khi các lớp đồng nhất nhưng hình thực tế vẫn sai, thử ứng viên camera trong bộ nhớ. Nếu cần thay dữ liệu nguồn, lập revision có lý do, so ảnh và duyệt riêng |

Mỗi lỗi cần tối thiểu một khung trượt, một khung đạt lân cận khi có và khung sau sửa cùng thời điểm. Nếu một yêu cầu trượt toàn cửa sổ, lấy đầu, giữa, cuối. Ghi bước đầu tiên khác nguồn. Không kết luận 18 mục đều do compiler. Không sửa đồng thời mọi tầng để rồi không biết thay đổi nào có tác dụng.

### 4.2. Các quy tắc phải giữ

- **Thời gian.** JSON trả về dùng ms tuyệt đối, dữ liệu đã chuyển sang shot dùng ms cục bộ. Với mốc cục bộ `t` tính `boundaryFrame(film_start_ms + t, fps) − start_frame` bằng [hàm hiện có](../../app/Video/Moto/MotoShotFilmPlanner.php#L39). Dùng khoảng [đầu, cuối). Nếu nguồn cho cả frame và ms mà không khớp, trả lỗi nguồn. Không cộng độ dài làm tròn từng đoạn. Không kéo cửa sổ đến hết shot khi nguồn đã ghi `until_ms`.
- **Yêu cầu nhìn thấy.** Truy mỗi yêu cầu về `must_show`, `results`, `in_frame`, `off_frame`, `primary_focus`, cỡ cảnh hoặc luật tương tác có phiên bản. Kết quả kỹ thuật của behavior chỉ cung cấp bằng chứng thực thi cho yêu cầu đã xác định. Không tự sinh thêm chủ thể phải thấy. Chỉ dùng hợp điểm theo thời gian khi chính sách đã phân loại là quét. Mặt kính đèn, dấu gia công, hình xe toàn cảnh và tiếp xúc dùng đúng vùng và quy tắc riêng. Không dùng hợp nhiều khung để giả lập một lần nhìn đồng thời.
- **Tọa độ.** Kiểm quy ước của [catalog](../../resources/ai/moto/releases/moto-cinematic-3s-v22/MotoCameraCatalog-1.0.0.json) và [Moto3DCoordinates](../../app/Video/Moto3D/Moto3DCoordinates.php). Trục đứng +Y, đầu xe +Z, bên trái người lái +X trong hệ xe. Đổi mm sang m đúng một lần. Phân biệt tọa độ location, object, vehicle và camera. Dùng ma trận thế giới của parent tại đúng khung. Kiểm scale, hướng và độ hữu hạn. Góc 90° trong location không mặc định là góc ngang xe.
- **Chiếu lên ảnh.** Dùng đúng aspect, lens và ma trận chiếu thực tế. So bốn mép vùng an toàn, vùng trước/sau camera, tọa độ pixel và độ sâu. Điểm ngoài hình, điểm bị che, vùng quá nhỏ và vùng không tồn tại là bốn nguyên nhân khác nhau. Khi cần, vẽ dấu kiểm trên ảnh chẩn đoán riêng. Không đưa dấu kiểm vào MP4 tham chiếu.
- **Chuyển động.** Kiểm khung đầu/cuối, khung k−1, k, k+1 ở mỗi mốc nối hợp lệ và toàn bộ các khung trong cửa sổ bắt buộc. Đo vận tốc, gia tốc, độ giật và giới hạn vùng theo profile đã ghim. Kiểm parallax để phân biệt dolly với zoom. Với rack focus, xác minh thay đổi khoảng nét có hiệu quả trên hình và không làm mờ tiếp xúc. Giữ kiểm 24/30 fps trên fixture đã hỗ trợ, dựng Radical ở 30 fps.
- **Tính đúng của phép kiểm.** Dùng hai cảnh đối chứng có cùng camera và vùng đo, lần lượt để lộ và che hoàn toàn chi tiết. Dùng thêm ca ngoài khung, gần biên ngưỡng, quay lưng đèn, tiếp xúc hụt, hai lớp vật và vật đỡ. Một sửa đổi chỉ hợp lệ khi cảnh sai vẫn bị từ chối. Nếu nguồn không yêu cầu chi tiết đang bị kiểm, phải có bằng chứng đường dẫn và test bác bỏ việc sinh thêm yêu cầu.

### 4.3. Thứ tự thử và giới hạn tự động

1. Xử lý phép đo dùng chung trước. Chạy nhóm P13/P14 trên SC03 và SC05 cùng nhau, sau đó P24 trên SC03 và SC04, PR01 trên SC01 và các thao tác SC02. Giữ riêng bài toán toàn xe và P12. Sau mỗi sửa chạy lại shot bị ảnh hưởng và các shot kế thừa trạng thái.
2. Cố định manifest, seed, phiên bản, action, camera và render preset khi kiểm compiler. So cùng frame. Dùng lại dung sai của test hiện có. Nếu phải thêm ngưỡng, ghi rõ đơn vị, lý do và ca sát biên hai phía trước khi dùng.
3. Khi cần thử camera khác, dùng ngân sách hiện tại `CAMERA_SEARCH_BUDGET=12` phương án mỗi shot mỗi lượt. Tận dụng thử một trường rồi cặp trường của dịch vụ. Không tìm kiếm ở lần mở giao diện. Tái sử dụng kết quả khi hash nguồn, mô hình, camera, solver và renderer trùng.
4. Loại ứng viên đổi hành động, trạng thái, trục kể chuyện hoặc phát sinh lỗi bắt buộc. So số yêu cầu đạt trên toàn cửa sổ, yêu cầu yếu nhất, độ liền mạch và mức thay đổi so với bản gốc. Ưu tiên ứng viên thay ít nhất khi chất lượng ngang nhau. Hết ngân sách ghi `planner.solver_limit` cùng số đã thử. Chưa đủ cơ sở kết luận vô nghiệm.
5. Với fixture dùng `cameraOptionsForFilm()` trên dữ liệu thử. Với project có model và nguồn được duyệt, [lệnh revision](../../app/Console/Commands/VideoShotsCameraRevision.php#L11) có `--search` ghi file đề xuất. Dùng đường dẫn mới riêng cho mỗi lần, xem trước trước khi áp dụng. Lệnh chỉ nhận một số trường mở máy và bố cục. Không dùng để đổi cả path, đổi thời gian, nhập A/B hay thay action. Kết quả tìm kiếm `render_verified=false` cần kiểm ảnh tiếp.
6. Nếu chính nguồn đã duyệt tự mâu thuẫn, lưu ví dụ, nguyên nhân và phương án tối thiểu để duyệt. Không ghi đè mẫu gốc. Giữ test cho lỗi gốc và thêm ca sửa đã xác nhận. Không đổi test từ “phải đạt” thành “chấp nhận trượt” để đóng đầu việc. Khi đổi hành vi làm thay đổi bản dựng, cập nhật phiên bản hoặc dấu nhận diện của thành phần thực sự đổi, kiểm dữ liệu cũ vẫn đọc được và file cũ không dùng nhầm cho bản mới.

**Điều kiện đóng mục 4** — Bản nghiệm thu cuối phải đủ 10/10 shot, 480 khung, không lỗi kỹ thuật hoặc nội dung bắt buộc và không bỏ rơi yêu cầu. Nếu còn xung đột nguồn, báo số còn lại và giữ trạng thái chưa đạt. Hai shot SC05 đang đạt phải tiếp tục đạt. Không tự động đổi `blocked` thành `succeeded` vì đã xuất được file.

## 5. Nghiệm thu lượt Phase 7 rev31 trên Radical đã có

### 5.1. Điểm bắt đầu mới

Tại lần kiểm ngày 13/12/2026, Radical đã chuyển release. **Không seed lại, không chuyển release lần nữa và không gửi thêm request để lặp mục 5.** Trước khi triển khai, đọc lại lựa chọn. Nếu nó đã thay đổi, lưu biên bản này làm mốc và lập biên bản mới cho lựa chọn thực tế. Không dùng kết quả cũ để ghi lên bản mới.

| Trường | Giá trị đã kiểm |
|---|---|
| Project | `a372ba2d-4471-4a89-9e02-8cb4c49c134b` |
| Release của project | `moto-current-db-20261213-camera-choreography-v1` |
| Phase 7 | Resolver chọn rev31, `872beeaa-8334-4185-bde9-b0791b71965e`, `is_current=0`. Rev30 vẫn `is_current=1` |
| Lượt C được chọn | `a3736883-d36d-4f17-9dcd-57f597488e39`, `claude-sonnet-5-5`, kiểm lại raw response đạt PASS, nội dung khớp hash lưu |
| Hash chuẩn hóa C | `sha256:5eb680d9d25115200ab3eddb6eb5e169749e121127fdecaa2d3e93b5a98519cf` |
| Lượt cũ rev30 | `a372d6ce-8f6c-46c7-9110-91db0a7e4b81` còn FAIL. Giữ để hồi quy, không cần phục hồi nó làm nguồn phim |
| Trạng thái 3D | 0 model, 0 plan 3D. Đã đọc `Video3DModelService::panel()` và nhận `supported=true`, `can_build_from_design=true`, `build_problems=[]`. Bản xem thử qua kiểm dựng từ design. Chưa tạo hoặc duyệt model |

Lệnh đọc lại, không ghi dự án. Chạy từ thư mục gốc bằng PowerShell. Tách từng lệnh và ghi mã thoát riêng. Không truyền `--candidate` khi chỉ đọc.

```powershell
$project = 'a372ba2d-4471-4a89-9e02-8cb4c49c134b'
$stage = 'a3736883-d36d-4f17-9dcd-57f597488e39'
php artisan video:moto-shot-coverage $project --camera --json
php artisan video:moto-shot-coverage $project --stage=$stage --camera --json
php artisan video:moto-shot-coverage $project --stage=$stage --camera --answer=docs/video/phase7-camera-rev31-baseline.json --json
php artisan video:moto-shot-coverage $project --stage=$stage --camera --answer=docs/video/phase7-camera-rev31-example.json --json
```

Lệnh đầu dùng lựa chọn thực. Đối chiếu `stage` với lệnh thứ hai. Hai lệnh cuối chỉ dùng A/B làm đầu vào chẩn đoán. Đã xác minh `context.input` và `context.sources` của hai lượt Radical giống nhau và A/B vẫn PASS khi kiểm bằng ngữ cảnh C. Đối chiếu hash A/B theo mục 2.1 bản 1.1. Không lấy việc PASS làm bằng chứng đã render.

### 5.2. Tám shot phải kiểm ở bản C

Các khoảng thời gian ở cột cuối là cục bộ trong shot. Khung phim tính từ 0 và gồm cả hai đầu. Giữ lịch do C ghi khi đánh giá C.

| Shot | Khung phim | Máy thực tế | Nội dung cần chứng minh trên hình |
|---|---:|---|---|
| SC01_SH01 | 0–74 | Wide 28 mm, dolly | Một nét than liên tục trên mẫu sáng. Thấy trọn nét hoàn tất 1,8–2,5 s, đủ lớn để đọc dù mở rộng |
| SC02_SH01 | 75–134 | Medium 40 mm, dolly | Hạ bình đúng vị trí, thấy đường phân màu và chi tiết trong dải sáng 1,3–2,0 s |
| SC02_SH02 | 135–194 | Medium 35 mm, truck | Trượt ngang giữ rõ điểm gặp giữa bình và yên 1,3–2,0 s. Không tự chèn rack focus từ B |
| SC02_SH03 | 195–239 | Medium 40 mm, dolly | Lắp dè 0–1,5 s. Shot này không có hàng result riêng, kiểm trạng thái cuối và bàn giao đúng sang shot kế |
| SC02_SH04 | 240–269 | Wide 28 mm, dolly ra | Dè, yên, bình đã lắp. Xe đủ hình và đèn chưa sáng trong 0–1,0 s. Không lặp động tác vừa kết thúc |
| SC03_SH01 | 270–389 | Wide 35 mm, dolly 0–2 s rồi orbit 2–4 s | Kiểm khung 329/330/331. Xe đứng yên, hình nghiêng rõ, hai bánh và khe đèn đỏ đọc được 3–4 s |
| SC03_SH02 | 390–479 | Wide 35 mm, tracking, lock, cắt khi đang chạy | AC06 đang lăn từ đầu, chạy qua nghiêng về bên trái khung. Kết quả 2,3–3 s tức khung 459–479. Kiểm vị trí tương đối như mục 5.3 |
| SC03_SH03 | 480–539 | Medium 28 mm, dolly | Sau lược thời gian, người lái đứng cạnh xe. Kiểm tay trên yên, đường thân và đèn đỏ cùng lúc 0,8–2,0 s |

**Đánh giá rev31.** C có 9 đoạn chuyển động, trong đó 6 đoạn dolly chiếm 11/18 s. Một shot phối hai kỹ thuật nền. Cả 9 đoạn dùng lock, không có zoom, đổi nét hay đổi hướng ngắm kiểu transition. Hệ thống đã nhận được phương án phối hợp thực ở SC03_SH01. Chưa đủ bằng chứng phim đã đa dạng và đẹp hơn. Không ép đếm hiệu ứng. Nếu cảnh rõ hơn với máy đơn thì giữ máy đơn. Cần xem riêng hai dolly nối ở SC02_SH03/04 có tạo nhịp tiến rồi lùi hợp lý hay gây giật thị giác.

### 5.3. AC06 là điểm phải chứng minh trước khi duyệt C

1. [Luật 3D 1.3.0](../../resources/ai/moto/3d/Moto3DFilmSetRules-1.3.0.json#L142) và [behavior 1.7.0](../../resources/ai/moto/3d/Moto3DBehaviorCatalog-1.7.0.json#L1308) có hỗ trợ. Kiểm hash thật của bộ luật sử dụng. Lưu `execution_gaps` gốc ghi `no_behavior` của catalog cũ, tách khỏi kết quả bind thực tế. Yêu cầu có đúng actor CH03, subject vehicle, đường đi, hướng, vận tốc, tiến độ và binding chạy suốt đoạn cần diễn.
2. Đọc `scene_plan.actions.AC06.result` yêu cầu xe đi ngang qua khung. Trong C, `tracking + lock` bám xe và mô tả bố cục giữ xe giữa khung. Đây là nguy cơ xung đột ý đồ. Phân biệt xe chạy trong thế giới 3D với xe dịch chuyển trong ảnh.
3. Ghi ở mỗi khung 0–89 của shot tọa độ xe và máy trong thế giới, hướng bánh, điểm giữa hai tâm bánh chiếu lên ảnh, độ rộng xe trên ảnh, vị trí trước/sau, vùng an toàn, tình trạng che và tiếp xúc bánh với đường. Tính `u = x_px / width_px`, gốc ảnh ở trái. So trung vị u ở 6 khung đầu với 6 khung cuối và vẽ đường u theo thời gian. Chuyển sang trái cần u giảm rõ ràng. Ghi độ dịch theo phần trăm bề rộng khung và theo chiều dài xe chiếu lên ảnh. Chuyển động nền đơn thuần không chứng minh xe qua khung.
4. Kiểm cả khung 68–70 cục bộ vì AC06 kết thúc tại 15.300 ms phim. Xe đang chạy phải còn lăn trong 21 khung đọc kết quả. Kiểm cut cuối shot, không tự thêm khởi hành hoặc phanh dừng. Đối chiếu vị trí người lái, P11, P12 và hướng chuyển động. Dùng chuyển cảnh đã duyệt khi sang shot cuối.
5. Nếu u gần như cố định, ghi “bám tâm, chưa thấy xe đi qua khung”. Đối chiếu hình mở, giữa và cuối. Không bịa ngưỡng dịch chuyển thành luật nguồn. Nếu cần, thử trên bản sao một máy trượt ngang chậm hơn xe hoặc hướng ngắm cố định cho xe đi qua, giữ trục, trạng thái, nhịp, thời lượng và hành lang máy. Kiểm lại chủ thể có đủ hình và còn khoảng trống phía trước.
6. Nếu cần đổi tracking sang truck hay đổi `look_mode`, đó là thay đổi đường máy. Lệnh sửa pose mở không hỗ trợ. Nộp ứng viên, số đo và ảnh đối chiếu để quyết định revision theo quy trình được duyệt. Không đổi ngầm trong renderer. Chỉ đề xuất sửa prompt tiếp khi có bằng chứng nhiều ca cùng hiểu sai. Quy tắc cần làm rõ là đi ngang qua khung đòi hỏi dịch chuyển tương đối trên màn hình, còn đi song song giữ tâm phục vụ mục đích khác.

## 6. Dựng video và so sánh A/B, rồi nghiệm thu C

### 6.1. Chuẩn bị model và cô lập dữ liệu

1. Trên môi trường thử kiểm cờ 3D, phiên bản PHP/Node, Chromium, FFmpeg, ffprobe, thư mục tạm, dung lượng và worker theo [Moto3DExportRunner::problem()](../../app/Video/Moto3D/Moto3DExportRunner.php#L58). Chạy thử một khung bằng bộ dựng hiện tại. Ghi thông số thật và trình điều khiển đồ họa. Nếu thiếu công cụ, ghi lỗi môi trường riêng.
2. Dùng màn motion-reference và [Video3DModelService::buildFromDesign()](../../app/Services/Video/Video3DModelService.php#L89) với design đủ điều kiện. Trước duyệt, so manifest, ID part, kích thước, hướng, parent, bề mặt, bánh, yên, đèn, điểm lắp với thiết kế. Kiểm model sheet, địa điểm, ảnh BG, trục và đạo cụ theo nguồn. Lưu ID, hash, revision và lock version. Thiếu gì báo đúng mục đó. Chỉ duyệt bản model đã xem và được phép.
3. Dùng cùng model và asset cho A/B. Tạo hai lần chạy thử độc lập trên dữ liệu test bằng adapter đã ghim, theo cách [Moto3DFilmFixture](../../tests/Support/Moto3DFilmFixture.php) dựng bộ đọc. Gọi kiểm schema, `check()`, `derive()` rồi dựng nguồn và binding từ chính plan tương ứng. Không thay JSON trong DB thật. Lệnh `--answer` chỉ kiểm, không nhập plan vào project.
4. Với A/B, dùng hàm trợ giúp trong test hoặc công cụ nội bộ sẵn có để cấp đúng dữ liệu vào `Video3DShotService::codePlan()`, continuity và gate. Nếu capture bắt buộc có bản ghi, dùng dự án thử trong DB tách biệt và cơ chế lưu, duyệt hiện hành. Không tạo giả chữ ký duyệt hay dùng route bỏ qua kiểm nguồn. Nếu chưa có cầu nối từ dữ liệu thử sang capture, đó là việc cần bổ sung trong bộ thử trước khi nhận A/B. Không thêm API nhập tự do.

   Thứ tự dữ liệu cho hàm trợ giúp A/B như sau.

   - Đọc hai tài liệu độc lập bằng cùng adapter và ngữ cảnh đã kiểm ở mục 5.1. Dựng bảng theo chính ID và timeline của từng plan. Kiểm đủ bảy ID, không lấy tám dòng C làm khung chứa và không nối theo vị trí mảng.
   - Tham khảo [Moto3DFilmFixture::derived()](../../tests/Support/Moto3DFilmFixture.php#L126) để lập lại requirements, kiểm node của model, assets và camera bindings từ đúng shot. Hàm này cần bản đọc đầu vào tương thích. Không truyền thẳng JSON trả lời của model vào hàm. Dùng [Moto3DFilmShotSource::inputs()](../../app/Video/Moto3D/Moto3DFilmShotSource.php#L263) tạo lại dữ liệu thực thi theo timeline tương ứng.
   - Với từng bản, khởi tạo lại trạng thái đầu phim. Theo [vòng lập phim của test](../../tests/Unit/Moto3DFilmProductionTest.php#L1977), đọc trạng thái trước qua `continuityFrom()`, nhóm chạy bằng `groupRun()` và `groupFrom()`, sau đó `codePlan()` và kiểm execution. Giữ vai trò, action và đồng hồ của bản đó. Không chuyển trạng thái cuối A sang đầu B.
   - Ghi kết quả vào thư mục riêng theo bản, hash plan, hash model và phiên bản renderer. Trước khi xử lý cả phim, thử một shot ngắn để chứng minh từ plan đọc được đến frame có hình, đúng kích thước, đúng thời gian và có báo cáo. Khi đã ổn định, chạy lại theo timeline từ đầu.
5. Với C, đọc lựa chọn hiện hành, xác nhận fingerprint, tạo plan bằng luồng chuẩn bị cả phim. Mỗi lần đổi nguồn kiểm lại model, plan, execution và những shot dùng trạng thái kế thừa. Không dùng lại file chỉ vì tên shot giống nhau.

### 6.2. Thiết kế phép so sánh

- **A với B** dùng cùng 7 ID, thời gian, action, uses, must_show, kết quả, điểm cắt và bối cảnh. Cố định model, phiên bản phần mềm, preset, nguồn sáng, hạt ngẫu nhiên, aspect và fps. Số đoạn tương ứng 7 và 14. B có 9 đoạn di chuyển, 5 giữ, 2 zoom, 1 đổi nét. Kiểm theo [bảng frame của B](phase7-camera-rev31-final.md#81-mốc-khung-hình-cần-kiểm-ở-bản-b). Tập trung SC02_SH02 cho chuyển nét, SC03_SH01 cho ghép chuyển động và SC03_SH02 cho dịch chuyển tương đối.
- **C với A/B** chỉ so theo ý nghĩa beat, thao tác và kết quả. C tách SC02_SH03 của mẫu thành SH03 và SH04 tại giây 8, đồng thời đổi mốc kết thúc một số action. C không phải biến thể chỉ thay camera. Không lấy chênh lệch hình giữa B và C làm bằng chứng riêng cho hiệu quả camera. Không tự áp camera B lên C.
- **C trước/sau sửa** nếu muốn đánh giá riêng một thay đổi của C, tạo một cặp thử từ cùng bản C, giữ nguyên 8 shot và toàn bộ lịch C. Mỗi lần chỉ thay một yếu tố. Khi cần đổi nhiều tham số, lưu lại lý do và giá trị từng tham số.

### 6.3. Xuất và kiểm file

Dùng [Video3DFilm](../../app/Console/Commands/Video3DFilm.php#L20), [Video3DBatchService](../../app/Services/Video/Video3DBatchService.php) và [Video3DRenderService](../../app/Services/Video/Video3DRenderService.php). Các lệnh dưới đây là hướng dẫn thực hiện sau khi được phép. `--prepare` có tạo dữ liệu lượt, `--approve-and-export` vừa duyệt vừa xuất. Không chạy chuỗi tự động không có điểm dừng.

```powershell
# Chỉ trên project có model và kế hoạch đúng bản đã chọn
php artisan video:3d-film $project --prepare
# Lấy đúng UUID batch vừa tạo, gán cho $batch trước khi xem trạng thái
php artisan video:3d-film $project --status --batch=$batch
# Chỉ sau khi xem và được duyệt đúng tập plan của lượt này
php artisan video:3d-film $project --approve-and-export --batch=$batch
php artisan video:3d-film $project --status --batch=$batch
```

Đọc trạng thái và danh sách vấn đề trong báo cáo, không dùng riêng mã thoát lệnh để kết luận thành công. Không lấy batch mới nhất nếu có nhiều người chạy. Nếu worker dừng, kiểm lý do rồi dùng `--resume --batch=$batch` cho lượt còn hợp lệ. Nếu nguồn đã thay đổi, tạo lượt chuẩn bị mới. Trường hợp cần hình để chẩn đoán khi nội dung trượt, dùng cơ chế chẩn đoán sẵn có trên môi trường thử. Giữ cờ chưa đạt, không chọn video đó làm đầu vào Phase 10.

Với mỗi MP4, gán đường dẫn file thật cho `$file` rồi kiểm metadata và hash.

```powershell
ffprobe -v error -count_frames -select_streams v:0 -show_entries stream=codec_name,width,height,avg_frame_rate,nb_read_frames,duration -show_entries format=duration -of json $file
Get-FileHash -Algorithm SHA256 -LiteralPath $file
```

- Chốt preset dọc 9:16, 30 fps theo Radical. Đề xuất 1080×1920 cho nghiệm thu khi preset hỗ trợ. Kiểm theo preset thực ghim. Chỉ dùng preview thấp để sàng lọc. Phép đo px cuối phải ở độ phân giải xuất thật. Kiểm frame đầu, cuối, tổng frame, giải mã, tỷ lệ và đúng báo cáo capture. Không bù khung thiếu bằng chèn hình đen hoặc lặp hình.
- Lưu 7 MP4 và timeline cho mỗi A/B, 8 MP4 và timeline cho C nếu các bản đủ điều kiện. Mỗi timeline có nội dung 540 khung. Không dùng file ghép cả phim làm video tham chiếu của từng shot. Với A/B tạo thêm bảng so khung đồng bộ hoặc clip đặt hai hình cạnh nhau, ghi nhãn ngoài vùng ảnh. File so sánh chỉ để xem.
- Chấm từng shot theo đúng hành động, đọc kết quả, mức che, kích thước, tiếp xúc, hướng chuyển động, nhịp máy và điểm nối. Mọi yêu cầu bắt buộc phải đạt trước khi chọn bản đẹp hơn. Nếu B dư hiệu ứng hoặc không rõ hơn thì giữ phương án đơn ở lần đề xuất kế tiếp. Nếu cả hai trượt, giữ nguyên số đo và quay về mục 4.
- Tệp xuất thành công nhưng trượt kiểm nội dung phải được đánh dấu chẩn đoán, lượt phim chưa đạt, không bàn giao Phase 10. Không hợp thức hóa bằng cách chỉnh trạng thái thủ công.

## 7. Đồng bộ video, ảnh, prompt và kết quả Phase 10

### 7.1. Hiện trạng và cách giải quyết trước khi gửi

Đã đọc [MotoClipPlanService::preview()](../../app/Services/Video/MotoClipPlanService.php#L154) tại thời điểm rà soát. Kế hoạch `MotoClipPlan@3.3.0` có 8 clip, 18.000 ms. Cả tám đang dùng `keyframe / image_to_video`. Bảy clip đang báo `keyframe_missing`, SC03_SH01 báo `duration_unsupported`. Đây chưa phải cấu hình dùng video 3D. Chưa có MP4 3D để gửi.

Đã thử riêng [MotoClipPlanBuilder::capability()](../../app/Video/Moto/MotoClipPlanBuilder.php#L501) với `video_3d` trong bộ nhớ. Bảng dưới dựa vào registry và cấu hình cục bộ của dự án ngày kiểm, chưa phải xác nhận từ request thật. T là thời lượng nội dung. R là thời lượng video tham chiếu gửi. G là thời lượng yêu cầu sinh. Đơn vị giây.

| Shot C | T | Omni 720p · R / G | MAGI-2 1080p · R / G | Giữ hình cuối khi chuẩn bị tham chiếu MAGI-2 |
|---|---:|---|---|---:|
| SC01_SH01 | 2,5 | 2,5 / 3 | 4 / 4 | 1,5 |
| SC02_SH01 | 2 | 2 / 3 | 4 / 4 | 2 |
| SC02_SH02 | 2 | 2 / 3 | 4 / 4 | 2 |
| SC02_SH03 | 1,5 | 1,5 / 3 | 4 / 4 | 2,5 |
| SC02_SH04 | 1 | 1 / 3 | 4 / 4 | 3 |
| SC03_SH01 | 4 | Chặn vì vượt 3 s | 4 / 4 | 0 |
| SC03_SH02 | 3 | 3 / 3 | 4 / 4 | 1 |
| SC03_SH03 | 2 | 2 / 3 | 4 / 4 | 2 |

- **Omni.** Với cấu hình đang chạy, bảy shot hợp thời lượng. Vẫn cần nguồn 3D, ảnh, prompt và duyệt hợp lệ. Không đệm MP4 gốc để đạt G. Lưu toàn bộ video model trả về và ghi riêng phần dùng [0,T). Phần G lớn hơn T không phải một hành động mới.
- **MAGI-2.** Tại lúc kiểm, cả tám lựa chọn trả `model_unavailable` do thiếu cấu hình `SAND_API_KEY`. Cấu hình khóa qua cơ chế bí mật hiện có khi được phép, không ghi khóa vào repo, báo cáo hay log. Kiểm lại registry của web và worker. Bộ chuẩn bị `ffmpeg-hold-last-frame-v1` dùng ảnh cuối từ T đến R. Kiểm PTS, fps, thời lượng, kích thước và hash cho cả bản gốc lẫn bản đã chuẩn bị. Giữ diễn biến trong [0,T), không giảm tốc để kéo dài.
- **SC03_SH01.** Ưu tiên giữ nguyên 4 s và một cú máy gồm dolly 2 s nối orbit 2 s. Có thể thử MAGI-2 khi khả dụng và được duyệt. Nếu dùng một model cho cả phim là yêu cầu bắt buộc, kiểm lựa chọn đó cho đủ tám shot và thử đồng nhất ngoại hình trước. Khi chưa có model phù hợp, giữ shot bị chặn. Không tự tách shot, cắt 1 s, tăng tốc, đổi model, sửa registry để lách hoặc tự gửi lại.
- **SC03_SH02.** Cần cắt trong chuyển động. Ưu tiên thử cấu hình có T = R = G nếu được duyệt. Nếu dùng Sand, đối chiếu nửa giây cuối nội dung và biên 3 s để chắc phần đệm không làm xe phanh sớm. Nếu hợp đồng cấm giữ hình ở điểm cắt, dừng và báo không tương thích.

### 7.2. Quy trình cho từng shot của C

1. **Chọn nguồn.** Sau khi 3D đạt, chọn đúng render từng shot làm đầu vào. Chọn phương thức video AI và `input_mode=video_3d` qua luồng cấu hình hiện có. Đọc lại preview, xác nhận `render.mode` và `render.task` đều là `reference_to_video` và `source_video.send_as=reference_video`. Nếu vẫn thấy `keyframe`, `image_to_video` hoặc `video_edit`, dừng kiểm lựa chọn và offer trước khi viết prompt. Không tự tạo thêm keyframe chỉ để xóa lỗi của mode cũ.
2. **Xác minh file và ảnh.** Dùng [MotoClipVideo3DService::reference()](../../app/Services/Video/MotoClipVideo3DService.php#L35) với kiểm nghiêm trước gửi. Đối chiếu project, ID shot và stage, model, plan, execution, render, nguồn đã duyệt, SHA-256, báo cáo capture, MIME, số khung, fps, kích thước và thời lượng. Hiện dung sai kiểm nguồn là ±50 ms, vẫn phải so số khung với kế hoạch. Từ chối file cũ, sai shot, thiếu nguồn, chưa duyệt, bị thay byte hay chưa đạt nội dung. Không chọn theo tên file hoặc thời gian tạo gần nhất.
3. **Chốt danh sách ảnh.** Từ ảnh đã duyệt, lấy đúng địa điểm, nhân vật và thiết kế liên quan. Lưu bảng vị trí, vai trò, artifact ID và hash. Yêu cầu Image + Video phải có một video cùng ít nhất một ảnh đúng nội dung. Kiểm cả giới hạn số ảnh ở model và offer. Nếu thiếu, trùng vai trò, sai thứ tự hoặc ảnh mâu thuẫn với cảnh, chặn và nêu đích danh ảnh. Không đánh số ảnh theo danh sách chưa lọc.
4. **Viết và kiểm prompt.** [MotoShotFilmPrompt::clip()](../../app/Video/Moto/MotoShotFilmPrompt.php#L53) phải nhận từ đúng C các trường `shot.camera.path`, `shot.camera.effects`, action, mốc kết quả, hình mở/kết, continuity, âm thanh và `execution`. Video hướng dẫn hành động, nhịp, bố cục và camera. Ảnh hướng dẫn ngoại hình, vật liệu, địa điểm và ánh sáng theo đúng vai trò. Không lấy tư thế hoặc nền studio của ảnh nhân vật thay chuyển động. Phần đầu prompt nói rõ dùng video đã đính kèm. Chỉ viết sau khi kiểm danh sách media sẽ gửi.
5. **Kiểm mốc.** Với C có 8 prompt riêng, tổng 9 dòng Camera theo đoạn đường máy và 0 hiệu ứng thêm. SC03_SH01 có hai dòng 0–2 và 2–4 s. SC03_SH02 dài 3 s, giữ động lượng qua giây 2,3 và khi cắt. Nếu revision làm thay đổi kế hoạch, tính lại từ dữ liệu mới. Dùng B để test 14 dòng và 3 hiệu ứng, mỗi hiệu ứng mô tả một lần. Kiểm riêng trường hợp hiệu ứng đi qua ranh giới hai đoạn. [MotoClipPrompt](../../app/Video/Moto/MotoClipPrompt.php) kiểm thời điểm, dev vẫn phải đối chiếu ý nghĩa.
6. **Kiểm thân request với HTTP giả.** [Omni](../../app/Video/Media/GeminiOmniVideoClient.php#L348) dùng interactions với một phần video, ảnh theo đúng thứ tự, sau cùng là text, đúng task và G. [Sand](../../app/Video/Media/SandMagiVideoClient.php#L360) dùng parts có text, đúng một `reference_video` và các `reference_image` theo danh sách. Kiểm hash của nội dung trước upload, ID hoặc URI sau upload và liên kết tới request. Không lưu khóa, URL ký hoặc base64 trong biên bản.
7. **Kiểm thay đổi trong lúc chờ.** Đổi nguồn ảnh, video, plan, model hoặc prompt sau preview phải làm mất hiệu lực lựa chọn cũ theo cơ chế hiện tại. Không gọi API khi kiểm thất bại. Hai lần bấm hoặc worker chạy lại phải giữ cơ chế chống gửi trùng hiện có. Không tự chuyển sang chỉ dùng ảnh khi thiếu video.
8. **Thử có phí có kiểm soát.** Sau khi test giả đạt, trình model, shot, nội dung, số ảnh, T/R/G, chi phí dự kiến và số lượt. Chỉ chạy lượt đã duyệt. Đề xuất thử SC03_SH02 để kiểm chuyển động và SC03_SH01 để kiểm nối máy khi model tương ứng sẵn sàng. Nếu so hai model, dùng cùng một shot tương thích, cùng nguồn hình và video gốc. Ghi khác biệt phần đệm. Nếu kết quả sai, dừng trước khi mở rộng ra cả phim.

### 7.3. Nghiệm thu clip AI

So ở cùng **thời gian nội dung** bằng PTS khi fps khác nhau. Xem đầu, giữa, cuối, hai phía mỗi điểm nối, giai đoạn tiếp xúc và toàn cửa sổ kết quả. Lưu ảnh đối chiếu cùng thời điểm và kết luận cho từng cột.

| Tiêu chí | Điều kiện đạt | Khi trượt |
|---|---|---|
| Nội dung | Đủ người, đồ vật, thao tác, đúng số lần, đúng điểm tiếp xúc, đúng trạng thái và hướng xe | Tìm mốc sai đầu tiên trong nguồn → 3D → prompt → payload → clip |
| Camera | Một cú máy liên tục theo shot, đúng hướng, điểm bắt đầu/kết thúc, độ mở và nhịp. Không biến orbit thành xe tự xoay | Nếu 3D đã sai, quay về mục 4. Nếu prompt mất đoạn, sửa khâu bàn giao. Nếu request đúng, ghi lỗi đầu ra theo model |
| Hình ảnh | Nhân vật, màu, vật liệu, cấu tạo xe và ánh sáng theo ảnh. Không hiện lưới, hình khối proxy hay nền sheet | Kiểm vai trò và thứ tự ảnh, vùng nhìn và xung đột nguồn |
| Thời gian | Đúng T trong timeline, lưu riêng G thật và phần dùng. Không lặp hành động, mất khung hay nhảy trục qua cut | Đối chiếu metadata, phần đệm và cách lấy đoạn. Không tự cắt mất chuyển động |
| Khả năng dùng | Báo cáo đạt cho đúng hash của shot. Không đánh dấu đạt cho model hoặc shot chưa thử | Giữ bản trước đã duyệt, ghi lý do và mốc phải xử lý |

Mẫu biên bản cho từng clip gồm `shot | stage/hash | model và phiên bản | plan/render/hash | ảnh theo vị trí | prompt/hash | T/R/G | mốc sai đầu | kết quả | người duyệt`. Đánh giá độ trung thực bằng hình thật. Không cam kết model tạo sinh khớp từng pixel.

## 8. Kiểm thử, bàn giao và khôi phục

### 8.1. Lệnh kiểm tra cho dev

Chạy trên DB test tách biệt, chặn request thật, giữ test riêng cho bản hợp đồng cũ. Đây là lệnh giao dev chạy sau sửa. Bộ 189 test đã đạt 187, bỏ qua 2 ở lần review trước. Số đó là mốc lịch sử, không phải chỉ tiêu số test sau thay đổi.

```powershell
$unit = @(
 'tests/Unit/MotoShotsCameraTest.php',
 'tests/Unit/MotoShotsCompactTest.php',
 'tests/Unit/MotoShotsFilmTest.php',
 'tests/Unit/Moto3DCameraCompilerTest.php',
 'tests/Unit/Moto3DCameraWiringTest.php',
 'tests/Unit/SandMagiPhase10Test.php',
 'tests/Unit/MotoDesignV4Test.php',
 'tests/Unit/MotoLocationsFilmTest.php',
 'tests/Unit/MotoScenesFilmTest.php',
 'tests/Feature/AiPhaseSeederTest.php',
 'tests/Feature/MotoLocationsV16FlowTest.php'
)
php vendor/bin/phpunit --do-not-cache-result --display-skipped @unit
php vendor/bin/phpunit --do-not-cache-result --display-skipped tests/Unit/Moto3DFilmProductionTest.php
php vendor/bin/phpunit --do-not-cache-result --display-skipped tests/Unit/MotoClipVideo3DReferenceTest.php tests/Unit/OmniReferenceVideoProbeTest.php tests/Unit/SandMagiVideoClientTest.php tests/Feature/SandMagiRenderFlowTest.php
```

Chạy từng nhóm, ghi mã thoát của từng lệnh. Khi sửa JS chạy thêm bộ kiểm tương ứng của repo và đối chiếu evaluator với PHP. Khi sửa tham chiếu hoặc batch chạy các test liên quan ngoài danh sách. Hai ca so byte gói release chỉ được ghi “bỏ qua do thiếu gói” nếu thật sự thiếu trên máy. Không đổi thành PASS.

### 8.2. Hiệu suất và trình tự giao bản

- Tách thay đổi thành từng phần dễ review. Đầu tiên kiểm ID và test, tiếp theo báo cáo 3D và số đo trước sửa, sau đó từng nguyên nhân có ca tái hiện, cuối cùng đối chiếu C và Phase 10. Không đưa thay đổi ngoài phạm vi vào cùng đợt.
- Lập mỗi bộ phim một lần trong lượt test. Tái sử dụng model, nguồn ghim và binding hợp lệ. Không gọi DB, tải tài nguyên hoặc khởi động trình duyệt mới cho từng frame. Chỉ ghi ảnh lỗi và mẫu cần review ngoài MP4, không giữ mọi frame trung gian sau khi đã xác minh đầu ra nếu không cần.
- Đo cùng máy, preset và bộ dữ liệu. Với phép kiểm PHP làm nóng một lần, đo 10 lần và báo trung vị, số query và bộ nhớ đỉnh. Với 3D ghi thời gian lập, số phương án thử, thời gian capture, encode, số frame và tỷ lệ dùng lại. Không bỏ bớt frame kiểm để tăng tốc. Không đặt mục tiêu tăng tốc theo hệ số khi chưa có số đo.
- Bàn giao danh sách file thay đổi và lý do, kết quả test, JSON trước/sau, ảnh mốc lỗi, bảng A/B, biên bản C và từng model. Mỗi vấn đề ghi rõ đơn vị đo, người xử lý, kết quả và điều còn chặn.

### 8.3. Khi có lỗi và tiêu chí phát hành

| Phạm vi | Cách dừng an toàn | Điều kiện nghiệm thu |
|---|---|---|
| ID | Dừng ở lỗi nguồn, không lưu đề xuất, không thay câu trả lời lịch sử | Đủ ca âm và dương, đúng mã, không exception, không thay hash hợp lệ |
| Bộ mẫu 3D | Lưu số đo và phương án thử riêng. Nếu hồi quy, hoàn tác phần sửa gây lệch, giữ dữ liệu nguồn | 10/10 shot, 0 lỗi bắt buộc, không mất yêu cầu và test đối chứng vẫn bắt lỗi |
| Rev31 trên Radical | Giữ lượt C đã chọn. Nếu cần dừng rev31 cho lượt mới, dùng cơ chế danh mục đã thử ở mục 10.2 bản 1.1. Không xóa rev31 hoặc tự quay lui project bằng lệnh cho release khác | Đã có PASS dữ liệu. Phải kiểm hình, nhất là AC06, mới kết luận đạt nội dung |
| A/B và C | Cô lập bản chẩn đoán. Không gắn file thử vào lựa chọn clip của dự án thật. Giữ bản được duyệt trước đó nếu có | Có so sánh A/B riêng, C đạt 8/8 video đúng hash và timeline 540 khung theo lượt hiện tại |
| Phase 10 | Chặn riêng clip sai nguồn, thiếu model hoặc vượt thời lượng. Không tự gửi lại | HTTP giả đạt, file thật đã xem, từng shot/model có biên bản. Chỉ xác nhận toàn phim khi đủ 8 clip và tổng 18 s dùng được |

**Kết luận giao dev.** Hai việc nên bắt đầu trước là sửa ID và làm báo cáo đủ 10 shot. Song song, đọc lại lượt C và kiểm điều kiện dựng model. Bước vận hành kế tiếp trên Radical là model 3D, không cần thêm một lượt viết shot ở thời điểm này. Chỉ mở rộng phạm vi khi có bằng chứng sai cụ thể. Mọi thay đổi ảnh hưởng nguồn đã duyệt hoặc phát sinh chi phí đều tách thành quyết định riêng.
