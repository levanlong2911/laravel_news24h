# Phase 5 • Địa điểm, ảnh nền và bối cảnh 3D

**Bản chốt kỹ thuật đề xuất để duyệt trước khi code • 16/12/2026**

Phạm vi là workflow Moto. Các tên v7, composer v5, bảng và route mới dưới đây là đề xuất. Giữ nguyên dự án đã ghim v6. Không gộp sửa DNA, thiết kế, kịch bản hay luật kiểm shot vào đợt này.

## 1. Mục tiêu nghiệm thu

Một lần tạo Phase 5 sinh một tài liệu dùng chung. Mỗi LOC mô tả một nơi có kích thước, vật thể, kiến trúc và nguồn sáng. Mỗi BG chọn một góc của nơi đó để phục vụ một hoặc nhiều phần kịch bản. Cùng LOC có thể dùng chung một ảnh nếu khu vực hành động, bố cục, ánh sáng và trạng thái vật thể tương thích. Đổi góc nhìn vẫn dùng lại mặt bằng.

Người dùng phải kiểm được ba việc trước khi trả phí ảnh. Đọc beat cạnh bố cục dự kiến, xoay xem mặt bằng 3D, rồi xem qua camera của từng BG với vùng cắt cuối. Sau đó duyệt chữ và mặt bằng một lần, render ảnh chuẩn trước, render biến thể sau. Người dùng vẫn được chọn từng ảnh. Dựng thử 3D bằng dữ liệu có sẵn không gọi API sinh nội dung.

Ảnh sạch dùng cho keyframe. Manifest 3D dùng để dựng hình trong Studio và shot. Ảnh chỉ là một cách nhìn vào cùng địa điểm. Một ảnh không xác định đủ hình học bị khuất. Phạm vi chất lượng 3D đợt này là đúng bố cục, tỷ lệ, ánh sáng chính và vật mốc. Chất lượng điện ảnh của video cuối cần nghiệm thu riêng.

## 2. Hiện trạng và nguyên nhân cần sửa

Mẫu đối chiếu là Shadow Rider a3508cf0, kịch bản rev 4, Locations rev 3, prompt rev 11, MotoLocations 6.0.1. Kiểm lại ID đầy đủ và hash trước khi dùng làm dữ liệu chuẩn vì project có thể đổi sau ngày khảo sát.

| Hiện tượng | Nguyên nhân cần xử lý | Nơi xử lý |
|---|---|---|
| Ba LOC chỉ dựng sàn mặc định | Dữ liệu sau compactData thiếu kind, kích thước có cấu trúc và footprint. ID O01 bị vòng dựng bỏ qua | MotoLocationPlanner, Moto3DEnvironmentCatalog |
| BG01 thấy cả phòng, BG04 và BG06 gần trùng | Mô tả toàn cảnh lấn át phạm vi khung. BG06 cần mặt đường cho hiệu ứng cuối | Prompt Phase 5, filmParts, composer và chỉ dẫn biến thể |
| BG03 đổi tường đặt kệ, bàn có thể chắn cửa | Vị trí viết lại độc lập theo từng BG | Mặt bằng LOC02, trạng thái vật, kiểm giao nhau |
| BG05 nhìn dọc đường | Chính mô tả góc máy yêu cầu nhìn dọc. Beat cần thấy bên hông và hơi phía sau | Chọn lại camera từ beat trước khi viết prompt ảnh |
| Nắng thay đổi theo máy | Mỗi BG dùng lại mô tả tương đối với máy | Ghim ánh sáng theo LOC và thời điểm, tính lại quan hệ với máy |
| Đưa v7 vào ngay sẽ chặn Scene và Shot | MotoScenes và MotoShots so sánh trực tiếp với v6 | Đọc đúng từng phiên bản, giữ kiểm nguồn |
| Studio vẫn dùng cảnh mẫu | Màn hình và bộ dựng Studio đang chọn bộ cảnh cố định | Thêm lựa chọn bối cảnh dự án và nối tới renderer thật |

## 3. Thứ tự triển khai và điểm dừng

Mỗi đợt có một thay đổi có thể kiểm riêng. Nếu không đạt điều kiện của đợt thì sửa tại đợt đó, chưa bật mặc định hoặc tạo dữ liệu tính phí.

### Đợt 0 • Ghi mốc trước khi thay đổi

1. Ghi Git HEAD, trạng thái file kể cả untracked, phiên bản PHP, DB test tách biệt. Không reset thay đổi sẵn có. Trước migration sao lưu và kiểm khả năng phục hồi trên bản sao.
2. Xuất mẫu đã loại thông tin riêng tư gồm tài liệu v6, dữ liệu sau chuẩn hóa, prompt thực gửi và hash, lựa chọn ảnh, nguồn Phase 6–7, một shot và một preset Studio đã lưu. Không ghi token, URL ký hay nội dung .env.
3. Chạy lại nhóm test hiện có của Locations, Anchor, Scene, Shot, 3D và Studio. Ghi từng tên ca, bộ dữ liệu và nguyên nhân lỗi sẵn có. Đo SQL ở cùng project, cùng quyền, bộ ảnh đầy đủ và project trống. Lưu ảnh chụp sáu BG cũ để so sau.
4. Chốt danh sách file bằng tìm kiếm LOCATIONS_FORMAT_V6, moto-locations-v6, moto-locations-plan-v6, compactData, filmParts, environment.place, approvedSource, tên composer và tên catalog. Số dòng phía dưới là mốc tra cứu, ưu tiên tên hàm.

**Đạt khi** có thể chạy lại mẫu v6 không gọi API và biết chính xác giá trị nào phải giữ nguyên.

### Đợt 1 • Chốt phân công dữ liệu

| Dữ liệu | Nơi quyết định | Quy tắc |
|---|---|---|
| Beat, tác vụ, kết quả, thứ tự, thế giới, hero và kết phim | Kịch bản được ghim | Phase 5 chỉ chọn nơi và góc phục vụ đúng hành động |
| Hình dạng, kích thước xe, chi tiết bánh | Thiết kế được ghim | Chỉ dùng để kiểm chỗ trống, không đưa xe vào ảnh sạch |
| Vị trí kiến trúc, vật cố định, hướng đường | LOC | Dùng chung cho mọi BG cùng nơi |
| Ánh sáng | LOC và ID thời điểm | Cùng thời điểm giữ nguyên hướng thế giới |
| Vật di chuyển, vùng thấy, camera, vùng hành động | BG gắn uses | Chỉ ghi thay đổi có căn cứ. Không di chuyển kiến trúc |
| Tỷ lệ, độ phân giải, vùng cắt, giới hạn ảnh gửi kèm | Policy và registry đang ghim | Code tính, AI không tự quyết |
| Khung hình và chuyển động cuối | Shot đã duyệt | Camera BG là điểm tham chiếu, không ghi đè đường máy của shot |

