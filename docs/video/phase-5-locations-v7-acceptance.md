# Phase 5 v7 — Biên bản nghiệm thu kỹ thuật

Đi kèm đặc tả [Final Revision 2](phase-5-locations-v7-environment-3d-final-preview.md). Ngày 16/12/2026, nhánh `moto-harley-davidson`, chưa commit.

| Phần nghiệm thu | Kết quả | Căn cứ |
|---|---|---|
| Code, đợt 0–12 | Đạt trên DB kiểm thử `news24h_test` và một DB bản sao (đã xóa) | Các bảng bên dưới |
| API nhận schema thật | **Chưa kiểm** | Cần một lượt Phase 5 có phí (đợt 13) |
| Ảnh đúng góc, hết lặp góc | **Chưa kiểm** | Cần ảnh thật (đợt 14–15) |
| Video dùng ảnh mới | **Chưa kiểm** | Mới có đoạn 3D thử, chưa có keyframe và clip thật |

Người nghiệm thu: **chưa có**. Cột "Đạt" trong tài liệu này là kết quả test của dev, không thay cho quyết định của người duyệt.

Câu trả lời Phase 5 dùng để thử do dev viết theo schema v7. Nó chứng minh đường xử lý chạy đúng, không chứng minh model sẽ trả lời tốt như vậy.

## 1. Ba phần bàn giao

| Phần | Nội dung | Trạng thái |
|---|---|---|
| A | Schema, chuẩn hóa, dựng mặt bằng, xem 3D | Xong |
| B | Duyệt chữ cùng mặt bằng, ảnh thường, shot, Studio | Xong |
| C | Thử gửi hai ảnh: ảnh chuẩn và ảnh góc máy 3D | Xong code, **đang tắt**. Chưa có model nào được chứng minh nhận đúng hai ảnh |

Phần C bật bằng `MOTO_LOCATIONS_GUIDE_ENABLED` cùng danh sách `video.moto.locations.shared_reference.guide.proven_models`. Khi tắt, đường gửi một ảnh không đổi.

## 2. Bảng nghiệm thu đợt 11

| Ca | Kết quả | Test |
|---|---|---|
| Đọc v6 | Đạt. Sáu bản duyệt cũ giữ nguyên hash prompt; bốn dự án trên DB `test` mở bình thường dù chưa có bảng mới | `LocationLayoutHandoffTest`, kiểm chỉ đọc trên DB `test` |
| Ghi và đọc v7 | Đạt | `LocationLayoutTest` |
| Định dạng lạ | Đạt. Trang nêu tên định dạng và danh sách được hỗ trợ | `LocationLayoutHandoffTest` |
| PHP và JS cùng tâm, cùng hướng, trong nhà và ngoài trời | Đạt. Số kỳ vọng viết tay, tính ngoài dự án | `MotoLocationSliceTest`, `location-environment.test.mjs` |
| Quay máy không quay nắng | Đạt | `location-environment.test.mjs` |
| Sai vùng, trùng ID, vật ẩn bị yêu cầu, bàn chắn cửa, thiếu kích thước | Đạt. Mỗi luật có ít nhất một ca, báo đúng đường dẫn và không công bố bản dựng | `MotoLocationRulesTest` (76 ca) |
| Một LOC ba BG, hai beat chung một BG | Đạt. Mỗi nơi một mặt bằng, ảnh chung chỉ tạo một lần | `LocationLayoutHandoffTest` |
| Hai BG cùng ảnh chuẩn, khác máy | Đạt. Cùng file nguồn, mỗi request chỉ nêu góc của mình | `LocationLayoutHandoffTest`, [requests.json](phase-5-locations-v7/requests.json) |
| Crop, vật bị che | Đạt về phép chiếu và cảnh báo. Vùng hành động và mốc nhận diện được đo, báo riêng. Độ đẹp của khung cần người xem | `MotoLocationRulesTest`, `location-environment.test.mjs`, sáu ảnh ở mục 3 |
| Ảnh xuất sạch lớp hỗ trợ | Đạt | `location-environment.test.mjs`, `LocationGuideTest` |
| Người khác, stage khác dự án, sửa hash | Đạt. Không duyệt, không gửi HTTP | `LocationLayoutTest`, `LocationLayoutScreenTest` |
| Nguồn hoặc máy đổi giữa lượt | Đạt, cả khi đang chờ và sau khi worker đã kiểm | `LocationLayoutTest`, `LocationLayoutHandoffTest` |
| Hai request dựng hoặc duyệt, lỗi giữa transaction | Đạt, gồm ca bắt buộc E1/E2 của mục 5.2 | `LocationLayoutTest` |
| File chuẩn hoặc ảnh hướng dẫn mất, sai hash, model nhận một ảnh | Đạt. Chặn trước HTTP, không tự hạ chế độ | `LocationLayoutHandoffTest`, `LocationGuideTest` |
| Shot ghim đúng môi trường và đúng góc máy, Studio dùng đúng bản đã ghim | Đạt | `MotoLocationShotTest`, `LocationStudioTest` |
| Render ngắn | Đạt về kỹ thuật. Đã dựng một MP4 60 khung hình từ Studio trên DB bản sao, dev xem rồi xóa | Kiểm tay trên trình duyệt |
| SQL và dung lượng | Đạt, số đo ở mục 4 | `LocationLayoutScreenTest` |
| Migration lên, xuống, lên lại | Đạt | `Video3DEnvironmentTableTest` |
| Seeder chạy lại, trùng ID khác hash | Đạt. Dừng và không ghi gì | `MotoEnvironmentReleaseTest` |
| Rollback release | Đạt. Lượt mới quay về v6, bộ v7 đã duyệt vẫn đọc và render được | `MotoEnvironmentReleaseTest`, kiểm trên DB bản sao |
| Hồi quy | Đạt. 566 ca, 76 ca hỏng trùng từng tên với danh sách trước khi làm, không ca nào bị bỏ qua | Mục 6 |

