<?php

/** Add authored overhead frame orientation; all existing preset defaults retain their previous camera values. */
$root = dirname(__DIR__, 2);
$catalog = json_decode(file_get_contents($root.'/resources/ai/camera/CameraShotCatalog-1.1.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.2.0';
$catalog->description .= ' Version 1.2.0 adds optional screen_up_deg to top_down: rotate the image orientation relative to the subject front without rotating the subject.';
$catalog->conventions->screen_up = 'top_down screen_up_deg: degrees from the subject front toward its left side, mirrored by side right; screen_up rear reverses that direction by 180 degrees';
foreach ($catalog->presets as $preset) {
    if ($preset->id === 'top_down') {
        $preset->motion->screen_up_deg = 0;
    }
}
file_put_contents($root.'/resources/ai/camera/CameraShotCatalog-1.2.0.json', json_encode($catalog, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built camera orientation release 1.2.0 locally.\n";