Đọc lại MotoLocations::filmInputs() trước khi thêm trường. Đã có main_idea, hero_beat, final_payoff, world và dữ liệu từng beat gồm purpose, visual_intent, action, result, transition_intent, sound_intent. Chỉ bổ sung thông tin còn thiếu như vùng cắt và kích thước cần giữ chỗ nếu nguồn cung cấp. Không chuyển cả tài liệu thiết kế vào tất cả BG.

### Đợt 2 • Viết dữ liệu thử trước khi sửa prompt

Tạo ba fixture test LOC01, LOC02, LOC03 cùng sáu camera và một mẫu khác hoàn toàn, chẳng hạn xưởng trong nhà với hai vùng làm việc dùng chung một ảnh. Mẫu viết tay chỉ dùng trong test, không cập nhật dữ liệu Shadow Rider. Kiểm tra cách catalog đọc từng trường bằng Moto3DEnvironmentCatalog::instance() và problems().

Ví dụ **một phần dữ liệu chuẩn hóa đưa vào thư viện**, chưa phải toàn bộ câu trả lời API. Các số là giả định thử.

```json
{
  "id": "LOC01",
  "kind": "studio",
  "setting": "interior",
  "dimensions": {
    "length_m": {"value": 5},
    "width_m": {"value": 4},
    "height_m": {"value": 3}
  },
  "zones": [
    {"id":"Z01","kind":"work","footprint":{"x_m":0.5,"y_m":1,"size_x_m":3,"size_y_m":2}}
  ],
  "set_design": {
    "objects": [
      {
        "id":"OB01","kind":"table","name":"Drafting table","present":true,
        "footprint":{"x_m":1,"y_m":1.5,"size_x_m":1.6,"size_y_m":0.8},
        "height_m":{"value":0.8},"facing":"south","tilt_deg":15
      }
    ]
  }
}
```

Quy ước mét. x tăng về đông, y tăng về bắc, h là độ cao. Gốc tại góc tây nam miền dựng. length chạy theo x, width theo y. footprint dùng góc x và y nhỏ nhất, không dùng tâm. Ví dụ tâm trên sàn trong Three.js là [1.8, 0, -1.9]. Dùng Moto3DCoordinates::footprintToWorld và locationToWorld. Kiểm enum facing và zone theo catalog phát hành trước khi đóng schema. Khi quay vật, không hoán đổi kích thước hai lần. Phân biệt tọa độ mặt bằng với hệ mm của xe.

### Đợt 3 • Dựng mặt bằng dùng chung

- Giữ Moto3DEnvironmentCatalog làm nơi chọn mẫu. Thêm phiên bản catalog cho v7, giữ nguyên file và hash cũ. Thêm lớp dựng đề xuất MotoEnvironmentBuilder nhận LOC đã chuẩn hóa và danh sách BG liên quan. Trả manifest nền dùng chung, trạng thái khác biệt từng BG, camera, giả định và lỗi theo đường dẫn.
- Trong app/Video/Moto3D/Moto3DEnvironmentCatalog.php kiểm releaseFor, choose, instance, problems và sourceProblems. Dùng ID OB01 ổn định cho v7, kiểm toàn bộ tham chiếu tới vật trong zone, changes, visible_objects, continuity và shot. Không đổi O01 của v6. Nếu đầu ra cũ của phase sau cần O01, dùng bảng ánh xạ hai chiều tại một nơi và kiểm trùng.
- Kiểm số hữu hạn, chiều dương, ID duy nhất theo phạm vi, vật trong miền dựng, vùng đặt vật, cửa không vượt tường, vật đặc không chắn lối cửa, hướng nhìn khác điểm đặt máy, 0 < góc nhìn < 180 độ. Phân biệt vật nằm trên bàn, vùng làm việc và vật đặc để không chặn nhầm do hình chiếu trùng.
- Lỗi thiếu vật bắt buộc, camera không hợp lệ hay chỉ dựng được sàn mặc định phải chặn duyệt v7 và ghi LOC/BG, trường, giá trị, cách khắc phục. Vật trang trí chưa hỗ trợ có thể dùng khối thay thế có cảnh báo. Không áp quy tắc này hồi tố cho v6.
- Ưu tiên số liệu đã có. Kích thước dựng do AI đề xuất phải ghi giả định và đơn vị để người duyệt biết. Không tự sinh vị trí bằng việc dò từ tiếng Anh trong PHP.

### Đợt 4 • Hoàn thiện bộ dựng 3D thực tế

Sửa đồng bộ catalog, kiểm manifest và public/assets/js/moto3d/environment-builder.js. Xác minh hình học trên khung render, không dừng ở JSON.

1. Studio thiết kế có cửa sổ đúng tường, bàn nghiêng quanh trục mặt bàn, chân bàn đứng thẳng, ghế, vật liệu và nguồn sáng cửa sổ.
2. Xưởng có cửa cuốn với khoảng mở thật, bệ, kệ, xe đẩy và bàn. Chia tường quanh lỗ cửa. Không đặt tấm màu giả cửa lên tường kín. Tạo vùng dành cho di chuyển bánh.
3. Ngoại cảnh có trục và rộng đường, lề, dải cồn cát một phía, mặt đất thoáng phía kia, chân trời, hướng mặt trời. Tận dụng phần dựng cồn cát và trời của Studio nếu tương thích. Ghim seed địa hình để đổi máy không đổi đường đỉnh cát.
4. Dùng cùng vector từ mặt đất hướng về mặt trời, azimuth 0° bắc tăng về đông, elevation tính từ chân trời. Tia sáng đi ngược vector này. Kiểm bằng bóng một cọc thử khi đổi máy 90°. Cọc thử chỉ có ở lớp kiểm tra.
5. Tách lớp chẩn đoán gồm vùng hành động, hình bao xe, vạch crop, lưới, nhãn và tia nắng. Tắt toàn bộ khi xuất ảnh sạch và ảnh hướng dẫn cho model.

**Đạt khi** xem được sáu camera từ ba fixture, đổi camera không làm vật cố định nhảy vị trí. Chụp ảnh kiểm bằng renderer thật của dự án. Không coi việc có nhiều hơn một mesh là đủ.

### Đợt 5 • Viết schema và chuẩn hóa v7

Tạo thư mục release mới bên cạnh resources/ai/moto/releases/moto-current-db-20261210-story-world-v1. Kế thừa các phần còn dùng của MotoLocations-6.0.1.schema.json. Đăng ký MotoLocations@7.0.0, format moto-locations-v7, planner moto-locations-plan-v7, composer phase5-background-prompt-v5 và checker riêng. Giữ envelope, status, flags, IDs nguồn, continuity và unplated tương thích với cơ chế hiện có.

