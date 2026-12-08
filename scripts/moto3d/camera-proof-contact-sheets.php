<?php

/** Local contact sheets from actual capture PNGs, without booting the application or fetching any resources. */
$subjectMotion = in_array('--subject-motion', $argv, true);
$subjects = in_array('--subjects', $argv, true);
if ($subjectMotion && $subjects) {
    throw new RuntimeException('Choose one proof family.');
}
$root = dirname(__DIR__, 2).'/storage/app/exports/'.($subjects ? 'studio-camera-subjects-proof' : ($subjectMotion ? 'studio-subject-motion-proof' : 'studio-camera-library-proof'));
$oriented = in_array('--oriented', $argv, true);
$showcase = in_array('--showcase', $argv, true);
if ($oriented || $showcase) {
    if (! $subjects) {
        throw new RuntimeException('Oriented and showcase inputs belong to the subjects proof.');
    }
    $root .= '/oriented';
}
$outputs = ['landscape' => '16x9_720p24', 'portrait' => '9x16_1080p24', 'square' => '1x1_1080p24'];
$mode = $argv[1] ?? '';
if (! isset($outputs[$mode])) {
    throw new RuntimeException('Choose landscape, portrait or square.');
}
$rows = array_values(array_filter(json_decode(file_get_contents($root.'/'.($showcase ? 'showcase-index.json' : 'index.json')), true, 512, JSON_THROW_ON_ERROR),
    static fn (array $row): bool => $row['output'] === $outputs[$mode]));
if (count($rows) !== ($subjects && ! $showcase ? 42 : ($subjectMotion ? 4 : 16))) {
    throw new RuntimeException('Unexpected number of proof records.');
}
foreach (array_chunk($rows, 4) as $page => $group) {
    $canvas = imagecreatetruecolor(960, 960);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 22, 25, 30));
    $white = imagecolorallocate($canvas, 255, 255, 255);
    foreach ($group as $r => $row) {
        foreach ($row['sample_frames'] as $column => $frame) {
            $file = $root.'/'.($showcase ? 'showcase-' : '').$mode.'/'.sprintf('frame_%06d.png', $frame);
            if (! is_file($file)) {
                throw new RuntimeException('Missing captured frame '.$file);
            }
            $image = imagecreatefrompng($file);
            $scale = min(320 / imagesx($image), 210 / imagesy($image));
            $width = (int) round(imagesx($image) * $scale);
            $height = (int) round(imagesy($image) * $scale);
            $x = $column * 320 + (int) ((320 - $width) / 2);
            $y = $r * 240 + 25 + (int) ((210 - $height) / 2);
            imagecopyresampled($canvas, $image, $x, $y, 0, 0, $width, $height, imagesx($image), imagesy($image));
            $label = (($row['profile'] ?? $row['subject'] ?? '') !== '' ? ($row['profile'] ?? $row['subject']).'/' : '').($row['id'] ?? $row['scene_id']);
            imagestring($canvas, 3, $column * 320 + 6, $r * 240 + 5, $label.' #'.$frame, $white);
            imagedestroy($image);
        }
    }
    $path = $root.'/'.($showcase ? 'showcase-' : '').$mode.'/contact-'.($page + 1).'.png';
    imagepng($canvas, $path);
    imagedestroy($canvas);
    echo $path.PHP_EOL;
}
