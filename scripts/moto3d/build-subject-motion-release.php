<?php

declare(strict_types=1);

/** Opt in new scenes to tracking the selected scene subject; keep earlier frozen scene compilers unchanged. */
$root = dirname(__DIR__, 2);
$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.6.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.7.0';
$catalog->camera_subject_motion = 'scene-target-v1';
$catalog->description .= ' Version 1.7.0 binds tracking/follow presets to the selected moving character or vehicle. A stationary prop/person cannot borrow the motion of an unrelated vehicle.';
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.7.0.json', json_encode($catalog, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built studio subject-motion release 1.7.0 locally.\n";