**Các nhóm dữ liệu bắt buộc về mặt chức năng**

| Nhóm đề xuất | Dữ liệu AI cần trả | Xử lý sau khi nhận |
|---|---|---|
| locations | id, name, kind, setting, space, dimensions, zones, architecture, objects, identity_rules, lighting_states, assumptions | Dựng duy nhất một bản chuẩn hóa cho mỗi LOC |
| dimensions, zones | chiều dài, rộng, cao theo mét, zone có id, kind, chức năng và footprint | Cao có thể null ngoài trời. Miền dựng hữu hạn khác kích thước thực toàn cảnh |
| architecture | id, loại, tường gắn, khoảng cách từ đầu tường, rộng, cao, cao độ đáy, vật liệu | Tường bắc/nam đo từ tây, đông/tây đo từ nam. Cửa không vượt chiều cao tường |
| objects | id, kind, name, zone, footprint, height_m, facing, material, condition, present, tilt_deg khi cần | Đưa vào set_design.objects, kiểm zone, dùng hướng north/south/east/west |
| terrain | vùng đường, hướng trục, kích thước, bề mặt, vùng lề, địa hình và phía tương ứng | Chỉ dùng cho nơi có địa hình đó. Mô tả bằng vùng có số đo và hướng, không đoán từ tên |
| lighting_states | id, thời điểm, thời tiết, khí quyển, trạng thái nền, nguồn sáng chính, hướng và độ cao mặt trời nếu có | Cửa sổ hoặc đèn liên kết ID vật thật. Không áp hướng mặt trời cho mọi phòng |
| backgrounds | id, name, location, uses, sharing, lighting_id, framing, visible_objects, visible_architecture, set_state, avoid | Mỗi BG có đúng một framing, ánh sáng và danh sách vật thuộc LOC đó |
| uses | beat, part, sequence, zone | Giữ kiểm độ phủ từ planner. Mọi phần phải có BG hoặc lý do unplated hợp lệ |
| framing | camera_m, target_m, vfov_deg, composition, visible_surfaces, action_space, horizon, required_landmarks | camera và target dùng x_m, y_m, h_m. Góc mở dọc tính bằng độ. Vùng hành động là hình bao trong không gian, gồm footprint và cao độ dưới/trên |
| set_state.changes | ref, zone, footprint mới khi di chuyển, condition, present | Áp lên bản sao riêng cho BG. Không sửa trực tiếp LOC, không rò sang BG khác |

Trường camera số là nguồn duy nhất cho hướng nhìn. Bỏ camera và composition cũ khỏi view v7. Không để AI viết lại hướng máy riêng bằng văn xuôi. Không yêu cầu AI trả đồng thời tọa độ thế giới, tọa độ Three.js, tiêu cự và góc mở. PHP tính hướng và phép chiếu. Định nghĩa horizon theo visible hoặc excluded hoặc unrestricted. Vật ngoài khung không bắt buộc xuất hiện trong ảnh.

Giữ cách mã hóa gọn ở mảng lặp đã ổn định. Nhóm mới có nhiều số và ID nên dùng object đóng có tên trường. Không tạo nhiều nhánh oneOf cho từng loại phòng. Với trường không áp dụng, quy ước null hoặc [] nhất quán theo schema. Ghi rõ thứ tự cột và test nếu vẫn dùng tuple. Thiết kế schema gửi API qua StructuredOutputSchema của dự án, kiểm bản thật sau chuyển đổi, không lấy việc JSON parse thành công làm bằng chứng API chấp nhận. Đo kích thước request, số token, giới hạn phản hồi và kiểu lồng. Nếu provider từ chối grammar thì thu gọn schema trước khi phát hành, không tự thử lại tính phí ở chế độ lỏng.

### Đợt 6 • Viết lại prompt Phase 5

Giữ một lượt sinh địa điểm. Rút các đoạn lặp về mô tả toàn phòng, thay bằng trình tự quyết định dưới đây. Áp dụng chung cho mọi dự án Moto chạy v7, không nhúng tên Shadow Rider, ID mẫu, số lượng 3 LOC hay 6 BG vào prompt hệ thống.

> Read the approved beats in order. Identify the action, visible result and space needed for each beat portion. Reuse a place when the story stays there. Define its fixed layout and light once. Mark invented set dimensions as staging assumptions.
>
> For each plate, choose the smallest useful view that leaves the action readable inside the delivery crop. Set one camera and target in world coordinates. List only the surfaces, architecture and objects seen from that camera. Describe the empty space the action will occupy. Preserve fixed positions and the world direction of light across views.
>
> Share a plate only when the same framing, light and set state serve the actions. When a new view is needed, change the camera or framing for a visible story reason. Keep people, the subject vehicle, loose vehicle parts and effects produced by the action out of the clean plate. Report unresolved conflicts using the schema.

Prompt thực tế còn phải giữ quy tắc nguồn, schema, continuity và xử lý xung đột của release. Người duyệt đánh giá đúng ý kịch bản. PHP kiểm cấu trúc, tham chiếu, hình học và trạng thái, không suy diễn nội dung từ từ khóa.

### Đợt 7 • Dùng chung một bộ dữ liệu cho prompt ảnh và dựng 3D

1. Tại app/Video/Moto/MotoLocationPlanner.php tách đọc v7 riêng, không sửa compactData v6. Chuẩn hóa một lần, lập chỉ mục theo LOC và BG, áp thay đổi trước khi lấy vật nhìn thấy. Dùng lại portions, kiểm vùng phục vụ và quan hệ chuẩn/biến thể khi tương thích.
2. Tạo nhánh ghép mới cạnh filmParts. Thứ tự là khung hình đích, góc nhìn, vùng trống, bề mặt và vật bắt buộc trong khung, ánh sáng quy đổi, thông tin nhận diện chung ngắn, điều cần tránh. Không nối lại danh sách toàn phòng hoặc câu camera cũ ở cuối.
3. Đăng ký v5 trong app/Video/Locations/LocationReferencePrompt.php và config/video.php. Tại MotoLocationImagePlan::instruction và LocationReferenceService::instruction, spec kiểm cả prompt chữ và chỉ dẫn cuối gửi model. Cùng nội dung đích cho ảnh chuẩn và biến thể. Với biến thể, ảnh chuẩn giữ nhận diện, góc của ảnh chuẩn không chi phối góc mới.
4. UI cho xem đúng phần chữ cuối, thứ tự ảnh đầu vào và vai trò. Ghi hash prompt, chỉ dẫn, ID và hash từng file, model, kích thước, phiên bản composer và camera. Kiểm request cuối bằng HTTP fake. Không ghi khóa API hay ảnh base64 vào log.
5. Tách chế độ có ảnh hướng dẫn 3D thành tùy chọn thử nghiệm tắt mặc định. spec hiện chỉ tạo mảng 0 hoặc 1 nguồn. Muốn gửi 2 ảnh phải kiểm registry, client, giới hạn định dạng, kích thước, cách đóng gói, thứ tự và hash. Ảnh 1 là chuẩn nhận diện, ảnh 2 là góc nhìn. Nếu không hỗ trợ thì vô hiệu hóa tùy chọn và báo nguyên nhân, không tự bỏ một ảnh.

