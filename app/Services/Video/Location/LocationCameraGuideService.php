<?php

declare(strict_types=1);

namespace App\Services\Video\Location;

use App\Models\VideoArtifact;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Services\Video\LocationSourceService;
use App\Video\Moto\MotoLocationGuide;
use App\Video\Moto\MotoLocationLayout;
use App\Video\Moto3D\Moto3DExportRunner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The stills of the two image trial (MotoLocationGuide): the approved environment of a background seen from its own
 * camera, with no guide line, name, motorcycle or person in it.
 * - draw(): one still drawn on this machine by the headless Chrome of the 3D exports (artisan video:location-guide);
 *   no model and no cost;
 * - captureInput(): what the signed page Chrome opens draws.
 * Which still a render may use is judged by LocationSourceService::cameraGuide().
 */
final class LocationCameraGuideService
{
    private const WORK_DIR = 'video-location-guides';

    public function __construct(
        private readonly LocationSourceService $sources,
        private readonly LocationEnvironmentService $environments,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly Moto3DExportRunner $runner,
    ) {}

    /**
     * @param  ?string  $baseUrl  scheme and host Chrome opens the page on; null uses the configured one
     * @return VideoArtifact the still of the background in the set in use; the one already drawn from the same environment and camera while it is whole
     *
     * @throws RuntimeException when no approved environment holds the background or the still cannot be drawn
     */
    public function draw(string $projectId, string $background, ?string $baseUrl = null): VideoArtifact
    {
        $text = $this->sources->approvedText($projectId);
        $pin = MotoLocationLayout::pinOf($text['selection']['text'][MotoLocationLayout::KEY] ?? null, $background)
            ?? throw new RuntimeException("Chưa có mặt bằng 3D đã duyệt của {$background} — duyệt chữ và mặt bằng trước.");

        if (($unsupported = MotoLocationGuide::unsupported($background, $pin)) !== null) {
            throw new RuntimeException($unsupported);
        }

        $binding = MotoLocationGuide::binding($background, $pin);

        try {
            $held = $this->sources->cameraGuide($text, $background);
        } catch (RuntimeException) {
            $held = null;
        }

        if ($held !== null) {
            return $this->artifacts->findArtifactOrFail($held['artifact_id']);
        }

        if (($missing = $this->runner->problem()) !== null) {
            throw new RuntimeException('Máy này chưa vẽ được ảnh góc máy 3D: '.$missing);
        }

        $input = $this->captureInput($projectId, $pin['environment_id'], $background);
        $work = storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR.DIRECTORY_SEPARATOR.Str::uuid());
        File::ensureDirectoryExists($work);

        try {
            $run = $this->runner->capture(
                ['mode' => 'sequence', 'url' => $this->captureUrl($projectId, $pin['environment_id'], $background, $baseUrl), 'out' => $work, 'frames' => 1] + array_intersect_key($input['preset'], ['width' => true, 'height' => true]),
                static fn (): bool => true,
                static fn (): bool => true,
            );
            $file = $work.DIRECTORY_SEPARATOR.'frame_000000.png';

            if (! $run['ok'] || ! is_file($file)) {
                throw new RuntimeException("Không vẽ được ảnh góc máy 3D của {$background} (".($run['code'] ?? 'no_frame').'): '.($run['message'] ?? 'trang chụp không trả khung nào'));
            }

            return $this->store($projectId, $binding, $pin, $input, (string) file_get_contents($file));
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * @return array{mode: string, background: string, environment: array<string, mixed>, camera: array<string, mixed>, catalog: array<string, mixed>, preset: array{width: int, height: int}} one environment of the project from the camera of one of its backgrounds, as the capture page draws it
     *
     * @throws RuntimeException when the project has no such whole environment, or it has no such background
     */
    public function captureInput(string $projectId, string $environmentId, string $background): array
    {
        $document = $this->environments->document($projectId, $environmentId);
        $camera = $document['cameras'][$background] ?? throw new RuntimeException("Bản dựng {$document['location']} không có camera của {$background} nên không hỗ trợ ảnh góc máy 3D.");

        return [
            'mode' => 'environment',
            'background' => $background,
            'environment' => $document['views'][$background],
            'camera' => $camera,
            'environment_catalog' => $document['catalog'],
            'preset' => MotoLocationGuide::size((array) config('video.moto.locations.shared_reference.guide'), (string) $camera['frame']['plate']),
        ];
    }

    /** @return string the temporary signed URL of the capture page of one still */
    private function captureUrl(string $projectId, string $environmentId, string $background, ?string $baseUrl): string
    {
        return rtrim($baseUrl ?? (string) config('video.moto3d.capture_base_url'), '/').URL::temporarySignedRoute(
            'video-projects.3d-capture-environment',
            now()->addSeconds((int) config('video.moto3d.timeouts.total_seconds') + 600),
            ['id' => $projectId, 'environment' => $environmentId, 'background' => $background],
            false,
        );
    }

    /**
     * @param  array{background: string, environment_id: string, manifest_sha256: string, camera_sha256: string}  $binding
     * @param  array<string, mixed>  $pin
     * @param  array<string, mixed>  $input  captureInput()
     */
    private function store(string $projectId, array $binding, array $pin, array $input, string $png): VideoArtifact
    {
        $plate = (string) $input['camera']['frame']['plate'];
        $size = getimagesizefromstring($png);
        $file = ['mime_type' => is_array($size) ? $size['mime'] : null, 'file_size' => strlen($png), 'width' => $size[0] ?? null, 'height' => $size[1] ?? null];

        if (($problem = MotoLocationGuide::fileProblem((array) config('video.moto.locations.shared_reference.guide'), $file, $plate)) !== null) {
            throw new RuntimeException("Không dùng được ảnh vừa vẽ của {$binding['background']}: {$problem}.");
        }

        $disk = (string) config('video.moto3d.disk');
        $path = "locations/{$projectId}/guides/".Str::uuid().'.png';

        if (! Storage::disk($disk)->put($path, $png)) {
            throw new RuntimeException('Không ghi được file ảnh góc máy 3D.');
        }

        return $this->artifacts->create([
            'project_id' => $projectId,
            'artifact_type' => 'image',
            'role' => MotoLocationGuide::ROLE,
            'storage_disk' => $disk,
            'storage_path' => $path,
            'sha256' => hash('sha256', $png),
            'metadata_json' => $binding + ['location' => $pin['location'], 'revision' => $pin['revision'], 'plate' => $plate],
        ] + $file);
    }
}
