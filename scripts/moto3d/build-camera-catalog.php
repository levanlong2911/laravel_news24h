<?php

declare(strict_types=1);

/** Offline release builder. Keep the original catalog for pinned revisions. */
$root = dirname(__DIR__, 2);
$catalog = json_decode(file_get_contents($root.'/resources/ai/camera/CameraShotCatalog-1.0.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.1.0';
$catalog->description .= ' Portrait variants choose a taller composition for vertical outputs. Explicit request parameters override these defaults; the original 1.0.0 release remains unchanged.';
$variants = [
    'establishing' => ['azimuth_deg' => 8, 'elevation_deg' => 30],
    'hero_three_quarter' => ['azimuth_deg' => 30, 'elevation_deg' => 35],
    'crane_to_top' => ['azimuth_deg' => 145, 'azimuth_to_deg' => 180],
];
foreach ($catalog->presets as $preset) {
    if ($preset->id === 'crane_to_top') {
        $preset->motion->azimuth_to_deg = $preset->motion->azimuth_deg;
    }
    if (isset($variants[$preset->id])) {
        $preset->portrait = ['motion' => $variants[$preset->id]];
    }
}
foreach ($catalog->sequences as $sequence) {
    if ($sequence->id === 'motorcycle_showcase') {
        // Use the preset's defaults for the output shape; 1.0.0 keeps its fixed side-on ending.
        unset($sequence->shots[5]->params);
    }
}
file_put_contents($root.'/resources/ai/camera/CameraShotCatalog-1.1.0.json', json_encode($catalog,
    JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built CameraShotCatalog 1.1.0 locally.\n";