**Ví dụ phần chữ đích BG05 để dev so với request**

> Empty pale hard-packed road seen broadside from the open shoulder, looking slightly toward the departing side of the route. The road crosses the frame diagonally. Keep the central strip clear for a side/rear three-quarter view and leave open road ahead. A low dune ridge runs beyond the far shoulder. Keep both road edges legible. No central vanishing point, vehicle, rider or lettering.

Bổ sung hướng sáng tính từ LOC03 và camera thật. Không dùng đoạn mẫu này cho mọi con đường. BG06 chỉ cần mặt đường nhận sáng, không tạo hình vệt xoáy hay bóng xe trước.

### Đợt 8 • Tương thích dữ liệu từ Phase 5 sang các phase khác

| File hoặc nhóm | Công việc bắt buộc |
|---|---|
| app/Video/Moto/MotoContract.php, MotoPipelineRelease.php | Đăng ký format, chọn theo release được ghim, không thay tất cả chuỗi v6 thành v7 |
| MotoLocations.php, MotoLocationsCheck.php | Chọn input, schema, checker, chuẩn hóa đúng phiên bản. Format lạ báo lỗi rõ |
| app/Services/Video/LocationWriterService.php và Script/LocationHistoryBuilder.php | Hiển thị lịch sử đúng định dạng. Không đọc dữ liệu gọn như dữ liệu đã chuẩn hóa |
| MotoScenes.php gần dòng 187, MotoShots.php gần dòng 240 | Cho v7 đi qua nhánh tương thích, vẫn so stage_id và content_hash, bảo vệ dữ liệu khác project |
| MotoSceneFilmInput.php, MotoShotFilmInput.php | Truyền ID, vùng, dữ kiện nhìn thấy, thay đổi và góc cần thiết. Giữ thông tin để tra lại hình học, không nhân bản manifest trong từng beat |
| Video3DSourceService::filmShotSources, Video3DShotService::forExecution, Moto3DShotDraft::build | Tra đúng môi trường đã ghim của shot. Kiểm BG thuộc LOC và nguồn đó. Giữ nhánh dữ liệu cũ |
| Luồng Reference, Keyframe, Clip, Film | Test đọc dữ liệu đã ghim, crop và hash liên quan. Chỉ sửa nơi thực sự không đọc được v7 |

Đăng ký một hàm phân loại format dùng chung. Tách quyền đọc lịch sử khỏi điều kiện tạo lượt mới. V7 không được lấy v6 thiếu tọa độ rồi tự gắn nhãn đã đủ 3D. Với dữ liệu thiếu, UI báo xem được ảnh cũ và cần tạo bản v7 để dựng mặt bằng đầy đủ.

### Đợt 9 • Lưu phiên bản và duyệt trước khi render

Đề xuất bảng video_3d_environments vì môi trường có vòng đời riêng trước shot. Một dòng cho một phiên bản của một LOC, chứa camera của các BG thuộc LOC đó. Không tạo bản sao bảng kịch bản hay bảng ảnh.

- Khóa chính và khóa ngoại dùng đúng kiểu DB hiện hành. Lưu project_id, locations_stage_id, location_key, revision, status, source_sha256, catalog_sha256, builder_version, manifest_sha256, manifest_json, cameras_json, assumptions_json, issues_json, created_by, approved_by, approved_at, timestamps. Dùng cơ chế lưu quyết định và file hiện có nếu đủ khả năng liên kết.
- Unique (project_id, locations_stage_id, location_key, revision). Index tra theo project, stage, location và source_sha256. Ghi operation ID để chống gửi lặp. Cùng đầu vào và cùng phiên bản dựng trả lại kết quả đã xong còn nguyên vẹn. Không ép unique theo hash nếu cần lưu các lần thất bại.
- Trạng thái đề xuất building → ready → approved hoặc building → failed. Tình trạng cũ so với nguồn hiện tại tính khi đọc. Giữ lịch sử duyệt và file. Không sửa đè manifest đã duyệt.
- Hash đầu vào theo JSON chuẩn của dự án, bao gồm nguồn chữ, LOC, BG, trạng thái, camera, crop, catalog, phiên bản dựng và seed. Không băm timestamp hoặc thứ tự key của object. Giữ thứ tự mảng mà nghiệp vụ phụ thuộc. Tách hash file ảnh, hash môi trường và hash tập lựa chọn để tránh vòng phụ thuộc.
- Lưu danh sách ID và hash môi trường được chọn cùng quyết định duyệt bộ chữ. Kiểm đủ mỗi LOC đúng một phiên bản. Không chọn theo "bản mới nhất" ở lúc dựng shot.

**Trình tự xử lý yêu cầu**

1. GET /locations và /3d-assets chỉ đọc. Thêm tab Environment vào màn hình hiện có qua Video3DAssetScreenService. Nút xem chuyển đúng stage và BG. Không tự dựng, ghi DB hay tự duyệt khi tải trang.
2. POST đề xuất /{id}/3d-assets/environments/build nhận stage_id, content_hash, prompts_hash, expected_version, operation_id và LOC cần dựng. Kiểm quyền dự án, kiểm stage thuộc project, gọi inspect hoặc prepareSource với bộ shown. Không yêu cầu approvedSource vì bước đó cần cả ảnh.
3. Khóa project khi giữ chỗ. Dựng ngoài transaction. Trước khi ghi ready, khóa lại, so nguồn mới, quyền, hash, phiên bản và token lượt. Nếu đã đổi thì đóng đúng lượt cũ, không công bố. Hai lượt đồng thời không tạo hai bản dùng chung ID. Có đường phục hồi lượt treo.
4. UI hiển thị mặt bằng, camera từng BG, khung cắt, phần việc trong beat, giả định và lỗi. Nút “Duyệt chữ và mặt bằng” gửi toàn bộ ID, hash đã xem và phiên bản lựa chọn. Không cần duyệt thủ công từng vật.
5. POST đề xuất /{id}/locations/approve-layout. Trong cùng transaction, khóa project rồi các dòng môi trường theo thứ tự cố định. Kiểm lại nguồn, từng manifest và quyền. Dùng lại confirmSource và cơ chế applyTextApproval hiện có, tránh gọi ghi duyệt hai lần. Ghi nhóm lựa chọn và lịch sử cùng lúc. Nếu một LOC lỗi thì rollback toàn bộ. Lặp cùng operation_id trả lại kết quả, đổi payload với ID cũ bị từ chối.
6. V7 chỉ nhận render khi server xác nhận nhóm vừa duyệt. Kiểm cả POST trực tiếp, retry, worker và trước từng HTTP. V6 giữ luồng chấp nhận chữ lúc render. Không giữ transaction trong lúc gọi HTTP. Không tự gửi lại yêu cầu tính phí khi chưa rõ kết quả trước.
7. Đổi ảnh chuẩn làm mất hiệu lực biến thể phụ thuộc vào ảnh đó. Đổi camera làm cũ BG liên quan và nhánh sử dụng nó. Nếu thay cả stage, giữ quy tắc ghim stage hiện có, không tự chuyển ảnh cũ sang stage mới chỉ vì trùng mã BG.

