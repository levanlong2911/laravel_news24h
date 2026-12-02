@php
    $steps = array_filter([
        'anchor' => ['video-projects.anchor', 'Kịch bản'],
        'scene' => ['video-projects.scene', 'Scenes'],
        'reference' => ['video-projects.reference', 'Reference'],
        'keyframes' => ['video-projects.keyframes', 'Keyframes'],
        'motion-reference' => config('video.moto3d.enabled') ? ['video-projects.motion-reference', 'Tham chiếu 3D'] : null,
        'render-video' => ['video-projects.render-video', 'Render video'],
    ]);
@endphp
<a href="{{ route('video-projects.index') }}">Video Projects</a>
<span class="sep">/</span>
@foreach($steps as $key => [$route, $label])
    @if(! $loop->first)
        <span class="sep">·</span>
    @endif
    @if($key === $current)
        <b>{{ $label }}</b>
    @else
        <a href="{{ route($route, $id) }}">{{ $label }}</a>
    @endif
@endforeach