### Lỗi do chính các ca này phát hiện, đã sửa

1. **Ba luật khung hình chưa từng chạy.** Phép chia hai số nguyên trả về `0` kiểu nguyên nên so với `0.0` luôn sai. Hậu quả: mốc nằm ngoài khung, vật ngoài khung và mốc chỉ thấy ở phần bị cắt đều không được báo.
2. **Rollback làm bộ v7 thành "bản cũ chỉ để xem".** Release v6 nay vẫn đọc v7.
3. **Định dạng của release sau này làm trang lỗi 500.** Nay báo rõ.

### Lỗi do vòng review Environment 3D phát hiện, đã sửa

Ba lỗi đầu đã được thử ngược: gỡ phần sửa ra thì test báo đỏ, lắp lại thì đạt.

| Mức | Lỗi | Cách sửa | Test |
|---|---|---|---|
| P1 | Mặt bằng mất, thừa hoặc đảo camera vẫn duyệt được | Danh sách camera phải khớp cả `manifest.backgrounds` lẫn các BG của bộ chữ, và mỗi camera đúng BG của nó. Bản thiếu camera được mời dựng lại, không dùng lại | `LocationLayoutTest` |
| P1 | Đổi góc máy mà giữ nguyên mặt bằng thì shot vẫn dùng được | Từng lần dùng được đối chiếu địa điểm, BG, bản dựng, hash mặt bằng và hash camera. Góc của BG không dùng tới không ảnh hưởng | `MotoLocationShotTest` |
| P2 | Khung 16:9 nhưng khổ render mặc định 3:2 | Trang chỉ đưa ra các khổ đúng `frame.plate` đã ghim và chọn sẵn cho từng model (hiện là 2048×1152). Server, worker và lượt gửi lại đều kiểm; model không có khổ đó được nêu tên | `LocationLayoutScreenTest`, `MotoLocationRulesTest` |
| P2 | Vùng cắt dọc của BG01 chỉ giữ 43% vùng giấy | Tách "Vùng hành động (bắt buộc)" và "Mốc nhận diện (phụ)" trên trang. Phần bị cắt được làm tối trong lớp "Vùng cắt", mặc định bật. Prompt yêu cầu vùng hành động nằm trọn trong khung xuất | `MotoLocationRulesTest`, `location-environment.test.mjs` |

Không có ngưỡng phần trăm chung. Vùng hành động bị cắt chỉ là lời nhắc kèm tỷ lệ, người duyệt quyết định. Hai vùng là hai trường riêng trong câu trả lời của AI, PHP không đoán từ mô tả.

Một điểm khác với cách đọc chặt nhất của review: nếu mặt bằng được dựng lại **giống hệt** (cùng hash mặt bằng và camera) thì shot không bị báo cũ, dù mã bản dựng mới khác mã đã ghim.

