<?php

declare(strict_types=1);

/**
 * Registers the textured 1.2.0 people (build_characters.sh with characters.build-1.2.0.json) in the local asset store,
 * beside the pinned 1.1.0 people, which stay as they are:
 * - copies <out>/neutral_male_v2.glb|.rig.json and neutral_female_v2.* to public/assets/moto3d/assets/characters/;
 * - adds (or refreshes) the records character.neutral_male_v2 / character.neutral_female_v2 of Moto3DAssetCatalog-1.0.0.json,
 *   cloned from the 1.1.0 records (same skeleton, bone map, finger tip points and licence) with the bounds measured on the
 *   new file; no set binding changes, so the motion-reference flow keeps drawing the 1.1.0 people;
 * - then bake the clips: node scripts/moto3d/assets/build_motion_clips.mjs --ids=character.neutral_male_v2,character.neutral_female_v2 --version=1.2.0
 * Usage: php scripts/moto3d/assets/register_textured_characters.php <build output folder>
 * No network, no database.
 */
$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Video\Moto3D\Moto3DAssetCatalog;

$out = rtrim((string) ($argv[1] ?? ''), '/\\');
if ($out === '' || ! is_dir($out)) {
    fwrite(STDERR, "usage: php scripts/moto3d/assets/register_textured_characters.php <build output folder>\n");
    exit(2);
}
$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
$catalogFile = $root.'/'.Moto3DAssetCatalog::FILE;
$catalog = json_decode((string) file_get_contents($catalogFile), true, 512, JSON_THROW_ON_ERROR);
$glb = new ReflectionMethod(Moto3DAssetCatalog::class, 'glb');
$bounds = new ReflectionMethod(Moto3DAssetCatalog::class, 'bounds');
$titles = [
    'neutral_male' => 'Neutral male person 1.2.0, rigged and textured (MakeHuman CC0 via MPFB 2.0.18: skin, short hair, brows, lashes, shirt and jeans; game_engine skeleton with fingers, neutral_male_v2.glb)',
    'neutral_female' => 'Neutral female person 1.2.0, rigged and textured (MakeHuman CC0 via MPFB 2.0.18: skin, ponytail, brows, lashes, T-shirt and jeans; game_engine skeleton with fingers, neutral_female_v2.glb)',
];

foreach (['neutral_male', 'neutral_female'] as $base) {
    $name = $base.'_v2';
    foreach (['.glb', '.rig.json'] as $suffix) {
        if (! copy($out.'/'.$name.$suffix, $root.'/public/assets/moto3d/assets/characters/'.$name.$suffix)) {
            throw new RuntimeException('cannot copy '.$name.$suffix);
        }
    }
    $file = $root.'/public/assets/moto3d/assets/characters/'.$name.'.glb';
    $rig = json_decode((string) file_get_contents($out.'/'.$name.'.rig.json'), true, 512, JSON_THROW_ON_ERROR);
    $measured = $bounds->invoke(null, $glb->invoke(null, $file)['json']);
    $old = null;
    foreach ($catalog['assets'] as $asset) {
        if ($asset['id'] === 'character.'.$base) {
            $old = $asset;
        }
    }
    if ($old === null) {
        throw new RuntimeException('the catalogue has no character.'.$base);
    }
    $record = $old;
    $record['id'] = 'character.'.$name;
    $record['version'] = '1.2.0';
    $record['title'] = $titles[$base];
    $record['path'] = 'characters/'.$name.'.glb';
    $record['sha256'] = 'sha256:'.hash_file('sha256', $file);
    $record['bytes'] = filesize($file);
    $record['source']['build']['script'] = 'scripts/moto3d/assets/build_characters.py';
    $record['source']['build']['inputs'][1]['name'] = 'makehuman_system_assets_cc0.zip (skin, eye, clothes and shoe textures, hair, eyebrows, eyelashes, low-poly eyes)';
    $record['source']['retrieved_on'] = '2026-12-04';
    $round = static fn (array $v): array => array_map(static fn (float $x): float => round($x, 6), $v);
    $record['bounds'] = ['min' => $round($measured['min']), 'max' => $round($measured['max'])];
    $record['nominal_size_m'] = array_map(static fn (int $i): float => round($measured['max'][$i] - $measured['min'][$i], 6), [0, 1, 2]);
    if (abs((float) $rig['height_m'] - (float) $old['rig']['height_m']) > 1e-9) {
        throw new RuntimeException($name.': height '.$rig['height_m'].' differs from the 1.1.0 body '.$old['rig']['height_m']);
    }
    $record['assumption'] = 'Same body, skeleton and calibration as the 1.1.0 person; drawn with its own CC0 textures (the runtime keeps the texture colours unless the person is given a colour). Local code-authored base clips; contacts and root travel remain controlled by the approved timeline and IK.';
    $catalog['assets'] = array_values(array_filter($catalog['assets'], static fn (array $asset): bool => $asset['id'] !== $record['id']));
    $at = array_search('character.'.$base, array_column($catalog['assets'], 'id'), true);
    array_splice($catalog['assets'], $at + 1, 0, [$record]);
    echo $record['id'].': '.$record['path'].' '.$record['bytes']." bytes, bounds measured\n";
}
file_put_contents($catalogFile, json_encode($catalog, $flags)."\n");
