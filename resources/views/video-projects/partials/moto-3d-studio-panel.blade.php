{{-- Khối "Dựng video 3D": bản dựng nhiều cảnh (bối cảnh, xe, nhân vật, hành động, 16 preset camera), xem thử, lưu phiên bản và render MP4.
     Toàn bộ nội dung do public/assets/js/video-3d-studio.js vẽ từ route video-projects.3d-studio (JSON). --}}
<details class="vk-edit m3d-block m3d-studio" id="m3d-studio" data-keep-open="m3d-studio"
         data-studio-url="{{ route('video-projects.3d-studio', $id) }}" data-engine-url="{{ asset('assets/js/moto3d/preview-player.js') }}">
    <summary class="vp-btn sm">Dựng video 3D</summary>
    <div class="m3d-body">
        <div class="m3d-line dim">Dựng chuỗi cảnh 3D: chọn bối cảnh, xe, nhân vật và hành động, chọn một trong 16 preset camera cho từng cảnh, xem thử, lưu phiên bản rồi xuất MP4. Mọi cảnh đi qua cùng bộ kiểm tra của engine trước khi lưu.</div>
        <div data-studio-app><div class="m3d-line dim">Mở khối để tải…</div></div>
    </div>
</details>
<style>
    .m3d-studio .st-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 6px 0; }
    .m3d-studio .st-row label { display: inline-flex; flex-direction: column; font-size: 12px; gap: 2px; }
    .m3d-studio .st-row input[type=number] { width: 80px; }
    .m3d-studio .st-card { border: 1px solid #d9d6cf; border-radius: 8px; padding: 8px 10px; margin: 8px 0; background: #fbfaf7; }
    .m3d-studio .st-card h4 { margin: 0 0 4px; font-size: 14px; display: flex; gap: 8px; align-items: center; }
    .m3d-studio .st-sub { border-left: 3px solid #e2ddd2; padding-left: 8px; margin: 6px 0; }
    .m3d-studio .st-timeline { display: flex; height: 34px; border: 1px solid #ccc; border-radius: 6px; overflow: hidden; margin: 8px 0; }
    .m3d-studio .st-tl-scene { position: relative; border-right: 1px solid #fff; background: #4b6cb7; color: #fff; font-size: 11px; padding: 2px 4px; overflow: hidden; white-space: nowrap; cursor: pointer; }
    .m3d-studio .st-tl-scene:nth-child(even) { background: #6b86c4; }
    .m3d-studio .st-tl-action { position: absolute; bottom: 2px; height: 5px; background: #ffd23f; border-radius: 2px; }
    .m3d-studio .st-msg { white-space: pre-line; font-size: 13px; margin: 6px 0; }
    .m3d-studio .st-msg.bad { color: #a12a2a; }
    .m3d-studio .st-msg.ok { color: #276b2e; }
    .m3d-studio .st-viewer { width: 100%; max-width: 960px; aspect-ratio: 16 / 9; background: #1d1f22; border-radius: 6px; position: relative; }
    .m3d-studio .st-progress { height: 6px; background: #e6e2d8; border-radius: 3px; overflow: hidden; width: 220px; display: inline-block; vertical-align: middle; }
    .m3d-studio .st-progress > i { display: block; height: 100%; background: #4b6cb7; }
    .m3d-studio video { max-width: 640px; width: 100%; display: block; margin-top: 6px; }
</style>
<script type="module" src="{{ asset('assets/js/video-3d-studio.js') }}?v={{ filemtime(public_path('assets/js/video-3d-studio.js')) }}"></script>
