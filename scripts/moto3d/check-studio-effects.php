<?php

/** Measure the five actual fixture captures; no application bootstrap or network. */
$root = dirname(__DIR__, 2).'/storage/app/exports/studio-effects-proof';
$images = [];
for ($i = 0; $i < 5; $i++) {
    $images[] = imagecreatefrompng($root.'/render/'.sprintf('frame_%06d.png', $i));
}
$rgb = static function ($image, int $x, int $y): float {
    $pixel = imagecolorat($image, $x, $y);

    return (($pixel >> 16 & 255) + ($pixel >> 8 & 255) + ($pixel & 255)) / 3;
};
$haloPixels = $centerSamples = $centerMatching = $cornerSamples = 0;
$cornerDelta = 0;
for ($y = 0; $y < 720; $y++) {
    for ($x = 0; $x < 1280; $x++) {
        $base = $rgb($images[0], $x, $y);
        $bloom = $rgb($images[1], $x, $y);
        $vignette = $rgb($images[2], $x, $y);
        if ($x >= 385 && $x <= 550 && $y >= 205 && $y <= 340 && $base < 130 && $bloom - $base > 5) {
            $haloPixels++;
        }
        if ($x > 1280 * 0.4 && $x < 1280 * 0.6 && $y > 720 * 0.4 && $y < 720 * 0.6) {
            $centerSamples++;
            if (abs($vignette - $base) <= 2) {
                $centerMatching++;
            }
        }
        if (($x < 128 || $x >= 1152) && ($y < 72 || $y >= 648)) {
            $cornerSamples++;
            $cornerDelta += $vignette - $base;
        }
    }
}
$metrics = ['halo_pixels_brighter_than_dark_baseline_by_5' => $haloPixels,
    'vignette_center_within_2_levels_fraction' => $centerMatching / $centerSamples,
    'vignette_mean_corner_delta_8bit' => $cornerDelta / $cornerSamples];
$seek = json_decode(file_get_contents($root.'/render/seek-check.json'), true, 512, JSON_THROW_ON_ERROR);
$checks = ['bloom_halo' => $haloPixels > 100, 'vignette_preserves_center' => $metrics['vignette_center_within_2_levels_fraction'] > 0.95,
    'vignette_darkens_corners' => $metrics['vignette_mean_corner_delta_8bit'] < -0.1,
    'seek_reverse' => $seek['reverse']['frames'] === 5 && $seek['reverse']['identical'] === 5,
    'seek_shuffled' => $seek['shuffled']['frames'] === 5 && $seek['shuffled']['identical'] === 5];
$before = dirname($root).'/studio-camera-library-proof/landscape/frame_000000.png';
$after = $root.'/legacy-render/frame_000000.png';
if (is_file($before) && is_file($after)) {
    $metrics['legacy_before_sha256'] = hash_file('sha256', $before);
    $metrics['legacy_after_sha256'] = hash_file('sha256', $after);
    $checks['legacy_frame_identical'] = $metrics['legacy_before_sha256'] === $metrics['legacy_after_sha256'];
}
$report = ['ok' => ! in_array(false, $checks, true), 'metrics' => $metrics, 'checks' => $checks];
file_put_contents($root.'/pixel-check.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
foreach ($images as $image) {
    imagedestroy($image);
}
echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
exit($report['ok'] ? 0 : 1);
