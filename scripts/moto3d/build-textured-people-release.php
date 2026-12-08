<?php

declare(strict_types=1);

/**
 * Studio catalog 1.8.0 = 1.7.0 + character_assets: new revisions draw the person chosen as "Nam"/"Nữ" with the textured
 * 1.2.0 people (character.neutral_male_v2 / neutral_female_v2: skin, hair, brows, lashes, clothes textures; same body,
 * skeleton and calibration as 1.1.0). Earlier revisions keep their frozen asset pins. Usage: php scripts/moto3d/build-textured-people-release.php
 */
$root = dirname(__DIR__, 2);
require __DIR__.'/release-file.php';
$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.7.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.8.0';
$catalog->character_assets = (object) ['character.neutral_male' => 'character.neutral_male_v2', 'character.neutral_female' => 'character.neutral_female_v2'];
$catalog->description .= ' Version 1.8.0 draws the chosen male/female person with the textured 1.2.0 assets (skin, hair, eyebrows, eyelashes and clothes textures on the same body and skeleton); revisions saved earlier keep the 1.1.0 people they pinned.';
moto3d_write_release($root.'/resources/ai/studio/StudioSceneCatalog-1.8.0.json', json_encode($catalog, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built studio textured-people release 1.8.0 locally.\n";
