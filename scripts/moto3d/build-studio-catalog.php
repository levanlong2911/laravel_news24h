<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.0.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.1.0';
$catalog->description .= ' Version 1.1.0 adds checked rolling terrain around the mountain road and true planar reflections on the wet night road. The authored drivable corridor remains level.';
$catalog->kits->mountain_road->level = 'Đường có vạch, địa hình nhấp nhô quanh đường, núi xa và sương; mặt đường là hành lang phẳng theo đường đi đã chọn';
$catalog->kits->mountain_road->backdrop->terrain = ['radius_m' => 160, 'segments' => 128, 'height_m' => 8, 'flat_half_width_m' => 12, 'blend_m' => 12];
$catalog->kits->night_street->level = 'Đường ướt phản chiếu xe, cửa sổ sáng, biển neon và đèn đường';
$catalog->kits->night_street->backdrop->reflection = ['resolution' => 512, 'strength' => 0.55, 'roughness' => 0.35];
$catalog->kits->night_street->backdrop->layout_version = 2;
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.1.0.json', json_encode($catalog,
    JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built StudioSceneCatalog 1.1.0 locally.\n";