## 3. Sáu góc của Shadow Rider

Ảnh vẽ từ mặt bằng mẫu, khung 16:9, không có lớp hỗ trợ. Đây là khối dựng 3D để kiểm góc và vị trí, không phải ảnh nền cuối. BG01 và BG03 vẽ lại sau vòng review bằng cùng bộ vẽ, từ dữ liệu mẫu mới. Cột giữa là phần vùng hành động còn lại sau khi cắt dọc 9:16.

| BG | Ảnh | Vùng hành động còn lại | Nhận xét của dev |
|---|---|---:|---|
| BG01 | ![BG01](phase-5-locations-v7/BG01.jpg) | 100% | Nhìn chéo xuống bàn, mặt bàn rộng khoảng 78% khung nền. Vùng hành động nay là một tờ giấy dựng đứng cỡ A2 kèm chỗ cho bút và tay, không còn là cả mặt bàn |
| BG02 | ![BG02](phase-5-locations-v7/BG02.jpg) | 98% | Chếch 3/4, kệ ở tường đông, xe đẩy phía bánh trước |
| BG03 | ![BG03](phase-5-locations-v7/BG03.jpg) | 100% | Nhìn ngang bệ, cả xe và bánh sau nằm trong khung dọc (trước đây 86%, đầu xe bị cắt). Kệ vẫn ở tường đông và chỉ thấy ở khung rộng: đây là mốc phụ. Chỉ xe đẩy đổi chỗ |
| BG04 | ![BG04](phase-5-locations-v7/BG04.jpg) | 98% | Lề đường trống, đường viền cồn ở phần trên |
| BG05 | ![BG05](phase-5-locations-v7/BG05.jpg) | 100% | Đường đi chéo, cồn cát ở bên trái |
| BG06 | ![BG06](phase-5-locations-v7/BG06.jpg) | 92% | Chúc xuống mặt đường, không chân trời |

Chưa xem hai vị trí máy thay thế của BG06 (máy thấp và máy cao hơn đỉnh bánh) mà đợt 14 yêu cầu. Việc này làm khi có câu trả lời thật của Phase 5.

## 4. Số đo

| Màn hình | Dữ liệu | SQL | SQL từ Blade | Ghi | Dung lượng |
|---|---|---:|---:|---:|---:|
| Locations | 1 BG | 10 | 0 | 0 | 74 KB |
| Locations | 6 BG | 10 | 0 | 0 | 220 KB |
| Locations | 30 BG | 10 | 0 | 0 | 617 KB |
| Tab Bối cảnh | 1 BG | 10 | 0 | 0 | 22 KB |
| Tab Bối cảnh | 6 BG | 10 | 0 | 0 | 39 KB |
| Tab Bối cảnh | 30 BG | 10 | 0 | 0 | 163 KB |
| Locations | Có ảnh, 40 bộ cũ, 20 bản dựng cũ | 12 | 0 | 0 | 250 KB |
| Tab Bối cảnh | Như trên | 12 | 0 | 0 | 39 KB |
| JSON một mặt bằng cho trình xem | 2 BG | 2 | 0 | 0 | 26 KB |
| Người không có quyền | Cả ba địa chỉ | 1–2 | 0 | 0 | Trả 403 |

Không màn hình nào đọc nội dung file ảnh. JSON mặt bằng chỉ tải khi người dùng mở nơi đó.

## 5. Chi phí

Chưa gọi API nên chưa có số thật của v7.

| | v6 (ba lượt thật) | v7 |
|---|---|---|
| Prompt | 5.166 byte | 5.912 byte |
| Schema | 11.336 byte | 16.884 byte |
| Câu trả lời | 8.067–12.164 byte | 12.065 byte (mẫu dev viết, đã bỏ khoảng trắng) |
| Token vào | 6.644–9.091 | Ước tính khoảng 11.000 |
| Token ra | 3.097–14.052 | Chưa biết, ước tính cùng khoảng với v6 |
| Giá một lượt | 0,048–0,159 USD | Ước tính 0,05–0,22 USD |

Ảnh nền, theo giá "estimated" trong registry: mức medium 0,041 USD mỗi ảnh, high 0,11 USD. Giá này chỉ tính theo chất lượng. Khổ 2048×1152 có số điểm ảnh gấp 1,5 lần khổ 1536×1024 nên giá thật có thể cao hơn.

