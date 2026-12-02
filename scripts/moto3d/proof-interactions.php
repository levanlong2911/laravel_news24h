<?php

/**
 * Local proof export of one interaction theme (resources/ai/moto/3d/themes/interactions): planned with the runtime check
 * and the strict render policy (a hidden result blocks, it never passes as a warning), exported by the capture engine
 * (scripts/moto3d/procedural-preview.mjs) with the seek check over every frame, then encoded. Never calls an AI provider
 * and never writes project records.
 * Usage: php scripts/moto3d/proof-interactions.php <room-cabinet|room-toolbox|workshop-cabinet|workshop-toolbox> [--prepare] [--verify-existing]
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Video\Video3DTaskSupport;
use App\Video\Moto3D\Moto3DExportRunner;
use App\Video\Moto3D\Moto3DRenderPolicy;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Moto3D\Moto3DThemeAdapter;
use Symfony\Component\Process\Process;

$name = $argv[1] ?? 'room-cabinet';
if (! in_array($name, ['room-cabinet', 'room-toolbox', 'workshop-cabinet', 'workshop-toolbox'], true)) {
    throw new RuntimeException('Unknown proof theme');
}
$directory = storage_path('app/exports/moto3d-wave8-strict-20261201');
if (! is_dir($directory)) {
    mkdir($directory, 0777, true);
}
$verifyExisting = in_array('--verify-existing', $argv, true);
if ($verifyExisting) {
    $input = json_decode(file_get_contents($directory.'/'.$name.'-input.json'), true, 512, JSON_THROW_ON_ERROR);
} else {
    $theme = Moto3DThemeAdapter::load(base_path('resources/ai/moto/3d/themes/interactions/'.$name.'-1.0.0.json'));
    $result = Moto3DThemeAdapter::plan($theme);
    if ($result['status'] !== 'full') {
        throw new RuntimeException(json_encode($result['problems'], JSON_UNESCAPED_UNICODE));
    }
    $input = Moto3DThemeAdapter::runtimeInput($theme, $result);
    $input += Video3DTaskSupport::renderPolicyInput(['policy' => Moto3DRenderPolicy::pin(Moto3DRenderPolicy::STRICT)]);
    file_put_contents($directory.'/'.$name.'-input.json', Moto3DStructure::encode(Moto3DStructure::runtime($input), JSON_HEX_TAG | JSON_HEX_AMP));
}
if (in_array('--prepare', $argv, true)) {
    echo $name." prepared\n";
    exit;
}
$out = $directory.'/'.$name;
$args = ['node', base_path('scripts/moto3d/procedural-preview.mjs'), $directory.'/'.$name.'-input.json', $out, (string) config('video.moto3d.chrome_bin', 'C:/Program Files/Google/Chrome/Application/chrome.exe'), '--verify-seek=true'];
if ($verifyExisting) {
    $args[] = '--verify-existing';
}
$capture = new Process($args);
$capture->setTimeout(3600);
$captureLog = $directory.'/'.$name.'-capture.log';
file_put_contents($captureLog, '');
$capture->run(static function (string $type, string $buffer) use ($captureLog): void {
    file_put_contents($captureLog, $buffer, FILE_APPEND);
});
if (! $capture->isSuccessful()) {
    echo substr($capture->getOutput().$capture->getErrorOutput(), -5000);
    exit(1);
}
$runner = $app->make(Moto3DExportRunner::class);
$encoded = $runner->encode($out, $input['expected_frames'], (array) config('video.moto3d.preset'), $directory.'/'.$name.'.mp4', 600, static fn () => true);
if (! $encoded['ok']) {
    throw new RuntimeException(json_encode($encoded));
}
echo $name.' rendered: '.$input['expected_frames']." frames\n";
