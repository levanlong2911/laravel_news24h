# Phase 10 — MAGI-2 Reference-to-Video (đặc tả gốc + danh sách file chốt)

Đặc tả do người dùng giao ngày 12/12/2026, lưu nguyên văn. Phần "Danh sách file chốt" ở cuối do dev bổ sung (bước 12.1).

## Bản final (12 mục)

**Bản final: bổ sung MAGI-2 Reference-to-Video vào Phase 10, sử dụng video tham chiếu 3D đã chọn.**

Phạm vi là thêm một provider video vào hệ thống hiện tại. **Giữ nguyên giao diện, route, controller, cấu trúc thư mục, luồng duyệt và cấu trúc database.** Các class hiện có chỉ được bổ sung nhánh xử lý cần thiết cho MAGI-2, không tổ chức lại kiến trúc.

**1. Mục tiêu và giới hạn bắt buộc**

Sau khi hoàn thành, người dùng thực hiện ngay trên màn Phase 10 hiện có:

**Chọn đầu vào “Video tham chiếu 3D” → chọn model MAGI-2 → viết và duyệt prompt → Render → xem và duyệt clip.**

Yêu cầu:

- MAGI-2 xuất hiện trong **ô Model đang có**. Đây là lựa chọn dữ liệu mới, không phải thành phần giao diện mới.
- Dùng video đã chọn qua `source_3d_render_id`.
- Dùng ảnh tham chiếu đang được chọn cho shot.
- Dùng lại nút Render, hộp xác nhận chi phí, trạng thái tiến độ và danh sách kết quả.
- Omni, Veo và Dynamic Crop tiếp tục hoạt động theo hành vi hiện tại.
- Không sửa mô hình 3D, camera, hành động hay ShotSpec để phục vụ MAGI-2.
- Không tự chọn MAGI-2 cho toàn bộ shot.
- Không tự duyệt prompt hoặc chọn clip thành phẩm.
- Chưa tích hợp Sand Batch API trong đợt này.

Không sửa Blade, CSS, JavaScript hoặc thêm màn hình, nút, modal, route mới.

**2. Chốt cấu hình MAGI-2 cho đợt triển khai này**

| Nội dung | Giá trị chốt |
|---|---|
| Nhà cung cấp | Sand.ai chính hãng |
| Định danh trong ứng dụng | `sand:magi-2` |
| Model gửi API | `magi-2` |
| Kiểu gọi | Bất đồng bộ |
| Đầu vào được mở ở Phase 10 | `video_3d` |
| Video tham chiếu | Một video của chính shot đã chọn |
| Ảnh tham chiếu | Các ảnh đang được chọn, tối đa 10 ảnh |
| Resolution | `1080p` |
| Tỷ lệ khung | Theo dự án, chỉ mở những tỷ lệ ứng dụng đã hỗ trợ |
| Prompt enhancement | `false` |
| Seed | Mặc định bỏ qua trường này; không thêm điều khiển trên giao diện |
| Âm thanh | `false` khi policy là `allow_silent`; `true` khi policy yêu cầu âm thanh |
| Model mặc định | Giữ nguyên model mặc định hiện tại |

