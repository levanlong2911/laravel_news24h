# Phase 7 · Phối hợp chuyển động camera và sửa lỗi lập kế hoạch shot

**Bản giao dev FINAL 1.1 · 13/12/2026 · Đề xuất rev31 · Chờ duyệt triển khai**

[A · Máy đơn đã sửa dữ liệu](phase7-camera-rev31-baseline.json) · [B · Máy phối hợp](phase7-camera-rev31-example.json) · [Prompt gốc rev30](../../resources/ai/moto/releases/moto-cinematic-3s-v24/phase-7-rev30.md) · [Schema 8.0.0](../../resources/ai/moto/releases/moto-cinematic-3s-v24/MotoShots-8.0.0.schema.json)

### Cách giao việc

| Thứ tự | Việc dev thực hiện | Điều kiện để đi tiếp |
|---|---|---|
| 1 · Tái hiện | Dùng mục 2–4 và test có sẵn. Kiểm cả bản lỗi lẫn A và B. | Phân biệt lỗi lịch, lỗi dẫn chứng và lỗi nội dung. Hai file mẫu đọc ra đúng 7 shot. |
| 2 · Thay đổi chính | Soạn prompt mới theo mục 5, dùng ví dụ ở mục 6 làm tiêu chuẩn nhìn hình. Chuẩn bị gói thử theo mục 10.2. | Chỉ Phase 7 thay prompt. Giữ nguyên schema, catalog và cách chọn bản đang dùng. |
| 3 · Đo chất lượng | Dùng mục 7 để lập báo cáo ngoài kết quả kiểm cũ. Chạy kiểm 3D và Phase 10 theo mục 8–9. | So sánh hai bản trên cùng nguồn. Khoanh vùng mọi chỗ mất dữ liệu trước khi đề nghị thay đổi bộ dựng. |
| 4 · Phát hành | Hoàn thành mục 10, kiểm lượt sinh thực sau khi được phép. | Có bằng chứng model tự lập được kế hoạch đạt yêu cầu và các đường đọc cũ vẫn hoạt động. |

**Phạm vi lượt sửa đầu tiên** gồm prompt, khai báo gói thử, test và báo cáo chẩn đoán cục bộ. Chưa tạo luồng nhập JSON, nút sửa, cơ chế tự duyệt mới hoặc tự chạy lại AI. Việc lưu bản cứu lượt cũ ở mục 4.3 là phương án riêng nếu có nhu cầu. Không yêu cầu thêm chức năng đó để giao rev31.

## 1. Quyết định và phạm vi

Mục tiêu là mỗi chuyển động giúp người xem theo dõi hành động, nhìn rõ một chi tiết hoặc hiểu không gian. Ví dụ, lúc đặt yên xe, máy trượt dọc bình xăng, chuyển nét đến đầu yên rồi ổn định để lộ đường tiếp giáp. Số đoạn camera chỉ là chỉ số quan sát. Một cú máy đơn vẫn đạt khi kể đúng nội dung và giữ rõ chủ thể.

- Ưu tiên sửa hai lỗi dữ liệu đang chặn Phase 7. Sau đó đổi cách AI lựa chọn và phối hợp camera, bổ sung cảnh báo mềm, kiểm lại 3D và Phase 10.
- Áp dụng cho mọi project dùng hợp đồng Moto tương thích được bật rev31. Kiểm theo workflow, phiên bản input, schema và catalog. Mã project, shot, beat và part trong tài liệu chỉ dùng cho ca thử. Chưa công bố hỗ trợ workflow ngoài Moto.
- Giữ `moto-shots-input-v17`, `moto-shots-v8`, `MotoShots@8.0.0`, camera catalog 1.0.0. Tái sử dụng dịch vụ, bộ giải mã và kiểm hiện có. Dự kiến 0 class nghiệp vụ mới, 0 bảng, 0 route, 0 màn hình, 0 thư viện mới. Giữ nguyên thiết kế, nội dung Phase 1–6, luồng duyệt và giá trị mặc định của model.
- Ghi rev31 vào gói mới khi số này còn trống. Nếu đã có người phát hành, dùng số kế tiếp và cập nhật tên trong test. Không thay nội dung rev30 hoặc áp thay đổi ngầm cho project cũ. Việc bỏ chuyển release toàn hệ thống nằm ngoài phạm vi.
- Không tự gửi lượt AI, render tính phí hay nâng project. Bản mẫu và phép thử dưới đây chỉ dùng dữ liệu cục bộ. Việc nghiệm thu trên model thực cần phê duyệt chi phí từng lượt.

## 2. Bằng chứng gốc và điều kiện tái hiện

| Thuộc tính | Giá trị đã kiểm tra |
|---|---|
| Project · stage | `a372ba2d-4471-4a89-9e02-8cb4c49c134b` · `a372d6ce-8f6c-46c7-9110-91db0a7e4b81` |
| Release | `moto-current-db-20261213-reference-video-v1` · Phase 7 rev30 · Phase 10 rev27 |
| Prompt SHA-256 | `152ab486966623457fe85be8c11725ddd28ea782a4f79c83db21c8f2c5e53b71` |
| Schema SHA-256 | `7abd93f6114475aaf721dc5c84352c21fe0ee557664ab372629eb8b9a4c1f2a5` |
| Input SHA-256 | `6bb6764427ab66a2b8df0cf2d0e741ef98a9a94241684ba582da4e58bd5533ba` |
| Phim | 3 scene, 7 shot, 7 action, 18.000 ms, 30 fps, 540 khung, dọc 9:16 |
| Camera gốc | 3 dolly, 1 truck, 2 orbit, 1 tracking. Mỗi shot 1 đoạn, cả 7 đều lock, 0 hiệu ứng |
| Trạng thái | Stage `succeeded`, phản hồi `status=ok`, schema hợp lệ, PHP `verdict=FAIL`, `derivable=false` |

**Cách tái hiện.** Đọc `output_json.document` và `input_json._meta.context` của đúng lượt, xác minh manifest và các hash. Dùng adapter của `spec.shots` theo hợp đồng đã ghim. Gọi trình kiểm schema trước, truyền kết quả kiểm vào `check()` và chỉ `derive()` khi đủ điều kiện. Bộ test tự động dùng fixture tách biệt, không truy cập dự án thật. JSON mẫu chỉ là phần phản hồi, cần ngữ cảnh nguồn tương ứng để chạy kiểm nghiệp vụ.

| Thử trong bộ nhớ, theo thứ tự | Kết quả đã quan sát |
|---|---|
| Giữ phản hồi gốc | Schema đạt, hai lỗi `MotoShotsScheduleCheck.cut.1` |
| Sửa hai dòng cut đầu scene trên bản sao | Hiện thêm bảy lỗi `MotoShotsFilmCheck.source.1` trên AC01–AC07 |
| Sửa đúng bảy đường dẫn vào input | Schema và kiểm nghiệp vụ đạt, tạo được dữ liệu nội bộ cho 7 shot |
| Dùng phương án camera trong file mẫu | PASS theo bộ kiểm rev30, 14 đoạn, 3 hiệu ứng, 15.500 ms chuyển động, 2.500 ms giữ khung trong cửa sổ kết quả |
| Cố tình mô tả xe dừng hoặc chỉ nhìn cận đèn trước khi nguồn yêu cầu chạy ngang | Bộ kiểm hiện tại vẫn có thể PASS. Phải so nội dung và video riêng |