### Đợt 10 • Nối màn hình, Studio và shot

- routes/web.php nhóm locations khoảng dòng 214 và 3d-assets khoảng dòng 264. Dùng middleware và kiểm quyền dự án như route đang có. Controller đọc form và gọi service. Repository đọc theo lô. Blade chỉ trình bày. Không query theo từng BG, không đưa toàn bộ mesh vào danh sách.
- Màn Locations giữ các nút cũ. Bổ sung cột hoặc vùng thu gọn “Yêu cầu từ kịch bản”, “Khung hình”, “Xem 3D”, “Nguồn ảnh”. Cho xem ảnh chuẩn và biến thể cạnh nhau. Giải thích nút bị khóa ngay tại BG. Không thêm các tab chưa có chức năng.
- Tại Video3DStudioService, bộ xác thực revision Studio và public/assets/js/moto3d/studio-scenes.js thêm nguồn “Bối cảnh dự án”. Chọn môi trường đã duyệt và BG, lưu ID cùng hash vào revision. Giữ nguyên preset cố định. Preview, render nền và file xuất phải cùng dùng manifest đã chọn. Kiểm bằng một vật mốc có vị trí khác preset.
- Với shot v7, tra từ nguồn chữ và BG mà shot ghim. Không tự lấy lựa chọn hiện tại của Studio. Đổi nguồn trong khi dựng phải báo cũ, không âm thầm dùng sàn mặc định. Kiểm vị trí xe, mặt tiếp xúc, hướng chạy, va chạm, vật che và vùng cắt theo đường máy của shot.
- Xem mặt bằng không phụ thuộc shot hay xe đã duyệt. Dựng shot hoàn chỉnh vẫn theo điều kiện hiện hành. Trong mẫu khảo sát, shot rev 2 chưa đạt và hai mô hình xe còn proposed. Cần kiểm riêng lỗi evidence_refs và target_ref khi có shot mới. Không bỏ chốt duyệt hoặc sửa Phase 6 chỉ vì thông báo fallback moto-scenes-v4.

### Đợt 11 • Nghiệm thu offline

| Ca kiểm | Kết quả bắt buộc |
|---|---|
| Đọc lại v6, ghi nhận v7, format lạ | v6 giữ prompt, hash và lựa chọn cũ. v7 đúng nhánh. Format lạ báo rõ |
| Tọa độ phòng, hướng vật, máy quay và nắng | PHP và JS cùng tâm, cùng chiều. Quay máy không quay nắng |
| Vật sai zone, ID trùng, vật ẩn được yêu cầu, bàn chắn cửa, thiếu kích thước | Báo đúng path và lý do. Không công bố bản dựng thiếu |
| Một LOC ba BG và hai beat chung một BG | Không nhân ba mặt bằng. Không bắt tạo ảnh cho mỗi beat |
| Hai BG khác camera nhưng có cùng ảnh chuẩn | Chỉ dẫn đích khác đúng yêu cầu. Kiểm request cuối sau client |
| Crop, vật bị che, logo debug | Vùng hành động thấy đủ. Kiểm hình bao bằng phép chiếu và xem occlusion thực tế. Ảnh xuất sạch |
| Quyền người khác, stage khác project, sửa hash, nguồn đổi giữa lượt | Không duyệt, không gửi HTTP và không thay nguồn đang dùng |
| Hai request build hoặc duyệt, lỗi giữa transaction, worker cũ | Không nhân bản, không duyệt dở, không ghi đè kết quả mới |
| File chuẩn hoặc ảnh hướng dẫn mất, sai hash, provider hỗ trợ một ảnh | Chặn đúng thao tác, không tự hạ chế độ. Mọi thao tác thử nghiệm dùng mock |
| Scene → Shot → Studio → render ngắn bằng fixture | Môi trường đúng bản đã ghim, không rơi xuống preset hoặc sàn trống |
| Hiệu năng | GET /locations giữ mục tiêu ≤15 SQL, 0 SQL từ Blade, 0 ghi GET. Đo với 1, 6 và 30 BG. Số query không tăng theo từng BG. Đo riêng tab Environment |
| Hồi quy | Chạy lại bộ test từ đợt 0, thêm test PHP/JS, route, migration và rollback trên DB test. Không có ca hỏng mới hoặc ca bị bỏ qua để đạt |

Bàn giao log lệnh, số test, dữ liệu fixture, hash mẫu, số query, ảnh chụp sáu góc, request mô phỏng đã loại bí mật và danh sách lỗi còn mở. Chỉ xóa nhánh thử không còn người gọi và có test thay thế. Không xóa reader, catalog, composer, migration hoặc preset mà lịch sử còn cần.

### Đợt 12 • Phát hành giới hạn

1. Tạo migration bổ sung, seeder prompt và schema mới có thể chạy lặp. Phát hành bằng quy trình DB hiện có. Không ghi đè rev 11 hoặc schema 6.0.1. Nếu ID đã tồn tại khác hash thì dừng.
2. Tạo release kế thừa đúng release gốc, ghim ID và hash thật của Phase 5 mới cùng phiên bản xử lý tương ứng. Kiểm resolver từ project tới payload thực. Chỉ seed chưa đủ để project dùng bản mới.
3. Giữ default_release. Dùng bản sao thử nghiệm đã xác minh quyền và nguồn, hoặc chuyển project thử bằng lệnh chuyển release của dự án sau khi kiểm điều kiện. Nếu lệnh chặn do đã có dữ liệu phụ thuộc, không ép cập nhật trực tiếp DB. Chọn project thử phù hợp.
4. Triển khai reader tương thích trước writer. Đồng bộ worker và cache cấu hình. Thử đọc lịch sử cũ. Khi rollback, ngừng phát sinh lượt v7, giữ reader v7 và dữ liệu đã lưu, chuyển mặc định cho dự án mới về bản trước. Không hạ bảng có dữ liệu đang dùng.

