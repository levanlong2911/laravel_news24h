<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Superyacht\Support\CanonicalJson;

/**
 * The trial that sends a variant of a floor plan set with two images (loc-shared-reference-guide-v1): image 1 is the
 * image in use for the standard plate and keeps the identity of the place, image 2 is a clean still of the approved
 * environment from the camera of the target background and shows the viewpoint. It is a mechanism of its own beside
 * MotoLocationImagePlan, whose requests of no image and of one image never pass here. It is off until it is switched
 * on and a model was shown to take both images; asked for while off, nothing is sent and no image is left out in
 * silence. Nothing here reads a database or a file.
 */
final class MotoLocationGuide
{
    public const MECHANISM = 'loc-shared-reference-guide-v1';

    /** @var string the role of the still, as a source of a request and as an artifact of the project */
    public const ROLE = 'location_camera_guide';

    /** @var int what a request of the trial sends: the standard image, then the still */
    public const SOURCES = 2;

    /** @var string said wherever a still is asked of a set whose backgrounds have no measured camera (moto-locations-v8) */
    public const NO_CAMERA = 'mặt bằng của bộ này không có camera 3D nên không hỗ trợ ảnh góc máy 3D — render ảnh nền theo đường bình thường.';

    /** @var list<string> what a still was drawn from: a request may use it only while the approved environment still names the same */
    private const BOUND = ['environment_id', 'manifest_sha256', 'camera_sha256'];

    /**
     * @param  ?array<string, mixed>  $pin  MotoLocationLayout::pinOf() of the background
     * @return ?string why no still can be made or sent for a background: the floor plan it is pinned in has no camera of its own. Null for one with a camera, and for one that is not pinned yet
     */
    public static function unsupported(string $background, ?array $pin): ?string
    {
        return $pin !== null && ($pin['camera_sha256'] ?? null) === null
            ? "{$background}: ".self::NO_CAMERA
            : null;
    }

    /** @param array<string, mixed> $spec the stored spec of a render request @return bool whether it was made as a request of the trial */
    public static function used(array $spec): bool
    {
        return ($spec['reference']['mechanism'] ?? null) === self::MECHANISM;
    }

