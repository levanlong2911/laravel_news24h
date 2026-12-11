{{-- Read only branch of the existing screen. All values are stored output, escaped by Blade. --}}
<div class="container-fluid vp">
    <div class="vp-panel">
        <div class="va-head"><b>{{ $history['title'] }} — lịch sử đã lưu</b></div>
        <div class="va-art">
            <p>Luồng này đã ngừng tạo lượt mới. Nội dung, trạng thái và file đã lưu được giữ để xem; không kiểm lại hay duyệt lại.</p>
            <a class="vp-btn" href="{{ route('video-projects.anchor', $id) }}">← Dự án</a>
            <a class="vp-btn" href="{{ route('video-projects.scene', $id) }}">Scene / Shot</a>
            <a class="vp-btn" href="{{ route('video-projects.reference', $id) }}">Reference</a>
            <a class="vp-btn" href="{{ route('video-projects.render-video', $id) }}">Render video</a>
            <a class="vp-btn" href="{{ route('video-projects.final-composition-preview', $id) }}">Final</a>
        </div>
    </div>
    @foreach($history['records'] as $record)
        <div class="vp-panel"><div class="va-art">
            <b>{{ $record->scene_code ?? $record->title ?? $record->id }}</b>
            <span>{{ $record->status instanceof \BackedEnum ? $record->status->value : $record->status }} · {{ $record->created_at }}</span>
            @if($history['section'] === 'reference')
                <p>{{ $record->role }} · {{ $record->width }} × {{ $record->height }}</p>
                <img loading="lazy" style="max-width:100%;max-height:540px" src="{{ route('video-artifacts.show', $record->id) }}" alt="Ảnh tham chiếu đã lưu">
            @elseif($history['section'] === 'render')
                <p>{{ $record->sent_prompt }}</p>
                @if($record->artifact_path || $record->artifact_manifest)
                    <video controls preload="none" style="max-width:100%;max-height:540px" src="{{ route('video-projects.scene-clip-file', [$id, $record->id]) }}"></video>
                @endif
            @elseif($history['section'] === 'final')
                @if($record->video_path)
                    <video controls preload="none" style="max-width:100%;max-height:540px" src="{{ route('video-projects.final-file', [$id, $record->id]) }}"></video>
                    <p><a href="{{ route('video-projects.final-file', [$id, $record->id]) }}">Mở file final</a></p>
                @endif
                <pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ \App\Services\Video\VideoProjectHistoryService::text($record->plan_json) }}</pre>
            @else
                <p>{{ $record->purpose }}</p>
                <p>{{ $record->delta_prompt }}</p>
                <pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ \App\Services\Video\VideoProjectHistoryService::text(['state' => $record->state_json, 'video_plan' => $record->video_plan_json, 'references' => $record->references_json]) }}</pre>
            @endif
        </div></div>
    @endforeach
    {{ $history['records']->links() }}
    @foreach($history['stages'] as $stage)
        <div class="vp-panel"><div class="va-art">
            <b>{{ $stage->stage }} · rev {{ $stage->planning_revision }}</b>
            <span>{{ $stage->status }} · {{ $stage->created_at }}</span>
            <pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ \App\Services\Video\VideoProjectHistoryService::text($stage->raw_response ?: $stage->output_json) }}</pre>
        </div></div>
    @endforeach
    {{ $history['stages']->links() }}
    @if($history['stages']->total() === 0 && $history['records']->total() === 0)
        <div class="vp-panel"><div class="va-art">Bước này chưa có nội dung được lưu.</div></div>
    @endif
</div>