Bản mẫu là phương án biên soạn thủ công để thử cấu trúc. Chưa có kết quả sinh bằng rev31. Chưa xác nhận khả năng thực hiện của cảnh 3D, ảnh thật hay clip AI. Không dùng `succeeded`, `status=ok`, hoặc một mình `derivable=true` làm điều kiện duyệt.

### 2.1. Các mốc kiểm lại được

Kết quả dưới đây lấy từ cùng ngữ cảnh rev30. Cả năm bản đều qua JSON Schema. Hai bản cuối đã được đọc lại từ đúng file đính kèm và kiểm bằng PHP. Chúng dùng chung dữ liệu nguồn, lịch, cut và bối cảnh. Bản A đã có các điều chỉnh biên tập ở mục 8, nên khác bản chỉ sửa lỗi.

| Bản kiểm | Verdict | `derivable` | Kết quả cần thấy |
|---|---|---|---|
| Gốc | FAIL | false | 2 lỗi lịch, chưa tạo được bản chuẩn hóa |
| Chỉ sửa cut đầu scene | FAIL | true | 7 lỗi dẫn chứng. Dừng tại đây, dù đã có hash bản chuẩn hóa |
| Sửa đủ hai nhóm lỗi | PASS | true | 7 shot, camera gốc, chưa đồng bộ điểm cắt nội bộ |
| A | PASS | true | 7 đoạn, 0 hiệu ứng, 18.000 ms máy chuyển động |
| B | PASS | true | 14 đoạn, 3 hiệu ứng, 15.500 ms máy chuyển động |

