<?php

// Read-only inspection; no provider calls or application writes.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$source = app(App\Services\Video\Video3DSourceService::class)->forModel($argv[1]);
if (($argv[2] ?? null) === '--build') {
    if (! $source['ready']) {
        throw new RuntimeException(implode(' ', $source['missing']));
    }
    $draft = App\Video\Moto3D\Moto3DModelDraft::build($argv[1], 1, $source['design']['data'], $source['sources'], $source['source_fingerprint']);
    $built = App\Video\Moto3D\Moto3DProceduralModelBuilder::build($draft, $source['design']['data'], (new App\Video\Moto3D\Moto3DPartGeometryBindings)->catalog());
    $directory = storage_path('app/moto3d-procedural-preview');
    if (! is_dir($directory)) {
        mkdir($directory, 0775, true);
    }
    file_put_contents($directory.'/model.json', App\Video\Moto3D\Moto3DStructure::encode(App\Video\Moto3D\Moto3DStructure::model($built['document'])));
    file_put_contents($directory.'/check.json', json_encode($built['check'], JSON_PRETTY_PRINT));
    echo json_encode(['ok' => $built['check']['ok'], 'errors' => $built['check']['errors'], 'parts' => count($built['document']['parts']), 'directory' => $directory]);
} else {
    echo json_encode($source['design']['data'] ?? ['missing' => $source['missing']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