### Đợt 13 • Chạy thử Phase 5 có phí sau khi được phép

Kiểm dự toán từ registry và model thực tại thời điểm chạy. Hiển thị tách lượt viết nội dung, số ảnh chuẩn, biến thể, thử A/B và phí thử lại. Không lấy mức 1,5 USD trong review làm cam kết. Người dùng chủ động bấm tạo. Giữ nguyên kịch bản, DNA, thiết kế và model sheet nếu nguồn tương thích. Đối chiếu bản mới với beat trước khi duyệt. Nếu model trả thiếu cấu trúc, lưu bằng chứng và báo lỗi, không tự gửi thêm lượt.

### Đợt 14 • Nghiệm thu sáu góc của Shadow Rider

Bảng sau là ca kiểm theo đúng kịch bản mẫu. Với dự án khác, đi theo uses và nội dung beat tương ứng. Tỷ lệ diện tích là mục tiêu thử bằng mắt trong vùng xuất cuối, không phải điều kiện PHP chặn tất cả dự án.

| Beat và BG | Góc và không gian cần thấy | Dấu hiệu phải sửa |
|---|---|---|
| B01 • BG01 • LOC01 | Cận chéo xuống bàn nghiêng, mặt bàn chiếm khoảng 75–85%, có hướng sáng cửa sổ bên trái, chừa khoảng cho giấy và bút | Toàn cảnh phòng, bàn bị cắt khỏi tâm, đã có tay hoặc nét vẽ |
| B02 • BG02 • LOC02 | Trung cảnh trước chếch 3/4, bệ và lối đưa bánh trước vào xe. Có mốc xe đẩy, tủ dụng cụ khi nằm trong góc | Lối đi bị chắn hoặc chỗ lắp bánh mất khi cắt dọc |
| B03 • BG03 • LOC02 | Nhìn ngang bệ, giữ khoảng cho xe và việc lắp bánh sau. Tường sau chủ thể theo đúng vị trí máy. Kệ vẫn ở tường phải của xưởng | Lặp lại BG02, kệ đổi tường, bàn chắn cửa cuốn |
| B04 • BG04 • LOC03 | Góc 3/4 ngang thấp, vùng trống vừa trọn xe đứng, lề phẳng và đường viền cồn cát, nắng cuối ngày | Góc chỉ thấy mặt đường hoặc không còn chỗ cho toàn xe |
| B05 • BG05 • LOC03 | Góc bên hông hơi sau theo chiều chạy, đường đi chéo qua khung, chừa phía trước để đọc hai bánh và chuyển động | Đường đâm thẳng vào điểm tụ giữa ảnh, trùng góc hero hoặc đảo phía cồn cát |
| B06 • BG06 • LOC03 | Cận mặt đường cạnh bánh sau dừng, khoảng 85–95% nền đường, không chân trời. Chừa vùng nhận hình sáng | Lặp toàn cảnh BG04, có sẵn vệt xoáy, bóng xe hay mặt trời sai phía |

BG06 thử hai vị trí không tốn phí trong preview. Nếu chỉ lấy mép bánh, thử máy thấp nhìn xuống nền. Nếu phải thấy trọn bánh và không có chân trời, thử máy cao hơn đỉnh bánh và chúc xuống. Dùng hình bao và hướng nắng kiểm đường chiếu qua bánh tới vùng đất nhìn thấy. Khi có mô hình xe thật, kiểm thêm khe xuyên sáng và các chi tiết che. Nếu không tạo được hình sáng cuối, báo xung đột cho người duyệt, không vẽ sẵn lên nền.

Với chính sách đang khảo sát, keyframe master 3840×2160 rồi cắt giữa 9:16. Đề xuất thử nền 2048×1152 khi registry hỗ trợ. Mô phỏng vùng giữa rộng 648 px, từ x=700 đến trước x=1348. Đây là lớp xem thử trên nền. Keyframe thật dùng MotoKeyframeFramingService và chính sách đã ghim. Kiểm riêng việc xe dài bị cắt đầu hoặc đuôi sau crop. Nếu không đủ chỗ, lùi máy hoặc chọn góc phù hợp rồi xem lại. Không kéo méo vật, không ép mọi release về 16:9.

### Đợt 15 • Nghiệm thu bằng ảnh thật và quyết định mở rộng

1. Duyệt đúng bộ chữ và môi trường đã xem. Render và chọn BG01, BG02, BG04 trước. Đối chiếu ảnh từng nơi với preview, chưa đạt thì dừng nhánh phụ thuộc.
2. BG03 dùng BG02 làm chuẩn. Bản A chỉ dùng ảnh chuẩn. Bản B thêm ảnh hướng dẫn 3D nếu đường truyền đã hỗ trợ. Giữ cùng văn bản đích, model, chất lượng, kích thước và seed nếu có thể. Đánh giá đổi góc, giữ vật mốc, chất liệu và vùng hành động. Không chọn bản B chỉ vì có thêm ảnh. Một cặp thử chỉ đủ chọn cho shot mẫu.
3. BG05 và BG06 cùng dùng BG04 chuẩn. So ba ảnh cạnh nhau cả khung rộng và vùng dọc. Đạt khi dễ phân biệt giới thiệu xe, chuyển động và chi tiết kết phim, trong khi vẫn nhận ra cùng địa điểm và cùng thời điểm.
4. Dự kiến 6 ảnh nếu mỗi BG một lần, 7 nếu thêm một lần thử B. Chưa gồm render lại, keyframe và video. Nếu ảnh chuẩn cũ chưa tương thích stage v7 thì không dùng lại ngoài quy trình.
5. Chạy tiếp Scene và Shot từ nguồn mới sau khi được duyệt. Kiểm một keyframe dọc và đoạn 3D ngắn cho chuyển tiếp B04–B06 khi có đủ nguồn. Nếu ảnh sạch đúng mà shot sai camera, sửa ở bước dựng shot hoặc keyframe, không tự tạo lại toàn bộ LOC.
6. Chỉ xem xét mở mặc định sau khi đạt bộ mẫu, kiểm thêm một dự án khác loại địa điểm và xác nhận lịch sử v6 vẫn dùng được. Nếu chưa đủ bằng chứng thì giữ thử nghiệm giới hạn.

## 4. Cách khoanh vùng khi kết quả chưa đạt

