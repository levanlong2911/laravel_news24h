# Phase 10 · Tạo video từ ảnh và video 3D tham chiếu

**Bản giao dev 1.1 · 12/12/2026 · Gemini Omni 1.2 Flash và MAGI-2**

**Mục tiêu** — Người dùng chọn video 3D, ảnh và model cho một shot, viết và duyệt prompt, sau đó bấm Render để nhận MP4 chân thực và duyệt clip. Khi đổi model, hệ thống kiểm tra lại hiệu lực của prompt.

**Quyết định triển khai** — Giữ giao diện, route, controller, database, queue và quy trình duyệt. Không tự gửi thử tính phí, chuyển model, duyệt clip hay render hàng loạt.

**Thứ tự làm việc** — Viết test tái hiện và sửa hai lỗi độc lập ở §3.1–3.2 trước. Sau đó thử từng model theo §1 với tiêu chí prompt ở §2.3. Có thể thử A độc lập trước rev27. Chỉ kích hoạt thay đổi §3.3–3.4 trên dự án thật cho nhánh đã đạt cả phép thử và nghiệm thu §4. Khi chưa được duyệt chi phí, dừng ở bản xem trước và test giả lập, ghi rõ phần chưa kiểm chứng.

| Bước | Dev bàn giao | Điều kiện chuyển bước |
|---|---|---|
| 1. Thử một shot | Mẫu yêu cầu đã ẩn dữ liệu nhạy cảm, video nguồn, thông số và kết quả riêng cho mỗi model | Ghi ba kết quả riêng cho từng model gồm API nhận yêu cầu, file đạt kỹ thuật và hình ảnh đạt nội dung. |
| 2. Chốt prompt | Một bộ quy tắc chung, phần khác biệt theo cách gửi, ví dụ có timeline | Từng ảnh đúng vai trò. Camera, hành động và trạng thái tại điểm cắt đúng nguồn. |
| 3. Sửa đúng luồng | Bản sửa lỗi MAGI-2, nhánh Omni đã kiểm chứng, phiên bản hợp đồng tối thiểu cần thiết | Một model lỗi chỉ chặn shot liên quan. Luồng cũ còn đọc và chạy đúng. |
| 4. Nghiệm thu | Test tự động, số đo hiệu suất, bằng chứng so video, cách khôi phục | Đạt tiêu chí kỹ thuật và được người duyệt chấp nhận nội dung. |

### Phạm vi và nguyên tắc giữ code gọn

- Mục tiêu dùng chung cho mọi dự án cung cấp đủ dữ liệu. Đợt này tích hợp vào workflow đang chạy `harley_custom_v1`. [Cấu hình clip](../../config/video.php) hiện mới khai báo workflow này. Category khác cần ánh xạ nguồn và kiểm thử riêng trước khi công bố hỗ trợ.
- Dùng chung đầu vào gồm video, ảnh có thứ tự và vai trò, prompt, tỷ lệ, độ phân giải, thời lượng, âm thanh và nhận dạng phiên bản. Bộ gửi API không tự đọc mã xe, linh kiện hoặc luật riêng của category. Không viết nhánh theo mã project, shot, part hay nhân vật.
- **Dự kiến 0 class nghiệp vụ mới.** Mở rộng method hiện có hoặc thêm method nhỏ cùng trách nhiệm. Chỉ tách class nếu có hai nơi thực sự phải lặp cùng thuật toán hoặc không thể dùng lại mà tạo phụ thuộc vòng. Ghi lý do và phần code trùng được loại bỏ trong bản bàn giao.
- Không thêm thư viện, hệ thống chấm điểm, màn hình so sánh, bảng dữ liệu, queue riêng hay bộ FFmpeg thứ hai. Không sửa Phase 1–9 để làm phép thử. Bảy shot 3D lỗi được xử lý ở công việc riêng.
- Thay đổi hợp đồng phải có phiên bản. Giữ file đã phát hành, prompt cũ, request đã ghim, video gốc và dữ liệu duyệt. Không áp dụng thay đổi ngầm cho dự án khác.

## 1. Kiểm chứng hai model trên cùng nguồn

### 1.1. Mốc đối chiếu trước khi sửa

Kết quả đọc cục bộ của dự án `a35cf7dc`, Phase 10 rev26, `MotoClipPlan@3.2.0`. Dữ liệu dưới đây chỉ dùng làm ca kiểm thử.

| Nhóm | Hiện trạng | Hành động |
|---|---|---|
| SC01_SH01, SC01_SH02, SC02_SH01 | Có prompt, lớp `performance` của 3D trượt | Giữ lịch sử. Chặn dùng nguồn lỗi cho lượt gửi mới. |
| SC02_SH02, SC03_SH01, SC04_SH01, SC04_SH02 | Chưa có prompt, `performance` trượt | Sửa nguồn trước khi dùng AI viết prompt hoặc render. |
| SC05_SH01, SC05_SH02, SC05_SH03 | Qua bốn lớp tự động, chưa có prompt. SH03 có cảnh báo | Xem nguồn, chọn SH01 làm ca đầu. SH02 kiểm chuyển tiếp. |

Tổng cộng 10 shot, 16 giây, đang chọn Omni `video_edit` 720p. Cấu hình cục bộ chưa có khóa Sand khả dụng. Chưa có bằng chứng hai model đã tạo thành công clip theo phương án mới.

### 1.2. Chuẩn bị SC05_SH01

