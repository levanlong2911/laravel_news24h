<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\VideoPlanningStage;
use App\Video\Screenplay\FilmBrief;
use App\Video\Screenplay\VesselDesign;

final class ScreenplayExpansionService
{
    public const PROFILE_SNAPSHOT_KEY = 'screenplay_profile';

    /** @var list<string> */
    private const FOUNDATION_PROFILE_KEYS = [
        'contract_version', 'subject_class', 'objective', 'arc_stages',
        'arc_required_stages', 'originality', 'identity_dimensions', 'design_requirements',
        'people_policy', 'concept_antipatterns', 'concept_forbidden_terms',
    ];

    public function __construct(
        private readonly CreativeProfileResolver $creativeProfiles,
    ) {}

    /** @return array<string, mixed>|null */
    public function screenplayProfile(string $category): ?array
    {
        $key = config("video.screenplay.profiles.{$category}");

        if (! is_string($key) || $key === '') {
            return null;
        }

        $path = rtrim((string) config('video.screenplay.profile_dir'), '/\\')
            .DIRECTORY_SEPARATOR.$key.'.json';

        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            return null;
        }

        $creative = $this->creativeProfiles->resolve($category);

        if ($creative === null || $creative->arcStages === []) {
            return null;
        }

        $defaults = [
            'objective' => $creative->conceptMission,
            'concept_antipatterns' => $creative->conceptAntipatterns,
            'concept_forbidden_terms' => $creative->conceptForbiddenTerms,
        ];

        if (($decoded['contract_version'] ?? null) === 'screenplay_v2') {
            $defaults['arc_stages'] = $creative->arcStages;
            $defaults['arc_required_stages'] = $creative->arcRequiredStages;
        }

        return $decoded + $defaults;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    public static function foundationShape(array $profile): array
    {
        $kept = array_intersect_key($profile, array_flip(self::FOUNDATION_PROFILE_KEYS));

        unset($kept['people_policy']['dialogue_requires_person_id'], $kept['people_policy']['dialogue_allowed']);
        $kept['contract_version'] = VesselDesign::FOUNDATION_CONTRACT;
        $kept['dimension_bounds'] = config('video.screenplay.dimension_bounds');

        return $kept;
    }

    /**
     * @param  array<string, mixed>|null  $current
     * @return array{0: ?array<string, mixed>, 1: string}
     */
    public static function profileForFoundation(VideoPlanningStage $foundation, ?array $current): array
    {
        $meta = PlanningStageStore::metadataOf($foundation->input_json);
        $snapshot = $meta[self::PROFILE_SNAPSHOT_KEY] ?? null;

        if (is_array($snapshot) && $snapshot !== []) {
            return [$snapshot, 'snapshot'];
        }

        $recorded = $meta['profile'] ?? null;

        if (! is_array($recorded) || $current === null) {
            return [null, 'screenplay_profile_unknown'];
        }

        $comparable = static function (array $shape): string {
            unset($shape['contract_version'], $shape[FilmBrief::PROFILE_SPACES_KEY]);

            return self::contentHash(self::sortedKeys($shape));
        };

        return $comparable(self::foundationShape($current)) === $comparable($recorded)
            ? [FilmBrief::applyToProfile($current, null), 'legacy']
            : [null, 'screenplay_profile_changed'];
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $child): mixed => self::sortedKeys($child), $value);
    }

    public static function contentHash(mixed $value): string
    {
        return hash('sha256', json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }
}