API sử dụng `parts[].type` là `reference_video` và `reference_image`; mỗi tài nguyên truyền bằng `assetId` hoặc URL theo đúng hợp đồng native. [API Reference Sand.ai](https://platform.sand.ai/docs/api-reference/).

Nếu thiếu API key hoặc cấu hình MAGI-2 chưa sẵn sàng, chỉ MAGI-2 hiện trạng thái chưa dùng được qua cơ chế hiện có. Không làm mất khả năng sử dụng các model khác.

**3. Bổ sung registry đúng nơi Phase 10 đang đọc**

Thực hiện trong `VideoModelRegistry` và `config/video.php`.

MAGI-2 phải được đăng ký tại:

`video.media_models.video.scene_clip`

Đồng thời bổ sung vào:

`policy.clip_execution.offers.ai_video.video_3d`

Không tạo riêng nhánh registry `reference_to_video` vì Phase 10 đang tìm model theo task `scene_clip`.

Registry cần nhận thêm:

| Thuộc tính | Giá trị đề xuất |
|---|---|
| `provider` | `sand` |
| `api_version` | `v2` |
| `method` | `sandGenerations` |
| `mode` | `async` |
| `default` | `false` |
| Thời lượng | Các số giây nguyên từ 4 đến 30 |
| Resolution | `1080p` |

Bổ sung nhánh xác minh hợp đồng cho Sand. Không ép bằng chứng Sand vào cấu trúc danh sách model của Google hoặc ghi một lượt thử chưa chạy thành bằng chứng đã kiểm thực tế.

**Kết quả phải đạt:** registry đọc được đồng thời Gemini và Sand; ô Model hiện có tự hiển thị MAGI-2 từ dữ liệu backend.

**4. Kiểm tra video và ảnh trước khi gửi**

Dùng lại `MotoClipVideo3DService`, `MotoClipRenderService`, `Mp4Probe` và kho artifact hiện tại.

Với video 3D gốc, bắt buộc kiểm:

- Thuộc đúng dự án và đúng shot.
- Là video tham chiếu chuyển động, không phải clip phim.
- Mô hình và kế hoạch xuất video còn được duyệt, nguồn còn hiệu lực.
- File tồn tại và hash khớp.
- Thời lượng phù hợp với nội dung shot hiện hành.
- Đọc và giải mã được video.

Không áp luật đầu vào 24 FPS của Omni cho MAGI-2. Không suy ra thời lượng shot bằng giá trị cố định 3 giây.

Với ảnh, giữ đúng thứ tự và lựa chọn hiện tại; kiểm file, hash và giới hạn của MAGI-2. File được chuẩn bị lại phải có nguồn gốc rõ ràng, không ghi đè ảnh gốc.

Nếu nguồn đã đổi, dừng trước khi tạo tác vụ tính phí và trả lý do qua thông báo đang có.

**5. Quy tắc xử lý thời lượng — chốt cụ thể**

Định nghĩa:

- `T`: thời lượng nội dung shot lấy từ kế hoạch đã duyệt.
- `G`: thời lượng yêu cầu MAGI-2 sinh, tính bằng giây nguyên.
- `used`: cửa sổ clip được kế hoạch phim giữ lại.

Công thức:

**`G = max(4, ceil(T / 1000))`**, với `T` tính bằng mili giây.

Nếu vượt 30 giây, báo không hỗ trợ; không tự chia shot.

Trong đợt này, bản video gửi MAGI-2 được chuẩn bị dài bằng `G`:

1. Giữ nguyên đoạn chuyển động gốc.
2. Với video bắt đầu hành động ở thời điểm 0, không thêm phần đứng yên phía trước.
3. Giữ khung cuối từ khi nội dung kết thúc đến hết `G`.
4. Không đổi tốc độ phát, không kéo giãn hành động.
5. Không dùng phần đệm để bù cho hành động bị thiếu.

| Nội dung shot | Video tham chiếu chuẩn bị | Thời lượng sinh | Phần phim giữ |
|---|---|---|---|
| 900 ms | Chuyển động 0–900 ms, giữ khung cuối đến 4 giây | 4 giây | Đúng `used` của shot |
| 2.400 ms | Chuyển động 0–2.400 ms, giữ khung cuối đến 4 giây | 4 giây | Đúng `used` của shot |
| 5.200 ms | Chuyển động 0–5.200 ms, giữ khung cuối đến 6 giây | 6 giây | Đúng `used` của shot |

File chuẩn bị là artifact riêng. Ghim tối thiểu:

- Render ID và hash video gốc.
- Hash và thời lượng file chuẩn bị.
- Phiên bản xử lý.
- Khoảng thời gian chuyển động.
- Thời lượng giữ khung cuối.
- Cửa sổ `used`.

**Đệm bằng thời lượng sinh là quy tắc của ứng dụng, không phải bảo đảm MAGI-2 sẽ bám thời gian 1:1.** Tài liệu yêu cầu timeline trong prompt khớp thời lượng sinh; khả năng thực hiện vẫn cần kiểm bằng kết quả thật. [Prompt Guide](https://sand.ai/resource/magi-2-prompt-guide/).

**6. Bổ sung hợp đồng và prompt theo phiên bản**

Dùng schema mới **`MotoClipPlan@3.2.0`** và input prompt mới **`moto-clip-prompt-input-v13`**; chọn revision Phase 10 chưa được sử dụng khi phát hành.

Không sửa đè schema 3.1.0, prompt rev25 hoặc cách serialize input v12.

Trong hợp đồng mới:

| Trường hợp | Cách biểu diễn |
|---|---|
| Omni sửa video | Giữ `video_edit`, `interactions`, `source_video` |
| MAGI-2 dùng video tham chiếu | `reference_to_video`, `sandGenerations`, `reference_video` |
| Nguồn tham chiếu | Ghim cả video gốc và bản chuẩn bị gửi |
| Thời lượng | Phân biệt nội dung, file tham chiếu gửi, file yêu cầu sinh và `used` |

Prompt MAGI-2 phải nêu:

- Video cung cấp hành động, bố cục và camera.
- Từng ảnh cung cấp ngoại hình, vật liệu, màu sắc hoặc bối cảnh.
- Hành động hoàn thành trong khoảng thời gian nội dung shot.
- Phần còn lại giữ trạng thái cuối, không thêm sự kiện hoặc chuyển động camera.
- Toàn bộ timeline prompt bao phủ đúng `G` giây.
- Yêu cầu một cảnh liên tục khi shot nguồn không có cắt cảnh.

Khi đổi model hoặc thay video/ảnh tham chiếu, dùng cơ chế fingerprint hiện có để yêu cầu kiểm tra lại prompt. Không âm thầm gửi prompt đã duyệt cho cấu hình khác.

**Kết quả phải đạt:** tạo prompt mới cho MAGI-2 nhưng các lượt cũ vẫn đọc được theo hợp đồng đã ghim.

**7. Chỉ bổ sung một client provider mới**

Thêm một file trong thư mục đã có:

`app/Video/Media/SandMagiVideoClient.php`

Client chịu trách nhiệm giao tiếp Sand; không quản lý quyết định duyệt hoặc tự thay đổi lựa chọn của shot.

Luồng API:

1. Upload video chuẩn bị và ảnh cần gửi bằng `POST /v1/assets`.
2. Lưu chính xác các asset ID đã nhận.
3. Tạo tác vụ bằng `POST /v2/generations`.
4. Lưu generation ID ngay khi nhận.
5. Hỏi trạng thái bằng `GET /v2/generations/{id}`.
6. Khi thành công, tải kết quả qua cơ chế lưu file hiện có.

Không dùng UUID render nội bộ thay cho asset ID Sand. ID số lớn phải giữ đủ độ chính xác.

Không gửi API key trong request snapshot, log, thông báo hoặc tài liệu bàn giao. Dev chỉ bổ sung tên cấu hình; key do bạn cấu hình ngoài mã nguồn.

**8. Mở rộng luồng gửi và theo dõi hiện có**

Các vị trí cần bổ sung nhánh MAGI-2:

| Class hiện có | Công việc |
|---|---|
| `MotoClipPlanBuilder` | Chọn capability, thời lượng và media policy của MAGI-2 |
| `MotoClipPlanService` | Đọc hợp đồng mới và chính sách kiểm file |
| `MotoClipRenderService` | Kiểm nguồn, chuẩn bị video, đóng băng request |
| `SceneClipDispatchService` | Tạo request theo payload MAGI-2 |
| `VideoRenderExecutionService` | Gửi, poll và nhận kết quả bằng client Sand |
| `MotoClipSelectionService` | Dùng dự toán giá và kết quả render hiện tại |
| `ClipPromptWriterService`, `MotoClipPrompt` | Đọc input mới, giữ khả năng đọc lịch sử |

Đặc biệt phải sửa điều kiện định tuyến đang coi clip Moto là Omni: phân biệt theo provider, method và phiên bản payload. MAGI-2 không được rơi vào nhánh Omni hoặc Veo.

Dùng lại các trạng thái hiện có:

| Trạng thái Sand | Cách xử lý trong ứng dụng |
|---|---|
| `queued`, `processing` | Giữ đang chạy, lên lịch hỏi tiếp |
| `succeeded` | Tải và kiểm file, sau đó hoàn tất |
| `failed` | Lưu lỗi, kết thúc thất bại |
| `canceled` | Kết thúc theo trạng thái hủy hiện có |
| Mất kết quả lúc tạo tác vụ | Giữ trạng thái chưa xác định; không tự gửi lại |

Không thêm bảng, queue hoặc hệ thống trạng thái mới.

**9. Chống gửi trùng và tuân thủ hạn mức**

Dùng lại `operation_id`, claim, checkpoint và submission receipt.

Quy tắc bắt buộc:

- Bấm Render lặp lại cùng thao tác không tạo tác vụ thứ hai.
- Có generation ID thì chỉ tiếp tục hỏi tác vụ đó.
- Timeout hoặc lỗi mạng lúc tạo mà chưa biết kết quả: không tự tạo lại.
- Upload lại không được coi là bằng chứng tác vụ sinh video chưa được tạo.
- Lỗi truy vấn trạng thái hoặc tải file được thử lại có khoảng chờ.

Hạn mức mặc định tính chung cho organization. Với năm tác vụ đang theo dõi, cấu hình poll mỗi tác vụ khoảng 20 giây, lệch thời điểm; không hỏi cả năm mỗi 10 giây. [Rate limits Sand.ai](https://platform.sand.ai/docs/limits/).

Đóng trang trình duyệt không được làm mất tác vụ đã gửi; tiến trình nền hiện có tiếp tục theo dõi.

**10. Kiểm kết quả, chi phí và bàn giao Phase 11**

Đầu ra gốc của MAGI-2 lưu nguyên trong kho artifact. Kiểm:

- File tải đủ, giải mã toàn bộ được.
- Hash, codec, kích thước, FPS và thời lượng thực tế.
- Đủ thời lượng chứa cửa sổ `used`.
- Âm thanh theo policy của shot.
- Bằng chứng kiểm file gắn với đúng request đã gửi.

Policy MAGI-2 kiểm đầu ra 1080p, 25 FPS theo hợp đồng riêng. Có thể khởi tạo sai số thời lượng video ở mức hai khung 25 FPS, tức 80 ms; đây là ngưỡng kiểm của ứng dụng, không phải cam kết từ provider. Nếu lượt thử không đạt, điều tra nguyên nhân trước khi sửa ngưỡng.

Dự toán dùng số giây yêu cầu sinh:

**`estimated_usd = G × 0,08`**

Tận dụng `MotoClipSelectionService::estimate()` bằng hợp đồng giá của MAGI-2. Ví dụ shot 900 ms nhưng sinh 4 giây phải hiện dự toán **0,32 USD** trong phần chi phí và hộp xác nhận đang có. [Bảng giá Sand.ai](https://platform.sand.ai/docs/model-pricing/).

Không ghi dự toán thành chi phí thực tế đã xác nhận.

Phase 11 tiếp tục dùng profile phim và `CompositionExecutor` hiện có. Với profile `moto-portrait-1080p30-v1`, bộ dựng đã có bước chuyển về 1080×1920, 30 FPS. Không chuẩn hóa lại thêm một lần ở Phase 10 chỉ để ghép phim.

Render thành công chỉ tạo **ứng viên clip**, không tự thay clip đang dùng.

**11. Phát hành cho dự án hiện có, bảo toàn lịch sử**

Đây là bước bắt buộc, không thể chỉ seed rồi coi dự án cũ đã dùng được.

Code hiện tại chặn chuyển revision Phase 10 khi dự án đã có lượt chạy. Vì vậy dev phải bổ sung **ngoại lệ nâng cấp Phase 10 dành riêng cho khả năng MAGI-2**, trong cơ chế release hiện có:

- Chỉ cho phép khi không có lượt Phase 10 đang chờ hoặc chạy.
- Các hợp đồng nguồn Phase 2–9 và Phase 11 giữ nguyên.
- Giữ video 3D đã chọn, ảnh đã chọn, prompt, clip và quyết định duyệt cũ.
- Lượt mới dùng hợp đồng mới; lịch sử đọc theo hợp đồng cũ.
- Không dùng `restart-dna`, `restart-story`, không xóa lựa chọn nguồn.
- Không mở rộng quyền nâng cấp sang các phase khác.

Nếu chưa chứng minh được các điều kiện này, chưa kích hoạt MAGI-2 cho dự án đã có dữ liệu.

Dùng công cụ phát hành hiện có để xem trước thay đổi trước khi áp dụng. Việc nâng cấp hợp đồng chỉ phục vụ thêm MAGI-2, không thay cấu trúc release.

**12. Thứ tự triển khai, kiểm thử và nghiệm thu**

Dev thực hiện theo thứ tự:

1. Lưu đặc tả và chốt danh sách file thay đổi.
2. Thêm hợp đồng Sand, cấu hình và registry.
3. Thêm client Sand cùng kiểm thử HTTP giả.
4. Bổ sung chuẩn bị video và ghim nguồn.
5. Thêm schema/input/revision prompt mới.
6. Nối các nhánh dispatch, submit, poll, download.
7. Bổ sung dự toán giá qua cơ chế hiện có.
8. Hoàn thiện nâng cấp Phase 10 có bảo toàn lịch sử.
9. Chạy kiểm thử trước khi gọi API thật.
10. Sau khi bạn duyệt chi phí, chạy lượt thử thật.

Các ca kiểm thử bắt buộc:

| Ca | Kết quả phải đạt |
|---|---|
| Thiếu key Sand | MAGI-2 chưa dùng được; Omni/Veo vẫn hoạt động |
| Chọn MAGI-2 từ ô Model hiện có | Lưu đúng cấu hình và lấy mặc định 1080p theo cơ chế sẵn có |
| Shot 900 ms | Bản tham chiếu 4 giây, hành động không bị dịch khỏi đầu shot |
| Shot 2.400 ms | Phần đệm chỉ nằm sau hành động |
| Nguồn hoặc hash đổi | Dừng trước khi tạo generation |
| Bấm Render hai lần | Một tác vụ provider |
| Timeout sau khi gửi tạo | Không tự gửi lại |
| Tác vụ thành công | Tải, kiểm và lưu đúng file |
| Khởi động lại tiến trình theo dõi | Tiếp tục bằng generation ID cũ |
| Đọc lịch sử Omni | Prompt, clip và quyết định cũ còn nguyên |
| Ghép clip MAGI-2 với clip cũ | Phase 11 dùng bộ dựng và profile hiện có |
| Kiểm phạm vi thay đổi | Không sửa view, CSS, JavaScript, route, controller hoặc database schema |

Lượt thử thật đề xuất gồm hai shot: một shot dưới 2 giây và một shot trên 2 giây. Nếu mỗi lượt sinh 4 giây, dự toán tổng **0,64 USD**, chưa gồm chi phí viết prompt. Chỉ chạy sau khi bạn duyệt khoản thử này.

**Điều kiện hoàn thành:** MAGI-2 dùng được từ ô Model hiện tại; nhận đúng video 3D và ảnh đã chọn; xử lý đúng thời lượng; không gửi trùng; kết quả xem và duyệt được; Phase 11 dựng được clip đã duyệt; lịch sử và các model cũ hoạt động bình thường. Chất lượng bám hành động, camera và ngoại hình phải được kiểm trên lượt thử thật.

Đây là bản đặc tả để bạn xem và giao dev thực hiện; tôi chưa sửa code hoặc gửi tác vụ tính phí.

## 6 điều khoản làm rõ (ưu tiên khi câu chữ phía trên còn mơ hồ)

**Có thể dùng bản trên để giao dev triển khai. Tôi chắc về hướng tích hợp dựa trên code đã kiểm tra, nhưng chưa thể bảo đảm chất lượng video trước lượt thử thật.**

Để dev không phải tự suy diễn, cần hợp nhất thêm **6 điều khoản dưới đây** vào bản final. Đây là phần làm rõ yêu cầu, không mở rộng phạm vi.

**1. Hiểu chính xác giới hạn “không thay đổi giao diện và cấu trúc code”**

Chốt như sau:

- Không sửa Blade, CSS, JavaScript, route và controller.
- Không thêm màn hình, nút, modal hoặc trường nhập.
- MAGI-2 chỉ xuất hiện như một lựa chọn trong ô Model đang có.
- Giữ nguyên database, queue, trạng thái render và luồng duyệt clip.
- Chỉ bổ sung nhánh MAGI-2 trong các class hiện có.
- Cho phép thêm **một client provider** trong thư mục `app/Video/Media` hiện tại, cùng các file hợp đồng, cấu hình và kiểm thử cần thiết.
- Không refactor những phần không liên quan.

Dev phải trình danh sách file dự kiến sửa trước khi thực hiện. Nếu phát hiện cần đổi giao diện hoặc cấu trúc ngoài phạm vi này, phải báo rõ nguyên nhân, không tự mở rộng.

**2. Chốt một hợp đồng gửi MAGI-2 duy nhất**

Dùng thống nhất:

| Thuộc tính | Giá trị |
|---|---|
| Provider nội bộ | `sand` |
| Model nội bộ | `sand:magi-2` |
| Model gửi Sand | `magi-2` |
| Method nội bộ | `sandGenerations` |
| Payload version | `sand-magi2-reference-to-video-v1` |
| Đầu vào Phase 10 | `video_3d` |
| Chế độ sinh | `reference_to_video` |

Request phải ghim video gốc, file chuẩn bị, ảnh, prompt đã duyệt, thời lượng, tỷ lệ khung, âm thanh và các tùy chọn gửi.

Thay bất kỳ đầu vào nào có ảnh hưởng đến video thì bản duyệt trước không được tự động dùng cho cấu hình mới. Các định dạng lịch sử vẫn được đọc nguyên trạng.

**3. Không được hiểu phần đệm là sửa nội dung shot**

Đây là ràng buộc bắt buộc:

- Thời lượng nội dung lấy từ kế hoạch đã duyệt.
- File tham chiếu gốc thiếu hành động hoặc không khớp nguồn thì báo lỗi.
- Chỉ đệm bằng cách giữ trạng thái cuối sau đoạn chuyển động hợp lệ.
- Không đệm phía trước khi hành động nguồn bắt đầu ở 0.
- Không đổi tốc độ, tự thêm hành động hoặc chuyển động camera.
- `used` giữ nguyên theo kế hoạch; không đổi thành thời lượng MAGI-2 sinh.

Ví dụ shot 900 ms: hành động vẫn ở **0–900 ms**; phần còn lại của video 4 giây giữ trạng thái cuối. Không được kéo hành động 900 ms thành 4 giây.

Ngưỡng 80 ms trong bản trước là **ngưỡng kiểm kỹ thuật ban đầu của ứng dụng**, không phải cam kết của Sand. Phải đo thời lượng luồng hình thực tế; nếu không đạt, điều tra và báo lỗi, không tự tăng ngưỡng để cho qua.

**4. Làm rõ bước nâng cấp Phase 10 cho dự án cũ**

Cụm “ngoại lệ nâng cấp Phase 10” trong bản trước **không có nghĩa bỏ qua kiểm tra release**.

Dev chỉ được bổ sung khả năng nâng cấp khi chứng minh:

- Phase 2–9 và Phase 11 giữ nguyên hợp đồng.
- Không có lượt liên quan đang chạy.
- Video 3D, ảnh, clip và quyết định đã duyệt còn nguyên.
- Các lượt cũ vẫn đọc được theo hợp đồng đã ghim.
- Chỉ lượt mới dùng hợp đồng có MAGI-2.

Không sửa trực tiếp release pin bằng SQL, không xóa dữ liệu để vượt kiểm tra, không bắt dự án chạy lại các phase nguồn.

**5. Phân biệt lỗi trước và sau khi tạo tác vụ**

Dev phải xử lý riêng:

| Tình huống | Hành vi |
|---|---|
| Chuẩn bị hoặc upload lỗi | Báo lỗi; chưa coi là đã tạo video |
| Có generation ID | Lưu ID, tiếp tục theo dõi đúng tác vụ |
| Gửi tạo tác vụ nhưng mất phản hồi | Giữ trạng thái chưa xác định, không tự gửi lại |
| Tải kết quả lỗi | Thử tải lại từ tác vụ đã có |
| Provider sinh thành công | Kiểm file rồi đưa vào danh sách ứng viên |

Dự toán phải tính theo thời lượng yêu cầu sinh, không theo đoạn phim giữ lại. Dự toán không được ghi thành chi phí thực tế đã xác nhận.

**6. Chốt rõ bằng chứng hoàn thành**

Dev phải bàn giao:

- Danh sách file đã thay đổi và giải thích từng thay đổi.
- Kết quả kiểm thử MAGI-2 và hồi quy Omni/Veo.
- Một request mẫu đã che thông tin nhạy cảm.
- Bằng chứng không tạo trùng tác vụ khi bấm lặp hoặc gặp timeout.
- Kết quả đo file MAGI-2 và kết quả dựng bằng Phase 11 hiện có.
- Xác nhận không thay giao diện, route hoặc database schema.

Lượt API thật chỉ chạy sau khi bạn duyệt chi phí. Video nhận về vẫn phải được xem và duyệt qua luồng hiện tại; tích hợp thành công không đồng nghĩa MAGI-2 chắc chắn tái hiện đúng mọi chi tiết cơ khí.

**Chốt sử dụng: bản final 12 mục trước, kèm 6 điều khoản làm rõ này. Các điểm tương ứng ở đây được ưu tiên nếu câu chữ trước đó còn mơ hồ. Không cần bổ sung thêm tính năng ngoài phạm vi để bắt đầu triển khai.**

## Danh sách file chốt (bước 12.1)

Không sửa Blade, CSS, JavaScript, route, controller, migration, queue hay trạng thái render.

| File | Thay đổi |
|---|---|
| `config/video.php` | Khối `sand` (tên biến môi trường của key, base URL, timeout, poll 20 s lệch nhịp, host tải, luật video tham chiếu và đầu ra 1080p/25 fps/80 ms); entry `sand:magi-2` trong `media_models.video.scene_clip` (`default: false`); release `moto-cinematic-3s-v26` mở rộng v25: Phase 10 thêm revision 26, input v13, schema `MotoClipPlan@3.2.0`, offer MAGI-2 trong `clip_execution.offers.ai_video.video_3d` |
| `resources/ai/providers/sand_magi2_contract_2026_12_12.json` (mới) | Hợp đồng Sand theo tài liệu chính hãng (không phải canary), có `documented.pricing.1080p_usd_per_second = 0.08` cho `estimate()` |
| `app/Video/Media/VideoModelRegistry.php` | Nhận provider `sand`, method `sandGenerations` (async), `api_version` v2; nhánh xác minh hợp đồng Sand, không dùng danh sách model Google |
| `app/Video/Media/SandMagiVideoClient.php` (mới, class duy nhất được thêm) | Upload asset → tạo generation → poll → tải file; id số lớn giữ dạng chuỗi |
| `app/Providers/AppServiceProvider.php` | Đăng ký client |
| `app/Video/Moto/MotoContract.php` | Hằng `MotoClipPlan@3.2.0`, `moto-clip-prompt-input-v13` |
| `app/Video/Moto/MotoClipPlanBuilder.php` | Capability, G, media policy, ghim `source_video` + `reference_video` của MAGI-2 |
| `app/Services/Video/MotoClipPlanService.php` | Đọc schema 3.2.0 và luật kiểm file Sand |
| `app/Services/Video/MotoClipSourceService.php` | Thiếu key → chỉ MAGI-2 "chưa dùng được" |
| `app/Services/Video/MotoClipRenderService.php` | Kiểm nguồn, chuẩn bị video G giây (artifact riêng), đóng băng request |
| `app/Video/Render/Video/SceneClipDispatchService.php` | Request payload `sand-magi2-reference-to-video-v1` |
| `app/Video/Render/Video/VideoRenderExecutionService.php` | Định tuyến theo payload version; submit/poll/download qua client Sand |
| `app/Services/Video/ClipPromptWriterService.php`, `app/Video/Moto/MotoClipPrompt.php`, `app/Video/Moto/MotoShotFilmPrompt.php` | Input v13 (model, render, `reference_video`, dòng Hold), v12 đọc nguyên trạng |
| `app/Video/Moto/MotoPipelineRelease.php` | Hằng v26 + ngoại lệ nâng Phase 10 chỉ cho MAGI-2 |
| `resources/ai/moto/releases/moto-cinematic-3s-v26/` (mới) | `phase-10-rev26.md`, `MotoClipPlan-3.2.0.schema.json` |
| `database/seeders/data/ai_phases_moto_phase_10_rev26.php` (mới) | Seed revision 26 + schema 3.2.0 |
| `tests/` (ngoài git) | Ca kiểm thử bắt buộc ở mục 12 |
