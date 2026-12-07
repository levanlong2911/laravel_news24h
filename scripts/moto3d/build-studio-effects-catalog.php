<?php

declare(strict_types=1);

/** Add an opt-in release without rewriting the catalogs pinned by existing revisions. */
$root = dirname(__DIR__, 2);
$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.1.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.2.0';
$catalog->description .= ' Version 1.2.0 adds versioned HDR bloom and vignette options shared by preview and capture.';
foreach ($catalog->looks as $id => $look) {
    $look->postprocess = ['bloom' => ['enabled' => $id !== 'reference', 'strength' => 0.2, 'threshold' => 1.2, 'radius' => 2.0],
        'vignette' => ['enabled' => $id !== 'reference', 'strength' => 0.18]];
}
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.2.0.json', json_encode($catalog,
    JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built StudioSceneCatalog 1.2.0 locally.\n";