1. Đọc bằng [MotoClipPlanService::preview()](../../app/Services/Video/MotoClipPlanService.php) và [MotoClipSourceService](../../app/Services/Video/MotoClipSourceService.php). Đối chiếu shot, kế hoạch và mô hình 3D đã duyệt, video đang chọn, báo cáo và hash. Không đổi lựa chọn đã lưu chỉ để thử.
2. Xem MP4 gốc `c8fd6f60…`. Mốc đã đo là 1.400 ms, H.264, 1080 × 1920, 30 fps, 42 khung. Một xe, một người ngồi lái, xe nghiêng qua cua, cảnh rộng góc thấp, camera pan phải 30° đều. Xe còn chạy khi cắt. Kế hoạch 3D tính khoảng 2,52 m/s ở cuối SH01 và đầu SH02.
3. Đúng bốn ảnh theo thứ tự hiện tại. Ảnh 1 nhận diện xe, ảnh 2 hình học chi tiết, ảnh 3 môi trường và ánh sáng, ảnh 4 ngoại hình người lái. Kiểm tra lại ID, thứ tự, hash, định dạng, dung lượng thực gửi. Không tự xóa ảnh, đảo nhãn hay ghép nhiều ảnh thành bảng.
4. Trước mọi lượt có phí, xem trước cục bộ và duyệt riêng từng lượt. Ghi model, chế độ, video nguồn và bản gửi, ảnh theo thứ tự, prompt, T/R/G (§2.2), đoạn dùng, âm thanh, chi phí dự kiến và mã băm. Kiểm lại ngay trước khi gửi. Dữ liệu thay đổi thì dừng để duyệt lại.

### 1.3. Chỉ hai lượt thử chính

| Thông số | A · Gemini Omni 1.2 Flash | B · MAGI-2 |
|---|---|---|
| Mục đích | Kiểm chứng tạo mới từ video + ảnh bằng task tường minh | Kiểm chứng luồng Sand đang có với cùng nội dung và ảnh |
| Video tham chiếu | MP4 gốc 1,4 giây | Bản 4 giây theo code hiện tại, giữ 2,6 giây cuối |
| Ảnh | Cùng bốn ảnh theo thứ tự trên | Cùng bốn ảnh theo thứ tự trên |
| Yêu cầu đầu ra | 3 giây, 720p, 9:16 | 4 giây, 1080p, 9:16 |
| Đưa vào phim | Từ 0 đến trước 1.400 ms | Từ 0 đến trước 1.400 ms |
| Ước tính phần video | Khoảng 0,21 USD | Khoảng 0,32 USD |