    /**
     * @param  array<string, mixed>  $settings  video.moto.locations.shared_reference.guide
     * @param  list<array<string, mixed>>  $entries  the models of the Phase 5 render task
     * @return ?string why no request of the trial may be made at all, null while at least one model may take it
     */
    public static function offProblem(array $settings, array $entries): ?string
    {
        if (($settings['enabled'] ?? null) !== true) {
            return 'Gửi kèm ảnh góc máy 3D là thử nghiệm và đang tắt (MOTO_LOCATIONS_GUIDE_ENABLED) — render dùng đường một ảnh chuẩn như bình thường.';
        }

        return array_filter($entries, static fn (array $entry): bool => self::modelProblem($settings, $entry) === null) === []
            ? 'Chưa có model nào của Phase 5 được chứng minh nhận đủ hai ảnh nguồn — tùy chọn gửi kèm ảnh góc máy 3D bị khóa, render dùng đường một ảnh chuẩn như bình thường.'
            : null;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $entry  one entry of the model registry
     * @return ?string why this model may not be sent the two images: the trial is off, the model was never shown to take both, or its registry entry leaves no room for them
     */
    public static function modelProblem(array $settings, array $entry): ?string
    {
        $label = (string) ($entry['label'] ?? $entry['id'] ?? '');

        return match (true) {
            ($settings['enabled'] ?? null) !== true => 'Gửi kèm ảnh góc máy 3D là thử nghiệm và đang tắt — không gửi request và không tự bỏ ảnh góc máy.',
            ! in_array($entry['id'] ?? null, (array) ($settings['proven_models'] ?? []), true) => "Chưa có bằng chứng model {$label} nhận đủ hai ảnh nguồn — không gửi request và không tự bỏ ảnh góc máy. Bỏ chọn ảnh góc máy 3D để render bằng một ảnh chuẩn.",
            ! in_array('edit_sources', (array) ($entry['capabilities'] ?? []), true) || ! is_int($entry['max_sources'] ?? null) || $entry['max_sources'] < self::SOURCES => "Model {$label} không khai nhận đủ ".self::SOURCES.' ảnh nguồn (edit_sources, max_sources) — không gửi request và không tự bỏ ảnh góc máy.',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array{mime_type: ?string, file_size: ?int, width: ?int, height: ?int}  $file  the still as it is stored
     * @param  string  $plate  the shape of the plate, as the camera of the background states it ("16:9")
     * @return ?string why the still may not be sent: its type or weight is outside what the trial allows, or it is not in the shape of the plate, so that it would show another frame than the one asked for
     */
    public static function fileProblem(array $settings, array $file, string $plate): ?string
    {
        [$wide, $high] = array_map('intval', explode(':', $plate) + [1 => 0]);
        [$width, $height] = [(int) $file['width'], (int) $file['height']];

        return match (true) {
            $file['mime_type'] !== $settings['mime_type'] => 'ảnh góc máy 3D không phải '.$settings['mime_type'],
            (int) $file['file_size'] < 1 || $file['file_size'] > $settings['max_bytes'] => 'ảnh góc máy 3D nặng quá '.$settings['max_bytes'].' byte hoặc rỗng',
            $high < 1 || $height < 1 || abs($width * $high - $height * $wide) > max($wide, $high) => "ảnh góc máy 3D {$width}×{$height} không đúng khung {$plate}",
            default => null,
        };
    }

    /** @param array<string, mixed> $settings @return array{width: int, height: int} the size the still of a plate is drawn in */
    public static function size(array $settings, string $plate): array
    {
        [$wide, $high] = array_map('intval', explode(':', $plate));
        $long = (int) $settings['long_side'];

        return $wide >= $high
            ? ['width' => $long, 'height' => (int) round($long * $high / $wide)]
            : ['width' => (int) round($long * $wide / $high), 'height' => $long];
    }

    /**
     * @param  array<string, mixed>  $pin  MotoLocationLayout::pinOf() of the background
     * @return array{background: string, environment_id: string, manifest_sha256: string, camera_sha256: string} what its still is found again by
     */
    public static function binding(string $background, array $pin): array
    {
        return ['background' => $background] + array_intersect_key($pin, array_flip(self::BOUND));
    }

    /** @param array<string, mixed> $pin @return array<string, mixed> the still as the second source of a request. It is no image of a cell, so it names no candidate */
    public static function source(string $background, array $pin, string $artifactId, string $sha256): array
    {
        return ['position' => 1, 'role' => self::ROLE, 'plate' => $background, 'candidate_id' => '', 'artifact_id' => $artifactId, 'sha256' => $sha256] + self::binding($background, $pin);
    }

    /**
     * @param  mixed  $source  the second source of a stored request
     * @param  ?array<string, mixed>  $pin  MotoLocationLayout::pinOf() of the background in the group approved now
     * @return ?string why the still a request carries is not the one of its background any more
     */
    public static function boundProblem(mixed $source, string $background, ?array $pin): ?string
    {
        return is_array($source) && $pin !== null && array_diff_assoc(self::binding($background, $pin), $source) === []
            ? null
            : "Ảnh góc máy 3D của {$background} vẽ từ một bản dựng hoặc một camera không còn dùng — ô cũ vẫn được giữ; tạo lại ảnh góc máy rồi render lại {$background}.";
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  string  $instruction  the words of the mechanism for the plate (MotoLocationImagePlan::instruction())
     * @return string the same words, led by what each of the two images is for
     */
    public static function instruction(array $settings, string $instruction): string
    {
        return trim((string) $settings['instruction'])."\n\n".trim($instruction);
    }

    /**
     * @param  array<string, mixed>  $verdict  MotoLocationImagePlan::verdict() of a variant that may be rendered
     * @param  string  $instruction  instruction()
     * @param  array<string, mixed>  $guide  source()
     * @return array<string, mixed> the trace of the request, in the shape of MotoLocationImagePlan::trace() under this mechanism
     */
    public static function trace(array $verdict, string $instruction, string $promptSha256, array $guide): array
    {
        return [
            'mechanism' => self::MECHANISM,
            'request_sha256' => self::requestHash($instruction, $promptSha256, [(array) $verdict['source'], $guide]),
        ] + MotoLocationImagePlan::trace($verdict, $instruction, $promptSha256);
    }

    /** @param list<array<string, mixed>> $sources in the order sent @return string the hash of what the request really sends: the words, the approved prompt and both images with what each stands for */
    public static function requestHash(string $instruction, string $promptSha256, array $sources): string
    {
        return CanonicalJson::hash([
            'mechanism' => self::MECHANISM,
            'role' => MotoLocationImagePlan::VARIANT,
            'instruction_sha256' => CanonicalJson::hashString($instruction),
            'prompt_sha256' => $promptSha256,
            'sources' => array_values(array_map(static fn (array $source): array => array_intersect_key($source, array_flip(['position', 'role', 'plate', 'candidate_id', 'artifact_id', 'sha256', ...self::BOUND])), $sources)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $spec  the stored spec of a request of the trial
     * @return ?string why it must not be sent as it is stored, null while it carries exactly two sources — the standard image first, the still second —, its words, and the hash of them
     */
    public static function specProblem(array $spec): ?string
    {
        $trace = (array) ($spec['reference'] ?? []);
        $sources = (array) ($spec['sources'] ?? []);
        $roles = array_is_list($sources) ? array_map(static fn (mixed $source): mixed => is_array($source) ? [$source['position'] ?? null, $source['role'] ?? null] : null, $sources) : [];

        return match (true) {
            ! self::used($spec) || ($trace['role'] ?? null) !== MotoLocationImagePlan::VARIANT => 'Ô ảnh không mang đúng dấu vết của cơ chế '.self::MECHANISM.' — không gửi request.',
            $roles !== [[0, MotoLocationImagePlan::STANDARD], [1, self::ROLE]] => 'Render có ảnh góc máy 3D phải mang đúng hai ảnh theo thứ tự: ảnh chuẩn rồi ảnh góc máy — không gửi request và không tự bỏ ảnh nào.',
            ! is_string($trace['instruction'] ?? null) || trim($trace['instruction']) === '' => 'Render có ảnh góc máy 3D thiếu chỉ dẫn cố định của cơ chế — không gửi request.',
            ! hash_equals(self::requestHash($trace['instruction'], (string) ($spec['prompt_sha256'] ?? ''), $sources), (string) ($trace['request_sha256'] ?? '')) => 'Dấu vết request của ô ảnh không khớp chỉ dẫn, prompt và hai ảnh nó mang — không gửi request.',
            default => null,
        };
    }
}