| Đợt thử | medium | high |
|---|---:|---:|
| 3 ảnh chuẩn | 0,12 USD | 0,33 USD |
| 6 ảnh | 0,25 USD | 0,66 USD |
| 7 ảnh, thêm một lượt thử hai nguồn | 0,29 USD | 0,77 USD |

Chưa gồm render lại, keyframe và video.

## 6. Lệnh và dữ liệu

```bash
# Hồi quy, cùng bộ lọc với đợt 0 (385 ca, 76 ca hỏng có sẵn) cộng các test mới
php vendor/bin/phpunit --filter '(Location|Anchor|SceneRevise|MotoStoryWorld|Video3D|Moto3D|MotoPhase10|MotoShot|MotoFilmFlow|MotoClipFlow|MotoEnvironment|MotoReleaseTransition|MotoStoryRestart)'

# Toàn bộ test JS: 18 file, 96 ca, 0 ca hỏng
for f in tests/js/*.test.mjs; do node --test "$f"; done

# Vẽ ảnh góc máy của một BG từ mặt bằng đã duyệt
php artisan video:location-guide {project} {BG} --base-url=http://127.0.0.1:8000
```

76 ca hỏng có sẵn: `MotoClipFlowTest` 49, `MotoFilmFlowTest` 18, `SceneReviseTest` 7, `MotoPhase10SeedTest` 2. Ngoài bộ lọc này còn hai ca hỏng có sẵn: một ca của `AiPhaseSeederTest` (mong phase-4 ở revision 11) và một ca của `MotoCheckRulesTest` (thông báo chưa đi qua `Finding`).

| File trong `tests/fixtures/moto3d/locations-v7/` | Nội dung |
|---|---|
| `ai-output.json`, `normalised.json`, `expected.json` | Ba file của lát cắt LOC02 theo mục 5.1. `expected.json` viết tay |
| `ai-output-full.json` | Ba địa điểm, sáu BG |
| `normalised-road.json`, `expected-road.json` | LOC03 ngoài trời. `expected-road.json` viết tay |
| `ai-output-other-shop.json` | Xưởng khác kích thước, một BG dùng cho hai beat |
| `film-shots.json` | Kế hoạch shot để kiểm ghim môi trường |

Request mô phỏng của sáu ảnh, đã bỏ khóa: [requests.json](phase-5-locations-v7/requests.json). Ảnh nguồn của BG03 trùng hash kết quả BG02; của BG05 và BG06 trùng hash kết quả BG04.

### Hash mẫu

| Thành phần | SHA-256 |
|---|---|
| Prompt phase-5 revision 12 | `e72d37c414b0d0a70240c715bd8ac78ea6ab9c4533f5e8136857649ef2f820f4` |
| Schema MotoLocations 7.0.0 | `e493197658db092da9b36485d39018862852982be241ccbe8cdb4076f8d9d4bd` |
| Catalog môi trường 1.2.0 | `2279871ad2bf8c74b474597af75a885eb28a02f6e6cfa17ba68535f83065abbd` |
| Manifest LOC01 | `83a8eb10328cf11e993c069372ebd783a4bb92f194471f1d223b99fba36fe79b` |
| Manifest LOC02 | `efbe1b2a42659089c336ee84f3683c1d62f3e59bd094a8ce5d401c5dc4760f50` |
| Manifest LOC03 | `b67ff37858f77b8a752412f2998313523997f8830d5678e0975bd431157414d9` |
| Nhóm đã duyệt | `d63bd5f35706be7e14b9f34470ab3d8fd83ac62b4f7fa2028d4c143faa1985b5` |

Hash manifest và hash nhóm lấy từ lượt đã tạo `requests.json`. Chúng gắn với bộ chữ và mã bản dựng của lượt đó, nên lượt khác sẽ ra giá trị khác.

## 7. Luật kiểm mặt bằng

Thông báo luôn bắt đầu bằng đường dẫn của giá trị sai. Luật **chặn** giữ bản dựng lại; luật **nhắc** chỉ để người duyệt xem.

