{{-- The kinds of asset of the screen "Tạo Tài Sản 3D". Takes $id, $tab (the kind on screen: model or environment) and $soon (why a control is not wired yet). --}}
<div class="m3da-card">
    @if($tab === 'model')
        <button type="button" class="m3da-kind on" aria-pressed="true"><i class="fas fa-motorcycle"></i> Xe mô tô (Motorcycle)</button>
    @else
        <a class="m3da-kind" href="{{ route('video-projects.3d-assets', $id) }}"><i class="fas fa-motorcycle"></i> Xe mô tô (Motorcycle)</a>
    @endif
    <button type="button" class="m3da-kind" disabled title="{{ $soon }}"><i class="far fa-user"></i> Nhân vật (Character)</button>
    <button type="button" class="m3da-kind" disabled title="{{ $soon }}"><i class="fas fa-box-open"></i> Phụ kiện (Props)</button>
    @if($tab === 'environment')
        <button type="button" class="m3da-kind on" aria-pressed="true"><i class="fas fa-mountain"></i> Môi trường (Environment)</button>
    @else
        <a class="m3da-kind" href="{{ route('video-projects.3d-assets', ['id' => $id, 'tab' => 'environment']) }}"><i class="fas fa-mountain"></i> Môi trường (Environment)</a>
    @endif
    <button type="button" class="m3da-kind" disabled title="{{ $soon }}"><i class="fas fa-layer-group"></i> Thư viện mẫu (Library)</button>
</div>