| So sánh | Nơi sửa trước |
|---|---|
| Beat đúng, bản chữ chọn hướng sai | Prompt Phase 5 và framing của BG |
| Bản chữ đúng, 3D sai | Chuẩn hóa, trục tọa độ, template hoặc renderer |
| 3D đúng, chữ gửi model sai | Planner, composer hoặc instruction biến thể |
| Chữ đúng, HTTP sai ảnh hoặc thứ tự | spec, registry và client |
| HTTP đúng, ảnh vẫn bám góc cũ | So sánh có và không có ảnh hướng dẫn, xem lại ảnh chuẩn và khả năng model |
| Ảnh đúng, cắt dọc sai | Chính sách khung, phép chiếu và keyframe |
| Preview đúng, Studio sai | Kiểm ID môi trường, hash revision và đường render thực |

## 5. Điều khoản triển khai bắt buộc • bản rà soát lần 2

Đọc mục này trước khi chia việc. Khi có cách hiểu khác nhau ở các đợt trên, áp dụng quy tắc cụ thể bên dưới. Các tên trường mới là thiết kế đề xuất cho v7. Chỉ đổi tên đồng bộ ở schema, bộ đọc, bản mẫu và bài kiểm thử.

### 5.1. Chốt một luồng chạy được trước khi làm toàn bộ giao diện

Làm lát cắt LOC02 → BG02 và BG03 trước. Dùng một mẫu đầu ra AI giả lập đi qua đúng bộ kiểm, chuẩn hóa, dựng phòng, hai camera, duyệt thử, tạo hai request ảnh giả lập và lập nguồn shot. Không truyền trực tiếp dữ liệu đã chuẩn hóa vào màn hình để bỏ qua bước đọc JSON. Làm xong lát cắt này mới nhân rộng sang hai địa điểm còn lại và hoàn thiện giao diện.

Dev bàn giao ba file mẫu cho cùng dữ liệu trong thư mục test của dự án.

1. **Đầu ra AI** đầy đủ envelope và các trường bắt buộc của schema v7, gồm cả một vật đổi trạng thái.
2. **Dữ liệu đã chuẩn hóa** có vị trí ban đầu, vị trí sau thay đổi, khung nhìn và ID thực tế mà PHP, JS cùng đọc.
3. **Kết quả mong đợi** gồm manifest, camera, prompt cuối, nguồn ảnh theo thứ tự và thông tin ghim vào shot. So sánh với giá trị kỳ vọng viết độc lập. Không sinh lại cả kỳ vọng lẫn kết quả từ chính hàm đang kiểm.

Đo thành công khi nhìn ngang BG03 vẫn thấy kệ ở đúng tường của BG02 và việc đổi vật ở BG03 không làm BG02 đổi theo. Mẫu LOC01 ở đợt 2 chỉ minh họa hình học, không dùng thay cho ba file này.

### 5.2. Ghim mặt bằng vào đúng bộ chữ và giữ qua mọi lần ghi

Trong LocationSourceService, selectionOf() và approvedSelection() dựng lại mảng theo danh sách khóa. Nếu chỉ thêm một khóa cấp ngoài vào metadata, lần lưu kế tiếp có thể đánh mất khóa đó. Với v7, lưu dưới `backgrounds_selection.text.environment` và lưu cùng nội dung trong quyết định duyệt bất biến. Dùng lại cấu trúc text, tránh thêm nơi lưu lựa chọn thứ hai.

- Dữ liệu gồm phiên bản cấu trúc, hash nhóm và danh sách theo LOC. Mỗi mục có location_key, environment_id, revision, source_sha256, manifest_sha256 và hash camera theo BG. Sắp theo ID trước khi băm danh sách dạng tập hợp. Không đưa hash nhóm vào chính đầu vào tính hash nhóm.
- Đọc lại sau từng thao tác chọn ảnh, đổi ảnh chuẩn, render, retry, tải lại trang và mở Studio. Các thao tác này không làm biến mất hoặc tự thay nhóm môi trường. Reset phải thực hiện đúng phạm vi reset hiện hành. Đổi sang stage khác không được mang nhóm cũ sang.
- Kiểm tra và sửa đồng bộ holds(), prepareSource(), validatePreparedApproval(), confirmSource(), applyTextApproval(), approvedSelection(), selectionOf() và nhánh tra cứu thao tác lặp. Giữ định dạng ghi và hash của v6.
- Khi duyệt v7, so cả expected_version và hash nhóm đã xem kể cả khi stage_id cùng prompts_hash chưa đổi. Nguồn chữ giống mà phiên bản 3D khác vẫn cần quyết định mới. Dùng một lần ghi quyết định, tăng version đúng một lần. Không để confirmSource() hợp thức hóa chữ trước khi kiểm đủ nhóm.
- Với cùng operation_id, kiểm quyền rồi tìm quyết định đã lưu trước khi từ chối vì version cũ. Nếu hash yêu cầu giống thì trả đúng kết quả trước mà không kích hoạt lại lựa chọn cũ. Nếu đổi thành viên nhóm, hash hoặc loại thao tác thì từ chối. Bổ sung hash nhóm vào operation_payload_hash và bên đối chiếu của v7.

**Ca bắt buộc** — Hai tab cùng mở một bộ chữ. Tab A duyệt nhóm E1. Tab B gửi E2 với version cũ phải bị từ chối. Sau khi tải mới và duyệt E2, gửi lại thao tác E1 không được chuyển dự án về E1. Giao dịch thất bại giữa chừng không để lại quyết định hoặc nhóm duyệt một phần.

### 5.3. Phân biệt xem thử, chỉnh nguồn và thay đổi ảnh phụ thuộc

Xoay hoặc di chuyển camera trong trình xem chỉ thay góc quan sát cục bộ. Có nút trở về camera BG. Phiên bản đầu không cho lưu một góc tùy ý từ trình xem vào manifest đã duyệt. Nếu góc gốc sai, báo đúng BG và yêu cầu tạo revision chữ đã sửa theo luồng Phase 5. Nút dựng lại cùng nguồn chỉ tái tạo hình học, không tự viết lại nội dung.

| Thay đổi | Việc phải làm |
|---|---|
| Chỉ xoay xem 3D, bật lưới hoặc crop | Không ghi DB, không đổi hash, không làm cũ ảnh |
| Tạo bản mới nhưng chưa duyệt | Bản đang dùng vẫn hoạt động. Hiển thị rõ nháp và đang dùng |
| Cùng stage, đổi phiên bản dựng | Duyệt lại nhóm. So hash đầu vào render từng BG để quyết định còn dùng được ảnh nào |
| Đổi ảnh chuẩn | Kiểm ảnh thực và thu hồi lựa chọn biến thể phụ thuộc theo cơ chế hiện tại. Không gỡ ảnh của LOC khác |
| Đổi stage chữ | Không chuyển tự động ảnh hoặc quyết định cũ. Lịch sử vẫn đọc được |
| Đổi crop hoặc camera ảnh dùng làm hướng dẫn | Tính lại dữ liệu phụ thuộc của BG. Không tiếp tục gửi job cũ với nguồn đã đổi |