Hai lượt khoảng **0,53 USD tiền video** theo [giá Google](https://ai.google.dev/gemini-api/docs/pricing#gemini-omni-1.2-flash) và [giá Sand](https://platform.sand.ai/docs/model-pricing/). Tách phí đầu vào Google, văn bản, viết prompt và các lần thử thêm. Hai độ phân giải khác nhau nên đánh giá chuyển động và bố cục trước, tránh kết luận chất lượng chi tiết từ độ nét.

**A · Omni.** [VideoProbeOmni](../../app/Console/Commands/VideoProbeOmni.php) hiện chưa nhận MP4 tham chiếu. Dùng lại lệnh này và [GeminiOmniVideoClient](../../app/Video/Media/GeminiOmniVideoClient.php). Không tạo client thử riêng.

- Đề xuất thêm duy nhất `--shot` cho ca này. Dùng cùng `--project`, `--group=scene_clip`, model tường minh, `--task=reference_to_video`, `--duration=3`, `--resolution=720p`, `--aspect=9:16` và `--prompt-file`. Tra đúng video và thứ tự ảnh đã chọn của shot. Nếu truyền `--artifact` thì danh sách phải khớp. Từ chối kết hợp với `--frame-from` hoặc `--extend-from`. Không đổi mặc định của lệnh cũ.
- Với nhánh mới, băm SHA-256 bản mô tả có thứ tự cố định gồm project, shot, render, hash báo cáo, MP4 gốc và bản gửi, ID/vai trò/hash từng ảnh thực gửi, prompt nguyên văn, model, task, T/R/G, tỷ lệ, độ phân giải, âm thanh và phiên bản cách gửi. Dùng mã này cho `--expect`, khóa và kiểm trùng. URI tạm chỉ có sau upload nên loại khỏi mã duyệt. Mặc định không upload. Chỉ sau khi `--send --expect=<sha256>` khớp mới upload, đối chiếu tài nguyên với bản duyệt trước khi tạo tác vụ. Giữ cách băm cũ cho các lệnh khác.

- Dùng `gemini-omni-1.2-flash` qua `interactions`. Một phần `video` qua Files API khi file ở trạng thái `ACTIVE`, bốn phần `image` và một phần `text`. Dùng `response_format.duration="3s"`, `aspect_ratio="9:16"`, `resolution="720p"` và cơ chế tải file sẵn có.
- Lượt A chủ đích gửi `generation_config.video_config.task="reference_to_video"` để kiểm chứng yêu cầu cụ thể. [Google khuyến nghị suy luận từ lời nhắc trước](https://ai.google.dev/gemini-api/docs/omni#tasks-parameter) và cảnh báo ép task có thể hạn chế tổ hợp đầu vào. Đây là phép thử có chủ đích. Không coi mẫu này đã được Google chấp nhận cho bốn ảnh của dự án.
- Nếu API từ chối, giữ mã lỗi và trường gây lỗi đã làm sạch. Không đổi task rồi tự gửi lại. Lượt không task hoặc Video Edit prompt ngắn chỉ dùng đối chứng khi được duyệt riêng. Kết quả đối chứng không xác nhận task tường minh đã thành công.

**B · MAGI-2.** Dùng bản sao dữ liệu thử tách biệt, giữ lựa chọn và lịch sử dự án gốc. Chọn Sand trên bản thử. `prompt-approve` nhận `stage_id`, không nhận văn bản tự dán. Dùng stage hợp lệ, đối chiếu §2.3 và duyệt đúng prompt thực gửi. Nếu cần gọi AI viết prompt, xin duyệt riêng chi phí đó. Nếu rev26 buộc dừng xe sớm, thử quy tắc §2 trên revision riêng trong môi trường thử, tạo và duyệt lại prompt trước khi render B. Không ghi đè stage. Không ghi khóa, URI tạm hoặc token vào hồ sơ bàn giao. Thiếu khóa hoặc quyền dùng model thì ghi “chưa thử thật”, vẫn kiểm A độc lập. Dùng [SandMagiVideoClient](../../app/Video/Media/SandMagiVideoClient.php) và [VideoRenderExecutionService](../../app/Video/Render/Video/VideoRenderExecutionService.php).

- Upload từng tài nguyên đúng một lần cho lượt bình thường. `POST /v2/generations` nhận `parts` gồm một `text`, một `reference_video` và các `reference_image` theo đúng thứ tự. `assetId` là chuỗi chữ số chính xác. Không thêm `role` của ứng dụng vào API.
- Dùng `duration=4`, `aspectRatio="9:16"`, `resolution="1080p"`, `enhancePrompt=false`. `generateAudio` theo policy, hiện `allow_silent` gửi `false`. Lưu generation ID, truy vấn tiến độ và tải MP4 bằng cơ chế cũ.
- Với cả hai model, mất phản hồi sau khi gửi thì kiểm bản ghi đã gửi. Có ID thì chỉ truy vấn trạng thái hoặc tải lại file. Nếu chưa rõ tác vụ đã tạo chưa, dừng và đối soát, không tự gửi lại. Với Sand, kiểm cả `details.generation_id` theo [hướng dẫn xử lý của Sand](https://platform.sand.ai/docs/create-generation/).

### 1.4. Cách ra quyết định

- **Đạt** khi API chấp nhận tổ hợp, trả file đúng kỹ thuật và người xem xác nhận camera, diễn biến cùng ngoại hình bám nguồn trong đoạn sử dụng. Bàn giao mẫu request đã ẩn thông tin nhạy cảm, ID lượt thử, thông số file và nhận xét từng tiêu chí ở bước 4.
- **Có MP4 nhưng sai nội dung** thì xác định sai từ nguồn, mô tả hay cách model xử lý thời lượng. Mỗi lần thử bổ sung chỉ thay một yếu tố. Không tự chạy chín shot còn lại.
- **Chỉ một model đạt** thì chỉ bật tổ hợp đã đạt cho dự án thử. Ví dụ, kết quả A ở 720p chưa xác nhận 1080p. Giữ model mặc định. Không coi một shot đạt là bằng chứng cho cả phim hay mọi category.
- **Không model nào đạt** thì giữ nguyên luồng hiện tại và dừng tích hợp mới. Vẫn hoàn thành sửa lỗi độc lập về schema và chặn nguồn lỗi. Không cần chờ API để viết test cục bộ cho hai lỗi này.

## 2. Viết prompt ngắn, giữ đúng nội dung và camera

### 2.1. Một nguồn dữ liệu cho người viết prompt và bộ gửi API

Dùng [ClipPromptWriterService](../../app/Services/Video/ClipPromptWriterService.php), [MotoShotFilmPrompt](../../app/Video/Moto/MotoShotFilmPrompt.php) và [MotoClipPrompt](../../app/Video/Moto/MotoClipPrompt.php). Lấy cùng lựa chọn đã được [MotoClipPlanBuilder](../../app/Video/Moto/MotoClipPlanBuilder.php) xác định. Tránh tự suy ra cách gửi theo tên provider ở nhiều nơi. Người viết prompt dùng dữ liệu shot, ảnh và thông tin đã kiểm về video. Chỉ kết luận chi tiết nào thực sự thấy trong MP4 sau khi xem nguồn. Phải kiểm riêng việc đính kèm MP4 ở request render.

| Nguồn | Nội dung lấy từ nguồn | Khi có xung đột |
|---|---|---|
| Kịch bản, shot đã duyệt | Việc phải làm, ai xuất hiện, số lượng, trạng thái, kết quả, khoảng thời gian và continuity | Chặn nếu thiếu hành động hoặc kết quả bắt buộc. Không tự thêm đoạn kết. |
| Video 3D đã kiểm | Bố cục, vị trí tương đối, tiếp xúc, nhịp, hướng và đường máy đã thể hiện | Nếu video sai nội dung shot, yêu cầu sửa nguồn. Không hứa trong prompt rằng phần bị che đã thấy rõ. |
| Từng ảnh đã chọn | Nhận diện, hình học, vật liệu, trang phục, ánh sáng theo `kind`, `role`, `target` | Không lấy góc máy, tư thế, nền studio, lưới ảnh hoặc trạng thái lắp ráp sai thời điểm. |

1. Viết một prompt tiếng Anh cho một shot liên tục. Nêu mục đích tạo cảnh mới, phần lấy từ video và vai trò từng ảnh theo đúng nhãn `Image N`. Chỉ mô tả những gì thấy trong khung. Không dùng ID nội bộ, ký hiệu điều khiển của Playground hoặc mô tả hình khối thô như ngoại hình cần giữ.
2. Giữ số dòng, thứ tự và mốc `Camera`, `Action` theo dữ liệu gốc. Mỗi đoạn camera giữ kỹ thuật, hướng, chủ thể, biên độ, diễn biến và kiểu kết thúc. Không tự cho dừng khi `join=cut`. Giữ hiệu ứng máy có trong nguồn đúng khoảng thời gian.
3. Dùng `phase` và `completes` của hành động. Với `start` hoặc `continue` còn dở, mô tả đúng phần đang diễn. Chỉ mô tả hoàn tất khi nguồn xác nhận, kể cả hành động trọn trong một shot. Không diễn lại việc đã làm trước đó. Giữ cửa sổ `results[].at_ms–until_ms` khi có.
4. Giữ quy tắc `Sound design` và cờ âm thanh theo hợp đồng đang dùng. Không tùy ý thêm nhạc, lời thoại hoặc nguồn âm. PHP kiểm tra cấu trúc, mốc thời gian và liên kết nguồn. Việc kiểm tra hình ảnh đầu ra do người duyệt thực hiện.

### 2.2. Xử lý thời lượng và điểm cắt

Dùng **T** cho độ dài nội dung đã duyệt, **R** cho độ dài kế hoạch của video tham chiếu thực gửi và **G** cho độ dài MP4 yêu cầu tạo. Tính bằng mili giây, chỉ đổi đơn vị lúc gọi API. Đo file bằng ffprobe và so với giá trị tương ứng theo dung sai của policy. Dung sai không cho phép vượt giới hạn cứng của nhà cung cấp.

- `content_duration_ms = used.duration_ms = T`, `used.start_ms = 0`. Đối chiếu MP4 gốc với T theo sai số đang áp dụng. `render.duration_ms = G`. Trường `execution.source_duration_ms` trong input người viết prompt đang mang G.
- `reference_video.duration_ms = R`, `motion` từ 0 đến T, `hold_ms = R − T`. Yêu cầu `0 < T ≤ R` và `T ≤ G`. Chỉ đệm khi cần cho bản tham chiếu. G lớn hơn T chưa đủ để sinh `Hold`.
- **Omni ở 720p trong đợt đầu** dùng video gốc đủ chuyển động, R = T, G = 3.000 ms theo registry hiện tại. Không chạy FFmpeg để đệm cho đủ 3 giây. Đo file trước khi gửi. [Giới hạn Google](https://ai.google.dev/gemini-api/docs/omni#limitations) là tối đa 3 giây mỗi video tham chiếu cho trường hợp này và tối đa 6 ảnh. Vượt giới hạn thì chặn riêng lựa chọn, không cắt mất hành động.
- **MAGI-2 hiện tại** giữ R = G. Chọn số giây nguyên nhỏ nhất được registry cho phép và đủ T, từ 4 đến 30 giây. Dùng lại `referenceVideo()`, `referenceVideoArguments()`, `keptReference()`. [Sand quy định](https://platform.sand.ai/docs/create-generation/) mỗi video tham chiếu từ 2 đến 30 giây, tối đa 10 ảnh. Đợt này chỉ dùng một video và tối thiểu một ảnh cho mỗi model.
- **Khi còn chuyển động tại điểm cắt**, đánh giá xem xe hay camera có chậm bất thường trước T hay không. Nếu B sai ở đây, mới đề nghị phép thử riêng với R = max(T, 2.000 ms), G giữ nguyên. Khi đó phải kiểm lại giới hạn, timing, hash và điều kiện R = G của `freezeSandRequest()`. Không bỏ điều kiện này trong production khi chưa có bằng chứng.
- Lưu đầy đủ MP4 gốc mà API trả về. Timeline phim dùng đoạn `[0, T)`. Giữ nguyên phần ngoài đoạn sử dụng trong file tải về. Không tăng tốc, nội suy, lặp hành động hay cắt ngắn file gốc để che lệch thời gian.

### 2.3. Mẫu thử cho SC05_SH01

Mẫu dùng chung để soát hai prompt. Trước khi gửi, đối chiếu lại ảnh, trạng thái động cơ và chính sách âm thanh. Ghi khác biệt giữa prompt thực gửi A và B, kể cả khi cùng ý nghĩa. Chưa có kết quả render từ mẫu này.

```text
Generate one continuous photoreal live-action shot, vertical 9:16.
For the first 1.4 seconds, follow the reference video's framing,
rider position, lean, path through the curve and camera timing.

Image 1 defines the single motorcycle's identity. Image 2 defines
its visible part shapes and finishes. Image 3 supplies the dry road,
ridge and low sunlight. Image 4 defines the single rider's appearance
and clothing. Keep the low, wide composition of the video throughout.

Camera [0.0–1.4s]: Pan 30 degrees right at a steady rate, following the motorcycle through the open arc. The pan is still in progress at the 1.4-second cut point.

Action [0.0–1.4s]: The seated rider leans with the motorcycle through the curve. The wheels keep turning. At 1.4 seconds the motorcycle is still moving mid-arc with the rider seated.
```

**Omni** — Thêm câu sau vào cuối dòng Action. Giữ nguyên mốc 1,4 giây của shot. Với R = T, không thêm `Hold`.

> After 1.4 seconds, continue the same smooth motion and camera pan without introducing a new event or angle.

**MAGI-2** — Bản 4 giây thêm dòng sau ngay sau phần Action.

```text
Hold [1.4–4.0s]: Hold the last frame after the cut point, preserving the rider's mid-turn pose. Keep the motorcycle moving right up to 1.4 seconds.
```

Cuối prompt dùng dòng âm thanh theo nguồn và policy, ví dụ khi trạng thái máy cho phép.

```text
Sound design: Tyres hum on dry asphalt. The V-twin note rises smoothly through the arc with the belt drive, then eases. No music. No dialogue.
```

**Đầu ra bước 2** — Đúng nhãn ảnh, timeline và trạng thái tại điểm cắt. Trong bản kế tiếp của [prompt rev26](../../resources/ai/moto/releases/moto-cinematic-3s-v26/phase-10-rev26.md), sửa đồng thời quy tắc bắt mọi hành động hoàn tất và quy tắc giữ hình đến cuối video. Rà cả hướng dẫn viết từng dòng Camera, Action và Hold để tránh lệnh mâu thuẫn. Giữ `MotoClipPrompt@1.0.1` khi cấu trúc trả về không đổi.

## 3. Tích hợp thay đổi nhỏ nhất cần thiết

### 3.1. Sửa lỗi độc lập khi thiếu khóa Sand

**Tái hiện** — Dùng test dựng kế hoạch nhiều shot với thiết lập đã lưu của một shot là `sand:magi-2`, `1080p`, T = 1.400 ms. Cho registry báo model chưa có khóa. Không sửa `.env` hay dữ liệu người dùng.

Trong `MotoClipPlanBuilder::capability()`, nhánh `model_unavailable` trả sớm khi thời lượng còn `null`. `executionClip()` ép giá trị này thành 0. Schema yêu cầu số dương, dẫn tới lỗi `/clips/7/reference_video/duration_ms` trên bộ dữ liệu hiện tại. [Schema 3.2.0](../../resources/ai/moto/releases/moto-cinematic-3s-v26/MotoClipPlan-3.2.0.schema.json) vẫn yêu cầu `reference_video` khi đã xác định `sandGenerations`.

**Cách sửa** — Trong `capability()`, với lựa chọn hợp lệ, kiểm độ phân giải và gọi `sourceDuration()` trước khi trả `model_unavailable` cho trường hợp registry báo thiếu khóa. Không gán cứng bốn giây, ép `null` thành 0 hay nới `positive_ms`. Kiểm cả kế hoạch qua schema.

**Trường hợp không xác định được G** — Nếu độ phân giải sai hoặc T vượt mọi thời lượng hỗ trợ, trả lý do chặn tương ứng. Trong bản kế hoạch bị chặn 3.2.0, để `render.transport`, `adapter` và `duration_ms` là `null`, bỏ `reference_video`. Với `video_3d` vẫn có khóa `source_video` theo schema, nhận `null` khi thiếu nguồn. Nếu có nguồn, giữ cách ghi `send_as=source_video` của nhánh chưa xác định transport. Tuyệt đối không gửi hoặc chuyển sang Edit. Kiểm cả các nhánh trả sớm, không chỉ ca thiếu khóa.

**Đạt khi** — Ca trên có G = R = 4.000 ms, giữ 2.600 ms, một shot báo thiếu khóa, cả danh sách vẫn xem được, Omni vẫn dùng được, số request Sand bằng 0. Khi mô phỏng cấu hình khả dụng với dữ liệu hiện nay, shot chuyển sang `prompt_missing` và kế hoạch vẫn đạt schema.

### 3.2. Chặn đúng nguồn trượt mà không chạy lại bộ dựng

- Dùng [MotoClipVideo3DService::reference(), stillHolds(), refusal()](../../app/Services/Video/MotoClipVideo3DService.php). Đối chiếu project, shot, render, duyệt, kế hoạch, mô hình, MP4 và hash. Lấy `kind=shot_report` trong `artifact_manifest.artifacts` của chính lượt xuất đó và xác minh SHA-256. Không lấy báo cáo mới nhất theo mã shot.
- Dùng cùng tiêu chuẩn như [Video3DBatchService](../../app/Services/Video/Video3DBatchService.php) và [Video3DShotService::contentOf()](../../app/Services/Video/Video3DShotService.php). `reportLayer()` hiện là private. Nếu cần dùng chung, tách phép đánh giá báo cáo không làm thay đổi dữ liệu vào một method dùng chung trong code sẵn có. Không gọi lại quá trình dựng batch, không dùng reflection trong production.
- Với nguồn diễn đầy đủ, yêu cầu `data`, `executable`, `performance` và `file` đạt. Xét lỗi từ `samples`, `content.ok=false` và chẩn đoán của kế hoạch. Thiếu `content` thì đọc từng lớp. Thiếu riêng lớp `file` trong báo cáo cũ thì dùng phép kiểm file thực như batch. Không coi thiếu bằng chứng là đạt.
- Dùng mã `blocked` hiện có cho thiếu nguồn, hết hiệu lực, sai file. Với báo cáo thiếu, sai hoặc nội dung trượt, dùng `motion_reference_invalid`, ghi shot, lớp và lý do trong `message`. Giữ file chẩn đoán. Cảnh báo đơn thuần không chặn. `layout_only` giữ xác nhận riêng, không tính là đã diễn đủ hành động.
- Áp dụng cho mọi lượt tính phí mới dùng `video_3d`, kể cả prompt cũ đã duyệt. Kiểm trước lúc viết prompt, khi lập yêu cầu và trên nguồn đã ghim ngay trước lúc worker gửi. Kiểm nghiêm cho đúng shot, không chạy lại mô phỏng hoặc đọc lại cả phim. Không áp quy tắc này để chặn truy vấn trạng thái hay tải file của job đã gửi.

### 3.3. Các điểm thay đổi có điều kiện

Bảng dưới là bản đồ trách nhiệm. Chỉ sửa file có hành vi cần đổi và có test tương ứng.

| Điểm xử lý | Việc dev thực hiện |
|---|---|
| [config/video.php](../../config/video.php), [VideoModelRegistry](../../app/Video/Media/VideoModelRegistry.php) | Dùng `scene_clip`, giữ mặc định. Trong release mới, chỉ một lựa chọn cho mỗi cặp đầu vào và model. Với Omni đã đạt, thay cách gửi của `video_3d` trong release đó. Không thêm hai lựa chọn trùng nhau để rồi lấy dòng đầu. |
| [MotoClipPlanBuilder](../../app/Video/Moto/MotoClipPlanBuilder.php), [MotoClipPlanService](../../app/Services/Video/MotoClipPlanService.php) | Trong `capability()` thay điều kiện chỉ Sand nhận `reference_video` bằng bốn trường hợp bên dưới. Dùng cùng quyết định cho `executionClip()`, `executionMedia()` và bộ đọc hợp đồng. Chỉ Edit dùng T thay cho thời lượng theo registry. Preview chỉ đọc. |
| [ClipPromptWriterService](../../app/Services/Video/ClipPromptWriterService.php), [MotoClipPrompt](../../app/Video/Moto/MotoClipPrompt.php), [MotoShotFilmPrompt](../../app/Video/Moto/MotoShotFilmPrompt.php) | Trong `package()` dùng cùng `send_as` và `execution.reference_video` như kế hoạch khi gửi kèm video tham chiếu. Giữ `reference_kind`, `unperformed`, vai trò ảnh, mốc hành động. Dùng quy tắc kiểm thời gian bên dưới. |
| [MotoClipRenderService](../../app/Services/Video/MotoClipRenderService.php) | Kiểm video và ảnh đúng lựa chọn. Dùng video gốc cho Omni khi hợp lệ. Tái dùng đường chuẩn bị FFmpeg của Sand. Giữ kiểm tra thời lượng, nguồn, `imagesProblem()` và `requestSeconds()` đúng theo mode. |
| [SceneClipDispatchService](../../app/Video/Render/Video/SceneClipDispatchService.php) | Trong `freezeOmniRequest()` chọn payload theo mode đã duyệt. Chỉ edit mới bỏ thời lượng. Với Omni tham chiếu, giữ `duration_seconds=3` và `response_duration="3s"` trong ca thử. Kiểm `assertPlannedDuration()` với G, giữ T cho timeline. |
| [GeminiOmniVideoClient](../../app/Video/Media/GeminiOmniVideoClient.php) | Tái dùng logic tạo phần ảnh, text, video, Files API và nhận kết quả. Dùng một cách dựng body cho phép thử và production. Định danh đề xuất `omni-reference-video-v1` cho hợp đồng mới. Không đổi nghĩa `omni-edit-video-v1`. |
| [VideoRenderExecutionService](../../app/Video/Render/Video/VideoRenderExecutionService.php) | Nhận đúng phiên bản payload mới ở tất cả nơi chọn cách gửi Omni. Tái dùng upload và xác minh nguồn. Không để nhánh mới rơi vào đường chỉ gửi ảnh hoặc đường edit. Giữ chống gửi trùng, kiểm quyền xử lý job, khôi phục tải file cùng job. |
| [SandMagiVideoClient](../../app/Video/Media/SandMagiVideoClient.php) | Giữ nguyên khi thử nghiệm xác nhận hợp đồng sẵn có. Không tạo client thứ hai. |

Chọn nhánh theo `input_mode`, model, `offer.send` và `transport` đã ghim. Riêng `task` hoặc việc có file video chưa đủ xác định nhánh. Chặn tổ hợp không hợp lệ trước upload, giữ nguyên các chế độ ngoài bảng.

| Đầu vào và model | `render.mode` | `transport` | `offer.send` và tài nguyên | Thời lượng |
|---|---|---|---|---|
| `references` · Omni | `reference_to_video` | `interactions` | `references`, chỉ ảnh cùng prompt, 0 video | Theo registry hiện tại |
| `video_3d` · Omni bản cũ | `video_edit` | `interactions` | `source_video`, video để sửa và ảnh | Hành vi cũ, không ép duration |
| `video_3d` · Omni bản mới đã đạt | `reference_to_video` | `interactions` | `reference_video`, MP4 gốc và ảnh | R = T, G theo registry |
| `video_3d` · MAGI-2 | `reference_to_video` | `sandGenerations` | `reference_video`, bản đã chuẩn bị và ảnh | R = G theo hợp đồng hiện tại |

**Hai điểm phải dùng chung giữa kế hoạch và prompt**

1. Truyền **R** vào đối số thứ hai của `MotoClipPlanBuilder::referenceVideo()` ở cả `executionClip()` và `ClipPromptWriterService::package()`. Nếu truyền G cho A, hệ thống sẽ tự tạo 1.600 ms giữ hình sai.
2. Dùng lại `MotoClipPrompt::holdLines()` và `timingProblems()`. Khi `hold_ms=0`, hàm đầu trả mảng trống nên hàm sau bỏ qua kiểm Hold. Trong ngữ cảnh mới có video tham chiếu, đặt tường minh `timing_lines['hold'] = []` để cấm dòng thừa. Với B yêu cầu đúng `[[1400,4000]]`. Áp dụng cùng quy tắc cho `MotoClipPrompt::inputs()` và `MotoShotFilmPrompt::clip()`. Giữ cách kiểm của các bản đã ghim. Không viết thêm bộ phân tích.

### 3.4. Phiên bản và tính nhất quán

- Nếu chỉ B đạt, giữ `MotoClipPlan@3.2.0` cùng đường gửi Sand hiện có. Chỉ tạo `MotoClipPlan@3.3.0` khi tích hợp Omni mới. Trong `planSchema()`, kiểm lựa chọn `video_3d + Omni + send=reference_video` của policy trước nhánh chung `reference_video` đang trả 3.2.0. Chọn theo release, không phụ thuộc khóa API hay model đang chọn ở một shot. Giữ kiểm 3.0.0–3.2.0.
- Trong 3.3.0, ràng buộc từng tổ hợp của bảng cho `source_video.send_as`, `reference_video`, `render` và `media_policy`. Với Omni mới, ghim đúng file gốc, hash, giới hạn và dung sai. Không dùng thông số bộ xử lý FFmpeg của Sand cho video không đệm. Tách ca bị chặn ở §3.1. Không thêm trường ngoài schema đóng của bản cũ.
- Khi sửa prompt, tạo rev27 và seeder theo cơ chế hiện có. Giữ input v13 nếu `execution.render` và `execution.reference_video` biểu diễn đúng hợp đồng. Dùng phiên bản prompt/adapter đã ghim để áp quy tắc mới. Chỉ lên v14 khi thay đổi hình dạng hoặc ý nghĩa đầu vào. Không gửi cả báo cáo 3D cho AI.
- Cập nhật [MotoContract](../../app/Video/Moto/MotoContract.php), [MotoPipelineRelease](../../app/Video/Moto/MotoPipelineRelease.php), registry schema và hash đúng phiên bản thực dùng. Giữ lịch sử rev26. Thử nâng cấp Phase 10 trên dự án thử khi không có job Phase 10 đang đợi hoặc đang chạy. Không sửa bản seed cũ hoặc tự nâng toàn bộ dự án.
- Ghim từ lúc duyệt các thông tin đã có gồm shot, nguồn 3D, hash báo cáo, ảnh theo thứ tự và hash, model, mode, task, thời lượng, policy, phiên bản và hash prompt. Ghim thêm hash file thực gửi ngay khi tạo xong bản đệm. Dùng fingerprint hiện có. Thay đổi nội dung hoặc cách gửi thì lập lại kế hoạch và duyệt lại phần ảnh hưởng. Không lấy lựa chọn mới trên UI để thay dữ liệu đã ghim trong job.

## 4. Kiểm tra, đo hiệu suất và bàn giao

### 4.1. Các ca bắt buộc trước khi bật cho người dùng

Mở rộng các test hiện có trong [SandMagiPhase10Test](../../tests/Unit/SandMagiPhase10Test.php), [SandMagiVideoClientTest](../../tests/Unit/SandMagiVideoClientTest.php) và [SandMagiRenderFlowTest](../../tests/Feature/SandMagiRenderFlowTest.php). Bổ sung ca Omni vào nhóm test phù hợp. Dùng HTTP giả lập, tắt mọi request ngoài dự kiến và dùng DB test riêng. Không dùng dữ liệu thật làm điều kiện để bộ test chạy được.

| Ca | Phải chứng minh |
|---|---|
| 01. Lựa chọn Sand chưa gửi được | Thiếu khóa trả `model_unavailable` kèm G = 4.000 ms. Thử thêm độ phân giải sai và thời lượng không hỗ trợ. Mọi ca chỉ chặn đúng shot, cả plan qua schema, không gọi mạng. |
| 02. Báo cáo 3D | Trượt, thiếu, đổi hash, nhầm render hoặc lỗi ở `samples` đều chặn trước chi phí kể cả khi có prompt đã duyệt. Bốn lớp đạt nhưng thiếu `content`, hoặc chỉ có cảnh báo, vẫn dùng được. |
| 03. MP4 hoặc ảnh sai | Thiếu file, đổi hash, sai shot, chưa duyệt, thiếu ảnh hoặc vượt 6 ảnh Omni / 10 ảnh Sand đều đưa ra lý do. Không tự bớt ảnh. |
| 04. Dữ liệu worker gửi qua HTTP giả lập | Sau tích hợp, bắt body worker gửi ra và so với mẫu đã duyệt theo từng tài nguyên, bỏ qua URI/ID tạm sau khi đã đối chiếu hash. A và B có đúng 1 MP4, đủ 4 ảnh đúng thứ tự, đúng prompt, task, độ phân giải, thời lượng, âm thanh. Sai `--expect` thì 0 upload. |
| 05. Thời lượng và prompt | Thử T = 900, 1.400, 2.000, 2.400, 3.000 ms. Omni 3.000 ms hợp lệ, MP4 3.001 ms vượt giới hạn. Kiểm riêng file đo vượt giới hạn khi T vẫn hợp lệ. A thêm Hold phải trượt. B thiếu, lặp hoặc sai mốc Hold phải trượt. Khi R = T thì 0 dòng Hold. |
| 06. Thay đổi khi chờ | Đổi nguồn, ảnh hoặc hiệu lực phê duyệt trước khi worker gửi. Chặn nếu dữ liệu không còn khớp, không dùng bản thay thế âm thầm. |
| 07. Gửi lặp | Nhấp hai lần, worker nhận lại job hoặc mất phản hồi sau gửi không tạo thêm tác vụ tính phí. Đã có ID thì chỉ lấy lại trạng thái hoặc file. |
| 08. File trả về | Đúng kích thước, giải mã được, âm thanh theo policy, đủ G trong dung sai và đủ đoạn dùng. Ví dụ yêu cầu 3 giây nhưng chỉ trả 2 giây thì từ chối dù T = 1,4 giây. Giữ file đầy đủ, chỉ cắt khi ghép phim. |
| 09. Hồi quy | Kiểm cả bốn dòng bảng §3.3. Nhánh chỉ ảnh phải có 0 video. Giữ cách gửi cũ cho Edit, keyframe, Veo, Dynamic Crop và khi tắt `VIDEO_3D_ENABLED`. Chặn nguồn lỗi theo §3.2 cho mọi lượt gửi mới. |
| 10. Tính dùng chung | Dùng thêm dữ liệu thử với ID, số ảnh, thời lượng và chủ thể khác. Không cần thêm điều kiện theo ID hay viết lại client. |

### 4.2. Nghiệm thu hình ảnh

Dùng màn duyệt hiện có hoặc trích khung cục bộ bằng FFmpeg. Xem cả đoạn ở tốc độ thật. So tại cùng mốc thời gian giữa các file có fps khác nhau, lấy khung gần nhất còn nằm trong đoạn sử dụng. Với SC05_SH01 kiểm tại 0, 200, 400, 600, 800, 1.000, 1.200 ms và khung cuối trước 1.400 ms. Xem riêng phần đuôi để phát hiện model đẩy hành động ra ngoài phạm vi cắt.

| Ca thực tế | Đạt khi | Lỗi buộc dừng |
|---|---|---|
| SC05_SH01, sau đó kiểm điểm nối với SH02 | Đúng xe, người lái ngồi, nghiêng qua cua, đường và ánh sáng theo ảnh. Cảnh rộng, pan phải theo xe. Vẫn chuyển động tại điểm cắt. | Dừng sớm, đảo hướng, nhảy vị trí, đổi người hoặc xe, cắt cảnh, còn hình khối mô phỏng rõ. |
| SC01_SH01 sau khi sửa nguồn | Một bàn tay trái đeo găng, một lượt lau trong 0–1,6 giây. Thấy kết quả, camera tiến 15 cm và dừng ở 2 giây. | Thừa tay, lặp thao tác, chuyển sang toàn cảnh, tay không chạm hoặc kết quả bị che. |
| SC02_SH01 sau khi sửa nguồn | Đúng thao tác và kết quả của shot 900 ms. Thấy đúng chi tiết trong cửa sổ 600–900 ms theo nguồn đã duyệt. | Kết quả xuất hiện muộn, sai vật thể, mất chi tiết hoặc lệch tiếp xúc. |

Các ca phát sinh phí sau lượt A/B cần dự toán và phê duyệt riêng. Ưu tiên mốc bắt buộc trong dữ liệu nguồn. Với mốc chưa có dung sai, đề xuất ngưỡng xem lại là số nhỏ hơn giữa 10% T và 200 ms. Ghi mức lệch quan sát được, không suy ra tốc độ vật lý chính xác từ ảnh. Người duyệt kết luận đạt hoặc chưa đạt và ghi lý do. Không cộng điểm để bù lỗi bắt buộc.

### 4.3. Hiệu suất phải đo được

**Mốc đo trước khi sửa, 12/12/2026.** PHP CLI 8.2.35, dự án `a35cf7dc`, cùng tiến trình, một lượt làm nóng rồi 10 lần gọi `MotoClipPlanService::preview()`. Cả 10 lần trả cùng hash kế hoạch. Thời gian dưới đây tính riêng lời gọi service, không gồm khởi động Laravel, trình duyệt hay API bên ngoài.

| Chỉ số trước sửa | Kết quả |
|---|---:|
| Thời gian trung vị cho 10 shot | 3.420,1 ms |
| Khoảng thời gian thấp nhất đến cao nhất | 3.302,4–3.591,2 ms |
| Số truy vấn mỗi lần | 583 |
| Thời gian SQL cộng dồn, trung vị | 500,6 ms |
| Bộ nhớ đỉnh lớn nhất do PHP cấp phát | 102 MiB |

Một lượt đếm riêng bằng `DB::listen` cho 583 truy vấn với 141 tổ hợp câu SQL và tham số. Riêng `video_projects` có 80 lượt và 2 tổ hợp, `video_planning_stages` có 121 lượt và 32 tổ hợp. Đây là dấu hiệu đọc lặp. Cần xác minh từng nơi gọi trước khi bỏ bất kỳ truy vấn nào.

**Ưu tiên thay đổi nhỏ.** Truyền lại project, workflow và dữ liệu nguồn đã đọc trong cùng một lần preview khi cùng phiên bản và quyền truy cập. Đếm lại số lượt đọc, đo lại tổng thời gian và so nội dung trả về. SQL chỉ chiếm khoảng 15% thời gian đo, do đó nếu vẫn chậm thì đo riêng phần đọc file, băm và kiểm schema trước khi tối ưu thêm. Không cache xuyên request, bỏ kiểm tra hash hoặc dùng kết quả preview thay cho xác nhận khi gửi. Không mở đợt tái cấu trúc repository riêng.

| Chỉ tiêu | Mục tiêu bàn giao |
|---|---|
| Mở trang, xem trước, request bị chặn cục bộ | 0 cuộc gọi AI, 0 upload nhà cung cấp, 0 lần dựng lại cảnh 3D. |
| Chuẩn bị tham chiếu | 0 lần mã hóa lại khi dùng nguyên MP4. Với Sand, chỉ tạo bản cần thiết một lần và dùng lại khi hash, thông số, phiên bản bộ xử lý và manifest còn khớp. |
| Gửi render | Một thao tác được duyệt tạo tối đa một tác vụ tính phí. Đếm riêng upload, tạo, polling và tải xuống. |
| Truy cập dữ liệu | Giảm số lần đọc trùng đã xác minh, giữ kết quả đúng. Với cùng bộ dữ liệu và nhánh cũ, không tăng quá 583 truy vấn mỗi lần preview. Không thêm truy vấn theo từng ảnh chỉ để dựng nhãn. |
| Độ trễ và bộ nhớ | Trên cùng máy, DB và 10 shot, làm nóng 1 lần rồi đo 10 lần `preview()` trước và sau. Báo trung vị, số truy vấn và bộ nhớ đỉnh. Nếu trung vị chậm hơn 10% thì tìm nguyên nhân, đo lại và giải trình trước khi bật. Đây là ngưỡng rà soát đề xuất. |

### 4.4. Kích hoạt và khôi phục

1. Lập một dòng cho từng lượt với model, mã băm đã duyệt, ID tác vụ, chi phí, T/R/G, thời lượng đo được, kết luận API, file và hình ảnh. Chưa chạy thật thì ghi “chưa kiểm chứng”. Test giả lập kiểm cách gửi, người xem xác nhận nội dung.
2. Đăng ký revision, schema và release mới khi cần. Xác minh không đổi các phase khác. Dùng cơ chế nâng cấp hiện có cho một dự án thử và kiểm lại preview trước khi cho phép phát sinh chi phí.
3. Nếu gặp lỗi, ngừng tạo lượt mới cho nhánh bị ảnh hưởng. Khôi phục cấu hình hoặc phiên bản tương thích đã diễn tập, giữ bộ đọc phiên bản đã ghim và các bản duyệt. Không hạ phiên bản dữ liệu bằng tay. Tiếp tục theo dõi job đã có ID. Giữ lịch sử và MP4 để điều tra.
4. Chỉ mở rộng cho các dự án Moto tương thích sau hồi quy. Muốn công bố hỗ trợ đa category cần có ít nhất một workflow ngoài Moto cung cấp đúng nguồn và được nghiệm thu qua cùng bộ gửi.

**Phiếu giao lại cho người duyệt**

- [ ] Danh sách file thực sự thay đổi, lý do, class đã dùng lại và lý do nếu phải tạo class mới.
- [ ] Test trước và sau, gồm ca thiếu khóa Sand và ca video trượt nội dung nhưng đã có prompt.
- [ ] Mỗi model có bản xem trước yêu cầu đã làm sạch, bằng chứng video và ảnh thực gửi, file gốc trả về, đoạn dùng trong phim và nhận xét hình ảnh.
- [ ] Có số đo hiệu suất, chi phí thực, bằng chứng không tạo tác vụ trùng và hướng khôi phục đã thử.
- [ ] Ghi rõ phần đã đạt, phần chưa kiểm chứng và dự án được kích hoạt. Không báo hoàn thành cả hai model khi chỉ một nhánh đạt.

**Tài liệu liên quan** — [Đặc tả MAGI-2 hiện tại của dự án](moto-phase10-magi2-reference-to-video.md) · [Google Interactions API](https://ai.google.dev/api/interactions-api) · [Google Omni](https://ai.google.dev/gemini-api/docs/omni) · [Sand Native API](https://platform.sand.ai/docs/create-generation/) · [MAGI-2 Prompt Guide](https://sand.ai/resource/magi-2-prompt-guide/)
