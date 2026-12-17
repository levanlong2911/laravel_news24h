<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width={{ (int) $input['preset']['width'] }}, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ \App\Services\Video\Video3DRenderService::LABEL }}</title>
    <script type="importmap">{!! json_encode(['imports' => ['three' => asset('assets/vendor/three/three.module.js'), 'three/addons/' => asset('assets/vendor/three/addons').'/']], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <script type="application/json" id="moto3d-capture-input">{!! $json !!}</script>
    <script type="module" src="{{ asset(($input['mode'] ?? null) === 'environment' ? 'assets/js/moto3d/environment-capture.js' : 'assets/js/moto3d/capture.js') }}"></script>
</head>
<body></body>
</html>
