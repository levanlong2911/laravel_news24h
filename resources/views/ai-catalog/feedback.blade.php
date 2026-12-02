@foreach(['success' => 'success', 'error' => 'danger', 'warning' => 'warning', 'info' => 'info'] as $flashKey => $alertStyle)
    @if(session($flashKey))
        <div class="alert alert-{{ $alertStyle }} py-2" role="alert">{{ session($flashKey) }}</div>
    @endif
@endforeach
@if($errors->any())
    <div class="alert alert-danger py-2" role="alert">
        <strong>Vui lòng kiểm tra lại dữ liệu:</strong>
        <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif
