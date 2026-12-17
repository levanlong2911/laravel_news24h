# FINAL 1.4.1 · Từ kế hoạch shot đã duyệt đến video tham chiếu 3D

**Ngày 14/12/2026 · Đặc tả bàn giao cho dev và QA · Chưa nghiệm thu triển khai**

Bản này hợp nhất 16 bước của FINAL 1.4 và 8 điều khoản bổ sung của FINAL 1.4.1. Khi có khác biệt, áp dụng quyết định trong bản hợp nhất này. [FINAL 1.3](phase7-camera-rev31-final-1.3.md) lưu các mốc điều tra, ca đối chứng và hướng dẫn vận hành trước đó. [Đặc tả Phase 10](phase10-image-video-reference-final.md) quy định chi tiết hợp đồng ảnh và video tham chiếu.

**Mục tiêu** — Từ cùng một shot đã duyệt, dựng đúng người, vật, hành động, thời gian, trạng thái và camera. Với từng yêu cầu bắt buộc, dev phải chỉ được trường nguồn, chỉ dẫn thực thi, phép kiểm và bằng chứng trên hình. Nếu một mắt xích còn thiếu, báo đúng chỗ thiếu và giữ trạng thái chưa đạt.

| Đọc nhanh | Dùng khi |
|---|---|
| [Phạm vi và mốc gốc](#pham-vi) | Xác định dữ liệu được dùng và phần được phép thay đổi |
| [Tám điều khoản và thứ tự giao việc](#giao-viec) | Chia đợt, chọn việc cần làm trước |
| [Bước 1–4 · Nguồn và ngữ nghĩa](#nguon) | Truy vết từ Phase 7 đến yêu cầu thực thi |
| [Bước 5–8 · Tài nguyên và chuyển động](#chuyen-dong) | Sửa trạng thái, hai tay, tiếp xúc và tư thế |
| [Bước 9–12 · Bố cục, camera và kiểm hình](#camera) | Xác định nguyên nhân che khuất và thử phương án |
| [Bước 13–16 · Hiệu suất, xuất phim và kiểm thử](#xuat-phim) | Đo chi phí, kiểm MP4 và bàn giao Phase 10 |
| [Nghiệm thu và báo cáo](#nghiem-thu) | Ký nhận từng phần và ghi rõ nội dung còn chặn |

<a id="pham-vi"></a>

## A. Phạm vi và mốc gốc

### Phạm vi áp dụng

- Dùng chung cho **mọi project Moto cùng hợp đồng dữ liệu phim**. Radical và mẫu 10 shot chỉ là dữ liệu nghiệm thu. Quyết định trong code dựa trên loại nguồn, vai trò, khả năng tài nguyên và quan hệ thời gian. Cấm rẽ nhánh theo ID project, shot, nhân vật, linh kiện hay tên riêng của mẫu.
- Giữ luồng đọc bản cũ theo phiên bản đã ghim. Nếu định dạng cũ thiếu thông tin, chỉ ra chính xác phần cần chuyển đổi. Không ép chuyển release hoặc tạo lại kế hoạch shot hàng loạt.
- Các chủ đề khác có thể dùng lại bộ kiểm, cách tính thời gian, hình chiếu và quy trình xuất. Chỉ công bố hỗ trợ một chủ đề sau khi có bộ chuyển đổi đầu vào, catalog phù hợp và phim nghiệm thu riêng.
- Giữ nguyên giao diện, route, DB, hàng đợi và quy trình duyệt. Mục tiêu ban đầu là **0 class sản phẩm mới**. Chỉ tách class khi có trách nhiệm độc lập, nhiều nơi sử dụng, lý do cụ thể khiến class hiện có khó bảo trì và test riêng. Không thêm dịch vụ, thư viện hoặc hệ thống JSON song song chỉ để bọc code sẵn có.
- Không tự sửa nguồn đã duyệt, không tự áp revision, đổi model, kích hoạt release hoặc gọi AI tính phí. Có thể thử trên bản sao cô lập. Không lấy bản thử làm đầu vào chính thức.

### Mốc kiểm tra để dev tái hiện

| Tập | Dữ liệu gốc | Cách sử dụng |
|---|---|---|
| Radical C | Project `a372ba2d-4471-4a89-9e02-8cb4c49c134b`, Phase 7 rev31, kế hoạch revision 2, stage `a3736883-d36d-4f17-9dcd-57f597488e39` | 8 shot, 7 action, 9 đoạn camera, 18 giây, 540 khung. Giữ kế hoạch này để sửa bộ chuyển đổi |
| Moto `a35cf7dc…` | 10 shot, 16 giây, 480 khung. Model rev2 là đối chứng, rev4 là mốc nghiệm thu | [Số đo gốc rev2](phase7-camera-3d-acceptance-baseline-20261213.json) và [model rev4](../../tests/Fixtures/Moto3DFilm/acceptance-model-rev4/model.json) |
| [Mẫu A](phase7-camera-rev31-baseline.json) và [mẫu B](phase7-camera-rev31-example.json) | Mỗi bản 7 shot, 540 khung. A có 7 đoạn máy. B có 14 đoạn và 3 hiệu ứng | So camera khi các yếu tố còn lại giống nhau. C đã đổi lịch và tách shot nên phải nghiệm thu riêng |

Hash kế hoạch C tại thời điểm đối chiếu là `sha256:21c893f266db361f42f02e5c32dc31f33ee8624d763aa999e32acddf952e7263`. Kiểm lại lựa chọn và hash trước mỗi lần đo. Nếu khác, tạo mốc mới và giải thích chênh lệch.

**Kết quả quan sát trước triển khai 1.4.1**

- Batch Radical `a3746960…` bị chặn. Đọc được nguồn 8/8, có 7 plan đề xuất, ghi nhận 7/7 action đã thực thi. Cả 7 plan vẫn trượt kiểm nội dung. Riêng SC02_SH04 thiếu căn cứ đặt 18 linh kiện ở khung đầu.
- 20 lỗi nội dung của 7 plan gồm 17 `camera.obstructed`, 2 `camera.subject_unreadable` và 1 `camera.detail_unreadable`. Tách riêng shot bị chặn. Đây là kết quả phép đo, chưa xác định được 20 nguyên nhân gốc.
- SC02_SH01, SC02_SH02 và SC02_SH03 đều ghi `hand=both` nhưng `hand_actions` và `contacts` đã lưu chỉ có tay phải. Thử đổi mô tả từ hai tay sang khuôn mặt trên bản sao SC02_SH03 vẫn cho cùng `native_visibility`. Đây là hai ca phải tái hiện trước khi sửa camera.
- Mẫu Moto ban đầu có 18 mục rev2 và 12 mục rev4. Sau thay đổi phép đo dấu bề mặt, báo cáo còn 17 và 11. Lưu các mốc riêng, kiểm lại vùng đo trên hình thật. Không viết test buộc số lỗi phải giữ nguyên.

<a id="giao-viec"></a>

## B. Tám điều khoản bắt buộc

| Điều | Quyết định | Bằng chứng tối thiểu |
|---|---|---|
| 1 | Giữ nghĩa từ nguồn đến MP4 | Cùng yêu cầu truy được qua adapter, planner, compiler, runtime và ảnh |
| 2 | Phân biệt hai tay giữ một vật và hai tay giữ hai vật | Hai điểm tiếp xúc và đúng số quỹ đạo vật |
| 3 | Dùng dữ liệu có cấu trúc trước, luật có phiên bản sau, AI khi thực sự thiếu | Có nguồn gốc cho từng kết luận, có test phủ định và mâu thuẫn |
| 4 | Đo đúng vùng cần nhìn thấy | PHP, JS và render dùng cùng vùng, khung và ngưỡng |
| 5 | Tự sửa trong giới hạn đã cho phép | Có danh sách tham số đã đổi, lý do và tác động qua cut |
| 6 | Tối ưu dựa trên số đo | Có mốc trước/sau cùng đầu vào, không bỏ frame nghiệm thu |
| 7 | Dùng chung nhiều project | Đổi ID, tỷ lệ, người, bối cảnh, thời lượng và thứ tự hợp lệ vẫn chạy đúng |
| 8 | Ký nhận theo năm cấp | Tách dữ liệu, chuyển đổi, thực thi, hình ảnh và video |

### Thứ tự dev thực hiện

Các bước 1–16 dưới đây mô tả chức năng. **Thực hiện theo thứ tự đợt trong bảng này.** Đặc biệt, chỉ đổi prompt hoặc schema sau khi đã chứng minh dữ liệu hiện hành chưa đủ.

| Đợt | Phần việc | Điều kiện chuyển tiếp |
|---|---|---|
| 0 | Ghi mốc, chạy ca lỗi trước sửa, lưu phiên bản và thời gian | Có báo cáo tái hiện được trên đúng tập |
| 1 | Truy ngữ nghĩa qua các tầng, bước 1, 2, 4 | Biết chính xác nơi mất tay, vùng nhìn và trạng thái |
| 2 | Hai tay giữ cùng một vật, bước 5, 7, 8 | Ba shot SC02 có chuyển động hai tay và kiểm được tiếp xúc |
| 3 | Trạng thái, `hold_state`, tư thế và chuyển cảnh, bước 6–8 | Phân biệt được lỗi chuyển đổi và thông tin nguồn còn thiếu |
| 4 | Đồng bộ vùng nhìn và bằng chứng, bước 11 | Ca đúng và ca sai được phân biệt trên cùng khung |
| 5 | Bố cục, camera và thử phương án, bước 9, 10, 12 | Có ảnh và số đo trước/sau, không đổi ngầm nguồn |
| 6 | Tối ưu theo bước 13 | Có số đo cho đủ các shot, không giảm chất lượng |
| 7 | Xuất và nghiệm thu nhiều bộ phim, bước 14, 16 | Có MP4, ảnh đối chiếu hoặc danh sách chặn cụ thể |
| 8 | Chỉ khi cần, triển khai thay đổi Phase 7 ở bước 3 | Phiên bản thử qua kiểm tương thích, chưa tự kích hoạt |
| 9 | Bàn giao Phase 10 theo bước 15 | Kiểm gói gửi giả, tách phần thử thật cần duyệt phí |

Sau mỗi đợt chạy test liên quan. Nếu một shot cần quyết định về nguồn, tiếp tục các ca độc lập. Không tự dựng trạng thái kế thừa giả để đi qua điểm chặn.

<a id="nguon"></a>

## C. Nguồn và ngữ nghĩa

### Bước 1. Đọc và ghim dữ liệu đã duyệt

1. Dùng `ShotSourceService::selection()` và [Video3DSourceService::forExecutions()](../../app/Services/Video/Video3DSourceService.php#L218) cho cả timeline. Đối chiếu đọc từng shot khi điều tra sai lệch.
2. Lấy model, kích thước, parent, điểm lắp, nhân vật, địa điểm, zone, bối cảnh, đạo cụ, action, trạng thái, camera, thời gian và bản duyệt. Ghi ID, hash nguồn, model, tài nguyên, catalog, policy, planner, renderer và preset.
3. Kiểm ID sai kiểu, toàn khoảng trắng Unicode, trùng trong cùng phạm vi và tham chiếu không tồn tại. Không ép kiểu hay tự đổi ID. Giữ kiểm `source.1`, `source.2` và nhánh chẩn đoán an toàn của [MotoShots](../../app/Video/Moto/MotoShots.php).
4. Trong [Moto3DFilmSet](../../app/Video/Moto3D/Moto3DFilmSet.php), cho phép fallback thiếu `words` theo đúng hợp đồng. Không cấp điểm cầm hay điểm tựa hư cấu cho khối hình chung. Giữ ca đảo thứ tự vật và hai location trùng ID cục bộ.

**Đạt** khi từng shot có nguồn hợp lệ hoặc báo đúng đường dẫn bị thiếu. Tách `ready`, `gaps`, `native_unplaced`, `unknown_actors`, `blocked` và `content` trong báo cáo.

### Bước 2. Phân tích ngữ nghĩa

- **Dữ liệu có cấu trúc.** Đọc `actor_refs`, `subject_refs`, `roles`, `operation`, `hand`, `placements`, `connections`, `states`, `must_show`, `results`, `in_frame`, `off_frame`, `camera`. Đọc cả điều kiện đầu và cuối. Không bỏ `hand=both` vì behavior hiện chỉ nhận một tay.
- **Luật có phiên bản.** Với thông tin chỉ có trong chữ, dùng [Moto3DPlanningRules](../../app/Video/Moto3D/Moto3DPlanningRules.php), [Moto3DFirstFrameState](../../app/Video/Moto3D/Moto3DFirstFrameState.php) và catalog để nhận diện chủ thể, động từ, bộ phận cơ thể, phủ định và khoảng thời gian. Lưu đường dẫn, cụm từ gốc và luật đã khớp.
- **Mơ hồ hoặc mâu thuẫn.** Không dùng câu chữ để âm thầm ghi đè trường đã duyệt. Khi hai yêu cầu bắt buộc trái nhau, chỉ rõ cả hai và đề xuất cách giải quyết nhỏ nhất. Nếu không đủ chứng cứ thì báo chưa hỗ trợ. Chỉ dùng AI bổ sung theo bước 3.

| Nội dung nguồn | Yêu cầu có thể kiểm |
|---|---|
| `both hands fitting the fender` | Hai tay thao tác trên cùng dè và cùng thấy khi nguồn yêu cầu |
| `only the face is visible` | Đo vùng mặt, không suy thấy mặt chỉ từ điểm đầu |
| `a gloved hand resting on the seat` | Bàn tay đeo găng và tiếp xúc yên trong đúng cửa sổ |
| `both hands remain clear of the seat` | Không tạo tiếp xúc tay–yên |
| `standing beside` | Giữ tư thế đứng cạnh, không tự thêm cử chỉ |
| `crosses the frame` và `keep pace` | Đo chuyển động trên ảnh và đối chiếu tốc độ bám máy |

**Đạt** khi đổi chi tiết bắt buộc làm đổi đúng yêu cầu tương ứng hoặc trả lỗi mâu thuẫn cụ thể. Thử hai câu khác nghĩa trên cùng dữ liệu nền và so đầu ra, không chỉ so chuỗi đầu vào.

### Bước 3. Bổ sung AI, prompt và schema khi có bằng chứng thiếu dữ liệu

1. Lập bảng các ý chưa biểu diễn được, ví dụ vùng cơ thể, loại tiếp xúc, tư thế, hướng trên màn hình, ý đồ camera, ràng buộc bố cục và biến được phép tối ưu. Mỗi đề xuất nêu ca lỗi và lý do trường hiện có chưa đủ.
2. Với project mới, ưu tiên cùng lần sinh Phase 7. AI trả dữ liệu có cấu trúc và ID hợp lệ. Không nhận mã PHP/JS để chạy. Tọa độ do AI ước lượng phải được ghi là giả định rồi kiểm hình học.
3. Với project đã duyệt, khai thác dữ liệu có sẵn trước. Nếu cần AI bổ sung, lưu ứng viên riêng gắn hash nguồn, trình khác biệt và chi phí. Không tự thay nội dung hoặc yêu cầu tạo lại toàn bộ Phase 7. Ba lỗi `hand=both` có thể giải quyết bằng code hiện có và phần mở rộng behavior.
4. Nếu thay hợp đồng, tạo revision mới. Kiểm schema gửi nhà cung cấp, codec hai chiều, trường bắt buộc, giá trị ngoài miền, dung lượng, token và ca HTTP 400 bằng kiểm cục bộ trước. Kiểm seeder, gói release, tương thích ngược và khôi phục. Chỉ kích hoạt sau duyệt.

**Đạt** khi A/B/C cũ vẫn đọc đúng theo bản ghim. Nếu không cần đổi hợp đồng, ghi rõ lý do và bỏ qua phần phát hành mới.

### Bước 4. Truy vết yêu cầu đến kết quả

Tận dụng `requirements`, `action_map`, `bindings`, `execution_inputs`, `constraints`, `expected_results` và `visibility`. Dùng cùng ID yêu cầu và đường dẫn nguồn. Bảng sau mô tả thông tin cần bảo toàn, không bắt buộc thêm bảng DB hay đổi định dạng công khai.

| Tầng | Điểm kiểm trong code | Bằng chứng cho AC04 của Radical |
|---|---|---|
| Nguồn | [MotoShotFilmPlanner](../../app/Video/Moto/MotoShotFilmPlanner.php#L241) | CH02, P22, P01, `fit_part`, `both` và thời gian |
| Chuyển đổi | [Moto3DFilmShotAdapter::actionMap()](../../app/Video/Moto3D/Moto3DFilmShotAdapter.php#L204) và [Moto3DFilmShotSource](../../app/Video/Moto3D/Moto3DFilmShotSource.php#L430) | Một action, một vật, hai tay và vùng cần thấy |
| Lập kế hoạch | [Moto3DShotPlanner](../../app/Video/Moto3D/Moto3DShotPlanner.php) và [Moto3DShotLayoutSolver](../../app/Video/Moto3D/Moto3DShotLayoutSolver.php) | Hai điểm cầm, tư thế với tới, một đường đi hợp lệ |
| Biên dịch | [Moto3DBehaviorCompiler](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php#L1706) | Một P22, tay trái và phải đều có đường đi, điểm chạm và thời gian |
| Kiểm thực thi | [Moto3DExecutionCheck](../../app/Video/Moto3D/Moto3DExecutionCheck.php) và [filmCoverage()](../../app/Services/Video/Video3DBatchService.php#L2013) | Không mất tay hoặc bước. Có segment thực, không chỉ có tên binding |
| Runtime và render | [timeline-evaluator.js](../../public/assets/js/moto3d/timeline-evaluator.js), [camera-check.js](../../public/assets/js/moto3d/camera-check.js), [render-passes.js](../../public/assets/js/moto3d/render-passes.js) | Tiếp xúc thực, hai tay và dè đúng cửa sổ, ảnh có thể đối chiếu |
| Đầu ra | MP4, báo cáo và hash | Truy được cùng shot, revision và mốc thời gian |

**Đạt** khi cố ý bỏ tay trái ở một tầng sẽ làm trượt phép kiểm phù hợp dù tổng số action vẫn đủ. Không tự sinh thêm yêu cầu phải nhìn thấy một chi tiết chỉ vì compiler ghi `expected_results` kỹ thuật.

<a id="chuyen-dong"></a>

## D. Tài nguyên, trạng thái và chuyển động

### Bước 5. Chọn tài nguyên và kiểm khả năng dựng

Ưu tiên model đã duyệt của project, tài nguyên GLB/GLTF trong kho, geometry procedural, rồi profile chung phù hợp. Nếu thiếu, bổ sung vào catalog sau khi kiểm nguồn, quyền sử dụng và tương thích. Không tải tài nguyên từ Internet theo từng frame.

- Dùng [Moto3DAssetCatalog](../../app/Video/Moto3D/Moto3DAssetCatalog.php), [Moto3DPropCatalog](../../app/Video/Moto3D/Moto3DPropCatalog.php), [Moto3DEnvironmentCatalog](../../app/Video/Moto3D/Moto3DEnvironmentCatalog.php), [Moto3DProceduralTemplates](../../app/Video/Moto3D/Moto3DProceduralTemplates.php) và [Moto3DPartGeometryBindings](../../app/Video/Moto3D/Moto3DPartGeometryBindings.php).
- Kiểm ID, kích thước dương, số hữu hạn, vật liệu, transform, bounds, parent, anchor cầm, tiếp xúc, nâng đỡ và lắp. Dùng [Moto3DCoordinates](../../app/Video/Moto3D/Moto3DCoordinates.php). Trong hệ xe, +Y lên, +Z hướng đầu xe, +X bên trái người lái. Đổi mm sang m một lần. Dùng đúng ma trận thế giới của parent tại từng frame.
- Phân biệt số liệu nguồn, giá trị thư viện và giả định. Vật phụ chỉ được dùng hình đơn giản khi vẫn đáp ứng vai trò. Không dùng hình thay thế để báo đạt tiếp xúc, hình dáng hoặc điểm lắp chưa có thật.
- Kiểm đúng cặp behavior, prop, film-set và schema theo hash execution. Không sửa tại chỗ catalog đã phát hành. Test cặp cũ, cặp mới, sai hash, thiếu công cụ và trường hợp từ “charcoal” chỉ màu sắc.

**Đạt** khi mỗi vai trò có tài nguyên và điểm tương tác phù hợp. Thiếu một trong hai phải nêu ref, khả năng thiếu và hành động bị ảnh hưởng.

### Bước 6. Giải trạng thái theo thời gian

1. Tại [firstFrameParts()](../../app/Video/Moto3D/Moto3DFilmShotAdapter.php#L129) và `inheritedState()`, đọc trạng thái có hiệu lực ở khung đầu, placement và connection, trạng thái kế thừa hợp lệ, sau đó xét bằng chứng khung mở và role của action. Thiết kế giúp xác định quan hệ hình học, riêng `design.parent` chưa chứng minh vật đã lắp.
2. Với vật đang được cầm, đối chiếu người trong mô tả, `actor_refs`, `roles`, tay, vật và mốc thao tác. Nếu hai người hoặc hai vật đều có thể khớp, báo mơ hồ. Không dùng kết quả attach cuối shot làm bằng chứng duy nhất cho trạng thái cầm đầu shot.
3. Với bộ phận con, yêu cầu parent phù hợp và có bằng chứng cụm tồn tại ở thời điểm đang xét. Khi chuyển parent, giữ vị trí thế giới liên tục trừ chuyển cảnh được cho phép. Không tạo bản sao vật.
4. Với cut liên tục, dùng `Video3DShotService::continuityFrom()`, `groupRun()` và `groupFrom()`. Với cut lược thời gian, dựng theo khung đầu mới và giữ các đặc tính còn hiệu lực. Phân biệt xe đang di chuyển với xe đã dừng sau khi lược thời gian.

| Ca kiểm | Kết quả bắt buộc |
|---|---|
| SC02_SH01 → SH02 | P11 từ trạng thái cầm sang gắn đúng khung, giữ kết quả này khi P12 được lắp |
| SC02_SH03 | P17 và P27 chỉ đi cùng P22 khi có căn cứ. Đổi parent P17 sang P01 hoặc đổi actor trái mô tả phải bị phát hiện |
| SC02_SH04 | Không có action mới. Kiểm trạng thái sau AC04 và 30 khung của shot. `vehicle` xuất hiện trong hình không có nghĩa mọi part đã lắp |
| SC03_SH02 → SH03 | Chuyển cảnh có lược thời gian. Giữ xe và người đúng ngoại hình. Không tự diễn phanh, xuống xe hoặc cho xe tiếp tục chạy |

**Quyết định còn mở ở SC02_SH04.** Nguồn hiện ghi `vehicle|completion=finished` ở cuối scene. Không gán ngược cho đầu shot. Nếu thiếu căn cứ, trình thay đổi tối thiểu tại sau AC04 hoặc đầu SH04. Khi thử riêng trên bản sao có trạng thái hoàn chỉnh, hết 18 ref chưa đặt nhưng P22 vẫn bị P04 che tới 92%, còn hai lỗi nội dung và cảnh báo biên sàn, tường. Phải kiểm lại cả nhóm sau khi nguồn được xác nhận.

### Bước 7. Biên dịch hành động và giữ đủ hai tay

**Ca ưu tiên cao nhất.** [namedHands()](../../app/Video/Moto3D/Moto3DShotPlanner.php#L2429) đang xét tay trái/phải cho vai dụng cụ. [Catalog 1.8.0](../../resources/ai/moto/3d/Moto3DBehaviorCatalog-1.8.0.json) dùng `hand_l` hoặc `hand_r` cho tham số `hand` của `fit_part`. [compileFitPart()](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php#L1706) sử dụng `hand_2` khi có `part_2`. Chỉ đổi một hàm hoặc nhét chuỗi `both` vào enum hiện tại sẽ không giải quyết đủ.

| Ý định | Điều kiện thực thi |
|---|---|
| Một tay, một vật | Đúng bên, không gán thao tác cho tay còn lại |
| Hai tay, một vật | Một vật, một parent tại mỗi thời điểm, một quỹ đạo, hai điểm cầm phân biệt |
| Hai tay, hai vật | Mỗi tay điều khiển đúng vật và điểm lắp, giữ tương thích với `part_2` |
| Một tay giữ, tay kia thao tác | Giữ tiếp xúc bên thứ nhất trong lúc bên thứ hai thực hiện đúng vai |
| Hai người cùng giữ | Phân vai theo actor, một quỹ đạo chung. Nếu chưa hỗ trợ thì chặn đúng khả năng thiếu |
| Không chỉ định tay | Chọn tay rảnh theo hình học và continuity, ghi lý do, không tự suy luôn là tay phải |

**Ví dụ logic nội bộ cho SC02_SH03.** Các tên dưới đây minh họa điều cần giữ qua các tầng. Chỉ dùng ID anchor thực tế đã xác minh, không sao chép nguyên ví dụ làm payload.

```json
{
  "operation": "fit_part",
  "actor": "character:CH02",
  "part": "part:P22",
  "mount": "part:P01",
  "source_hand": "both",
  "contacts": [
    {"effector": "hand_l", "anchor": "grip_left"},
    {"effector": "hand_r", "anchor": "grip_right"}
  ]
}
```

1. Biểu diễn chế độ cầm một vật bằng hai tay trong binding hợp lệ. Nếu hợp đồng hiện tại không biểu diễn được, mở rộng phiên bản behavior và validator liên quan. Không lạm dụng `part_2`, không tạo hai action từ một action nguồn.
2. Giải hai điểm cầm trong hệ cục bộ của part. Kiểm khoảng cách, hướng bàn tay, tay đang bận, tầm với và va chạm. Không chọn cùng một điểm cho hai tay. Giữ dấu vết hai điểm cầm và lý do chọn.
3. Tính một đường di chuyển và một lần chuyển parent sang điểm lắp. Từ transform của vật suy ra hai mục tiêu cổ tay theo thời gian. Có thể dùng một tay dẫn và một tay bám nếu cả hai duy trì tiếp xúc đúng. Tham khảo [compileCarryPlace()](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php#L1897) và [carryMirrorKeys()](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php#L2095). Không mặc định đối xứng nếu hình học không cho phép.
4. Nếu vật đã cầm ở khung đầu thì không lặp pha nhặt. Đặt mốc tiếp xúc, hạ, căn chỉnh, lắp và thả theo dữ liệu. Không tự thả tay khi yêu cầu còn giữ. Kiểm `hand_actions`, `contacts`, ràng buộc từng tay, parent cuối và quỹ đạo thực. Không tính hai tay xuất hiện lần lượt là cùng cầm.
5. Dùng lại các nhóm behavior đang có cho di chuyển, tư thế, cầm nắm, lắp ráp, bề mặt, quan sát và phương tiện. Chỉ bổ sung hành vi chưa hỗ trợ khi có ca nguồn, phép kiểm kết quả và test đối chứng.

**Đạt** khi cả SC02_SH01, SH02 và SH03 có hai tay thực sự thao tác lần lượt trên P11, P12 và P22. Bỏ một tay, tráo tay, đổi vật, đặt hai tay vào cùng điểm hoặc thả quá sớm đều phải trượt.

### Bước 8. Tư thế, IK và tiếp xúc

Dùng [Moto3DCharacterBody](../../app/Video/Moto3D/Moto3DCharacterBody.php), [Moto3DWorkPosture](../../app/Video/Moto3D/Moto3DWorkPosture.php), [Moto3DInteractionPoints](../../app/Video/Moto3D/Moto3DInteractionPoints.php), [character-ik.js](../../public/assets/js/moto3d/character-ik.js), [hand-rig.js](../../public/assets/js/moto3d/hand-rig.js) và [grip-fit.js](../../public/assets/js/moto3d/grip-fit.js).

- Giải vùng đứng, hướng thân, độ nghiêng cho phép, vai, khuỷu, cổ tay và hướng bàn tay. Kiểm vị trí chân, giới hạn khớp và khoảng cách tiếp xúc theo dung sai ghim. Không kéo dài chi, co model hoặc thay tư thế bắt buộc để giải bài toán.
- Phân biệt đứng cạnh, đứng nhìn, đặt tay lên yên, giữ vật và giữ xe đứng yên. Trong [quy tắc film-set](../../resources/ai/moto/3d/Moto3DFilmSetRules-1.4.0.json#L164), chỉ chọn `rest_hand` khi có bằng chứng dương về duy trì tiếp xúc, đúng tay nếu đã nêu và có điểm tiếp xúc duy nhất phù hợp. Một người và một part chưa đủ. Câu phủ định phải được ưu tiên xử lý.
- AC07 là `scene_state`, `state_only`, không có actor nguồn. Giữ nguyên bản gốc. Nếu subject xác định duy nhất CH03, ghi phép phân giải vai tại lớp 3D và dùng chung ở adapter, planner, compiler và coverage. Không suy tương tự cho action động thiếu actor.
- SC03_SH03 phải đứng cạnh xe, tay đeo găng trên yên. [compileRestHand()](../../app/Video/Moto3D/Moto3DBehaviorCompiler.php#L3067) cần giữ tiếp xúc đúng thời gian. Tư thế `crouch` trái yêu cầu `stand` phải làm trượt nghiệm thu nội dung dù phép kiểm hiện hành chỉ ghi cảnh báo. Không nâng mọi cảnh báo thành lỗi.
- Với AC01, giữ đúng than vẽ, mặt mẫu và nét liên tục. Kiểm đầu than thực sự chạm trong pha vẽ, nét xuất hiện theo tiến độ và không tự thêm hình khác.

**Đạt** khi tư thế và tiếp xúc đúng ở tất cả cửa sổ bắt buộc. Ca đối chứng đầu dụng cụ hụt 2,5 mm khi dung sai là 2 mm hoặc hụt 20 mm phải thất bại. Nếu không có tư thế hợp lệ, nêu vị trí thử, khoảng cách còn thiếu và ràng buộc gây chặn.

<a id="camera"></a>

## E. Bố cục, camera và kiểm hình

### Bước 9. Bố trí không gian theo cả nhóm shot

1. Khóa kích thước không gian, vị trí nguồn xác định, sàn, tường và quan hệ nâng đỡ. Đặt chủ thể, vùng thao tác, người, đạo cụ, đường máy, sau đó tới vật phụ có vị trí tự do.
2. Tính vùng chuyển động của cả nhân vật, vật đang cầm, vật đỡ và camera theo thời gian. Kiểm xuyên sàn, vượt tường, va chạm, vùng làm việc và hướng nhìn. Dùng cùng bố cục cho các shot liên tục trong một địa điểm.
3. Đánh dấu từng tham số là giá trị nguồn cố định, quan hệ phải giữ hoặc giả định được phép tối ưu. Thử vị trí vật phụ, hướng xe và chỗ đứng theo đúng phân loại. Nếu có nhiều biến cùng thay đổi, lưu từng giá trị trước/sau.
4. Ví dụ SC02_SH03 có bàn đá `object:LOC01/O04` được dựng thành `object:OO04`. Mốc cũ ghi che P22 tới 65%, P04 tới 100%, CH02 tới 78%. Kiểm quan hệ với tường, zone và kích thước trước khi thử dịch chuyển. Không xóa, làm trong suốt hay dời bàn độc lập trong một shot.

**Đạt** khi bố cục hợp lệ qua toàn nhóm, không đẩy vật cản từ một shot sang shot khác. Nếu vị trí đã khóa gây xung đột, trình ảnh và số đo.

### Bước 10. Biên dịch đường camera và ý đồ chuyển động

Dùng [Moto3DCameraBindings](../../app/Video/Moto3D/Moto3DCameraBindings.php), [Moto3DCameraCompiler](../../app/Video/Moto3D/Moto3DCameraCompiler.php), [Moto3DCameraCheck](../../app/Video/Moto3D/Moto3DCameraCheck.php), [camera-plan.js](../../public/assets/js/moto3d/camera-plan.js) và [camera-rig.js](../../public/assets/js/moto3d/camera-rig.js).

- Giữ 16 kỹ thuật và cơ chế phối đoạn, hiệu ứng hiện có. Kiểm pose mở, `target_ref`, `frame_ref`, look-at, lens, hướng, độ cao, khoảng cách, easing và điểm nối. Không thay target thiếu bằng tâm xe hoặc tâm địa điểm.
- Theo dõi chủ thể, độ lớn trên ảnh, vùng an toàn, khoảng trống trước hướng chạy, parallax, giai đoạn tiếp xúc, tốc độ, gia tốc và độ giật. Kiểm dolly có dịch chuyển thật, orbit không làm xe tự xoay, hiệu ứng qua hai đoạn không bị lặp.
- SC03_SH01 giữ dolly 0–2 s rồi orbit 2–4 s. So ba khung phim 329, 330, 331 và cả cửa sổ cuối. Không ép thêm kỹ thuật vào những shot nguồn đã chọn máy đơn.
- SC03_SH02 ghi tọa độ xe, máy, hai tâm bánh trên ảnh và tỷ lệ xe trong khung ở đủ 90 frame. Tính `u = x_px / width_px` với gốc trái và x là trung điểm hai tâm bánh. So trung vị 6 khung cuối với 6 khung đầu và xem toàn đường u. Kiểm thêm khung cục bộ 68–70 và 21 khung cuối.
- Mốc AC06 đã đo xe và máy cùng đi 14,833 m, `Δu=0`. Nếu nguồn đòi xe đi ngang hình và đồng thời giữ tâm, trình xung đột kèm khung mở, giữa, cuối. Thử trên bản sao một hướng ngắm cố định hoặc máy đi chậm hơn xe. Không suy ý đồ từ một ngưỡng dịch chuyển tự đặt.

**Đạt** khi đúng đường máy và ý đồ đã thống nhất, đủ chủ thể ở mọi cửa sổ bắt buộc. Thay tracking, lock, kỹ thuật hay nhịp cần đúng luồng revision đường máy.

### Bước 11. Đo đúng vùng cần thấy

Dùng cùng bản mô tả yêu cầu ở ba tầng. PHP xác định đối tượng, vùng, thời gian và ngưỡng. JavaScript tính điểm chiếu, chuyển động và che. Render ID pass đo phần mesh hiện ra trên ảnh, khung RGB dùng xác nhận chi tiết, ánh sáng và ý nghĩa.

| Nội dung | Vùng và phép kiểm |
|---|---|
| Toàn người hoặc toàn xe | Hình chiếu toàn đối tượng theo cỡ cảnh và biên an toàn |
| Mặt, tay trái, tay phải, chân | Đúng bộ phận và đúng bên. Điểm đầu chỉ giúp sàng lọc, không đủ để chứng minh thấy mặt |
| Hai tay | Hai vùng độc lập cùng đạt trong các khung cần thấy đồng thời |
| Tay cầm dụng cụ | Bàn tay, vùng cầm và dụng cụ. Kiểm tiếp xúc riêng với khả năng nhìn thấy |
| Đầu dụng cụ và điểm lắp | Đầu làm việc, vùng đích và quan hệ đúng thời điểm |
| Mặt đèn, nan bánh, vật liệu | Vùng chức năng được nêu, không lấy mọi điểm của cả cụm làm đại diện |
| Nét vẽ hoặc dấu gia công | Phần dấu thực sự xuất hiện theo tiến độ trên đúng bề mặt |

- Mở rộng `visibility()` và `partRegion()` theo hợp đồng chung. [subjectPoints()](../../public/assets/js/moto3d/camera-check.js#L1306) có điểm effector, [render-passes.js](../../public/assets/js/moto3d/render-passes.js#L191) hỗ trợ mesh tay. Không dùng tập khớp toàn người của [targetSamplePoints()](../../public/assets/js/moto3d/timeline-evaluator.js#L2012) thay cho yêu cầu riêng bàn tay. Nếu đồng thời yêu cầu toàn thân, giữ phép kiểm riêng.
- Ưu tiên `results[].at_ms` và `until_ms` theo nguồn. Dùng `boundaryFrame(film_start_ms + t, fps) − start_frame` với mốc cục bộ t. Thời gian và chỉ số kết thúc trong JSON dùng khoảng đầu đóng, cuối mở. Không cộng dồn độ dài từng đoạn đã làm tròn. Nếu dữ liệu frame và ms mâu thuẫn, báo sai lệch.
- Chỉ gộp các điểm nhìn thấy qua thời gian cho yêu cầu quét được luật có phiên bản cho phép. Không dùng hai khung khác nhau để chứng minh hai tay cùng hiện. Không miễn che cho toàn bộ vật, thân người hay thiết bị.
- Khi các tầng đo khác nhau, giữ cùng ID, PTS, camera, ma trận, độ phân giải và ngưỡng để đối chiếu. Lưu khung lỗi, khung đạt gần nhất nếu có và cùng khung sau sửa. Nếu trượt trọn cửa sổ thì lưu đầu, giữa, cuối. Không đưa lớp đánh dấu chẩn đoán vào MP4 chính thức.

**Đạt** khi cảnh tay rõ nhưng thân bị che có thể qua yêu cầu chỉ thấy tay, còn trường hợp thân rõ nhưng một tay khuất phải trượt yêu cầu thấy cả hai. Tay nhìn thấy nhưng chạm hụt vẫn trượt thực thi.

### Bước 12. Tự xử lý lỗi theo giới hạn

| Khi gặp | Việc cần làm |
|---|---|
| Mất thông tin, sai mapping, sai phép đo | Sửa đúng tầng chuyển đổi, thêm ca tái hiện trước/sau |
| Thiếu profile hoặc behavior | Bổ sung một lần theo vai trò chung, kiểm tương thích cũ |
| Vị trí hoặc tư thế chưa khóa | Thử điều chỉnh trong giới hạn nguồn, hình học và giải phẫu |
| Nguồn thiếu, mâu thuẫn hoặc camera đã duyệt cần đổi | Thử trên bản sao, trình đúng trường cần quyết định và ảnh so sánh |
| Hết ngân sách | Báo chưa tìm được phương án trong miền đã thử. Không kết luận vô nghiệm |

**Thứ tự điều tra che khuất** — Kiểm yêu cầu nguồn → vùng đo → hình học và tỷ lệ → trạng thái → tư thế → bố cục → camera → khung render → thử camera → trình revision nếu cần.

1. Tái sử dụng [Video3DShotService::cameraOptions()](../../app/Services/Video/Video3DShotService.php#L946). Giữ ngân sách thường. Chẩn đoán mở rộng chỉ khi còn lỗi, dữ liệu đo đáng tin và có ngân sách. Chuẩn hóa số theo miền hợp lệ, loại trùng trước khi lập.
2. Thử từng trường rồi cặp tốt nhất. Nếu còn trượt, ghép tối đa hai giá trị tốt mỗi trường như cơ chế hiện hành. Với 14 lượt đơn và 4 trường, trần lý thuyết là 38 trước loại trùng. Ghi riêng số pose thử và số lần giải bố cục. Không tự chạy tìm mở rộng khi mở màn hình.
3. Loại ứng viên vi phạm yêu cầu bắt buộc. Không dùng điểm trung bình bù cho lỗi hành động, tư thế hoặc camera. Trong số phương án hợp lệ, ưu tiên vùng nhìn, chuyển động ổn định và mức thay đổi nhỏ. Kiểm lại nhóm liên kết và các cut sau khi ghép lựa chọn.
4. [Lệnh tìm camera](../../app/Console/Commands/VideoShotsCameraRevision.php) có thể ghi file patch. Chọn đường dẫn mới, không tự chạy `--apply`. Giữ `render_verified=false` khi chỉ qua runtime.

**Ứng viên chỉ để so hình** — Mẫu rev4 SC01_SH02 thử 90° và 35 mm, SC02_SH01 thử khoảng cách 1,125 m và cao 1,5 m. Radical SC01_SH01 thử 30°. Các ứng viên đã từng qua kiểm bắt buộc runtime, vẫn cần đo lại với converter mới, kiểm ảnh và duyệt riêng.

<a id="xuat-phim"></a>

## F. Hiệu suất, xuất phim và kiểm thử

### Bước 13. Tối ưu có số đo

| Vòng | Thực hiện | Điều kiện dừng |
|---|---|---|
| 1 · Hình học nhanh | Bounds, vùng sàn, hướng, khoảng cách, biên camera | Loại sớm chỉ khi chắc chắn vi phạm |
| 2 · Khung quan trọng | Đầu, cuối, tiếp xúc, điểm nối, nguy cơ che | Xếp hạng và tìm nguyên nhân. Chưa ký nhận |
| 3 · Đủ khung | Runtime, ID pass, RGB, capture và encode | Kiểm đủ cửa sổ bắt buộc và toàn bộ frame xuất |

- Tái sử dụng model, GLB, geometry, texture, skeleton và catalog trong cùng phiên hợp lệ. Quỹ đạo và IK chỉ dùng lại khi độc lập với thay đổi camera. Tính lại phép chiếu, vùng nhìn, che khuất và mọi phụ thuộc bị ảnh hưởng.
- Khóa tái sử dụng bao gồm project, dữ liệu đã duyệt, model, asset, phiên bản catalog, policy, solver, renderer, preset, nhóm và trạng thái kế thừa. Đổi nguồn thì tính lại đến khi trạng thái kết thúc khớp. So với một lần chạy sạch toàn phim.
- Mục tiêu 0 query DB theo frame, 0 khởi động trình duyệt theo frame, 0 tính lặp ứng viên trong cùng ngữ cảnh, 0 gọi AI để dò camera và 0 frame nghiệm thu bị bỏ. Không lấy số query fixture thuần làm chuẩn cho đọc dự án thật.
- Đo cùng máy, bộ dữ liệu và tải tương đương. PHP nhẹ làm nóng một lần, đo 10 lần. Với cả phim, ghi số lần chạy, trung vị và khoảng dao động. Tách cache nóng/lạnh. Lưu thời gian đọc nguồn, giải action, camera, capture, encode, bộ nhớ đỉnh và tỷ lệ dùng lại. Ghép theo ID, kiểm đủ 10/10 hoặc 8/8 trước khi cộng.
- Mốc lịch sử rev2 khoảng 119,93 → 134,46 giây, rev4 khoảng 107,03 → 125,55–134,09 giây. Đo lại trước khi kết luận nguyên nhân. Mục tiêu khôi phục hiệu suất trên cùng khối lượng công việc. Không công bố hệ số tăng tốc khi chưa có số đo, không giảm fps, độ phân giải hay độ nghiêm của kiểm tra.

### Bước 14. Dựng thử, xuất và kiểm MP4

1. Kiểm PHP, Node, Chromium, FFmpeg, ffprobe, worker, GPU, dung lượng tạm và [Moto3DExportRunner](../../app/Video/Moto3D/Moto3DExportRunner.php). Dựng một khung thử. Tách lỗi môi trường khỏi lỗi nguồn.
2. Lập từ đầu từng tập với trạng thái riêng. Dùng luồng chuẩn bị hiện có. Kiểm danh sách plan, ID, hash và lock version trước duyệt. Không dùng batch mới nhất theo thời gian để thay UUID đang kiểm.
3. Chỉ xuất chính thức sau khi đúng tập plan được phép duyệt. Shot chưa đạt được phép xuất chẩn đoán theo luồng sẵn có. Giữ file riêng, nhãn chưa đạt, không chọn sang Phase 10. Lỗi nội dung giữ `blocked`, lỗi kỹ thuật theo cơ chế `failed` hiện có. Chỉ nhận `succeeded` sau khi đủ điều kiện.
4. Kiểm từng MP4 và timeline bằng giải mã, số khung, PTS, tỷ lệ, fps, thời lượng và SHA-256. Xem hai phía điểm nối, các tương tác và cửa sổ kết quả. Không bù khung lỗi bằng hình đen hay hình lặp.

Trong PowerShell, gán `$file` bằng đường dẫn đến MP4 rồi chạy các lệnh sau.

```powershell
ffprobe -v error -count_frames -select_streams v:0 -show_entries stream=codec_name,width,height,avg_frame_rate,nb_read_frames,duration:format=duration -of json $file
Get-FileHash -Algorithm SHA256 -LiteralPath $file
```

**Đạt với Radical** khi có 8 MP4 và timeline H.264 dọc 1080×1920, 30 fps, 540 khung, 18 giây, đúng preset và toàn bộ tiêu chí hình. Không dùng kiểm metadata thay cho xem nội dung.

### Bước 15. Gửi đúng nguồn cho Phase 10

- Dùng [MotoClipPlanService](../../app/Services/Video/MotoClipPlanService.php), [MotoClipPlanBuilder](../../app/Video/Moto/MotoClipPlanBuilder.php), `MotoClipSourceService`, `MotoClipSelectionService` và [MotoClipVideo3DService](../../app/Services/Video/MotoClipVideo3DService.php). Kiểm `input_mode=video_3d`, mode và task `reference_to_video`, video gửi dạng `reference_video`.
- Mỗi shot chọn đúng một MP4 đạt nội dung và ít nhất một ảnh hợp lệ trong giới hạn model. Đối chiếu project, stage, shot, model 3D, plan, execution, render, bản duyệt, MIME, kích thước, hash và thời gian. Không tự chuyển sang chỉ ảnh hay chỉnh sửa video.
- [MotoShotFilmPrompt](../../app/Video/Moto/MotoShotFilmPrompt.php) và `MotoClipPrompt` lấy cùng hành động, tay, mốc kết quả, bố cục, đường máy và âm thanh. Video chỉ dẫn nhịp và chuyển động. Ảnh chỉ dẫn ngoại hình, vật liệu, môi trường và ánh sáng. Đánh số theo danh sách thực gửi. Kiểm 8 prompt, 9 đoạn máy và 0 hiệu ứng thêm đối với C gốc.
- Phân biệt T là thời lượng nội dung, R là video tham chiếu gửi, G là thời lượng yêu cầu sinh. Kiểm lại registry và offer đang dùng. Nếu cấu hình chỉ nhận 3 giây, giữ chặn cú máy 4 giây của SC03_SH01. Không tự cắt, tăng tốc hay đổi model. Khi cần đệm cuối theo hợp đồng, giữ bản gốc, kiểm phần đệm và lưu nguyên video trả về.
- Kiểm request bằng HTTP giả cho [Gemini Omni](../../app/Video/Media/GeminiOmniVideoClient.php) và [MAGI-2](../../app/Video/Media/SandMagiVideoClient.php). Chặn sai shot, đổi byte, sai ảnh, thiếu ảnh, quá giới hạn, model chưa sẵn sàng, quá thời lượng hoặc nguồn đổi sau preview. Kiểm nhấn hai lần và worker giao lặp. Không ghi khóa, URL ký hay base64 vào báo cáo.
- Chỉ thử có phí khi được duyệt rõ shot, model, số lượt và chi phí. So kết quả thật theo cùng PTS trong phần T. HTTP giả đạt chỉ xác nhận tích hợp, không chứng minh chất lượng video AI.

### Bước 16. Hồi quy và tính dùng chung

Dùng DB test cô lập và chặn request thật. Mở rộng test gần chức năng nhất. Tham chiếu [bộ lệnh và danh sách nhóm kiểm của FINAL 1.3](phase7-camera-rev31-final-1.3.md#L285). Ghi mã thoát từng nhóm, số ca đạt, lỗi và bỏ qua. Nếu sửa JS, kiểm đối chiếu PHP/JS và so seek thẳng với chạy tuần tự.

| Nhóm ca bắt buộc | Điều kiện đạt |
|---|---|
| [MotoShotsCameraTest](../../tests/Unit/MotoShotsCameraTest.php) và [MotoShotsCompactTest](../../tests/Unit/MotoShotsCompactTest.php) | Không mất hand/role/window. ID sai, phủ định, mâu thuẫn và trạng thái chưa đến thời điểm bị nhận diện |
| [Moto3DFilmProductionTest](../../tests/Unit/Moto3DFilmProductionTest.php) và [Moto3DFilmFixture](../../tests/Support/Moto3DFilmFixture.php) | Đo rev2/rev4 riêng, liệt kê đủ lỗi mọi shot trước assert, không bỏ ca bị chặn |
| Hành động và tiếp xúc | Một tay, hai tay một vật, hai tay hai vật, thiếu một tay, tay lệch, tay bị khuất, đứng cạnh không chạm, đứng bị đổi thành ngồi |
| Camera và vùng đo | [Moto3DCameraWiringTest](../../tests/Unit/Moto3DCameraWiringTest.php), [Moto3DCameraCompilerTest](../../tests/Unit/Moto3DCameraCompilerTest.php). Có ca lộ rõ, che kín, mép khung, bám tâm, nối máy, 24/30 fps |
| Tính dùng chung | Đổi toàn bộ ID, tên part, tỷ lệ và số linh kiện, người và hình thể, nhiều location trùng mã cục bộ, vật phụ, thời lượng, số shot, thứ tự hợp lệ và tổ hợp camera |
| Batch và nguồn cũ | [Moto3DFilmOperationsTest](../../tests/Feature/Moto3DFilmOperationsTest.php). Đổi hash, hủy, tiếp tục, thiếu tài nguyên, thiếu action, hết budget và file chẩn đoán |
| Phase 10 | [MotoClipVideo3DReferenceTest](../../tests/Unit/MotoClipVideo3DReferenceTest.php), [SandMagiPhase10Test](../../tests/Unit/SandMagiPhase10Test.php), [OmniReferenceVideoProbeTest](../../tests/Unit/OmniReferenceVideoProbeTest.php), [SandMagiRenderFlowTest](../../tests/Feature/SandMagiRenderFlowTest.php). Đúng payload và không gửi trùng |

**Đạt** khi ca đúng chạy đúng và ca sai vẫn trượt đúng lý do. Không sửa kỳ vọng để hợp thức hóa kết quả sai, không xóa yêu cầu, không tính ca bỏ qua là đạt.

<a id="nghiem-thu"></a>

## G. Nghiệm thu và báo cáo

### Bảng kiểm Radical C

Khung phim đánh số từ 0, tính cả hai đầu trong cột khung. Thời gian tính từ đầu từng shot, khoảng thời gian lấy đầu và loại cuối. Tại 30 fps, khung 54 của shot đầu bắt đầu ở 1,8 giây. Các ID trong bảng chỉ dùng cho ca nghiệm thu này.

| Shot | Khung phim | Máy theo C | Điều phải nhìn thấy và đối chiếu |
|---|---|---|---|
| SC01_SH01 | 0–74 | Wide 28 mm, dolly | CH01 dùng than PR01 vẽ một nét liền trên bề mặt PR02 từ 0 đến 1,8 s. Khung 54–74 đọc được toàn nét. Không tự vẽ xoắn, mất nét hay nhảy vị trí |
| SC02_SH01 | 75–134 | Medium 40 mm, dolly | CH02 dùng hai tay hạ bình P11 vào đúng vị trí trên P01. Từ 1,3 đến 2 s thấy đường phân màu và chi tiết ở vùng sáng |
| SC02_SH02 | 135–194 | Medium 35 mm, truck | Hai tay đưa yên P12 vào vị trí. Máy trượt ngang, đọc được điểm nối P11 và P12 từ 1,3 đến 2 s. Không lấy hiệu ứng đổi nét từ B |
| SC02_SH03 | 195–239 | Medium 40 mm, dolly | Hai tay lắp một dè P22 trên bánh rộng P04 trong 1,5 s. Kiểm trạng thái cuối và chuyển sang shot sau. Không tạo thêm cửa sổ kết quả hay lặp thao tác |
| SC02_SH04 | 240–269 | Wide 28 mm, dolly ra | Ngay khung 240 thấy trọn xe với bình, yên và dè đã lắp. Đèn tắt trong 1 s. Không có action mới. Kiểm nhịp đảo hướng máy qua điểm cắt |
| SC03_SH01 | 270–389 | Wide 35 mm, dolly rồi orbit | Xe đứng yên. Máy tiến 2 s rồi vòng 2 s. Kiểm khung 329–331. Từ 3 đến 4 s thấy dáng xe nhìn nghiêng, hai bánh và khe đỏ theo trạng thái đèn nguồn |
| SC03_SH02 | 390–479 | Wide 35 mm, tracking + lock | Xe lăn từ đầu, còn chạy qua khung 459–479 đến lúc cắt. Kiểm chuyển động ngang trên ảnh theo bước 10. Nếu AC06 còn mâu thuẫn, ghi chặn và trình phương án |
| SC03_SH03 | 480–539 | Medium 28 mm, dolly | Sau khoảng lược thời gian, xe đã dừng. CH03 đứng cạnh xe, tay đeo găng đặt trên yên, thấy P11 và P12 suốt shot. Khung 504–539 thấy đường thân khép, P22 và khe đỏ sáng P17 |

### Năm cấp ký nhận độc lập

| Cấp | Điều kiện đạt trên Radical C | Bằng chứng phải giao |
|---|---|---|
| 1. Dữ liệu | Đọc 8/8 shot đúng phiên bản. Mọi ID và trạng thái bắt buộc có căn cứ. Mâu thuẫn đã được giải quyết và ghi nhận | Bảng nguồn, hash, đường dẫn trường và các quyết định đã duyệt |
| 2. Chuyển đổi | 8/8 plan dùng được. 100% yêu cầu bắt buộc truy được đến lệnh thực thi hoặc phép kiểm. Đủ 7/7 action nguồn, 9/9 đoạn máy, 0 hành động thừa hoặc thiếu, 0 thay đổi camera chưa duyệt | Bảng truy vết theo bước 4, so sánh nguồn với plan và execution |
| 3. Thực thi | 7/7 action chạy đúng thời gian và trạng thái cảnh. 3/3 shot lắp hai tay đạt. Không mất tiếp xúc bắt buộc. SC02_SH04 giữ đúng trạng thái dù không có action | Dữ liệu runtime, quỹ đạo, khoảng cách, trạng thái khung đầu, cuối và hai phía điểm cắt |
| 4. Hình ảnh | Mọi vùng bắt buộc đạt trong cửa sổ quy định. Không còn lỗi nội dung chưa giải quyết. Người kiểm xem được đúng hành động, kết quả và đường máy | Ảnh RGB, mask ID, khung lỗi trước sửa và cùng khung sau sửa, số đo và kết luận khi xem |
| 5. Video | 8/8 MP4 đạt và timeline H.264 1080×1920, 30 fps, 540 khung, 18 s. Phát trọn phim đúng thứ tự, không lỗi giải mã, giật nối hoặc lặp hình ngoài ý đồ | Kết quả kiểm file, hash, vị trí lưu và nhận xét khi xem toàn phim |

Mỗi cấp ghi **đạt**, **chưa đạt** hoặc **chưa kiểm**. Nếu bị chặn, nêu rõ bước và điều kiện gỡ chặn. Một shot chưa lập được vẫn nằm trong mẫu số. Không dùng số action đã chạy để kết luận hình ảnh đã đúng.

### Điều kiện đóng đợt

- **Hồi quy Moto.** Model rev4 đạt 10/10 shot và timeline 480 khung ở 30 fps. Giữ rev2 để kiểm khả năng phát hiện lỗi đã biết. Báo riêng từng lỗi còn lại theo phiên bản và nêu bằng chứng nếu một phép đo cũ đã được sửa.
- **So sánh A/B.** Dựng 7 shot A và 7 shot B, mỗi phim 540 khung. Giữ nguyên nội dung, tài nguyên, tư thế, ánh sáng, lịch và thông số xuất, chỉ thay phần camera được so sánh. So khả năng đọc hành động, chi tiết, độ mượt và nhịp nối. Số kỹ thuật camera chỉ là thống kê. Không tự đưa B hoặc C thành bản chính thức.
- **Tính dùng chung.** Chạy lại các biến thể của bước 16. Không có nhánh riêng theo ID, lỗi hồi quy mới, yêu cầu bị bỏ qua hoặc lần thử vượt ngân sách. Cùng đầu vào đã ghim phải cho cùng quyết định và số đo trong dung sai đã công bố.
- **Phase 10.** Báo riêng kết quả kiểm prompt, payload giả lập và kết quả nhà cung cấp thật. Nếu mới kiểm giả lập, ghi rõ phần thực tế chưa kiểm. Không có lệnh gọi tính phí khi chưa được duyệt. Khi có phép thử thật, đối chiếu video trả về với video 3D theo đúng mốc hành động và máy. Ghi riêng sai lệch do model sinh video.

### Mẫu báo cáo sau mỗi đợt

1. **Phạm vi.** Ghi phiên bản code, dữ liệu, model, luật, renderer, cấu hình máy, hash và các shot đã kiểm.
2. **Lỗi trước sửa.** Nêu yêu cầu gốc, cách tái hiện, kết quả thực tế, tầng đầu tiên làm mất nghĩa và bằng chứng xác nhận nguyên nhân.
3. **Thay đổi.** Liệt kê file và hàm đã sửa, phần tái sử dụng, lý do cần class mới nếu có, ảnh hưởng đến dữ liệu cũ và quyền duyệt.
4. **Xác minh.** Ghi lệnh đã chạy, mã thoát, số ca đạt, trượt và bỏ qua. Đính kèm số đo trước/sau, thời gian, bộ nhớ, số lần thử, ảnh và MP4 có thể mở lại.
5. **Kết luận.** Ghi kết quả từng cấp, từng tập dữ liệu, các yêu cầu còn chặn và quyết định cần duyệt. Với lỗi còn lại, chỉ rõ bước tiếp theo và điều kiện để kiểm lại.
6. **Hoàn tác.** Ghi cách khôi phục phiên bản code và luật trước đợt, chọn lại đúng bản đã ghim và làm mới riêng dữ liệu dẫn xuất bị ảnh hưởng. Giữ nguyên nguồn, lịch sử duyệt, bản tốt trước đó và bằng chứng chẩn đoán.

**Việc đầu tiên khi nhận bàn giao** là tái hiện ba ca mất nghĩa trên bản sao cô lập gồm hai tay giữ một vật, đổi vùng cần thấy và trạng thái đầu SC02_SH04. Xác định tầng sai đầu tiên trước khi thay đổi camera hoặc tạo lại bất kỳ kế hoạch shot nào.