Tách hash nhóm phục vụ duyệt khỏi hash đầu vào thực của từng ảnh. Hash nhóm đổi không tự động chứng minh mọi ảnh đều sai. Chỉ giữ lựa chọn khi thỏa các kiểm tra nguồn hiện hành và chứng minh được đầu vào ảnh tương đương. Nếu thiếu bằng chứng, báo cần kiểm lại. Không tự render.

### 5.4. Khóa đường render và tách thử nghiệm hai ảnh

LocationReferenceService hiện có đường gọi prepareSource() rồi confirmSource() có thể duyệt chữ trong giao dịch nhận render. Với v7, chỉ route duyệt mặt bằng được phép tạo quyết định. Route render phải đọc bộ đã duyệt, so bộ người dùng đang xem và từ chối nếu cần duyệt mới. Áp dụng cùng hàm kiểm cho tạo, retry, claim, từng lần gửi HTTP và lúc chọn ảnh. Khi phản hồi về sau khi nguồn đổi, ghi nhận lịch sử và chi phí thực, không tự chọn làm ảnh hiện hành.

MotoLocationImagePlan::specProblem() hiện kiểm số nguồn chính xác theo vai trò. Không nới chung thành chấp nhận từ 0 đến 2 ảnh.

| Trường hợp | Số nguồn | Kết quả |
|---|---:|---|
| Ảnh chuẩn thông thường | 0 | Cho phép nếu đúng nguồn đã duyệt |
| Biến thể thường | 1 | Bắt buộc ảnh chuẩn đã chọn |
| Biến thể có hướng dẫn, cơ chế thử nghiệm riêng | 2 | Ảnh chuẩn ở vị trí 1, hướng dẫn camera BG ở vị trí 2 |
| Thiếu, dư, đảo thứ tự, sai file hoặc model chưa hỗ trợ | Bất kỳ | Chặn trước HTTP và báo lý do |

Nếu triển khai thử nghiệm, cấp phiên bản cơ chế riêng cho trace, requestHash, specProblem, verdict, kiểm file và client. Hash hướng dẫn gắn với đúng BG, camera, manifest và file. Kiểm cả đường chọn lại ảnh sau render. Chưa chứng minh nhà cung cấp nhận hai nguồn thì để tắt. Đường render một nguồn phải vận hành độc lập và là phạm vi nghiệm thu chính.

### 5.5. Shot có nhiều bối cảnh hoặc không dùng ảnh nền

MotoShotFilmInput::places() và backgrounds() chỉ lấy một số trường. MotoShotFilmPlanner tạo environment.place từ nơi của use đầu tiên và environment.backgrounds là danh sách. Không lấy phần tử đầu tiên làm quyết định cho toàn shot. Không đọc chuỗi hiển thị do MotoShotFilmPresenter ghép.

1. Khi lập kế hoạch, code gắn ánh xạ từ từng use_id tới khoảng start_ms, end_ms, LOC, BG, môi trường và hash tương ứng. Lấy từ nguồn đã duyệt, không yêu cầu AI chép UUID và hash. Kiểm thông tin khi đọc lại từ DB.
2. Nếu các use cùng LOC, cùng trạng thái vật và ánh sáng, giữ một mặt bằng. Nhiều BG không bắt buộc đổi máy đột ngột. Camera chuyển động đi theo shot. Nếu cần đổi trạng thái, phải có mốc thay đổi xác định và renderer hỗ trợ.
3. Nếu một shot liên tục đổi LOC hoặc yêu cầu hai trạng thái không thể biểu diễn, báo đúng shot và use khi dựng 3D để điều chỉnh kế hoạch. Không tự cắt shot hoặc lấy LOC đầu thay cho các LOC còn lại.
4. Với unplated, giữ nguyên ý nghĩa không cần ảnh. Nếu có nguồn LOC hợp lệ và đủ dữ liệu thì có thể dùng mặt bằng. Nếu không đủ thì báo chưa dựng được phần 3D đó. Không bắt tạo ảnh giả hoặc chặn toàn bộ luồng 2D vì thiếu môi trường 3D cho use này.
5. Video3DSourceService::filmShotSources() đang băm shot.environment. Đưa các tham chiếu môi trường vào dữ liệu được băm trước khi duyệt shot. Đảm bảo giữ qua lưu, đọc, kiểm nguồn, dựng draft và Studio. Thử thay manifest cùng LOC nhưng khác hash, hệ thống phải phát hiện được.

### 5.6. Kiểm soát chi phí và điều kiện chuyển sang dùng thật

- Báo cáo riêng ba mức kiểm tra. Schema hợp lệ tại máy phát triển, API nhận schema thật, và ảnh hoặc video đạt yêu cầu là ba kết quả khác nhau. Đợt offline không xác nhận được hai kết quả sau.
- Ghi số token đầu vào, đầu ra, thời gian, giá dự kiến và thực tế khi có dữ liệu. So cùng kịch bản với v6. Không lặp toàn bộ mặt bằng trong từng BG hoặc từng shot. Giới hạn sử dụng theo cấu hình dự án và model. Nếu vượt thì báo trước khi gọi, không âm thầm cắt mất beat.
- Đo SQL riêng cho màn hình có quyền xem và không có quyền, có lịch sử dài và nhiều BG. Kiểm cả dung lượng JSON trả về và số lần đọc file. Không đạt bằng cách chuyển toàn bộ chi phí sang nhiều request tải ngầm.
- Chia bàn giao thành ba phần có thể kiểm riêng. Phần A gồm schema, chuẩn hóa và dựng thử. Phần B gồm duyệt, ảnh thường, Studio và shot. Phần C gồm thử nghiệm hướng dẫn hai ảnh. Phần C tắt không được làm hỏng A hoặc B.
- Trước khi mở mặc định, lập bảng đạt hoặc chưa đạt cho từng ca ở đợt 11, sáu BG, một dự án khác, ít nhất một đoạn video 3D thật, quyền truy cập, chi phí và lịch sử v6. Ghi rõ ai nghiệm thu và revision nào. Ca chưa chạy ghi “chưa kiểm”, không đánh dấu đạt.

## 6. Kết luận bàn giao

**Nghiệm thu code** khi đợt 0–12 có bằng chứng test, giao diện và rollback. **Nghiệm thu ảnh** khi có kết quả thật của đợt 13–15. **Nghiệm thu video** khi shot và mô hình hợp lệ đã dựng ra đoạn phim đúng môi trường. Ghi riêng từng trạng thái. Chưa có ảnh thật thì chưa kết luận lỗi lặp góc đã hết.