| Loại | Mã |
|---|---|
| Chặn, địa điểm | `place_empty`, `size_invalid`, `zone_outside`, `architecture_id`, `architecture_open_place`, `architecture_wall`, `architecture_size`, `architecture_outside`, `architecture_overlap`, `terrain_indoor`, `terrain_id`, `terrain_outside`, `terrain_axis`, `terrain_height`, `light_id`, `light_source`, `light_sun` |
| Chặn, vật | `object_id`, `object_size`, `object_outside`, `object_zone`, `object_tilt` (ngoài 0–75°), `door_blocked` |
| Chặn, khung hình | `background_light`, `background_reference`, `background_hidden`, `camera_place`, `camera_horizon`, `landmark_unknown`, `landmark_unseen`, `action_size`, `action_outside`, `action_unseen` |
| Nhắc | `object_kind`, `object_tilt` (vật không phải bàn), `route_blocked`, `object_overlap`, `zone_blocked`, `camera_angle`, `camera_twin`, `background_unseen`, `landmark_cropped`, `landmark_hidden`, `action_cropped`, `action_occupied`, `material` |

PHP chỉ kiểm cấu trúc, ID, số đo và hình học. Không có luật nào đọc từ khóa trong mô tả.

## 8. Phát hành và rollback

Release `moto-current-db-20261216-environment-v1` kế thừa `moto-current-db-20261210-story-world-v3`, chỉ đổi Phase 5. `default_release` giữ nguyên.

1. Đưa code lên máy chủ và khởi động lại worker. Dự án cũ chạy bình thường khi chưa có bảng mới.
2. Sao lưu DB, chạy migration `2026_12_16_100000_create_video_3d_environments_table`.
3. Chạy `php artisan db:seed --class=MotoEnvironmentV1Seeder`. Lệnh này chạy lại được; trùng ID khác hash thì dừng.
4. Chuyển một dự án thử: `php artisan video:moto-release {project} --to=moto-current-db-20261216-environment-v1 --reason="…" --apply`.

Dự án đã chọn bộ địa điểm v6 sẽ bị lệnh từ chối. Shadow Rider `a3508cf0` thuộc trường hợp này, nên cần dự án thử khác hoặc một bản sao.

**Rollback.** Đưa dự án về release trước. Lượt mới dùng lại v6, còn bộ v7 đã lưu vẫn đọc, xem 3D và render được. Không hạ bảng khi còn dữ liệu đang dùng.

## 9. Giới hạn và việc còn mở

- Shot đã lưu của Shadow Rider chưa dựng được 3D vì lý do có sẵn ở bước trước, không phải vì mặt bằng. Đoạn MP4 thử dựng từ Studio, không từ các shot đó.
- Một shot liên tục đổi địa điểm, hoặc cần hai trạng thái vật khác nhau, được báo đúng shot và use. Hệ thống không tự tách shot.
- Duyệt bản dựng mới của cùng bộ chữ: shot phải lập lại phần 3D khi mặt bằng của nơi đó, hoặc góc máy của BG mà shot dùng, đã khác. Ảnh và video 2D không bị ảnh hưởng.
- Ảnh góc máy của phần C gắn với đúng bản dựng. Duyệt bản dựng khác thì ảnh nền làm từ hai nguồn cần render lại.
- Prompt phase-5 revision 12 và dữ liệu mẫu BG01, BG03 đã đổi sau vòng review. Revision 12 chưa phát hành ở đâu ngoài DB kiểm thử nên giữ nguyên số. DB nào đã seed bản trước đó sẽ bị seeder dừng vì trùng ID khác hash.
- Khổ khác tỷ lệ khung nền không render được cho bộ v7. Bộ v6 vẫn chọn được mọi khổ như trước.
- `docs/moto-check-rules.md` đã cũ từ trước và không có công cụ sinh lại. Mã luật mới nằm ở mục 7.

## 10. Điều kiện trước khi mở mặc định

| Điều kiện (mục 5.6) | Trạng thái |
|---|---|
| Các ca đợt 11 | Đạt bằng test, chờ người nghiệm thu |
| Sáu BG với câu trả lời và ảnh thật | Chưa kiểm |
| Một dự án khác loại địa điểm | Chưa kiểm bằng dự án thật. Bộ mẫu xưởng khác dựng được |
| Một đoạn video 3D thật | Chưa đạt. Đoạn thử của dev đã xóa cùng DB bản sao, cần dựng lại để người duyệt xem |
| Quyền truy cập | Đạt bằng test |
| Chi phí thật | Chưa kiểm |
| Lịch sử v6 | Đạt bằng test và trên DB `test` |