Đối chiếu `check.canonical.hash` của [MotoShots::compactCheck()](../../app/Video/Moto/MotoShots.php#L546) với hai giá trị dưới đây. Đây là hash tài liệu đã chuẩn hóa theo codec và bộ kiểm lịch, khác với SHA-256 của file JSON trên đĩa. Chỉ dùng các giá trị này để tái hiện đúng bộ mẫu và ngữ cảnh đã ghim.

- A · `sha256:d05f72d2474be5b8974bb47780499c4195850ce300cecd803507d0203e3d8147`
- B · `sha256:9341796fcd0d1eca15bb7d0db5199e002713785f46efc1770bab9b697cbd9ce8`

**Quy tắc cho phép thử** — Xác minh đúng nguồn và phiên bản trước khi kiểm. Dừng nếu schema lỗi, `verdict` khác `PASS`, còn lỗi nghiệp vụ hoặc `derivable` khác `true`. Khi qua kiểm, chạy `derive()` rồi kiểm `status`, `blocking`, `execution_gaps` và số shot. A và B đều trả `ok`, `blocking=false`, 7 shot, cùng còn một khoảng trống AC06. Có thể thử tiếp ở 3D. Việc chọn bản trong phần mềm vẫn tuân theo [ShotSourceService](../../app/Services/Video/ShotSourceService.php#L107) và chính sách nguồn đã ghim. Không gọi hàm duyệt khi chạy thử.

**Chạy ở máy khác** — Hai file JSON chứa đầu ra, thiếu input và catalog ghim của lượt. Có thể kiểm schema độc lập. Để tái hiện hash cần đúng `input_json._meta.context` và adapter của stage nêu trên. Nếu không có, ghi rõ chưa tái hiện được kiểm nghiệp vụ của ca thật. Dùng dữ liệu giả lập trong test hồi quy, không truy vấn DB dự án từ CI và không tự tạo ngữ cảnh rỗng.

## 3. Bước 1 — Viết test lỗi gốc trước khi sửa

1. Trong [MotoShotsCameraTest](../../tests/Unit/MotoShotsCameraTest.php) và [MotoShotsCompactTest](../../tests/Unit/MotoShotsCompactTest.php), tạo ca có ít nhất hai scene, mỗi scene có shot đầu và shot tiếp. Thêm ca sai cả cut lẫn đường dẫn. Xác nhận lần đầu hỏng ở lịch, sau khi sửa lịch mới đến kiểm nghĩa. Không cộng hai nhóm thành chín lỗi xuất hiện đồng thời.
2. Kiểm rev30 đọc nguyên phản hồi, giữ nguyên lỗi và hash cũ. Với rev31, kiểm đường dẫn hợp lệ, sai tên, sai ID, nhầm scene, hai ID trùng và thiếu transition. So mức chặn, mã lỗi, vị trí lỗi và nguồn.
3. Tạo ca máy đơn chính đáng, ca nhiều chuyển động, hiệu ứng vắt qua ranh giới hai đoạn, shot đang chạy khi cắt và cảnh có lược thời gian. Chụp trước thay đổi các trường timeline, action, kết quả, trạng thái, camera, hash và việc chọn bản đang dùng.

**Điều kiện chuyển bước** — Test tái hiện chính xác lỗi trước sửa và chỉ rõ dữ liệu nào phải được giữ. Không dùng phản hồi đã lưu thành công làm bằng chứng đã đạt nội dung.

## 4. Bước 2 — Xử lý hai lỗi chặn, giữ nguyên chứng cứ nguồn

### 4.1. Shot mở đầu scene

Theo [MotoShotsScheduleCheck::inside()](../../app/Video/Moto/MotoShotsScheduleCheck.php#L323), mỗi shot đầu scene có `"cut":[["",""]]`. [MotoShotsCompactCodec](../../app/Video/Moto/MotoShotsCompactCodec.php#L278) đọc chuyển cảnh do Phase 6 cung cấp. Hai dòng gốc sai ở `SC02_SH01` và `SC03_SH01`. Cần giữ lần lượt chuyển cảnh theo dải sáng trong kho và chuyển ra đê kèm âm thanh biển.

- Trong prompt mới, đặt ví dụ ngay cạnh quy tắc, nhấn mạnh áp dụng cho **mọi** scene. Kiểm shot đầu bằng thứ tự và quan hệ scene trong nguồn, đối chiếu ID hợp lệ. Không chỉ dò hậu tố `_SH01`.
- Khi model trả đúng hai ô rỗng, giữ nguyên. Nếu model khai thừa một hàng có hai chuỗi, chỉ đề xuất chuẩn hóa khi thứ tự scene, shot trước, transition nguồn đều xác định duy nhất và loại chuyển cảnh khớp nguồn. Không tự dùng diễn giải mới để thay ý nguồn. Nếu ý mới xung đột hoặc chưa xác định, yêu cầu người duyệt chọn lại trên bản ứng viên. Không suy đoán ý nghĩa bằng so từ khóa.
- Thiếu nguồn, sai loại, nhiều hàng, nhầm scene, sai thứ tự hoặc shot giữa scene rỗng đều tiếp tục báo lỗi. Shot giữa scene dùng `cut`, `match_cut`, `continuous` có mục đích rõ. Có lược thời gian thì ghi nhận điểm cắt. Không dựng lại việc lắp ráp đã diễn ra giữa hai shot.

### 4.2. Đường dẫn dẫn chứng

Input v17 có `scene_plan.actions`. Ví dụ dùng cùng một shot:

```json
["IN:beats.B02","IN:scene_plan.actions.AC02","IN:scene_plan.scenes.SC02"]
```

- Trong prompt, phân biệt danh sách `data.actions` của câu trả lời với `scene_plan.actions` của đầu vào. Bổ sung kiểm trước khi trả JSON. Mỗi đường dẫn phải đọc được trên input đã cấp.
- Sử dụng [MotoShotFilmInput::valueAt() và evidence()](../../app/Video/Moto/MotoShotFilmInput.php#L608). Khi đường dẫn cũ không tồn tại và khớp chính xác mẫu `IN:actions.<id>`, có thể đề xuất `IN:scene_plan.actions.<id>` nếu ID xuất hiện duy nhất và action thuộc đúng scene, giao với shot theo lịch. Không áp dụng thay chuỗi toàn cục hoặc đoán ID gần giống. Không bỏ dẫn chứng để qua kiểm.
- Đường dẫn đúng giữ nguyên. ID trùng, nguồn thiếu, sai shot, hậu tố lạ hoặc trường hợp mơ hồ phải báo lỗi kèm shot và đường dẫn.

### 4.3. Cách tích hợp gọn và cứu lượt cũ

- **Phần bắt buộc cho lượt mới:** sửa prompt, giữ bộ kiểm nghiêm, đưa cả hai nhóm lỗi có thể xác định độc lập vào chẩn đoán. Khi lịch chưa hợp lệ, chỉ báo trước các đường dẫn không tồn tại, chưa kết luận liên kết thời gian hay chạy `derive()`. Không tự gọi AI lần hai.
- **Đường xử lý không mất phí:** chuẩn bị bản sao ứng viên từ phản hồi lỗi, hiển thị chênh lệch cho dev kiểm, chạy lại toàn bộ schema → decode → lịch → chuyển đổi → nghiệp vụ → derive. Có thể thực hiện trong công cụ kiểm thử trước. Sau khi được duyệt mới lưu thành lượt mới qua dịch vụ lưu stage hiện có, có liên kết lượt gốc, lý do, phiên bản, hash cũ và mới. Giữ nguyên văn phản hồi AI và nguồn ban đầu. Không coi bản sửa thủ công là phản hồi của model rev31.
- Nếu cần dùng thường xuyên, đặt logic xác định hai sửa đổi trên bản sao trong một method của [MotoShots](../../app/Video/Moto/MotoShots.php#L445), tách khỏi codec nghiêm và dùng chính `canonicalOf()` cho mọi lần kiểm ứng viên. Chỉ bật trên đường tạo bản ứng viên tường minh. Không sửa kết quả lịch sử lúc mở màn hình. Kiểm hash nguồn và trạng thái duyệt lại trong giao dịch ngay trước khi ghi. Cùng bản gốc, hash và phương án không được sinh hai bản trùng.
- [ShotWriterService::cameraRevision()](../../app/Services/Video/ShotWriterService.php#L253) hiện yêu cầu có bản đã duyệt và chỉ hỗ trợ một số thông số. Lệnh sửa camera hiện tại chưa thể nhập cả kế hoạch FAIL hay thay danh sách đoạn và hiệu ứng. Không dùng lệnh đó làm bước bắt buộc. Nếu chưa có đường lưu riêng, bàn giao file và kết quả kiểm cục bộ, ghi rõ chưa đưa vào project. Chỉ bổ sung đường lưu ứng viên khi cần cứu lượt cũ, không mở API import tùy ý.
- [ShotWriterService::approvedWhenPassed()](../../app/Services/Video/ShotWriterService.php#L71) có thể tự chọn lượt đầu đạt. Không đưa ứng viên thực nghiệm qua nhánh tự duyệt. Tách bài thử khỏi project thật. Giữ hành vi người dùng hiện tại cho lượt bình thường.

**Kết quả phải đạt** — Bản chỉ sửa hai nhóm lỗi cho ra bảy shot cùng thời lượng, action, kết quả và camera gốc. Các thay đổi nghệ thuật ở phần tiếp theo là một bản riêng, có thể so với bản này.

## 5. Bước 3 — Viết prompt rev31 cho mọi project tương thích

Bắt đầu từ rev30, giữ các ràng buộc nguồn, thứ tự ô, kiểu dữ liệu, danh mục kỹ thuật, mục tiêu nhìn, điểm cắt, cửa sổ kết quả, tốc độ, gia tốc, xung đột và trạng thái trả về. Đặt quy tắc đạo diễn trước phần định dạng camera. Thay hai hướng dẫn ngắn về cut và dẫn chứng ở cuối bằng các ví dụ cụ thể. Đừng đưa nguyên bảng Radical Viper vào prompt dùng chung.

### 5.1. Trình tự chọn camera

1. Đọc beat, mục tiêu, hero, kết quả và trạng thái đã duyệt. Chọn một điều người xem cần hiểu. Ghi mục tiêu trong `purpose` và chủ thể chính trong `composition.primary_focus`.
2. Xác định chủ thể đứng hay di chuyển, hướng đi, phần cần nhìn thấy, điểm tiếp xúc và thời gian phải đọc kết quả. Tách nhịp hành động khỏi nhịp máy. Hành động đang dở qua điểm cắt phải giữ hướng, tay cầm, vị trí và tiến độ. Không thêm động tác để biện minh cho một cú máy.
3. Mô tả hình mở và hình cuối bằng `first_frame`, `end_frame` và năm ô `composition`. Nêu góc tương đối, khoảng trống trước chủ thể, chi tiết không được cắt và vị trí chủ thể ở đầu/cuối nếu có ý nghĩa. Mô tả thay đổi hình nhìn thấy trong `description` của từng đoạn. Chỉ dùng tỷ lệ số khi có phép đo hoặc yêu cầu nguồn, không đoán số từ ảnh.
4. Chọn chuyển động nền. Nếu có thay đổi điểm chú ý hoặc tiết lộ hình khối, xét thêm đoạn thứ hai, chuyển điểm nhìn hoặc hiệu ứng quang học. Nếu cảnh cần liên tục và một đường máy đã đủ thì giữ một đường máy. Không tính thêm một đoạn đứng yên là cải thiện nghệ thuật tự động.
5. Kiểm riêng phần người xem phải nhìn thấy từ `at_ms` đến trước `until_ms`. Không bắt buộc dừng máy ở mọi kết quả. Một cảnh xe chạy cần tiếp tục chuyển động khi cắt. Kết quả cần quan sát tĩnh thì giảm tốc hoặc giữ ngắn có chủ ý.
6. So với shot trước và sau. Tránh lặp cùng cỡ cảnh, kỹ thuật, hướng và điểm nhìn khi nội dung đã đổi. Ưu tiên giữ trục không gian và hướng chuyển động nếu đổi góc làm người xem mất phương hướng.

### 5.2. Đoạn tiếng Anh đề xuất để tích hợp vào rev31

```text
Plan the visible change before choosing the camera. Give each shot one main
viewing goal. Describe the opening and closing image, the subject's screen
position and direction, and the detail that must stay readable. Preserve
the approved action clock, contact, result windows, object count, placement,
light state and continuity. Do not infer a change of state from a new angle.

Compare a single move with a coordinated alternative when a subject moves,
a contact happens, attention changes or a reveal develops. Prefer the simpler
move if it shows the same information. For a reveal with several distinct
visual beats, design the approach, reveal and readable result. Use a second
motivated path segment, a change of aim or a timed lens effect when it
makes the beat clearer. A static tail alone does not make a shot richer.
Vary adjacent shots when the subject or goal changes. Preserve purposeful
repetition and uninterrupted travel. Never add an effect just to meet a count.

Use one base path at a time. Describe actual movement and parallax separately
from changes of focal length. Use look_mode transition to redirect the aim
while moving if allowed. Use rack_focus only between distinct usable depths.
Give each effect its own source-motivated interval. Do not obscure required
contacts, labels, faces, results or silhouettes. When the subject must cross
the image, plan relative travel and lead room. A target lock at equal speed
can keep it centred. Never rotate the subject to imitate an orbit.

Use absolute film milliseconds. Keep the existing typed camera rules and
cell layout. Name the visible start, destination and reason in each segment
description. Respect the current lens, focus, velocity and direction at joins.
Settle before changing technique where required. Cut in motion when the next
image inherits movement. A time omission requires a change of shot.

For the FIRST shot of EACH scene, including later scenes, return exactly
"cut":[["",""]]. The source scene already provides the transition. Only
subsequent shots of that scene supply a cut kind and a meaningful intent.
Cite paths in the supplied input, never in your output. For example, when
these IDs exist, use IN:scene_plan.actions.AC02, IN:scene_plan.scenes.SC02
and IN:beats.B02. Never cite IN:actions.AC02 for this input format.
Check every path, action, result, camera interval and scene opening before
returning the existing JSON shape. Keep editorial reasoning out of the JSON.
```

### 5.3. Quy tắc kỹ thuật bắt buộc

[Danh mục camera 1.0.0](../../resources/ai/moto/releases/moto-cinematic-3s-v22/MotoCameraCatalog-1.0.0.json#L46) có 16 kỹ thuật. Khi chọn cách phối, phân biệt chức năng của từng nhóm.

| Mục đích | Kỹ thuật | Ví dụ quyết định |
|---|---|---|
| Ổn định hình hoặc đổi hướng ngắm tại chỗ | `static`, `pan`, `tilt` | Đọc đường ghép sau khi đặt yên. Khi chỉ cần nhìn từ thấp lên cao tại cùng vị trí, xét tilt. |
| Thay đổi vị trí theo trục hoặc trượt gần | `dolly`, `truck`, `pedestal`, `macro_slide` | Cần thấy độ nổi của bề mặt thì trượt ngang. Cần thu hẹp khoảng cách thực thì tiến máy. |
| Mở không gian và thấy hình khối | `orbit`, `crane`, `drone` | Nâng máy để lộ dáng xe, sau đó xoay quanh xe nếu góc mới cho thấy thêm thông tin. |
| Đi theo chủ thể hoặc gắn với điểm nhìn | `tracking`, `follow`, `pov` | Chọn theo hướng chuyển động, hệ quy chiếu và điểm gắn hiện có. Nếu cần xe đi ngang qua khung, kiểm chuyển động tương đối. |
| Thay đổi nét, độ rung hoặc tiêu cự | `rack_focus`, `handheld`, `zoom` | Ba kỹ thuật này được phép dùng ở lớp hiệu ứng. Phải kiểm xung đột với thuộc tính đường nền đang điều khiển. |

Thứ tự quyết định cho dev là chọn đường máy, chọn cách ngắm, rồi xét hiệu ứng. Ví dụ muốn vừa trượt vừa nhìn theo chi tiết đang lắp, dùng một đường trượt với kiểu ngắm phù hợp. Nếu cần đổi cả độ sâu nét, mới thêm `rack_focus`. Không ghép chuỗi tên tự đặt như `truck_pan_focus` vào JSON.

| Điểm xử lý | Dev giữ hoặc kiểm tra |
|---|---|
| Pose mở | `camera` là pose tại đầu shot. Phân biệt hệ trục `frame_ref`, đích ngắm `target_ref`, đối tượng định cỡ `framing_ref`, điểm nét `focus_ref`. Không tự coi góc 90° của địa điểm là góc ngang xe. Dùng transform thực. |
| Đường máy | Mỗi thời điểm có một đường nền. `camera_path` phủ đủ shot, đúng thứ tự, không khe hở hoặc chồng lấn. Dolly + orbit phải chia đoạn nếu chưa có đường phối hợp được hỗ trợ. Crane thực hiện thay đổi độ cao và tầm ngang trong cùng một đường cong. |
| Chuyển hướng nhìn | `fixed` kế thừa hướng ngắm, `lock` bám mục tiêu, `transition` hướng đến đích mới, `rig` theo rig. Dùng đúng tổ hợp catalog. Orbit hiện yêu cầu lock. Không cộng pan tùy ý thành hiệu ứng. |
| Hiệu ứng | `camera_effects` chỉ có zoom, rack_focus, handheld. Đồng thời với đường nền khi hợp lệ. Không ghi đè cùng thuộc tính trong cùng khoảng thời gian. Zoom bắt đầu tại tiêu cự có hiệu lực. Rack focus cần cặp focus và khẩu độ ở pose mở, điểm đầu đúng nét đang dùng, điểm cuối khác và có khoảng cách thực. Handheld chỉ khi động tác cần, theo giới hạn và thời gian tăng giảm của catalog. |
| Điểm nối | `continue` chỉ nối kỹ thuật và hướng tương thích theo catalog, giữ vận tốc tuyến tính khi cần. `settle` kết thúc ở trạng thái nghỉ. `cut` chỉ ở đoạn cuối khi máy còn chạy. Trường `cut` của shot mô tả cách vào shot, khác với `join` của segment. Tránh ngừng giữa hai chuyển động đang cần liền mạch. |
| Thời gian | `shot.end_ms` là số nguyên. Thời gian trong các hàng và `cells` là chuỗi chữ số, dùng ms tuyệt đối của phim. PHP suy ra điểm bắt đầu đoạn. Chỉ chuyển sang thời gian cục bộ khi dựng hoặc viết prompt clip. Các khoảng cùng quy ước [đầu, cuối). |
| Hình học | Đúng cỡ cảnh của kỹ thuật. Macro slide chỉ dùng close/macro. Biên độ chuyển động phải dương. Theo catalog mẫu, trần tốc độ tịnh tiến 3 m/s, góc 90°/s, gia tốc tịnh tiến 6 m/s². Lấy từ catalog đã ghim của lượt. Đo trên quỹ đạo thực bao gồm hiệu ứng và mục tiêu di động. |
| Nhịp | Dưới 1 s ưu tiên một đường đơn. 1–3 s xét một chuyển động và một đổi nét hoặc đoạn ngắn khi cần. Trên 3 s xét hai hoặc ba pha nếu có thay đổi thị giác. Đây là gợi ý biên tập, không phải giới hạn schema. |

## 6. Bước 4 — Bản mẫu Radical Viper để dev kiểm thử

Mọi khoảng trong bảng tính bằng **giây cục bộ từ đầu shot**. Cột thứ hai là mốc trên phim. [JSON mẫu](phase7-camera-rev31-example.json) đã chuyển sang ms tuyệt đối. Giá trị khoảng cách, tiêu cự, hướng, quỹ đạo là phương án thử, cần xác nhận bằng hình học và video.

| Shot | Trên phim | Máy và hiệu ứng | Hình ảnh phải đạt |
|---|---|---|---|
| SC01_SH01 | 0–2,5 | 35 mm, dolly vào 0,50 m từ 0–2,0. Giữ 2,0–2,5. | Thấy tay và một nét than duy nhất. Cuối shot thấy trọn nét trên mẫu sáng. Không tự vẽ xoắn ốc. |
| SC02_SH01 | 2,5–4,5 | Truck phải 0,28 m, bám bình xăng từ 0–1,6. Zoom 50→54 mm từ 0,3–1,4. Giữ 1,6–2,0. | Thấy bình hạ đúng khung, điểm tiếp xúc, đường phân màu và bảy đường kim loại dưới dải sáng. Không để tay che kết quả 1,5–2,0. |
| SC02_SH02 | 4,5–6,5 | Close, 50 mm, cách 1,3 m, f/5,6. Macro slide phải 0,12 m cùng chuyển hướng ngắm P11→P12 từ 0–1,6. Đổi nét 0,4–1,2. Giữ 1,6–2,0. | Đầu yên gặp mép bình, đọc được cả hai phía của đường nối từ 1,5–2,0. Nếu hai điểm cùng độ sâu hoặc nét đổi che tiếp xúc, bỏ đổi nét, giữ trượt và đổi hướng nhìn. |
| SC02_SH03 | 6,5–9 | Orbit 18° trong 0–1,4, sau đó dolly ra 0,18 m trong 1,4–2,5. Hai đoạn smooth và settle. | Mép dè nằm trên lốp rộng. Thấy hình xe liền mạch và khe đèn vẫn tắt tại 2,0–2,5. Nếu nhịp ngừng giữa hai đoạn quá rõ, đổi sang một đường đơn có chủ đích. |
| SC03_SH01 | 9–13 | Wide, 35 mm. Crane lùi 0,45 m, nâng 1,00→1,25 m, độ cong 0,06 m trong 0–1,6. Orbit 14° trong 1,6–3,2. Giữ 3,2–4,0. | Giữ xe đứng yên, thấy toàn thân gần ngang, hai mâm và khe đèn sáng trên nền biển. Kiểm từ 3,0 s, kể cả 0,2 s cuối khi còn orbit. Nếu mất hình ngang, giảm cung hoặc đổi hướng máy sau khi kiểm hệ trục. |
| SC03_SH02 | 13–16 | Truck song song 1,8 m trong 3 s, tuyến tính, hướng ngắm cố định, cắt trong chuyển động. Zoom ra 50→45 mm từ 0,4–2,4. | Xe đã chạy khi mở, đi ngang rõ so với khung, người lái ngồi, hai bánh trong khung, khoảng trống phía trước. Xe vẫn chạy đến điểm cắt. Không diễn lại xuất phát hoặc dừng. |
| SC03_SH03 | 16–18 | Dolly vào 0,16 m và chuyển hướng nhìn P12→P17 từ 0–1,6. Giữ 1,6–2,0. | Lược thời gian dừng và chống xe. Người đã đứng bên xe. Thấy tay trên yên, đường cong thân và khe đèn đỏ cùng lúc trong giây cuối. |

### 6.1. Đọc kết quả mẫu đúng cách

- 14 đoạn gồm **9 đoạn di chuyển và 5 đoạn giữ**. Hai shot thực sự phối hai kỹ thuật di chuyển nền là SC02_SH03 và SC03_SH01. Ba shot có hiệu ứng quang học đi kèm. Hai shot chuyển hướng ngắm bằng `transition`. Các nhóm có thể giao nhau.
- Tổng 15,5 s chuyển động và 2,5 s giữ có chủ đích. Đây là số đo của mẫu, không dùng làm chỉ tiêu bắt buộc cho phim khác. Tỷ lệ giữ khung tĩnh hiện cảnh báo khi vượt 20% theo profile thử. Không cắt ngắn cửa sổ kết quả để xóa cảnh báo.
- Chuyển cảnh nội bộ SC02 có lược thời gian cố định chi tiết theo nguồn. Mẫu dùng `cut` vào SH02 và SH03. Không đổi thứ tự lắp, nhịp action hoặc trạng thái xe. Chỉnh câu nền SH01 theo bệ thép của nguồn. Nếu ảnh BG02 đang thể hiện bệ đá hoặc ảnh ngang, ghi nhận chênh lệch tài sản, dừng dùng ảnh sai cho ca nghiệm thu liên quan. Không tự sửa dữ liệu Phase 5.
- Không áp trực tiếp tọa độ hay tốc độ của mẫu sang địa điểm khác. Riêng SC03_SH02, 1,8 m/3 s = 0,6 m/s là tốc độ máy dự kiến. Phải kiểm hướng chiếu chuyển động xe lên trục ngang của camera. Chiều phải là giả định. Nếu xe chạy ngược hoặc quá chậm, hiệu chỉnh hướng và quãng đường trong phương án đã xem trước, không thay vận tốc xe để vừa máy.

## 7. Bước 5 — Bổ sung cảnh báo chất lượng có thể kiểm được

Tái sử dụng kết quả của [MotoShotsCameraCheck::quality()](../../app/Video/Moto/MotoShotsCameraCheck.php#L235) mà [MotoShotsFilmCheck](../../app/Video/Moto/MotoShotsFilmCheck.php#L106) đã trả qua `camera_metrics` và `quality_warnings`. Chỉ áp dụng tiêu chí mới trong báo cáo thử. Không làm thay đổi hash hoặc kết quả kiểm của lượt đã ghim.

**Cách làm đã chốt cho đợt này** — Dùng kết quả `quality()` hiện có làm số đo gốc. Tính phần bổ sung khi chạy báo cáo thử trên bản chuẩn hóa, tách khỏi `check` lưu trên stage. Không thay `MotoShotsCameraCheck::VERSION`. [MotoShots::contextProblem()](../../app/Video/Moto/MotoShots.php#L354) so phiên bản camera bằng điều kiện bằng tuyệt đối cho cả v6 và v8. Đổi hằng số trực tiếp có thể khiến ngữ cảnh cũ bị từ chối. Nếu sau này cần đưa chỉ số mới vào ứng dụng, phải có test đọc lại cả hai phiên bản trước.

**Thuật toán đề xuất.** Duyệt một lượt qua các shot, đoạn và hiệu ứng đã giải mã. Đếm riêng các loại sau.

| Chỉ số đề xuất | Cách tính |
|---|---|
| `segment_count`, `effect_count` | Tổng số phần tử path, tổng số phần tử effects. Không cộng thời lượng effect vào thời lượng phim. |
| `multi_segment_shots` | Danh sách shot có từ hai đoạn nền. Kèm số đoạn static để phân biệt dừng máy. |
| `multi_move_shots` | Có ít nhất hai kỹ thuật nền khác nhau làm thay đổi vị trí hoặc hướng máy theo catalog. Không tính static, không đếm hai đoạn dolly cùng loại thành hai kỹ thuật. |
| `effect_shots`, `attention_transitions` | Shot có hiệu ứng hợp lệ, số đoạn chuyển aim và số lần đổi nét riêng. Phân biệt đổi nét với đổi trục máy. |
| `technique_distribution` | Số lần và tổng ms của từng kỹ thuật nền. Tách thời gian giữ hình nằm trong cửa sổ kết quả. Khi nhiều kết quả trùng thời gian chỉ tính hợp các khoảng. |

**Ngưỡng rà soát ban đầu**, đặt trong cùng chính sách kiểm nếu cần cấu hình. Không xem việc thiếu một hiệu ứng là lỗi.

1. Nhắc một lần cho chuỗi từ ba shot liền nhau có cùng cỡ mở, cùng thứ tự kỹ thuật chuyển động, hướng và kiểu nhìn. Bỏ đoạn giữ cuối khi so. Không phát cảnh báo riêng trên từng cặp.
2. Nếu phim có ít nhất ba shot dài từ 2 s, tất cả chỉ có một chuyển động chính, không đổi hướng nhìn, không hiệu ứng và không phối kỹ thuật, nhắc xem lại sự lặp nhịp. Một đường máy bám hành động liên tục vẫn có thể được duyệt.
3. Shot chứa `policy.results.hero_refs` dài từ 3 s mà dùng một cách quan sát xuyên suốt thì nhắc xem có cần tiết lộ hình khối thêm hay không. Không suy đoán hero bằng chuỗi ID, tên dự án hoặc chữ tiếng Anh trong mục đích.
4. Giữ cảnh báo hiện có về thời lượng đọc kết quả. Trong ca này là 200 ms thông thường và 400 ms cho hero/payoff, lấy từ policy. Cửa sổ thực tế do nguồn hoặc kế hoạch đã kiểm định nghĩa vẫn phải được giữ đủ.
5. Cảnh báo nêu shot, khoảng thời gian, số đo, điều cần xem lại. Không tự thêm zoom, static hoặc handheld. Không tự sinh lại cả phim. Test riêng bảo đảm cảnh báo không hạ PASS thành FAIL hay vô tình làm mất quyền duyệt.

### 7.1. Hai ca biên dễ báo sai

- **Cửa sổ kết quả giao nhau.** Đã thử trực tiếp `quality()` với một đoạn tĩnh dài 1.000 ms, hai khoảng [100,400) và [200,500) ms. Bộ đếm hiện có trả `static_on_result_ms=600` do cộng cả phần giao hai lần. Thời gian duy nhất là 400 ms. Trong báo cáo mới, sắp xếp theo mốc đầu, gộp các khoảng giao nhau hoặc liền nhau, sau đó lấy giao với các đoạn có máy đứng yên. Đặt tên riêng `unique_static_on_result_ms`, giữ số cũ để đối chiếu. Mẫu B phải có 2.500 ms theo cả hai cách. Không đổi thời lượng hay gộp yêu cầu kiểm nội dung của từng kết quả.
- **Hiệu ứng trên máy đứng yên.** Đếm kỹ thuật nền theo `motion` của catalog. Một đoạn static có zoom chạy đồng thời vẫn là một đoạn giữ vị trí máy với một hiệu ứng. Một kỹ thuật quang học nằm trong đường nền được ghi riêng theo bộ đếm hiện tại. Không tính hai lần một khoảng thời gian. Kiểm tổng `moving_ms + static_ms + lens_focus_noise_only_ms = total_ms`.

## 8. Bước 6 — Kiểm chứng bộ dựng 3D

1. Giữ bản chỉ sửa hai nhóm lỗi làm mốc tái hiện. Khi so **hình ảnh**, dùng A là bản camera gốc đã đồng bộ thêm bốn hàng `cut` khác nhau ở SC02_SH02, SC02_SH03, SC03_SH02, SC03_SH03 và mô tả nền `composition` ở SC02_SH01 theo mẫu B. B là file JSON phối máy. A sau đồng bộ cũng đã qua schema, kiểm PHP và chuyển đổi cục bộ với 7 đoạn, 0 hiệu ứng. Cả hai phải dùng cùng mô hình, bối cảnh, trạng thái, hành động, ánh sáng, tỷ lệ khung, fps và phiên bản render. Các mô tả góc nhìn và giả định riêng cho từng phương án không được làm đổi thế giới 3D. Nếu thay đổi tài sản, lập cặp đối chiếu mới và ghi rõ.
2. Tái sử dụng [Moto3DCameraCompiler](../../app/Video/Moto3D/Moto3DCameraCompiler.php), [Moto3DCameraCheck](../../app/Video/Moto3D/Moto3DCameraCheck.php), [timeline-evaluator.js](../../public/assets/js/moto3d/timeline-evaluator.js) và [render-passes.js](../../public/assets/js/moto3d/render-passes.js#L150). So pose, hướng ngắm, lens, focus, aperture của PHP và JS tại khung đầu, trước và sau từng mốc nối, giữa hiệu ứng, khung cuối. Kiểm thêm giới hạn chuyển động trên toàn bộ các khung bằng bộ kiểm hiện có.
3. Kiểm hình thật của từng cửa sổ `must_show` và `results`. Dùng báo cáo 3D và các khung trích ở đầu, giữa, cuối khoảng. Đánh giá vị trí trong khung, mức che, độ rõ, kích thước, tiếp xúc và số lần thực hiện. Tránh lấy chính khung `until_ms` thuộc đoạn kế tiếp. Đo tỷ lệ và vị trí trên hình render đã chiếu, không suy từ tiêu cự đơn lẻ.
4. SC02_SH02 kiểm riêng `focus_m` thay đổi, khẩu độ hợp lệ và render có bật DOF. Hai khoảng cách gần như bằng nhau hoặc tay bị mờ thì so bản bỏ rack focus. SC03_SH01 so hai bên mốc 1,6 s để phát hiện đứng khựng khi đổi crane sang orbit. SC03_SH03 kiểm đèn sau không kéo bàn tay ra khỏi khung.
5. SC03_SH02 có một mục trong `execution_gaps[]` với `source_action_id=AC06`, ghi `ride_through / no_behavior` theo thư viện 1.0.0. Trong repo có [luật ánh xạ ride_through](../../resources/ai/moto/3d/Moto3DFilmSetRules-1.0.0.json#L142) và [catalog 1.7.0](../../resources/ai/moto/3d/Moto3DBehaviorCatalog-1.7.0.json#L1308). Kiểm phiên bản và binding thực sự của lượt chạy, quỹ đạo, tốc độ, hướng xe và thời gian 3 s. Xác nhận xe đi ngang trên ảnh, không chỉ quay bánh. Không xóa cảnh báo nguồn, không đổi thành `ride_in_stop` hoặc `ride_off` để vượt kiểm. Nếu chưa map được, ghi chính xác bước hỏng và chặn nghiệm thu riêng shot này.
6. Khi phương án phối hợp kém hơn bản đơn, thử bỏ hiệu ứng phụ trước, giảm biên độ sau đó mới đổi đường máy. So lại cùng một hành động. Không đổi tốc độ chủ thể, cắt hành động hay dời kết quả để làm đẹp camera. Chỉ sửa code compiler/runtime nếu có ca tái hiện sai lệch thực tế.

**Điều kiện đạt** — Người xem nhận ra đúng hành động và kết quả, không nhảy góc, xuyên vật, mất tiếp xúc, đổi vật liệu hay sai trạng thái đèn. Bàn giao MP4 so sánh cục bộ và mốc lỗi nếu có. Không kết luận đạt 3D chỉ từ kết quả kiểm kế hoạch.

### 8.1. Mốc khung hình cần kiểm ở bản B

Tính bằng [MotoShotFilmPlanner::boundaryFrame()](../../app/Video/Moto/MotoShotFilmPlanner.php#L39) trên **ms tuyệt đối** rồi trừ khung mở shot nếu cần chỉ số cục bộ. Không làm tròn riêng độ dài từng đoạn rồi cộng dồn. Bảng dùng số khung toàn phim, bắt đầu từ 0, hai đầu trong bảng đều được xem. Mốc nối là khung đầu của đoạn tiếp theo. Xem ít nhất khung ngay trước và ngay sau mỗi mốc, đồng thời chạy kiểm đầy đủ cửa sổ kết quả.

| Shot | Khung phim | Mốc nối | Hiệu ứng | Cửa sổ đọc kết quả |
|---|---:|---:|---|---:|
| SC01_SH01 | 0–74 | 60 | — | 60–74 |
| SC02_SH01 | 75–134 | 123 | Zoom 84–116 | 120–134 |
| SC02_SH02 | 135–194 | 183 | Đổi nét 147–170 | 180–194 |
| SC02_SH03 | 195–269 | 237 | — | 255–269 |
| SC03_SH01 | 270–389 | 318, 366 | — | 360–389 |
| SC03_SH02 | 390–479 | — | Zoom 402–461 | 465–479 |
| SC03_SH03 | 480–539 | 528 | — | 510–539 |

### 8.2. Cách quyết định giữ hoặc bỏ một kỹ thuật

1. Với cặp mẫu A/B, chỉ chấp nhận khác biệt ở `camera`, `camera_path`, `camera_effects` và phần mô tả góc nhìn liên quan trong `composition`, `end_frame`, `assumptions`. So riêng nội dung ba trường văn bản. Mọi thay đổi về chủ thể, nền, hành động, vận tốc xe hoặc trạng thái vật đều làm phép so sánh mất giá trị. Quy tắc so từng trường này chỉ dành cho cặp mẫu cố định.
2. Xem cùng khung ở A và B để trả lời ba câu. Thao tác có rõ hơn không? Người xem có thấy thêm chi tiết cần thiết không? Có phát sinh giật, đổi hướng sai, che khuất hay mất nét không? Ghi theo mẫu `shot | khung | điều phải thấy | A | B | giữ/bỏ | lý do`. Chỉ giữ B nếu giúp đọc hành động hoặc bố cục tốt hơn và không mất yêu cầu nguồn. Nếu đều trượt, ghi lỗi còn lại và dừng nghiệm thu shot đó.
3. Ví dụ SC02_SH02, kiểm độ sâu thực của bình và yên trước khi đổi nét. Nếu 147–170 không tạo chuyển nét hữu ích, bỏ riêng hiệu ứng đó, giữ đường trượt và kiểm lại 180–194. Với SC03_SH01, nếu thấy ngắt nhịp tại 317–318, thử một đường máy đơn trước khi thay thông số bộ dựng. Với SC03_SH02, nếu xe không chạy trên quỹ đạo, giải quyết AC06 trước khi đánh giá zoom.
4. Khi chẩn đoán, nếu sai ngay trong JSON thì sửa hướng dẫn Phase 7. Nếu JSON đúng nhưng dữ liệu đã chuyển đổi thiếu đoạn thì kiểm codec và planner. Nếu dữ liệu đủ mà khung 3D sai thì kiểm binding, compiler và runtime. Nếu 3D đúng nhưng prompt clip mất hiệu ứng thì kiểm đầu vào và quy tắc Phase 10. Chỉ sửa tầng có ví dụ tái hiện được lỗi. Nếu prompt và tài sản gửi đi đúng mà video model sai, lưu lại khác biệt từng khung để đánh giá riêng model.

## 9. Bước 7 — Bảo toàn sang Phase 10

Tái sử dụng [MotoShotFilmPrompt](../../app/Video/Moto/MotoShotFilmPrompt.php#L53), [MotoClipPrompt::timingProblems()](../../app/Video/Moto/MotoClipPrompt.php#L635) và [prompt Phase 10 rev27](../../resources/ai/moto/releases/moto-cinematic-3s-v27/phase-10-rev27.md#L157).

- Kiểm payload có đủ `shot.camera.path`, `effects`, `first_frame`, `end_frame`, kết quả, nguồn âm thanh và tiến độ hành động. Một dòng Camera cho mỗi đoạn nền, đúng thứ tự. Mô tả từng hiệu ứng một lần, gồm thời gian, hướng và đích thay đổi. Hiệu ứng chạy qua hai đoạn không được khởi động lại. Không biến zoom thành dolly hoặc quay xe thay cho orbit.
- Ví dụ SC02_SH02 có khoảng phim 4.500–6.500 ms. Slide chạy 4.500–6.100, đổi nét 4.900–5.700, giữ 6.100–6.500. Sau chuyển đổi, Camera 0–1,6 s và 1,6–2 s. Đổi nét 0,4–1,2 s, tổng 24 frame của video 3D 30 fps. Kết quả được đọc từ 1,5 s, sớm hơn lúc bắt đầu giữ 0,1 s.
- Với mẫu này tổng cộng 14 dòng Camera trên 7 prompt riêng và 3 hiệu ứng, không yêu cầu thêm ba dòng Camera. Phân biệt đoạn static nằm trong nội dung với Hold đệm sau điểm cắt. Giữ quy tắc độ dài nội dung, tham chiếu và đầu ra của từng model. Không đổi thời lượng shot để khớp giới hạn API.
- Dùng HTTP giả lập để kiểm đúng mode, video, ảnh, thứ tự, model và timing. Bộ kiểm timing chỉ kiểm mốc thời gian, nên cần xem các dòng mô tả và video thực tế khi nghiệm thu. Chưa thay Phase 10 nếu chưa chứng minh có dữ liệu bị mất. Không kích hoạt hàng loạt chỉ vì PHP PASS.

**Ví dụ minh họa hai dòng Camera của SC02_SH02** dùng cho đối chiếu nội dung, chưa phải prompt gửi model.

```text
Camera [0.0–1.6s]: Slide 12 cm right in close profile, shifting the aim from the tank roll to the approaching seat nose. From 0.4 to 1.2 seconds, shift focus from the tank edge to the seat nose. Keep both sides of the joint readable as they meet.
Camera [1.6–2.0s]: Hold the same close view on the joined curve, with the tank edge and the stitched seat both clear.
```

## 10. Bước 8 — Kiểm thử, phát hành và khôi phục

### 10.1. Bộ test bắt buộc

| Ca | Điều kiện đạt |
|---|---|
| 01. Lỗi đầu scene | Sai ở scene thứ hai và thứ ba được bắt. Phiên bản hợp lệ kế thừa đúng transition từ Phase 6. Không thể che sai khác bằng xóa transition. |
| 02. Dẫn chứng | Bảy đường dẫn sai được chỉ ra. Đường dẫn mới đến đúng action, sai ID/nhầm scene/trùng ID vẫn trượt. |
| 03. Hai lỗi đi cùng nhau | Kiểm bản gốc, bản sửa lịch, bản sửa dẫn chứng và bản phối máy. Chỉ hai bản sau khi đã sửa đủ hai lỗi đạt kiểm cấu trúc và nghiệp vụ. |
| 04. Cấu trúc camera | Sai số ô, thứ tự tham số, đoạn hở/chồng, thời gian ngoài shot, hai effect cùng thuộc tính chồng nhau, focus sai nguồn, cỡ macro sai đều bị bắt đúng lớp. |
| 05. Nối chuyển động | Test đổi kỹ thuật, linear/continue, đảo hướng, settle và cut giữa shot. Kiểm cả trường hợp cắt khi xe đang đi. |
| 06. Số liệu chất lượng | B có 14 đoạn nền, 9 đoạn di chuyển, 5 static, 3 hiệu ứng. Có 6 shot nhiều đoạn, chỉ 2 shot phối hai kỹ thuật di chuyển khác nhau, 3 shot có hiệu ứng và 2 đoạn đổi hướng nhìn. Chạy thêm hai ca mục 7.1. Cảnh quay tối giản hợp lệ không bị chặn. |
| 07. Tính trung thực | Kế hoạch B giữ nguyên `uses`, `actions`, `end_ms`, `must_show`, `results`, trình tự ID và nguồn của A. Kiểm thêm câu mô tả trái nghĩa như xe dừng, cận đèn thay cho đi ngang. Nếu không có dữ liệu cấu trúc để bắt tự động, bắt buộc đối chiếu hình và ghi kết luận thủ công. |
| 08. 3D | Kiểm hai kỹ thuật nền nối tiếp, zoom đồng thời với truck, DOF, chuyển aim, khung trước/sau mốc nối, PHP và JS. Không bỏ qua cảnh báo AC06. |
| 09. Phase 10 | Đúng mốc cục bộ, không lặp hiệu ứng, giữ động lượng, không thêm Hold trái policy. Kiểm lẫn trường hợp camera đơn. |
| 10. Hồi quy và tính dùng chung | Thêm fixture thay toàn bộ ID, thời lượng, số scene và loại chủ thể. Ví dụ cảnh một người di chuyển vật trên bàn và một shot theo chủ thể duy nhất. Rev30 và các hợp đồng cũ vẫn đọc lại được, không đổi bản đã duyệt. |
| 11. Chạy lại và tải đồng thời | Hai lần kiểm cùng dữ liệu cho cùng kết quả. Nguồn đổi trong lúc chờ phải dừng trước khi ghi bản mới. Mở màn hình và chạy kiểm không tự gọi AI hay đổi dữ liệu. |

Mở rộng những file test có sẵn. Chạy trên DB test riêng, chặn HTTP ngoài dự kiến. Lệnh khởi điểm từ thư mục gốc:

```powershell
php vendor/bin/phpunit --do-not-cache-result --display-skipped tests/Unit/MotoShotsCameraTest.php tests/Unit/MotoShotsCompactTest.php tests/Unit/MotoShotsFilmTest.php tests/Unit/Moto3DCameraCompilerTest.php tests/Unit/Moto3DCameraWiringTest.php
```

Chạy thêm test Phase 10 tương ứng với đường bàn giao bị ảnh hưởng. Ghi riêng tổng số, số đạt, lỗi, bỏ qua và lý do. Lệnh trên là hướng dẫn khi triển khai, không phải kết quả kiểm thử đã chạy của rev31.

### 10.2. Phát hành có kiểm soát

1. Tạo gói prompt mới, dùng [seeder gốc rev30](../../database/seeders/data/ai_phases_moto_cinematic_3s_v24.php#L81) làm mẫu. Giữ đúng liên kết schema cho `api_output_template` và `shots`. Không sao chép schema nếu nội dung không đổi. Ghi ID và SHA-256 tính từ file mới.
2. Kiểm [config/video.php](../../config/video.php#L3097) và [PhaseResolver::choose()](../../app/Video/Superyacht/Spec/PhaseResolver.php#L256). Danh mục release lọc theo ID, hash và định dạng. Seed chưa đủ để chọn rev31, đồng thời thêm rev31 vào danh mục dùng chung có thể đổi mọi project đang dùng danh mục đó. Trước tiên chỉ cho resolver của môi trường thử chọn gói ứng viên. Kiểm `forProject(..., 'spec.shots')`, `ready()`, revision, format, hash và schema thực chọn. Không sửa thẳng pin của project thật.
3. Dùng cơ chế đăng ký và phát hành hiện có, chỉ mở cho các release đã xác nhận tương thích sau nghiệm thu. Giữ bộ đọc theo manifest cũ, worker đã ghim vẫn dùng hợp đồng của lượt đó. Kiểm cả đọc lại plan, prompt, clip đã duyệt. Không dùng việc sửa một prompt để buộc làm lại Phase 1–6.
4. Tách kiểm có phí khỏi test hồi quy. Sau khi được duyệt, thử một lượt lập kế hoạch trên dự án thử để xem AI có thực sự chủ động phối máy. So với bản A và mẫu B, không yêu cầu khớp từng thông số. Ưu tiên xem shot có tiếp xúc, hero và xe đang chạy trước khi đề xuất render AI. Chỉ thử từng model được duyệt.
5. Nếu có lỗi, ngừng chọn rev31 cho lượt mới, trả cấu hình thử về danh mục trước đó và xác minh resolver thật sự chọn lại rev30. Không chỉ đổi `is_current`. Giữ manifest, prompt và kết quả đã ghim của cả hai bản. Không xóa lịch sử hay sửa dữ liệu bằng tay.

### 10.3. Hiệu suất và biên bản bàn giao

- Đếm đoạn và hiệu ứng bằng một lượt duyệt dữ liệu đã giải mã. Với `r` cửa sổ kết quả của một shot, nếu chưa theo thứ tự thì sắp xếp một lần với chi phí `O(r log r)`. Gộp rồi duyệt song song hai danh sách khoảng đã xếp để tính giao. Không query, đọc file, gọi model hay chạy 3D riêng cho từng đoạn. Không chạy kiểm motion trên từng frame khi chỉ mở danh sách shot.
- Đo cùng máy và fixture trước/sau. Làm nóng một lần, chạy 10 lần kiểm cục bộ rồi báo trung vị, bộ nhớ đỉnh, truy vấn DB và thời gian tính chất lượng. Mục tiêu 0 query bổ sung từ phép tính thống kê, 0 request ngoài. Ghi riêng độ dài prompt, số token và chi phí khi có thử thật. Không cam kết tỷ lệ tăng tốc khi chưa đo.
- Bàn giao danh sách file, lý do, kết quả test, hash, mẫu A/B, báo cáo từng shot và cách khôi phục đã thử. Phân biệt rõ bốn mức nghiệm thu bên dưới.

| Mức | Điều kiện | Trạng thái khi soạn tài liệu |
|---|---|---|
| Mẫu kế hoạch | Schema, kiểm PHP và chuyển đổi 7 shot bằng ngữ cảnh hiện có | A và B đạt cục bộ với mẫu thủ công |
| Prompt rev31 | Đã triển khai, test hồi quy và có lượt AI thực sự phối camera đúng nguồn | Chưa triển khai |
| Bản dựng 3D | Kiểm hình, chuyển động, hiệu ứng và khoảng trống AC06 | Chưa nghiệm thu |
| Clip AI | Đã xem đầu ra thực của từng model so với bản 3D được duyệt | Chưa nghiệm thu |

**Quyết định bàn giao** — Dev có thể bắt đầu từ test lỗi gốc và phương án prompt. Chỉ chốt chất lượng khi bản phối máy làm rõ hành động hoặc hình khối hơn bản đơn và không làm mất chi tiết bắt buộc. Nếu hai bản tương đương, giữ phương án đơn giản hơn.
