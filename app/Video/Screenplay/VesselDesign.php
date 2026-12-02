<?php

declare(strict_types=1);

namespace App\Video\Screenplay;

use App\Models\VideoProject;
use App\Services\Video\ScreenplayExpansionService;

final class VesselDesign
{
    public const WORKFLOW_KEY = 'workflow';

    public const WORKFLOW = 'design_first_v1';

    public const CONTRACT = 'vessel_design_v2';

    public const CONTRACT_V3 = 'vessel_design_v3';

    public const CONTRACT_V4 = 'vessel_design_v4';

    public const LEGACY_CONTRACT = 'vessel_design_v1';

    /** @var list<string> */
    public const CONTRACTS = [self::CONTRACT, self::LEGACY_CONTRACT, self::CONTRACT_V3, self::CONTRACT_V4];

    /** @var list<string> */
    public const AUTHORING_CONTRACTS = [self::CONTRACT, self::CONTRACT_V3, self::CONTRACT_V4];

    /** @var list<string> */
    public const V3_CONTRACTS = [self::CONTRACT_V3, self::CONTRACT_V4];

    /** @var array<string, array{0: int, 1: int}> */
    public const DESCRIPTION_LIMITS = [
        'figures' => [10, 300],
        'governing_lines' => [40, 800],
        'primary_masses' => [60, 1200],
        'primary_voids' => [60, 1000],
        'signature_regions' => [60, 1200],
        'spatial_topology' => [60, 1200],
        'geometric_relationships' => [30, 600],
        'transitions' => [40, 600],
        'permanent_secondary_geometry' => [40, 600],
        'configuration_states' => [60, 1000],
        'must_preserve' => [30, 600],
        'must_not_introduce' => [30, 600],
        'reference_proof_requirements' => [30, 600],
        'access_points' => [40, 600],
        'decks' => [40, 900],
        'openings' => [40, 800],
        'surfaces' => [40, 800],
        'basins' => [40, 800],
        'routes' => [60, 1000],
    ];

    /** @var array<string, list<string>> */
    private const DESCRIPTION_KEYS = [
        'figures' => ['quantity', 'value', 'unit', 'origin', 'source_path', 'note'],
        'signature_regions' => ['feature_id'],
        'configuration_states' => ['component_id'],
        'reference_proof_requirements' => ['target', 'proof_condition', 'views'],
        'geometric_relationships' => ['subject', 'relation', 'object', 'statement'],
    ];

    public const FOUNDATION_CONTRACT = 'screenplay_foundation_v4';

    public const SCENES_CONTRACT = 'screenplay_scene_expansion_v6';

    public const VESSEL_KEY = 'vessel';

    public const VESSEL_ID = 'ch_vessel';

    public const LOCK_KEY = 'design_anchor';

    public const SELECTION_KEY = 'design_selection';

    public const UNRESOLVED_KEY = 'unresolved_decisions';

    public const CORRECTION_INPUT_KEY = 'correction_version';

    public const GEOMETRY_MODEL_KEY = 'geometry_model';

    public const GEOMETRY_TYPED = 'typed';

    public const GEOMETRY_LEGACY = 'legacy';

    public const GEOMETRY_UNKNOWN = 'unknown';

    public const GEOMETRY_LINKS_KEY = 'geometry_links';

    public const INTERIOR_POLICY_KEY = 'interior_policy';

    public const FURNISHED_ROOMS_POLICY = 'furnished_rooms_v1';

    public const PROFILE_PATHS_KEY = 'profile_paths';

    public const CONNECTS_KEY = 'connects';

    /** @var list<string> */
    public const TYPED_LISTS = ['decks', 'openings', 'surfaces', 'basins', 'routes'];

    public const EXTERIOR_ROLE_KEY = 'exterior_role';

    public const INTERIOR_ONLY = 'interior_only';

    /** @var list<string> */
    public const EXTERIOR_ROLES = ['exterior', 'interior_affects_exterior', self::INTERIOR_ONLY, 'undetermined'];

    /** @var list<string> */
    public const ROLE_CLASSIFIED_LISTS = ['spatial_topology', 'openings', 'surfaces', 'basins', 'routes'];

    public const SIDE_KEY = 'side';

    public const SIDE_UNSPECIFIED = 'unspecified';

    public const SECONDARY_FORM_KEY = 'form';

    public const EQUIPMENT_KIND_KEY = 'equipment_kind';

    public const EQUIPMENT_EXCLUDED_REASON = 'finishing equipment: not installed in the reference state';

    /** @var list<string> */
    public const SIDES = ['port', 'starboard', 'centerline', 'both', self::SIDE_UNSPECIFIED];

    public const ANCHOR_SCOPE_VERSION = 'anchor-scope-v2';

    private const GUARD_TERMS ='/\b(?:rails?|railings?|guards?|guarding|guardrails?|balustrades?)\b/iu';

    /** @var list<string> */
    public const MOVABLE_OPENING_KINDS = ['movable_closure', 'hatch'];

    public const STANDARD_STATE_KEY = 'standard_state';

    public const MOVABLE_STANDARD_STATE = 'closed';

    public const LANDMARK_KEY = 'landmark';

    public const ANCHOR_ROLE_KEY = 'anchor_role';

    public const ANCHOR_SUPPORT = 'support';

    public const SOURCE_DESIGN_KEY = 'source_design';

    public const SOURCE_ANCHOR_KEY = 'source_anchor';

    public const SUBJECT_PREFIX = 'vd_';

    public const CANONICAL_KEY = 'canonical_design';

    /** @var list<string> */
    private const V3_PROFILE_KEYS = ['figures', 'construction'];

    /** @var array<string, array{0: string, 1: string}> */
    private const V3_LABELS = [
        'governing_lines' => ['id', 'name'],
        'primary_masses' => ['id', 'name'],
        'primary_voids' => ['id', 'name'],
        'transitions' => ['id', 'name'],
        'spatial_topology' => ['id', 'region'],
        'permanent_secondary_geometry' => ['id', 'element'],
        'signature_regions' => ['feature_id', 'feature'],
        'configuration_states' => ['component_id', 'component'],
        'decks' => ['id', 'name'],
        'openings' => ['id', 'name'],
        'surfaces' => ['id', 'name'],
        'basins' => ['id', 'name'],
        'routes' => ['id', 'name'],
        'must_preserve' => ['id', 'statement'],
    ];

    /** @var list<string> */
    public const CONTENT_KEYS = ['vessel', 'design_thesis', 'principal_dimensions', ProtagonistProfile::OUTPUT_KEY];

    /** @var list<string> */
    public const CONTENT_KEYS_V3 = ['vessel', 'design_thesis', 'principal_dimensions', 'figures', 'construction'];

    /** @var list<string> */
    public const STORY_KEYS = ['logline', 'premise', 'synopsis', 'stage_treatments', 'ending'];

    /** @var list<string> */
    public const GATE_CHECKS = [
        'design_thesis_defined',
        'novelty_thesis_defined',
        'principal_dimensions_defined',
        'length_beam_ratio_defined',
        'global_silhouette_defined',
        'governing_lines_defined',
        'bow_topology_defined',
        'stern_topology_defined',
        'primary_masses_defined',
        'primary_voids_defined',
        'signature_geometry_defined',
        'major_topology_relationships_complete',
        'major_transitions_defined',
        'configuration_state_separated_from_permanent_geometry',
        'P0_must_preserve_defined',
        'design_specific_forbidden_interpretations_defined',
        'reference_proof_requirements_defined',
    ];

    /** @var list<string> */
    public const RESERVED_IDS = ['hull', 'waterline'];

    private const LOCKED = 'locked';

    private const UNDETERMINED = 'undetermined';

    /** @var list<string> */
    private const THESIS_FIELDS = ['central_idea', 'visible_difference', 'spatial_consequence', 'coherence'];

    /** @var list<string> */
    private const LEGACY_THESIS_FIELDS = [...self::THESIS_FIELDS, 'realization'];

    /** @var array<string, list<string>> */
    private const SECTION_FIELDS = [
        'design_identity' => ['novelty_thesis', 'conventional_patterns', 'replacement_principle', 'superyacht_reading'],
        'proportion_system' => ['overall', 'masses', 'signature_regions'],
        'global_silhouette' => ['profile_view', 'plan_view', 'silhouette_test'],
        'hull_geometry' => ['stem_and_bow', 'sheer', 'freeboard_distribution', 'midbody', 'stern_and_transom', 'hull_superstructure_relationship'],
        'superstructure_geometry' => ['primary_mass_organization', 'forward_to_aft_massing', 'rooflines', 'setbacks_or_transitions', 'relationship_to_hull'],
        'bow_geometry' => ['stem_type', 'rake_or_plumb', 'bow_volume', 'relationship_to_forward_superstructure'],
        'stern_geometry' => ['aft_silhouette', 'transom_closure', 'relationship_to_waterline', 'relationship_to_superstructure'],
    ];

    /** @var list<string> */
    private const CORE_SECTIONS = [
        'design_identity', 'proportion_system', 'global_silhouette', 'hull_geometry',
        'superstructure_geometry', 'bow_geometry', 'stern_geometry',
    ];

    private const TRANSITIONS_KEY = 'transitions';

    /** @var array<string, string> */
    private const ID_LISTS = [
        'governing_lines' => 'id',
        'primary_masses' => 'id',
        'primary_voids' => 'id',
        'spatial_topology' => 'id',
        'permanent_secondary_geometry' => 'id',
        'signature_regions' => 'feature_id',
        'configuration_states' => 'component_id',
        'decks' => 'id',
        'openings' => 'id',
        'surfaces' => 'id',
        'basins' => 'id',
        'routes' => 'id',
    ];

    /** @var list<string> */
    private const ANCHOR_OBJECTS = [
        'design_identity', 'proportion_system', 'global_silhouette', 'hull_geometry',
        'superstructure_geometry', 'stern_geometry', 'bow_geometry',
    ];

    /** @var list<string> */
    private const ANCHOR_LISTS = [
        'governing_lines', 'primary_masses', 'primary_voids', 'signature_regions', 'spatial_topology',
        'geometric_relationships', 'transitions', 'permanent_secondary_geometry',
    ];

    /** @var list<string> */
    private const ANCHOR_CONFIGURATION_FIELDS = ['component_id', 'feature_id', 'fixed_geometry', 'canonical_state'];

    /** @var list<string> */
    private const ANCHOR_POLICY_FIELDS = ['include_for_identity_anchor', 'exclude_unless_visually_relevant', 'conflict_priority'];

    /** @var array<string, array{hull: list<string>, objects: list<string>, faces: list<string>, all_surfaces: bool, side: ?string}> */
    private const REFERENCE_ASPECTS = [
        'forward' => ['hull' => ['stem_and_bow', 'waterline_entry', 'forefoot', 'sheer', 'underbody_and_appendages'], 'objects' => ['bow_geometry'], 'faces' => ['forward'], 'all_surfaces' => true, 'side' => null],
        'aft' => ['hull' => ['stern_and_transom', 'freeboard_distribution', 'underbody_and_appendages'], 'objects' => ['stern_geometry'], 'faces' => ['aft'], 'all_surfaces' => true, 'side' => null],
        'port' => ['hull' => ['hull_side_organization', 'sheer', 'freeboard_distribution', 'midbody', 'hull_superstructure_relationship', 'design_waterline'], 'objects' => [], 'faces' => ['port'], 'all_surfaces' => false, 'side' => 'port'],
        'starboard' => ['hull' => ['hull_side_organization', 'sheer', 'freeboard_distribution', 'midbody', 'hull_superstructure_relationship', 'design_waterline'], 'objects' => [], 'faces' => ['starboard'], 'all_surfaces' => false, 'side' => 'starboard'],
        'upward' => ['hull' => [], 'objects' => [], 'faces' => ['upward'], 'all_surfaces' => true, 'side' => null],
        'below' => ['hull' => ['forefoot', 'waterline_entry', 'freeboard_distribution', 'midbody', 'design_waterline', 'underbody_and_appendages'], 'objects' => [], 'faces' => ['downward'], 'all_surfaces' => false, 'side' => null],
    ];

    /** @var list<string> */
    private const REFERENCE_COMMON_OBJECTS = ['proportion_system', 'global_silhouette', 'superstructure_geometry'];

    /** @var list<string> */
    private const ANCHOR_HULL_FIELDS = [
        'waterline_entry', 'forefoot', 'sheer', 'freeboard_distribution', 'midbody',
        'hull_side_organization', 'hull_superstructure_relationship', 'design_waterline',
    ];

    /** @var list<string> */
    private const ANCHOR_PROPORTION_FIELDS = ['overall', 'masses', 'vertical'];

    /** @var list<string> */
    private const ANCHOR_SILHOUETTE_FIELDS = ['profile_view'];

    /** @var list<string> */
    private const REFERENCE_SIGNATURE_FIELDS = ['feature_id', 'feature', 'kind', 'priority', 'description', 'topology', 'relationships', 'must_preserve'];

    /** @var array<string, list<string>|null> */
    private const EXTERIOR_OBJECT_FIELDS = [
        'proportion_system' => null,
        'global_silhouette' => ['profile_view', 'plan_view'],
        'hull_geometry' => null,
        'bow_geometry' => null,
        'stern_geometry' => null,
        'superstructure_geometry' => null,
    ];

    /** @var array<string, list<string>> */
    private const EXTERIOR_LIST_FIELDS = [
        'decks' => ['id', 'name', 'level', 'body'],
        'governing_lines' => ['id', 'line', 'runs_from', 'runs_to', 'governs'],
        'primary_masses' => ['id', 'role', 'position', 'relative_length', 'relative_width', 'relative_height', 'connections', 'transition_to_adjacent_geometry', self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'primary_voids' => ['id', 'role', 'position', 'relative_extent', 'boundaries', 'open_or_enclosed_state', 'relationship_to_surrounding_masses', self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'signature_regions' => ['feature_id', 'feature', 'priority', 'description', 'topology', 'relationships', 'must_preserve'],
        'spatial_topology' => ['id', 'region', 'deck', 'boundaries', self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'openings' => ['id', 'deck', 'face', 'kind', 'host', 'serves', self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'surfaces' => ['id', 'deck', 'kind', 'relative_to', 'relation', self::SIDE_KEY, self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'basins' => ['id', 'surface', 'orientation', 'water_level', 'access_routes', self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'routes' => ['id', 'kind', 'from', 'to', 'direction', 'support', self::EXTERIOR_ROLE_KEY, self::ANCHOR_ROLE_KEY],
        'geometric_relationships' => ['subject', 'relation', 'object', 'statement'],
        'transitions' => ['id', 'kind', 'between', 'description'],
        'permanent_secondary_geometry' => ['id', 'element', 'position', 'description', self::SECONDARY_FORM_KEY],
        'configuration_states' => ['component_id', 'feature_id', 'fixed_geometry', 'canonical_state'],
        'must_preserve' => ['id', 'priority', 'statement', 'refs'],
        'must_not_introduce' => ['id', 'interpretation', 'instead', 'refs'],
    ];

    public static function isDesignFirst(?VideoProject $project): bool
    {
        return $project !== null
            && ($project->metadata_json[self::WORKFLOW_KEY] ?? config('video.screenplay.workflow')) === self::WORKFLOW;
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public static function content(array $output): array
    {
        $content = [];

        foreach (self::isV3($output) ? self::CONTENT_KEYS_V3 : self::CONTENT_KEYS as $key) {
            $content[$key] = $output[$key] ?? null;
        }

        if (self::hasCanonical($output)) {
            $content[self::CANONICAL_KEY] = $output[self::CANONICAL_KEY];
        }

        if (self::unresolvedDecisions($output) !== []) {
            $content[self::UNRESOLVED_KEY] = $output[self::UNRESOLVED_KEY];
        }

        if (array_key_exists(self::GEOMETRY_LINKS_KEY, $output)) {
            $content[self::GEOMETRY_LINKS_KEY] = $output[self::GEOMETRY_LINKS_KEY];
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, mixed>|null
     */
    public static function surfacePlacement(array $canonical, string $id): ?array
    {
        $surfaces = [];
        $decks = [];

        foreach (self::rows($canonical['surfaces'] ?? null) as $row) {
            if (is_string($row['id'] ?? null)) {
                $surfaces[$row['id']] = $row;
            }
        }

        foreach (self::rows($canonical['decks'] ?? null) as $row) {
            if (is_string($row['id'] ?? null)) {
                $decks[$row['id']] = mb_strtolower(is_string($row['name'] ?? null) && trim($row['name']) !== '' ? $row['name'] : $row['id']);
            }
        }

        $surface = $surfaces[$id] ?? null;

        if ($surface === null) {
            return null;
        }

        $deckName = static fn (mixed $deck): string => is_string($deck) ? ($decks[$deck] ?? $deck) : '';
        $relation = ($surface['relation'] ?? 'none') === 'none' ? null : (string) $surface['relation'];
        $relative = $surface['relative_to'] ?? null;
        $reference = null;
        $regions = array_column(self::rows($canonical['spatial_topology'] ?? null), null, 'id');
        $basins = array_column(self::rows($canonical['basins'] ?? null), null, 'id');
        $secondaries = array_column(self::rows($canonical['permanent_secondary_geometry'] ?? null), null, 'id');

        if ($relation !== null && is_string($relative)) {
            $reference = match (true) {
                isset($surfaces[$relative]) => ['deck' => $deckName($surfaces[$relative]['deck'] ?? null), 'kind' => (string) ($surfaces[$relative]['kind'] ?? '')]
                    + (self::declaredSide($surfaces[$relative]) === null ? [] : ['side' => self::declaredSide($surfaces[$relative])]),
                $relative === 'hull' => 'hull',
                isset($regions[$relative]) => ['type' => 'region', 'name' => (string) ($regions[$relative]['region'] ?? '')],
                isset($secondaries[$relative]) => ['type' => 'secondary', 'name' => (string) ($secondaries[$relative]['element'] ?? '')],
                isset($basins[$relative]) => [
                    'type' => 'basin',
                    'deck' => $deckName($surfaces[$basins[$relative]['surface'] ?? '']['deck'] ?? null),
                    'orientation' => (string) ($basins[$relative]['orientation'] ?? ''),
                ],
                default => 'unnamed',
            };
        }

        return [
            'deck' => $deckName($surface['deck'] ?? null),
            'kind' => (string) ($surface['kind'] ?? ''),
            'side' => self::declaredSide($surface),
            'relation' => $relation,
            'reference' => $reference,
        ];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<array{0: string, 1: string}>
     */
    public static function indistinctSurfaces(array $canonical): array
    {
        $seen = [];
        $pairs = [];

        foreach (self::rows($canonical['surfaces'] ?? null) as $surface) {
            $id = $surface['id'] ?? null;

            if (! is_string($id)) {
                continue;
            }

            $words = json_encode(self::surfacePlacement($canonical, $id));

            if (isset($seen[$words])) {
                $pairs[] = [$seen[$words], $id];
            } else {
                $seen[$words] = $id;
            }
        }

        return $pairs;
    }

    /** @param array<string, mixed> $output */
    public static function geometryModel(array $output): string
    {
        $canonical = $output[self::CANONICAL_KEY] ?? null;

        if (! is_array($canonical) || ! array_key_exists(self::GEOMETRY_MODEL_KEY, $canonical)) {
            return self::GEOMETRY_LEGACY;
        }

        return $canonical[self::GEOMETRY_MODEL_KEY] === self::GEOMETRY_TYPED ? self::GEOMETRY_TYPED : self::GEOMETRY_UNKNOWN;
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, string> id => the name the design gives that part; the reserved ids keep their own word
     */
    public static function v3Labels(array $output): array
    {
        $cd = is_array($output[self::CANONICAL_KEY] ?? null) ? $output[self::CANONICAL_KEY] : [];

        return array_filter(self::v3Index($cd)['labelOf'], static fn (string $label): bool => $label !== '')
            + array_combine(self::RESERVED_IDS, self::RESERVED_IDS);
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, list<string>> space id => the surfaces and voids that belong to it, as the reachability check reads them
     */
    public static function v3SpaceParts(array $output): array
    {
        return self::v3Index(is_array($output[self::CANONICAL_KEY] ?? null) ? $output[self::CANONICAL_KEY] : [])['partsOf'];
    }

    /**
     * @param  array<string, mixed>  $output
     * @return list<string> referenced ids the design gives no name
     */
    public static function v3UnnamedReferences(array $output): array
    {
        $cd = is_array($output[self::CANONICAL_KEY] ?? null) ? $output[self::CANONICAL_KEY] : [];
        $labels = self::v3Labels($output);

        return array_values(array_unique(array_map(static fn (array $ref): string => $ref[0],
            array_filter(self::v3References($cd), static fn (array $ref): bool => ! isset($labels[$ref[0]])))));
    }

    /**
     * @param  array<string, mixed>  $cd
     * @return array{byId: array<string, array<string, mixed>>, listOf: array<string, string>, labelOf: array<string, string>, partsOf: array<string, list<string>>, components: array<string, array<string, mixed>>}
     */
    private static function v3Index(array $cd): array
    {
        $byId = [];
        $listOf = [];
        $labelOf = [];

        foreach (self::V3_LABELS as $list => [$idField, $labelField]) {
            foreach (self::rows($cd[$list] ?? null) as $row) {
                if (is_string($row[$idField] ?? null)) {
                    $byId[$row[$idField]] = $row;
                    $listOf[$row[$idField]] = $list;
                    $labelOf[$row[$idField]] = trim((string) ($row[$labelField] ?? ''));
                }
            }
        }

        $partsOf = [];

        foreach (self::rows($cd['spatial_topology'] ?? null) as $space) {
            $listed = array_values(array_filter((array) ($space['parts'] ?? []), static fn (mixed $part): bool => is_string($part)
                && in_array($listOf[$part] ?? null, ['surfaces', 'primary_voids'], true)));
            $parts = $listed;

            foreach (self::rows($cd['surfaces'] ?? null) as $surface) {
                if (($surface['relation'] ?? null) === 'within'
                    && (($surface['relative_to'] ?? null) === ($space['id'] ?? null) || in_array($surface['relative_to'] ?? null, $listed, true))) {
                    $parts[] = (string) $surface['id'];
                }
            }

            $partsOf[(string) ($space['id'] ?? '')] = array_values(array_unique($parts));
        }

        $components = [];

        foreach (self::rows($cd['configuration_states'] ?? null) as $component) {
            if (is_string($component['component_id'] ?? null)) {
                $components[$component['component_id']] = $component + ['locked' => ($byId[$component['feature_id'] ?? '']['status'] ?? null) === self::LOCKED];
            }
        }

        return ['byId' => $byId, 'listOf' => $listOf, 'labelOf' => $labelOf, 'partsOf' => $partsOf, 'components' => $components];
    }

    /**
     * @param  array<string, mixed>  $cd
     * @return list<array{0: string, 1: string}>
     */
    private static function v3References(array $cd): array
    {
        $refs = [];
        $add = static function (mixed $id, string $where) use (&$refs): void {
            if (is_string($id)) {
                $refs[] = [$id, $where];
            }
        };

        foreach (self::rows($cd['decks'] ?? null) as $i => $row) {
            $add($row['body'] ?? null, "decks[{$i}].body");
        }

        foreach (self::rows($cd['openings'] ?? null) as $i => $row) {
            $add($row['deck'] ?? null, "openings[{$i}].deck");
            $add($row['host'] ?? null, "openings[{$i}].host");
            $add($row['serves'] ?? null, "openings[{$i}].serves");

            foreach ((array) ($row['connects'] ?? []) as $side) {
                $add($side, "openings[{$i}].connects");
            }
        }

        foreach (self::rows($cd['surfaces'] ?? null) as $i => $row) {
            $add($row['deck'] ?? null, "surfaces[{$i}].deck");
            $add($row['relative_to'] ?? null, "surfaces[{$i}].relative_to");
        }

        foreach (self::rows($cd['basins'] ?? null) as $i => $row) {
            $add($row['surface'] ?? null, "basins[{$i}].surface");
            $add($row['space'] ?? null, "basins[{$i}].space");

            foreach ((array) ($row['access_routes'] ?? []) as $route) {
                $add($route, "basins[{$i}].access_routes");
            }
        }

        foreach (self::rows($cd['routes'] ?? null) as $i => $row) {
            foreach (['from', 'to'] as $end) {
                $add($row[$end]['deck'] ?? null, "routes[{$i}].{$end}.deck");
                $add($row[$end]['place'] ?? null, "routes[{$i}].{$end}.place");
            }

            foreach ((array) ($row['through'] ?? []) as $opening) {
                $add($opening, "routes[{$i}].through");
            }
        }

        foreach (self::rows($cd['spatial_topology'] ?? null) as $i => $row) {
            foreach (['deck_ids', 'parts', 'open_to'] as $field) {
                foreach ((array) ($row[$field] ?? []) as $id) {
                    $add($id, "spatial_topology[{$i}].{$field}");
                }
            }
        }

        foreach (self::rows($cd['geometric_relationships'] ?? null) as $i => $row) {
            $add($row['subject'] ?? null, "geometric_relationships[{$i}].subject");
            $add($row['object'] ?? null, "geometric_relationships[{$i}].object");
        }

        foreach (self::rows($cd[self::TRANSITIONS_KEY] ?? null) as $i => $row) {
            foreach ((array) ($row['between'] ?? []) as $id) {
                $add($id, "transitions[{$i}].between");
            }
        }

        foreach (['must_preserve', 'must_not_introduce'] as $list) {
            foreach (self::rows($cd[$list] ?? null) as $i => $row) {
                foreach ((array) ($row['refs'] ?? []) as $id) {
                    $add($id, "{$list}[{$i}].refs");
                }
            }
        }

        foreach (self::rows($cd['reference_proof_requirements'] ?? null) as $i => $row) {
            $add($row['target'] ?? null, "reference_proof_requirements[{$i}].target");
        }

        foreach (self::rows($cd['configuration_states'] ?? null) as $i => $row) {
            $add($row['feature_id'] ?? null, "configuration_states[{$i}].feature_id");
        }

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  list<string>  $views
     * @return list<array{target: string, proof_condition: string}>
     */
    public static function proofsForViews(array $canonical, array $views): array
    {
        $proofs = [];

        foreach (self::rows($canonical['reference_proof_requirements'] ?? null) as $row) {
            if (is_string($row['target'] ?? null) && array_intersect($views, (array) ($row['views'] ?? [])) !== []) {
                $proofs[] = ['target' => $row['target'], 'proof_condition' => (string) ($row['proof_condition'] ?? '')];
            }
        }

        foreach (self::rows($canonical['signature_regions'] ?? null) as $row) {
            if (is_string($row['feature_id'] ?? null) && array_intersect($views, (array) ($row['proof_views'] ?? [])) !== []) {
                $proofs[] = ['target' => $row['feature_id'], 'proof_condition' => (string) ($row['proof_conditions'] ?? '')];
            }
        }

        $unique = [];

        foreach ($proofs as $proof) {
            $unique[$proof['target']."\n".mb_strtolower(trim($proof['proof_condition']))] ??= $proof;
        }

        return array_values($unique);
    }

    /**
     * @param  array<string, mixed>  $design
     * @return list<string>
     */
    /**
     * @param  array<string, mixed>  $output
     * @return list<array<string, mixed>>
     */
    public static function unresolvedDecisions(array $output): array
    {
        $decisions = $output[self::UNRESOLVED_KEY] ?? null;

        return is_array($decisions) && array_is_list($decisions) ? $decisions : [];
    }

    /** @param array<string, mixed> $output */
    public static function contentHash(array $output): string
    {
        return ScreenplayExpansionService::contentHash(self::content($output));
    }

    /** @param array<string, mixed> $output */
    public static function hasCanonical(array $output): bool
    {
        return is_array($output[self::CANONICAL_KEY] ?? null) && $output[self::CANONICAL_KEY] !== [];
    }

    public static function subjectKey(string $designStageId): string
    {
        return self::SUBJECT_PREFIX.substr(hash('sha256', $designStageId), 0, 40);
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public static function vesselRow(array $output): array
    {
        $vessel = is_array($output[self::VESSEL_KEY] ?? null) ? $output[self::VESSEL_KEY] : [];

        return [
            'id' => self::VESSEL_ID,
            'name' => (string) ($vessel['name'] ?? ''),
            'role' => 'protagonist',
            'kind' => 'object',
            'description' => (string) ($vessel['description'] ?? ''),
            'personality' => null,
            'appearance' => (string) ($vessel['appearance'] ?? ''),
            ProtagonistProfile::CHARACTER_KEY => self::isV3($output)
                ? [self::V3_PROFILE_KEYS[0] => $output['figures'] ?? [], self::V3_PROFILE_KEYS[1] => $output['construction'] ?? null]
                : ($output[ProtagonistProfile::OUTPUT_KEY] ?? null),
        ];
    }

    /**
     * @return bool true when the profile is the one a v3 design gives its vessel row
     */
    public static function isV3Profile(mixed $profile): bool
    {
        return is_array($profile)
            && count($profile) === count(self::V3_PROFILE_KEYS)
            && array_diff_key($profile, array_flip(self::V3_PROFILE_KEYS)) === [];
    }

    public static function isDesign(mixed $output): bool
    {
        return is_array($output) && in_array($output['schema_version'] ?? null, self::CONTRACTS, true);
    }

    public static function isV3(mixed $output): bool
    {
        return is_array($output) && in_array($output['schema_version'] ?? null, self::V3_CONTRACTS, true);
    }

    public static function isV4(mixed $output): bool
    {
        return is_array($output) && ($output['schema_version'] ?? null) === self::CONTRACT_V4;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function descriptionKey(string $list, array $row): ?string
    {
        $fields = self::DESCRIPTION_KEYS[$list] ?? ['id'];
        $parts = [];

        foreach ($fields as $field) {
            $value = $row[$field] ?? null;

            if (is_array($value) && array_filter($value, 'is_string') === $value) {
                $value = array_values(array_unique($value));
                sort($value);
            } elseif (! is_string($value) || ($parts === [] && $value === '')) {
                return null;
            }

            $parts[] = $value;
        }

        return count($parts) === 1 && is_string($parts[0])
            ? $parts[0]
            : json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, array<string, string>> list => row key => the description the design wrote for that row; empty unless the design is vessel_design_v4
     */
    public static function descriptions(array $output): array
    {
        if (! self::isV4($output)) {
            return [];
        }

        $found = [];

        foreach (array_keys(self::DESCRIPTION_LIMITS) as $list) {
            $rows = $list === 'figures' ? self::rows($output['figures'] ?? null) : self::rows($output[self::CANONICAL_KEY][$list] ?? null);

            foreach ($rows as $row) {
                $key = self::descriptionKey($list, $row);

                if ($key !== null && is_string($row['description'] ?? null) && trim($row['description']) !== '') {
                    $found[$list][$key] = trim($row['description']);
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    public static function thesisFields(?string $contract): array
    {
        return in_array($contract, self::AUTHORING_CONTRACTS, true) ? self::THESIS_FIELDS : self::LEGACY_THESIS_FIELDS;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return list<string>
     */
    public static function gateChecks(array $profile): array
    {
        $checks = $profile['design_completeness_gate']['checks'] ?? null;

        return is_array($checks) && $checks !== []
            ? array_values(array_filter($checks, static fn (mixed $check): bool => in_array($check, self::GATE_CHECKS, true)))
            : self::GATE_CHECKS;
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $profile
     * @return array<string, list<string>>
     */
    public static function gate(array $design, array $profile): array
    {
        $canonical = is_array($design[self::CANONICAL_KEY] ?? null) ? $design[self::CANONICAL_KEY] : [];
        $contract = $design['schema_version'] ?? $profile['contract_version'] ?? null;
        $results = [];

        foreach (self::gateChecks($profile) as $check) {
            $results[$check] = self::checkViolations($check, $design, $canonical, is_string($contract) ? $contract : null);
        }

        return $results;
    }

    /** @param array<string, mixed> $design */
    public static function lengthBeamRatio(array $design): ?float
    {
        $length = $design['principal_dimensions']['length_m'] ?? null;
        $beam = $design['principal_dimensions']['beam_m'] ?? null;

        if (! is_int($length) && ! is_float($length)) {
            return null;
        }

        if (! is_int($beam) && ! is_float($beam)) {
            return null;
        }

        return $length > 0 && $beam > 0 ? round($length / $beam, 2) : null;
    }

    /**
     * @param  array<string, mixed>  $design
     * @return list<array{id: string, statement: string}>
     */
    public static function p0(array $design): array
    {
        $canonical = is_array($design[self::CANONICAL_KEY] ?? null) ? $design[self::CANONICAL_KEY] : [];
        $rows = [];

        foreach (self::rows($canonical['must_preserve'] ?? null) as $row) {
            if (($row['priority'] ?? null) === 'P0') {
                $rows[] = ['id' => (string) ($row['id'] ?? ''), 'statement' => (string) ($row['statement'] ?? '')];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $design  the verified source design output
     * @return array<string, mixed> the design's identity fields, copied verbatim, must_preserve P0 first
     */
    public static function storyboardIdentity(array $design): array
    {
        $canonical = is_array($design[self::CANONICAL_KEY] ?? null) ? $design[self::CANONICAL_KEY] : [];
        $unstatused = static fn (mixed $row): mixed => is_array($row) ? array_diff_key($row, ['status' => true]) : $row;
        $preserve = self::rows($canonical['must_preserve'] ?? null);
        usort($preserve, static fn (array $a, array $b): int => strcmp((string) ($a['priority'] ?? 'P9'), (string) ($b['priority'] ?? 'P9')));

        return [
            'name' => $design[self::VESSEL_KEY]['name'] ?? null,
            'principal_dimensions' => array_intersect_key((array) ($design['principal_dimensions'] ?? []), array_flip(['length_m', 'beam_m'])),
            'proportion_system' => $unstatused($canonical['proportion_system'] ?? null),
            'global_silhouette' => $unstatused($canonical['global_silhouette'] ?? null),
            'primary_masses' => array_map($unstatused, self::rows($canonical['primary_masses'] ?? null)),
            'decks' => array_map($unstatused, self::rows($canonical['decks'] ?? null)),
            'signature_regions' => array_map(
                static fn (array $row): array => array_intersect_key($row, array_flip(['feature_id', 'feature', 'priority', 'region', 'description', 'visual_difference'])),
                self::rows($canonical['signature_regions'] ?? null),
            ),
            'must_preserve' => $preserve,
            'must_not_introduce' => self::rows($canonical['must_not_introduce'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $design
     * @return array<string, true> every id a row of the canonical design carries
     */
    public static function canonicalIds(array $design): array
    {
        $canonical = is_array($design[self::CANONICAL_KEY] ?? null) ? $design[self::CANONICAL_KEY] : [];
        $ids = [];

        foreach ($canonical as $value) {
            foreach (self::rows($value) as $row) {
                foreach (['id', 'feature_id'] as $key) {
                    if (is_string($row[$key] ?? null) && $row[$key] !== '') {
                        $ids[$row[$key]] = true;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * @param  list<string>  $skip
     * @return array<string, string>
     */
    public static function textPaths(mixed $node, string $path, array $skip = []): array
    {
        $texts = [];
        $walk = static function (mixed $node, string $path) use (&$walk, &$texts, $skip): void {
            if (is_string($node)) {
                $texts[$path] = $node;
            } elseif (is_array($node)) {
                foreach ($node as $key => $child) {
                    if (! in_array($key, $skip, true)) {
                        $walk($child, "{$path}.{$key}");
                    }
                }
            }
        };

        $walk($node, $path);

        return $texts;
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>|null  $policy
     * @return array<string, mixed>
     */
    public static function anchorDesign(array $output, ?array $policy): array
    {
        return self::scoped($output, $policy)[0];
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array{version: string, design_content_hash: string, classified: bool, rows: list<array{list: string, id: string, exterior_role: ?string, decision: string, reason: string}>}
     */
    public static function anchorScope(array $output): array
    {
        return self::scoped($output, null)[1];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $extract
     * @return array<string, mixed>
     */
    public static function exteriorDesign(array $output, array $extract, ?string $view): array
    {
        $canonical = is_array($extract[self::CANONICAL_KEY] ?? null) ? $extract[self::CANONICAL_KEY] : [];
        $sheet = [
            'vessel' => ['name' => $output[self::VESSEL_KEY]['name'] ?? null],
            'principal_dimensions' => [
                'length_m' => $output['principal_dimensions']['length_m'] ?? null,
                'beam_m' => $output['principal_dimensions']['beam_m'] ?? null,
                'length_beam_ratio' => self::lengthBeamRatio($output),
            ],
        ];

        foreach (self::EXTERIOR_OBJECT_FIELDS as $key => $fields) {
            if (is_array($canonical[$key] ?? null)) {
                $sheet[$key] = $fields === null ? $canonical[$key] : array_intersect_key($canonical[$key], array_flip($fields));
            }
        }

        $covered = [];

        foreach (self::rows($canonical['must_not_introduce'] ?? null) as $row) {
            foreach ((array) ($row['refs'] ?? []) as $ref) {
                $covered[$ref] = true;
            }
        }

        foreach (self::EXTERIOR_LIST_FIELDS as $key => $fields) {
            if (! is_array($canonical[$key] ?? null)) {
                continue;
            }

            $sheet[$key] = array_map(static function (array $row) use ($key, $fields, $covered): array {
                $kept = array_intersect_key($row, array_flip($fields));

                if ($key === 'signature_regions' && ! isset($covered[$row['feature_id'] ?? null]) && isset($row['forbidden_interpretations'])) {
                    $kept['forbidden_interpretations'] = $row['forbidden_interpretations'];
                }

                return $kept;
            }, self::rows($canonical[$key]));
        }

        if (isset($sheet['must_preserve'])) {
            $order = array_flip(['P0', 'P1', 'P2']);
            $rows = $sheet['must_preserve'];
            uksort($rows, static fn (int $a, int $b): int => [$order[$rows[$a]['priority'] ?? ''] ?? 3, $a] <=> [$order[$rows[$b]['priority'] ?? ''] ?? 3, $b]);
            $sheet['must_preserve'] = array_values($rows);
        }

        $sheet['proof_for_view'] = $view === null ? [] : self::proofsForViews($canonical, [$view]);
        $bases = self::fittedLaterIds(is_array($output[self::CANONICAL_KEY] ?? null) ? $output[self::CANONICAL_KEY] : [], $canonical);

        if ($bases !== []) {
            $sheet['permanent_secondary_geometry'] = array_values(array_filter($sheet['permanent_secondary_geometry'] ?? [],
                static fn (array $row): bool => ! isset($bases[$row['id'] ?? null])));
            $sheet['geometric_relationships'] = array_values(array_filter($sheet['geometric_relationships'] ?? [],
                static fn (array $row): bool => ! isset($bases[$row['subject'] ?? null]) && ! isset($bases[$row['object'] ?? null])));
        }

        if (isset($sheet['spatial_topology'])) {
            $sheet['spatial_topology'] = array_map(static fn (array $row): array => ($row[self::EXTERIOR_ROLE_KEY] ?? null) === 'exterior'
                ? $row : array_diff_key($row, ['boundaries' => true]), $sheet['spatial_topology']);
        }

        if (($sheet['configuration_states'] ?? null) === []) {
            unset($sheet['configuration_states']);
        }

        if (isset($sheet['openings'])) {
            $sheet['openings'] = self::withStandardState($sheet['openings']);
        }

        return $sheet;
    }

    /**
     * @param  list<array<string, mixed>>  $openings
     * @return list<array<string, mixed>>
     */
    private static function withStandardState(array $openings): array
    {
        return array_map(static fn (array $row): array => in_array($row['kind'] ?? null, self::MOVABLE_OPENING_KINDS, true)
            ? $row + [self::STANDARD_STATE_KEY => self::MOVABLE_STANDARD_STATE] : $row, $openings);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $kept
     * @return array<string, true>
     */
    private static function fittedLaterIds(array $source, array $kept): array
    {
        $secondary = self::rows($source['permanent_secondary_geometry'] ?? null);
        $positions = array_map(static fn (array $row): string => mb_strtolower((string) ($row['position'] ?? '')),
            array_filter($secondary, static fn (array $row): bool => is_string($row[self::EQUIPMENT_KIND_KEY] ?? null)));
        $bases = [];

        foreach ($secondary as $row) {
            $id = $row['id'] ?? null;
            $element = mb_strtolower(trim((string) ($row['element'] ?? '')));

            if (! is_string($id) || ($row[self::EQUIPMENT_KIND_KEY] ?? null) !== null) {
                continue;
            }

            if (preg_match(self::GUARD_TERMS, $element.' '.str_replace('_', ' ', $id)) === 1) {
                $bases[$id] = true;

                continue;
            }

            $standsOn = '/\bon\s+(?:the\s+)?(?:'.preg_quote(mb_strtolower($id), '/').($element === '' ? '' : '|'.preg_quote($element, '/')).')\b/u';

            foreach ($positions as $position) {
                if (preg_match($standsOn, $position) === 1) {
                    $bases[$id] = true;

                    break;
                }
            }
        }

        foreach (['must_preserve', 'must_not_introduce'] as $key) {
            foreach (self::rows($kept[$key] ?? null) as $row) {
                foreach ((array) ($row['refs'] ?? []) as $ref) {
                    unset($bases[$ref]);
                }
            }
        }

        foreach (self::rows($kept[self::TRANSITIONS_KEY] ?? null) as $row) {
            foreach ((array) ($row['between'] ?? []) as $ref) {
                unset($bases[$ref]);
            }
        }

        foreach (self::rows($kept['openings'] ?? null) as $row) {
            unset($bases[$row['host'] ?? '']);
        }

        foreach (self::rows($kept['surfaces'] ?? null) as $row) {
            unset($bases[$row['relative_to'] ?? '']);
        }

        return $bases;
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array{near_end: ?string, side: ?string, aspects: list<string>}  $frame
     * @param  list<string>  $proofViews
     * @return array<string, mixed>
     */
    public static function referenceDesign(array $output, string $view, array $frame, array $proofViews): array
    {
        return self::referenceExtract($output, $view, $frame, $proofViews)[0];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array{near_end: ?string, side: ?string, aspects: list<string>}  $frame
     * @param  list<string>  $proofViews
     * @return list<string>
     */
    public static function referenceDesignGaps(array $output, string $view, array $frame, array $proofViews): array
    {
        return self::referenceExtract($output, $view, $frame, $proofViews)[1];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array{near_end: ?string, side: ?string, aspects: list<string>}  $frame
     * @param  list<string>  $proofViews
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function referenceExtract(array $output, string $view, array $frame, array $proofViews): array
    {
        $extract = [
            'view' => $view,
            'camera' => ['near_end' => $frame['near_end'], 'side' => $frame['side']],
            'identity' => [
                'name' => $output[self::VESSEL_KEY]['name'] ?? null,
                'length_m' => $output['principal_dimensions']['length_m'] ?? null,
                'beam_m' => $output['principal_dimensions']['beam_m'] ?? null,
                'length_beam_ratio' => self::lengthBeamRatio($output),
            ],
        ];

        if (! self::hasCanonical($output)) {
            return [$extract, []];
        }

        $scoped = self::anchorDesign($output, null)[self::CANONICAL_KEY] ?? [];
        $scoped['openings'] = self::withStandardState(self::rows($scoped['openings'] ?? null));
        $bases = self::fittedLaterIds(is_array($output[self::CANONICAL_KEY] ?? null) ? $output[self::CANONICAL_KEY] : [], $scoped);

        if ($bases !== []) {
            $scoped['permanent_secondary_geometry'] = array_values(array_filter(self::rows($scoped['permanent_secondary_geometry'] ?? null),
                static fn (array $row): bool => ! isset($bases[$row['id'] ?? null])));
            $scoped['geometric_relationships'] = array_values(array_filter(self::rows($scoped['geometric_relationships'] ?? null),
                static fn (array $row): bool => ! isset($bases[$row['subject'] ?? null]) && ! isset($bases[$row['object'] ?? null])));
        }

        $hullFields = [];
        $objects = self::REFERENCE_COMMON_OBJECTS;
        $faces = [];
        $sides = [];
        $allSurfaces = false;

        foreach ($frame['aspects'] as $aspect) {
            $rule = self::REFERENCE_ASPECTS[$aspect] ?? null;

            if ($rule === null) {
                continue;
            }

            $hullFields = [...$hullFields, ...$rule['hull']];
            $objects = [...$objects, ...$rule['objects']];
            $faces = [...$faces, ...$rule['faces']];
            $allSurfaces = $allSurfaces || $rule['all_surfaces'];

            if ($rule['side'] !== null) {
                $sides[] = $rule['side'];
            }
        }

        $selected = [];

        foreach (array_unique($objects) as $key) {
            if (is_array($scoped[$key] ?? null)) {
                $selected[$key] = $scoped[$key];
            }
        }

        if ($hullFields !== [] && is_array($scoped['hull_geometry'] ?? null)) {
            $selected['hull_geometry'] = array_intersect_key($scoped['hull_geometry'], array_flip($hullFields));
        }

        $selected['decks'] = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'name', 'level', 'body'])), self::rows($scoped['decks'] ?? null));
        $selected['primary_masses'] = self::rows($scoped['primary_masses'] ?? null);
        $selected['primary_voids'] = self::rows($scoped['primary_voids'] ?? null);
        $selected['signature_regions'] = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(self::REFERENCE_SIGNATURE_FIELDS)), self::rows($scoped['signature_regions'] ?? null));
        $selected['openings'] = array_values(array_filter(self::rows($scoped['openings'] ?? null), static fn (array $row): bool => in_array($row['face'] ?? null, $faces, true)));
        $selected['surfaces'] = array_values(array_filter(self::rows($scoped['surfaces'] ?? null), static fn (array $row): bool => $allSurfaces
            || ($sides !== [] && ! in_array($row[self::SIDE_KEY] ?? null, array_diff(self::SIDES, [...$sides, 'both', 'centerline', self::SIDE_UNSPECIFIED]), true))));
        $kept = array_flip(array_filter(array_column($selected['surfaces'], 'id'), 'is_string'));
        $selected['routes'] = array_values(array_filter(self::rows($scoped['routes'] ?? null), static function (array $row) use ($allSurfaces, $kept): bool {
            $places = array_values(array_filter([$row['from']['place'] ?? null, $row['to']['place'] ?? null], 'is_string'));

            return $allSurfaces || $places === [] || array_intersect($places, array_keys($kept)) !== [];
        }));
        $selected['basins'] = array_values(array_filter(self::rows($scoped['basins'] ?? null), static fn (array $row): bool => $allSurfaces || isset($kept[$row['surface'] ?? null])));
        $selected['permanent_secondary_geometry'] = self::rows($scoped['permanent_secondary_geometry'] ?? null);
        $selected['configuration_states'] = self::rows($scoped['configuration_states'] ?? null);
        $selected['must_preserve'] = self::rows($scoped['must_preserve'] ?? null);
        $selected['must_not_introduce'] = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'interpretation', 'instead', 'refs'])), self::rows($scoped['must_not_introduce'] ?? null));

        [$walked, $gaps] = self::withLandmarks($selected, $scoped);
        $landmarks = [];

        foreach ($walked as $list => $rows) {
            if (! is_array($rows) || ! array_is_list($rows)) {
                continue;
            }

            $walked[$list] = [];

            foreach ($rows as $row) {
                if (is_array($row) && ($row[self::LANDMARK_KEY] ?? false) === true) {
                    $landmarks[] = ['list' => $list] + array_diff_key($row, [self::LANDMARK_KEY => true]);
                } else {
                    $walked[$list][] = $row;
                }
            }
        }

        $order = array_flip(['P0', 'P1', 'P2']);
        $preserve = $walked['must_preserve'];
        usort($preserve, static fn (array $a, array $b): int => ($order[$a['priority'] ?? ''] ?? 3) <=> ($order[$b['priority'] ?? ''] ?? 3));

        $common = array_intersect_key($walked, array_flip(self::REFERENCE_COMMON_OBJECTS));
        $viewObjects = array_intersect_key($walked, array_flip(['hull_geometry', 'bow_geometry', 'stern_geometry']));

        return [$extract + [
            'common_geometry' => $common + [
                'decks' => $walked['decks'],
                'primary_masses' => $walked['primary_masses'],
                'primary_voids' => $walked['primary_voids'],
                'signature_regions' => $walked['signature_regions'],
            ],
            'view_geometry' => $viewObjects + [
                'openings' => $walked['openings'],
                'surfaces' => $walked['surfaces'],
                'routes' => $walked['routes'],
                'basins' => $walked['basins'],
                'permanent_secondary_geometry' => $walked['permanent_secondary_geometry'],
                'geometric_relationships' => $walked['geometric_relationships'] ?? [],
            ],
            'landmarks' => $landmarks,
            'configuration_states' => $walked['configuration_states'],
            'constraints' => ['must_preserve' => $preserve, 'must_not_introduce' => $walked['must_not_introduce']],
            'proof_for_view' => self::proofsForViews($scoped, $proofViews),
        ], $gaps];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<string, mixed>  $locked
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function withLandmarks(array $canonical, array $locked): array
    {
        $index = [];

        foreach ([...self::ID_LISTS, self::TRANSITIONS_KEY => 'id'] as $list => $field) {
            foreach (self::rows($locked[$list] ?? null) as $row) {
                if (is_string($row[$field] ?? null)) {
                    $index[$row[$field]] = [$list, $row];
                }
            }
        }

        $present = array_fill_keys(self::RESERVED_IDS, true);
        $queue = [];

        foreach ($canonical as $list => $rows) {
            if (! is_array($rows) || ! array_is_list($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                $id = $row[self::ID_LISTS[$list] ?? 'id'] ?? null;

                if (is_string($id)) {
                    $present[$id] = true;
                }

                foreach (self::extractReferences($list, $row) as $ref) {
                    $queue[] = [$list, $id, $ref];
                }
            }
        }

        $gaps = [];

        while ($queue !== []) {
            [$fromList, $fromId, $ref] = array_shift($queue);

            if (isset($present[$ref])) {
                continue;
            }

            if (! isset($index[$ref])) {
                $gaps[] = "{$fromList} ".self::label($fromId).": references {$ref}, which the design does not hold as a locked part";
                $present[$ref] = true;

                continue;
            }

            [$list, $row] = $index[$ref];
            $present[$ref] = true;
            $canonical[$list][] = $row + [self::LANDMARK_KEY => true];

            foreach (self::extractReferences($list, $row) as $next) {
                $queue[] = [$list, $ref, $next];
            }
        }

        $canonical['geometric_relationships'] = array_values(array_filter(
            self::rows($locked['geometric_relationships'] ?? null),
            static fn (array $row): bool => isset($present[$row['subject'] ?? null], $present[$row['object'] ?? null]),
        ));

        return [$canonical, array_values(array_unique($gaps))];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private static function extractReferences(string $list, array $row): array
    {
        $refs = match ($list) {
            'routes' => [$row['from']['place'] ?? null, $row['to']['place'] ?? null, $row['from']['deck'] ?? null, $row['to']['deck'] ?? null],
            'surfaces' => [$row['deck'] ?? null, $row['relative_to'] ?? null],
            'basins' => [$row['surface'] ?? null, ...(array) ($row['access_routes'] ?? [])],
            'openings' => [$row['deck'] ?? null, $row['host'] ?? null, $row['serves'] ?? null],
            'decks' => [$row['body'] ?? null],
            'must_preserve', 'must_not_introduce' => (array) ($row['refs'] ?? []),
            'configuration_states' => [$row['feature_id'] ?? null],
            self::TRANSITIONS_KEY => (array) ($row['between'] ?? []),
            default => [],
        };

        return array_values(array_filter($refs, 'is_string'));
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>|null  $policy
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function scoped(array $output, ?array $policy): array
    {
        $extract = self::lockedDesign($output, $policy);
        $report = ['version' => self::ANCHOR_SCOPE_VERSION, 'design_content_hash' => self::contentHash($output), 'classified' => false, 'rows' => []];
        $canonical = $extract[self::CANONICAL_KEY] ?? null;

        if (! is_array($canonical)) {
            return [$extract, $report];
        }

        $classified = [];

        foreach (self::ROLE_CLASSIFIED_LISTS as $list) {
            foreach (self::rows($canonical[$list] ?? null) as $row) {
                if (is_string($row['id'] ?? null)) {
                    $role = $row[self::EXTERIOR_ROLE_KEY] ?? null;
                    $classified[$row['id']] = ['list' => $list, 'role' => in_array($role, self::EXTERIOR_ROLES, true) ? $role : null];
                    $report['classified'] = $report['classified'] || $classified[$row['id']]['role'] !== null;
                }
            }
        }

        $decisions = [];

        foreach ($classified as $id => $row) {
            $decisions[$id] = match ($row['role']) {
                null => ['render', 'unclassified: kept until the design classifies it'],
                'undetermined' => ['render', 'undetermined: kept until the design settles it'],
                'exterior' => ['render', 'exterior'],
                'interior_affects_exterior' => ['render', 'interior that shapes or shows on the exterior'],
                default => ['excluded', 'interior only'],
            };
        }

        $protect = static function (mixed $id, string $reason) use (&$decisions): void {
            if (is_string($id) && ($decisions[$id][0] ?? null) === 'excluded') {
                $decisions[$id] = ['render', $reason];
            }
        };

        foreach (['must_preserve', 'must_not_introduce'] as $key) {
            foreach (self::rows($canonical[$key] ?? null) as $row) {
                foreach ((array) ($row['refs'] ?? []) as $ref) {
                    $protect($ref, "interior only, kept: {$key} ".self::label($row['id'] ?? null).' names it');
                }
            }
        }

        foreach (self::rows($canonical['reference_proof_requirements'] ?? null) as $row) {
            $protect($row['target'] ?? null, 'interior only, kept: a reference proof requirement targets it');
        }

        foreach (self::rows($canonical['configuration_states'] ?? null) as $row) {
            $protect($row['feature_id'] ?? null, 'interior only, kept: a configuration state belongs to it');
        }

        $links = [];

        foreach (self::rows($canonical['geometric_relationships'] ?? null) as $index => $row) {
            $links[] = ['geometric_relationships', $index, [$row['subject'] ?? null, $row['object'] ?? null]];
        }

        foreach (self::rows($canonical[self::TRANSITIONS_KEY] ?? null) as $index => $row) {
            $links[] = [self::TRANSITIONS_KEY, $index, array_values((array) ($row['between'] ?? []))];
        }

        $references = static function (string $list, array $row): array {
            return match ($list) {
                'surfaces' => [$row['relative_to'] ?? null],
                'openings' => [$row['serves'] ?? null],
                'basins' => [$row['surface'] ?? null, ...(array) ($row['access_routes'] ?? [])],
                'routes' => [$row['from']['place'] ?? null, $row['to']['place'] ?? null],
                default => [],
            };
        };

        do {
            $changed = false;
            $kept = static fn (mixed $id): bool => is_string($id) && isset($decisions[$id]) && $decisions[$id][0] !== 'excluded';

            foreach (self::ROLE_CLASSIFIED_LISTS as $list) {
                foreach (self::rows($canonical[$list] ?? null) as $row) {
                    if (! $kept($row['id'] ?? null)) {
                        continue;
                    }

                    foreach ($references($list, $row) as $ref) {
                        if (is_string($ref) && ($decisions[$ref][0] ?? null) === 'excluded') {
                            $decisions[$ref] = ['support', "interior only, kept as a landmark: {$list} {$row['id']} refers to it"];
                            $changed = true;
                        }
                    }
                }
            }

            foreach ($links as [$key, $index, $ids]) {
                $anchored = array_filter($ids, static fn (mixed $id): bool => is_string($id) && ($decisions[$id][0] ?? null) === 'render');

                if ($anchored === []) {
                    continue;
                }

                foreach ($ids as $id) {
                    if (is_string($id) && ($decisions[$id][0] ?? null) === 'excluded') {
                        $decisions[$id] = ['support', "interior only, kept as a landmark: {$key}[{$index}] relates it to ".implode(', ', $anchored)];
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        $excluded = array_keys(array_filter($decisions, static fn (array $decision): bool => $decision[0] === 'excluded'));
        $equipment = [];

        foreach (self::rows($canonical['permanent_secondary_geometry'] ?? null) as $row) {
            if (is_string($row[self::EQUIPMENT_KIND_KEY] ?? null) && is_string($row['id'] ?? null)) {
                $equipment[] = $row['id'];
                $report['rows'][] = ['list' => 'permanent_secondary_geometry', 'id' => $row['id'], 'exterior_role' => null,
                    'decision' => 'excluded', 'reason' => self::EQUIPMENT_EXCLUDED_REASON];
            }
        }

        if ($equipment !== []) {
            $canonical['permanent_secondary_geometry'] = array_values(array_filter(
                self::rows($canonical['permanent_secondary_geometry']),
                static fn (array $row): bool => ! in_array($row['id'] ?? null, $equipment, true),
            ));
            $excluded = [...$excluded, ...$equipment];
        }

        foreach (self::ROLE_CLASSIFIED_LISTS as $list) {
            if (! is_array($canonical[$list] ?? null)) {
                continue;
            }

            $rows = [];

            foreach (self::rows($canonical[$list]) as $row) {
                $id = $row['id'] ?? null;

                if (in_array($id, $excluded, true)) {
                    continue;
                }

                if (is_string($id) && ($decisions[$id][0] ?? null) === 'support') {
                    $row[self::ANCHOR_ROLE_KEY] = self::ANCHOR_SUPPORT;
                }

                $rows[] = $row;
            }

            $canonical[$list] = $rows;
        }

        foreach ($links as [$key, $index, $ids]) {
            $dropped = array_values(array_intersect($ids, $excluded));

            if ($dropped !== []) {
                $report['rows'][] = ['list' => $key, 'id' => (string) ($canonical[$key][$index]['id'] ?? "{$key}[{$index}]"), 'exterior_role' => null,
                    'decision' => 'excluded', 'reason' => (array_intersect($dropped, $equipment) === [] ? 'relates interior-only parts' : 'relates finishing equipment')
                        .' that the anchor leaves out: '.implode(', ', $dropped)];
                unset($canonical[$key][$index]);
            }
        }

        foreach ([self::TRANSITIONS_KEY, 'geometric_relationships'] as $key) {
            if (is_array($canonical[$key] ?? null)) {
                $canonical[$key] = array_values($canonical[$key]);
            }
        }

        foreach ($decisions as $id => [$decision, $reason]) {
            $report['rows'][] = ['list' => $classified[$id]['list'], 'id' => (string) $id, 'exterior_role' => $classified[$id]['role'], 'decision' => $decision, 'reason' => $reason];
        }

        $extract[self::CANONICAL_KEY] = $canonical;

        return [$extract, $report];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>|null  $policy
     * @return array<string, mixed>
     */
    public static function lockedDesign(array $output, ?array $policy): array
    {
        if (! self::hasCanonical($output)) {
            return [];
        }

        $canonical = $output[self::CANONICAL_KEY];
        $locked = self::lockedId($canonical);
        $kept = [];

        foreach (self::ANCHOR_OBJECTS as $key) {
            $section = $canonical[$key] ?? null;

            if (is_array($section) && ($section['status'] ?? null) === self::LOCKED) {
                unset($section['status'], $section['conventional_patterns']);
                $kept[$key] = $section;
            }
        }

        $lists = self::geometryModel($output) === self::GEOMETRY_TYPED
            ? [...self::ANCHOR_LISTS, ...self::TYPED_LISTS]
            : self::ANCHOR_LISTS;

        foreach ($lists as $key) {
            $kept[$key] = array_values(array_map(
                static function (array $row): array {
                    unset($row['status'], $row[self::PROFILE_PATHS_KEY]);

                    return $row;
                },
                array_filter(self::rows($canonical[$key] ?? null), static fn (array $row): bool => ($row['status'] ?? null) === self::LOCKED),
            ));
        }

        $kept['configuration_states'] = array_values(array_map(
            static fn (array $row): array => array_intersect_key($row, array_flip(self::ANCHOR_CONFIGURATION_FIELDS)),
            array_filter(self::rows($canonical['configuration_states'] ?? null), static fn (array $row): bool => $locked($row['feature_id'] ?? null)),
        ));

        foreach (['must_preserve', 'must_not_introduce', 'reference_proof_requirements'] as $key) {
            $kept[$key] = self::rows($canonical[$key] ?? null);
        }

        return array_filter([
            self::CANONICAL_KEY => $kept,
            'length_beam_ratio' => self::lengthBeamRatio($output),
            'compilation_policy' => is_array($policy) ? array_intersect_key($policy, array_flip(self::ANCHOR_POLICY_FIELDS)) : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $extract
     * @return list<string>
     */
    public static function extractIntegrityViolations(array $output, array $extract): array
    {
        if (! self::hasCanonical($output)) {
            return [];
        }

        $kept = is_array($extract[self::CANONICAL_KEY] ?? null) ? $extract[self::CANONICAL_KEY] : [];
        $present = array_fill_keys(self::RESERVED_IDS, true);
        $violations = [];

        foreach (self::ID_LISTS as $key => $field) {
            foreach (self::rows($kept[$key] ?? null) as $row) {
                if (is_string($row[$field] ?? null)) {
                    $present[$row[$field]] = true;
                }
            }
        }

        $invariants = [];

        foreach (self::rows($kept['must_preserve'] ?? null) as $row) {
            if (is_string($row['id'] ?? null)) {
                $invariants[$row['id']] = true;
            }
        }

        $keptJoints = self::transitionIds($kept);
        $missing = static function (mixed $id, string $where, bool $jointAllowed = false) use (&$violations, $present, $keptJoints): void {
            if (is_string($id) && (isset($present[$id]) || ($jointAllowed && isset($keptJoints[$id])))) {
                return;
            }

            $violations[] = is_string($id) && isset($keptJoints[$id])
                ? "{$where} names {$id}, a transition where a part is required"
                : "{$where} names ".self::label($id).', which the extract does not contain';
        };

        foreach (self::CORE_SECTIONS as $key) {
            if (! is_array($kept[$key] ?? null)) {
                $violations[] = self::CANONICAL_KEY.".{$key} is missing from the extract";
            }
        }

        foreach (self::rows($kept['geometric_relationships'] ?? null) as $index => $row) {
            $missing($row['subject'] ?? null, "geometric_relationships[{$index}].subject");
            $missing($row['object'] ?? null, "geometric_relationships[{$index}].object");
        }

        foreach (self::rows($kept[self::TRANSITIONS_KEY] ?? null) as $index => $row) {
            foreach ((array) ($row['between'] ?? []) as $id) {
                $missing($id, "transitions[{$index}].between");
            }
        }

        foreach (['must_preserve', 'must_not_introduce'] as $key) {
            foreach (self::rows($kept[$key] ?? null) as $index => $row) {
                foreach ((array) ($row['refs'] ?? []) as $ref) {
                    $missing($ref, "{$key}[{$index}].refs", true);
                }
            }
        }

        foreach (self::rows($kept['reference_proof_requirements'] ?? null) as $index => $row) {
            if (! isset($invariants[$row['target'] ?? ''])) {
                $missing($row['target'] ?? null, "reference_proof_requirements[{$index}].target");
            }
        }

        foreach (self::rows($kept['configuration_states'] ?? null) as $index => $row) {
            $missing($row['feature_id'] ?? null, "configuration_states[{$index}].feature_id");
        }

        foreach (self::rows($output[self::CANONICAL_KEY]['signature_regions'] ?? null) as $region) {
            if (($region['priority'] ?? null) === 'P0') {
                $missing($region['feature_id'] ?? null, 'P0 signature region');
            }
        }

        foreach (self::p0($output) as $row) {
            if (! isset($invariants[$row['id']])) {
                $violations[] = "P0 invariant {$row['id']} is missing from the extract";
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function checkViolations(string $check, array $design, array $canonical, ?string $contract): array
    {
        return match ($check) {
            'design_thesis_defined' => self::filledViolations('design_thesis', $design['design_thesis'] ?? null, self::thesisFields($contract)),
            'novelty_thesis_defined' => self::sectionViolations($canonical, 'design_identity'),
            'principal_dimensions_defined' => self::dimensionViolations($design),
            'length_beam_ratio_defined' => [
                ...(self::lengthBeamRatio($design) === null ? ['principal_dimensions: length and beam do not give a ratio'] : []),
                ...self::sectionViolations($canonical, 'proportion_system'),
            ],
            'global_silhouette_defined' => [
                ...self::sectionViolations($canonical, 'global_silhouette'),
                ...self::sectionViolations($canonical, 'hull_geometry'),
                ...self::sectionViolations($canonical, 'superstructure_geometry'),
            ],
            'governing_lines_defined' => self::listViolations($canonical, 'governing_lines'),
            'bow_topology_defined' => self::sectionViolations($canonical, 'bow_geometry'),
            'stern_topology_defined' => self::sectionViolations($canonical, 'stern_geometry'),
            'primary_masses_defined' => self::listViolations($canonical, 'primary_masses'),
            'primary_voids_defined' => self::listViolations($canonical, 'primary_voids'),
            'signature_geometry_defined' => self::signatureViolations($design, $canonical),
            'major_topology_relationships_complete' => self::relationshipViolations($canonical),
            'major_transitions_defined' => self::transitionViolations($canonical),
            'configuration_state_separated_from_permanent_geometry' => self::configurationViolations($design, $canonical),
            'P0_must_preserve_defined' => self::mustPreserveViolations($canonical),
            'design_specific_forbidden_interpretations_defined' => self::forbiddenInterpretationViolations($canonical),
            'reference_proof_requirements_defined' => self::proofViolations($canonical),
            default => ['no rule implements this check'],
        };
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private static function filledViolations(string $path, mixed $section, array $fields): array
    {
        if (! is_array($section)) {
            return ["{$path}: is missing"];
        }

        $violations = [];

        foreach ($fields as $field) {
            if (! is_string($section[$field] ?? null) || trim($section[$field]) === '') {
                $violations[] = "{$path}.{$field}: is empty";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function sectionViolations(array $canonical, string $key): array
    {
        $path = self::CANONICAL_KEY.".{$key}";
        $section = $canonical[$key] ?? null;
        $violations = self::filledViolations($path, $section, self::SECTION_FIELDS[$key] ?? []);

        if (is_array($section) && ($section['status'] ?? null) !== self::LOCKED) {
            $violations[] = "{$path}: is ".self::label($section['status'] ?? null).', core geometry must be locked before the design is frozen';
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function listViolations(array $canonical, string $key): array
    {
        $rows = self::rows($canonical[$key] ?? null);
        $violations = $rows === [] ? [self::CANONICAL_KEY.".{$key}: is empty"] : [];

        foreach ($rows as $index => $row) {
            if (($row['status'] ?? null) !== self::LOCKED) {
                $violations[] = self::CANONICAL_KEY.".{$key}[{$index}]: is ".self::label($row['status'] ?? null)
                    .', a primary part must be locked; an unsettled element belongs in permanent_secondary_geometry';
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return \Closure(mixed): bool
     */
    private static function lockedId(array $canonical): \Closure
    {
        $statuses = self::statuses($canonical);

        return static fn (mixed $id): bool => is_string($id)
            && (in_array($id, self::RESERVED_IDS, true) || ($statuses[$id] ?? null) === self::LOCKED);
    }

    /**
     * @param  array<string, mixed>  $design
     * @return list<string>
     */
    private static function dimensionViolations(array $design): array
    {
        $length = $design['principal_dimensions']['length_m'] ?? null;
        $beam = $design['principal_dimensions']['beam_m'] ?? null;
        $violations = [];

        if (! is_int($length) || $length <= 0) {
            $violations[] = 'principal_dimensions.length_m: must be a positive whole number';
        }

        if ((! is_int($beam) && ! is_float($beam)) || $beam <= 0) {
            $violations[] = 'principal_dimensions.beam_m: must be a positive number';
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function signatureViolations(array $design, array $canonical): array
    {
        $v3 = self::isV3($design);
        $names = self::profileFeatureKinds($design);
        $regions = self::rows($canonical['signature_regions'] ?? null);
        $violations = [];
        $covered = [];
        $hasP0 = false;

        foreach ($regions as $index => $region) {
            $path = self::CANONICAL_KEY.".signature_regions[{$index}]";
            $feature = $region['feature'] ?? null;

            if ($v3 && (! is_string($feature) || trim($feature) === '')) {
                $violations[] = "{$path}.feature: names the signature region";
            } elseif ($v3) {
                if (isset($covered[mb_strtolower(trim($feature))])) {
                    $violations[] = "{$path}.feature: {$feature} already names another signature region";
                }
                $covered[mb_strtolower(trim($feature))] = true;
            } elseif (! is_string($feature) || ! array_key_exists($feature, $names)) {
                $violations[] = "{$path}.feature: must be the exact name of a signature feature in the protagonist profile";
            } elseif (isset($covered[$feature])) {
                $violations[] = "{$path}.feature: {$feature} already has a signature region";
            } else {
                $covered[$feature] = true;
            }

            if (($region['priority'] ?? null) === 'P0') {
                $hasP0 = true;

                if (($region['status'] ?? null) !== self::LOCKED) {
                    $violations[] = "{$path}: a P0 signature region is ".self::label($region['status'] ?? null)
                        .', it must be locked before the design is frozen';
                }
            }
        }

        foreach (array_keys($names) as $name) {
            if (! isset($covered[$name])) {
                $violations[] = "signature feature \"{$name}\" has no signature region";
            }
        }

        if (! $hasP0) {
            $violations[] = self::CANONICAL_KEY.'.signature_regions: no region has priority P0';
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function relationshipViolations(array $canonical): array
    {
        [$known, $violations] = self::knownIds($canonical);
        $joints = self::transitionIds($canonical);
        $locked = self::lockedId($canonical);
        $related = [];

        foreach (self::rows($canonical['geometric_relationships'] ?? null) as $index => $relation) {
            $path = self::CANONICAL_KEY.".geometric_relationships[{$index}]";
            $status = $relation['status'] ?? null;

            if ($status === self::UNDETERMINED) {
                $violations[] = "{$path}: a relationship is never undetermined; leave out one that is not decided";

                continue;
            }

            foreach (['subject', 'object'] as $side) {
                $id = $relation[$side] ?? null;
                $wrong = self::partViolation($id, $known, $joints, "{$path}.{$side}");

                if ($wrong !== null) {
                    $violations[] = $wrong;
                } elseif ($status === self::LOCKED && ! $locked($id)) {
                    $violations[] = "{$path}.{$side}: a locked relationship names {$id}, which is not locked";
                } elseif ($status === self::LOCKED) {
                    $related[$id] = true;
                }
            }
        }

        foreach (['primary_masses', 'primary_voids'] as $key) {
            foreach (self::rows($canonical[$key] ?? null) as $row) {
                if (is_string($row['id'] ?? null) && ! isset($related[$row['id']])) {
                    $violations[] = self::CANONICAL_KEY.".{$key}: {$row['id']} takes part in no locked geometric relationship";
                }
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function transitionViolations(array $canonical): array
    {
        [$known] = self::knownIds($canonical);
        $joints = self::transitionIds($canonical);
        $locked = self::lockedId($canonical);
        $violations = [];
        $joined = [];
        $lockedJoined = [];
        $hullJoint = false;

        foreach (self::rows($canonical['transitions'] ?? null) as $index => $transition) {
            $path = self::CANONICAL_KEY.".transitions[{$index}]";
            $status = $transition['status'] ?? null;

            if ($status === self::UNDETERMINED) {
                $violations[] = "{$path}: a transition is never undetermined; leave out one that is not decided";

                continue;
            }

            if (($transition['kind'] ?? null) === 'hull_superstructure' && $status === self::LOCKED) {
                $hullJoint = true;
            }

            foreach ((array) ($transition['between'] ?? []) as $id) {
                $wrong = self::partViolation($id, $known, $joints, "{$path}.between");

                if ($wrong !== null) {
                    $violations[] = $wrong;
                } elseif ($status === self::LOCKED && ! $locked($id)) {
                    $violations[] = "{$path}.between: a locked transition joins {$id}, which is not locked";
                } else {
                    $joined[$id] = true;
                    $lockedJoined[$id] = ($lockedJoined[$id] ?? false) || $status === self::LOCKED;
                }
            }
        }

        if (! $hullJoint) {
            $violations[] = self::CANONICAL_KEY.'.transitions: the locked hull to superstructure transition is missing';
        }

        foreach (self::rows($canonical['signature_regions'] ?? null) as $region) {
            $feature = $region['feature_id'] ?? null;

            if (! is_string($feature)) {
                continue;
            }

            if (! isset($joined[$feature])) {
                $violations[] = self::CANONICAL_KEY.".transitions: signature region {$feature} has no transition";
            } elseif (($region['priority'] ?? null) === 'P0' && ! $lockedJoined[$feature]) {
                $violations[] = self::CANONICAL_KEY.".transitions: P0 signature region {$feature} has no locked transition";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function configurationViolations(array $design, array $canonical): array
    {
        $kinds = self::featureKinds($design);
        $transforming = [];
        $violations = [];

        foreach (self::rows($canonical['signature_regions'] ?? null) as $region) {
            if (is_string($region['feature_id'] ?? null) && ($kinds[$region['feature'] ?? ''] ?? null) === 'transforming') {
                $transforming[$region['feature_id']] = false;
            }
        }

        foreach (self::rows($canonical['configuration_states'] ?? null) as $index => $row) {
            $feature = $row['feature_id'] ?? null;

            if (! is_string($feature) || ! array_key_exists($feature, $transforming)) {
                $violations[] = self::CANONICAL_KEY.".configuration_states[{$index}].feature_id: "
                    .self::label($feature).' is not the region of a transforming signature feature';
            } else {
                $transforming[$feature] = true;
            }
        }

        foreach ($transforming as $feature => $described) {
            if (! $described) {
                $violations[] = self::CANONICAL_KEY.".configuration_states: transforming region {$feature} has no configuration state";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function mustPreserveViolations(array $canonical): array
    {
        $known = self::protectableIds($canonical);
        $locked = self::lockedId($canonical);
        $violations = [];
        $hasP0 = false;

        foreach (self::rows($canonical['must_preserve'] ?? null) as $index => $row) {
            $path = self::CANONICAL_KEY.".must_preserve[{$index}]";
            $hasP0 = $hasP0 || ($row['priority'] ?? null) === 'P0';

            foreach ((array) ($row['refs'] ?? []) as $ref) {
                if (! is_string($ref) || ! isset($known[$ref])) {
                    $violations[] = "{$path}.refs: ".self::label($ref).' is not a declared id';
                } elseif (! $locked($ref)) {
                    $violations[] = "{$path}.refs: an invariant depends on {$ref}, which is not locked";
                }
            }
        }

        if (! $hasP0) {
            $violations[] = self::CANONICAL_KEY.'.must_preserve: no entry has priority P0';
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function forbiddenInterpretationViolations(array $canonical): array
    {
        $known = self::protectableIds($canonical);
        $ruleIds = array_column(self::rows($canonical['must_preserve'] ?? null), 'id');
        $locked = self::lockedId($canonical);
        $rows = self::rows($canonical['must_not_introduce'] ?? null);
        $violations = $rows === [] ? [self::CANONICAL_KEY.'.must_not_introduce: is empty'] : [];

        foreach ($rows as $index => $row) {
            foreach ((array) ($row['refs'] ?? []) as $ref) {
                if (is_string($ref) && ! isset($known[$ref]) && in_array($ref, $ruleIds, true)) {
                    $violations[] = self::CANONICAL_KEY.".must_not_introduce[{$index}].refs: {$ref} is a must_preserve rule id; refs must reference geometry parts or locked transitions";
                } elseif (! is_string($ref) || ! isset($known[$ref])) {
                    $violations[] = self::CANONICAL_KEY.".must_not_introduce[{$index}].refs: ".self::label($ref).' is not a declared id';
                } elseif (! $locked($ref)) {
                    $violations[] = self::CANONICAL_KEY.".must_not_introduce[{$index}].refs: protects {$ref}, which is not locked";
                }
            }
        }

        foreach (self::rows($canonical['signature_regions'] ?? null) as $index => $region) {
            if (! is_string($region['forbidden_interpretations'] ?? null) || trim($region['forbidden_interpretations']) === '') {
                $violations[] = self::CANONICAL_KEY.".signature_regions[{$index}].forbidden_interpretations: is empty";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return list<string>
     */
    private static function proofViolations(array $canonical): array
    {
        [$known] = self::knownIds($canonical);
        $locked = self::lockedId($canonical);
        $preserve = self::rows($canonical['must_preserve'] ?? null);
        $invariants = [];

        foreach ($preserve as $row) {
            if (is_string($row['id'] ?? null)) {
                $invariants[$row['id']] = true;
            }
        }

        $violations = [];
        $proven = [];

        foreach (self::rows($canonical['reference_proof_requirements'] ?? null) as $index => $row) {
            $target = $row['target'] ?? null;
            $path = self::CANONICAL_KEY.".reference_proof_requirements[{$index}].target";

            if (! is_string($target) || (! isset($known[$target]) && ! isset($invariants[$target]))) {
                $violations[] = "{$path}: ".self::label($target).' is not a declared id';
            } elseif (! isset($invariants[$target]) && ! $locked($target)) {
                $violations[] = "{$path}: {$target} is not locked, only canonical geometry needs proof";
            } elseif ((array) ($row['views'] ?? []) !== []) {
                $proven[$target] = true;
            }
        }

        $required = [];

        foreach (self::rows($canonical['signature_regions'] ?? null) as $region) {
            if (($region['priority'] ?? null) === 'P0' && is_string($region['feature_id'] ?? null)) {
                $required[] = $region['feature_id'];
            }
        }

        foreach ($preserve as $row) {
            if (($row['priority'] ?? null) === 'P0' && is_string($row['id'] ?? null)) {
                $required[] = $row['id'];
            }
        }

        foreach ($required as $target) {
            if (! isset($proven[$target])) {
                $violations[] = self::CANONICAL_KEY.".reference_proof_requirements: P0 target {$target} has no proof view";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array{0: array<string, true>, 1: list<string>}
     */
    private static function knownIds(array $canonical): array
    {
        $known = array_fill_keys(self::RESERVED_IDS, true);
        $violations = [];

        foreach (self::ID_LISTS as $key => $field) {
            foreach (self::rows($canonical[$key] ?? null) as $row) {
                $id = $row[$field] ?? null;

                if (! is_string($id)) {
                    continue;
                }

                if (isset($known[$id])) {
                    $violations[] = self::CANONICAL_KEY.": id {$id} is used for more than one part";
                }

                $known[$id] = true;
            }
        }

        $joints = [];

        foreach (array_keys(self::transitionIds($canonical)) as $id) {
            if (isset($known[$id]) || isset($joints[$id])) {
                $violations[] = self::CANONICAL_KEY.": id {$id} is used for more than one part";
            }

            $joints[$id] = true;
        }

        return [$known, $violations];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, true>
     */
    private static function transitionIds(array $canonical): array
    {
        $ids = [];

        foreach (self::rows($canonical[self::TRANSITIONS_KEY] ?? null) as $row) {
            if (is_string($row['id'] ?? null)) {
                $ids[$row['id']] = true;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, true>
     */
    private static function protectableIds(array $canonical): array
    {
        [$known] = self::knownIds($canonical);

        return $known + self::transitionIds($canonical);
    }

    /**
     * @param  array<string, true>  $known
     * @param  array<string, true>  $joints
     */
    private static function partViolation(mixed $id, array $known, array $joints, string $where): ?string
    {
        if (is_string($id) && isset($known[$id])) {
            return null;
        }

        return is_string($id) && isset($joints[$id])
            ? "{$where}: {$id} is a transition, which joins parts and cannot itself be a part"
            : "{$where}: ".self::label($id).' is not a declared id';
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, string>
     */
    private static function statuses(array $canonical): array
    {
        $statuses = [];

        foreach (self::ID_LISTS as $key => $field) {
            foreach (self::rows($canonical[$key] ?? null) as $row) {
                if (is_string($row[$field] ?? null) && is_string($row['status'] ?? null)) {
                    $statuses[$row[$field]] = $row['status'];
                }
            }
        }

        foreach (self::rows($canonical['configuration_states'] ?? null) as $row) {
            if (is_string($row['component_id'] ?? null) && is_string($row['feature_id'] ?? null)) {
                $statuses[$row['component_id']] = $statuses[$row['feature_id']] ?? self::UNDETERMINED;
            }
        }

        foreach (self::rows($canonical[self::TRANSITIONS_KEY] ?? null) as $row) {
            if (is_string($row['id'] ?? null) && is_string($row['status'] ?? null) && ! isset($statuses[$row['id']])) {
                $statuses[$row['id']] = $row['status'];
            }
        }

        return $statuses;
    }

    /**
     * @param  array<string, mixed>  $design
     * @return array<string, string>
     */
    private static function featureKinds(array $design): array
    {
        if (self::geometryModel($design) !== self::GEOMETRY_TYPED) {
            return self::profileFeatureKinds($design);
        }

        $kinds = [];

        foreach (self::rows($design[self::CANONICAL_KEY]['signature_regions'] ?? null) as $region) {
            if (is_string($region['feature'] ?? null)) {
                $kinds[$region['feature']] = (string) ($region['kind'] ?? '');
            }
        }

        return $kinds;
    }

    /**
     * @param  array<string, mixed>  $design
     * @return array<string, string>
     */
    private static function profileFeatureKinds(array $design): array
    {
        $kinds = [];

        foreach (self::rows($design[ProtagonistProfile::OUTPUT_KEY]['signature_features'] ?? null) as $feature) {
            if (is_string($feature['name'] ?? null)) {
                $kinds[$feature['name']] = (string) ($feature['kind'] ?? '');
            }
        }

        return $kinds;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) && array_is_list($value)
            ? array_values(array_filter($value, 'is_array'))
            : [];
    }

    private static function label(mixed $value): string
    {
        return is_string($value) ? "\"{$value}\"" : 'the value';
    }

    /**
     * @param  array<string, mixed>  $output
     * @return list<string>
     */
    public static function anchorBlockers(array $output): array
    {
        if (! self::hasCanonical($output)) {
            return array_keys(array_filter([
                'anchor_design_unresolved' => self::unresolvedDecisions($output) !== [],
                'anchor_design_not_canonical' => true,
            ]));
        }

        $source = self::anchorPromptSource($output, self::anchorDesign($output, null));
        $kept = array_flip(array_filter(array_column($source['geometry']['surfaces'], 'id'), 'is_string'));
        $ambiguous = array_filter(
            self::indistinctSurfaces(self::lockedDesign($output, null)[self::CANONICAL_KEY] ?? []),
            static fn (array $pair): bool => isset($kept[$pair[0]], $kept[$pair[1]]),
        );

        return [...array_keys(array_filter([
            'anchor_design_unresolved' => self::unresolvedDecisions($output) !== [],
            'anchor_design_placement_ambiguous' => $ambiguous !== [],
            'anchor_design_name_missing' => self::isV3($output) && self::v3UnnamedReferences($output) !== [],
        ])), ...self::anchorPromptGaps($source)];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $extract
     * @return array{view: string, near_end: string, side: string, subject: array<string, mixed>, geometry: array<string, mixed>, identity: array<string, mixed>, construction: string|array<string, string>|null}
     */
    public static function anchorPromptSource(array $output, array $extract): array
    {
        $view = \App\Video\Reference\ReferenceView::DESIGN_ANCHOR_VIEW;
        preg_match('/^(bow|stern)_three_quarter_(port|starboard)$/', $view, $parts);
        [, $nearEnd, $side] = $parts;
        $farSide = $side === 'port' ? 'starboard' : 'port';
        $farEnd = $nearEnd === 'bow' ? 'stern' : 'bow';
        $sheet = self::exteriorDesign($output, $extract, null);
        $hidden = self::anchorHiddenIds($sheet, $nearEnd === 'bow' ? 'aft_of' : 'forward_of');
        $drop = static fn (array $row, array $fields): array => array_diff_key($row, array_flip($fields));
        $farWords = $farEnd === 'stern' ? '/\b(stern|aft|transom)\b/i' : '/\b(bow|forward|stem)\b/i';
        $featureSides = [];

        $features = self::isV3($output)
            ? array_map(static fn (array $region): array => ['name' => $region['feature'] ?? null, 'region' => $region['region'] ?? null], self::rows($output[self::CANONICAL_KEY]['signature_regions'] ?? null))
            : self::rows($output['protagonist_profile']['signature_features'] ?? null);

        foreach ($features as $feature) {
            if (is_string($feature['name'] ?? null)) {
                $featureSides[$feature['name']] = $feature['region'] ?? null;
            }
        }

        foreach (self::rows($output[self::CANONICAL_KEY]['signature_regions'] ?? null) as $region) {
            if (is_string($region['feature_id'] ?? null) && ($featureSides[$region['feature'] ?? ''] ?? null) === $farSide) {
                $hidden[$region['feature_id']] = true;
            }
        }

        foreach (self::rows($output[self::CANONICAL_KEY]['configuration_states'] ?? null) as $row) {
            if (is_string($row['component_id'] ?? null) && isset($hidden[$row['feature_id'] ?? null])) {
                $hidden[$row['component_id']] = true;
            }
        }

        $mandatoryRefs = [];

        foreach (self::rows($output[self::CANONICAL_KEY]['must_preserve'] ?? null) as $row) {
            foreach ((array) ($row['refs'] ?? []) as $ref) {
                if (is_string($ref)) {
                    $mandatoryRefs[$ref] = true;
                }
            }
        }

        $secondary = [];

        foreach (self::rows($sheet['permanent_secondary_geometry'] ?? null) as $row) {
            $text = ($row['element'] ?? '').' '.($row['position'] ?? '');
            $farOnly = preg_match('/\b'.$farSide.'\b/i', $text) === 1 && preg_match('/\b'.$side.'\b/i', $text) !== 1;

            if (($row[self::EQUIPMENT_KIND_KEY] ?? null) !== null || ($row['form'] ?? null) === 'equipment' || isset($hidden[$row['id'] ?? null]) || $farOnly) {
                $hidden[(string) ($row['id'] ?? '')] = true;

                continue;
            }

            $secondary[] = $drop($row, [self::EQUIPMENT_KIND_KEY]);
        }

        $touches = static fn (array $ids): bool => array_intersect(array_filter($ids, 'is_string'), array_keys($hidden)) !== [];
        $faces =[$nearEnd === 'bow' ? 'forward' : 'aft', $side, 'upward', 'top'];
        $openings = array_values(array_map(static fn (array $row): array => $drop($row, ['serves', self::STANDARD_STATE_KEY]),
            array_filter(self::rows($sheet['openings'] ?? null), static fn (array $row): bool => ($row[self::EXTERIOR_ROLE_KEY] ?? null) !== 'interior_only'
                && in_array($row['face'] ?? null, $faces, true) && ! isset($hidden[$row['id'] ?? null]))));

        return [
            'view' => $view,
            'near_end' => $nearEnd,
            'side' => $side,
            'subject' => [
                'name' => $sheet['vessel']['name'] ?? null,
                'length_m' => $sheet['principal_dimensions']['length_m'] ?? null,
                'beam_m' => $sheet['principal_dimensions']['beam_m'] ?? null,
                'length_beam_ratio' => $sheet['principal_dimensions']['length_beam_ratio'] ?? null,
                'proportion_system' => array_intersect_key((array) ($sheet['proportion_system'] ?? []), array_flip(self::ANCHOR_PROPORTION_FIELDS)),
                'global_silhouette' => array_intersect_key((array) ($sheet['global_silhouette'] ?? []), array_flip(self::ANCHOR_SILHOUETTE_FIELDS)),
            ],
            'geometry' => [
                'hull_geometry' => array_intersect_key((array) ($sheet['hull_geometry'] ?? []),
                    array_flip([...self::ANCHOR_HULL_FIELDS, $nearEnd === 'bow' ? 'stem_and_bow' : 'stern_and_transom'])),
                "{$nearEnd}_geometry" => (array) ($sheet["{$nearEnd}_geometry"] ?? []),
                "{$farEnd}_geometry" => array_intersect_key((array) ($sheet["{$farEnd}_geometry"] ?? []), array_flip(['relationship_to_waterline'])),
                'decks' => array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'name', 'level', 'body'])), self::rows($sheet['decks'] ?? null)),
                'superstructure_geometry' => (array) ($sheet['superstructure_geometry'] ?? []),
                'governing_lines' => array_values(array_filter(self::rows($sheet['governing_lines'] ?? null), static fn (array $row): bool => ! isset($hidden[$row['id'] ?? null])
                    && ! (preg_match($farWords, (string) ($row['runs_from'] ?? '')) === 1 && preg_match($farWords, (string) ($row['runs_to'] ?? '')) === 1))),
                'primary_masses' => array_values(array_map(static fn (array $row): array => $drop($row, ['role']),
                    array_filter(self::rows($sheet['primary_masses'] ?? null), static fn (array $row): bool => ! isset($hidden[$row['id'] ?? null])))),
                'primary_voids' => array_values(array_map(static fn (array $row): array => $drop($row, ['role']),
                    array_filter(self::rows($sheet['primary_voids'] ?? null), static fn (array $row): bool => ! isset($hidden[$row['id'] ?? null])))),
                'openings' => $openings,
                'surfaces' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'deck', 'kind', 'relative_to', 'relation', self::SIDE_KEY])),
                    array_filter(self::rows($sheet['surfaces'] ?? null), static fn (array $row): bool => ($row[self::EXTERIOR_ROLE_KEY] ?? null) === 'exterior'
                        && ! isset($hidden[$row['id'] ?? null]) && ($row[self::SIDE_KEY] ?? null) !== $farSide))),
                'permanent_secondary_geometry' => $secondary,
                'configuration_states' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, array_flip(self::ANCHOR_CONFIGURATION_FIELDS)),
                    array_filter(self::rows($sheet['configuration_states'] ?? null), static fn (array $row): bool => ! $touches([$row['component_id'] ?? null, $row['feature_id'] ?? null])
                        || isset($mandatoryRefs[$row['component_id'] ?? null]) || isset($mandatoryRefs[$row['feature_id'] ?? null])))),
                'transitions' => array_values(array_filter(self::rows($sheet[self::TRANSITIONS_KEY] ?? null), static fn (array $row): bool => ! $touches((array) ($row['between'] ?? [])))),
                'geometric_relationships' => array_values(array_filter(self::rows($sheet['geometric_relationships'] ?? null),
                    static fn (array $row): bool => ! $touches([$row['subject'] ?? null, $row['object'] ?? null]))),
            ],
            'identity' => [
                'signature_regions' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['feature_id', 'feature', 'priority', 'description']))
                    + ['topology' => array_intersect_key((array) ($row['topology'] ?? []), array_flip([$nearEnd === 'bow' ? 'fore' : 'aft', $side, 'top', 'bottom']))],
                    array_filter(self::rows($sheet['signature_regions'] ?? null), static fn (array $row): bool => ! isset($hidden[$row['feature_id'] ?? null])))),
                'must_preserve' => self::rows($sheet['must_preserve'] ?? null),
                'must_not_introduce' => self::rows($sheet['must_not_introduce'] ?? null),
            ],
            'construction' => self::isV3($output)
                ? array_filter(array_intersect_key(array_map(static fn (mixed $text): string => trim((string) $text), (array) ($output['construction'] ?? [])),
                    array_flip(['structure', 'materials'])), static fn (string $text): bool => $text !== '')
                : (is_string($output['protagonist_profile']['construction_new_build_and_refit'] ?? null)
                    && trim($output['protagonist_profile']['construction_new_build_and_refit']) !== ''
                    ? trim($output['protagonist_profile']['construction_new_build_and_refit'])
                    : null),
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @return list<string>
     */
    public static function anchorPromptGaps(array $source): array
    {
        $subject = $source['subject'];
        $geometry = $source['geometry'];
        $text = static fn (mixed $value): bool => is_string($value) && trim($value) !== '';
        $nearEnd = $source['near_end'];

        return array_keys(array_filter([
            'anchor_design_missing_dimensions' => ! $text($subject['name']) || ! is_numeric($subject['length_m']) || ! is_numeric($subject['beam_m']),
            'anchor_design_missing_decks' => $geometry['decks'] === [],
            'anchor_design_missing_near_end' => ! $text($geometry['hull_geometry'][$nearEnd === 'bow' ? 'stem_and_bow' : 'stern_and_transom'] ?? null)
                && array_filter($geometry["{$nearEnd}_geometry"], $text) === [],
            'anchor_design_missing_side' => ! $text($geometry['hull_geometry']['hull_side_organization'] ?? null),
            'anchor_design_opening_unplaced' => array_filter($geometry['openings'], static fn (array $row): bool => ! $text($row['deck'] ?? null) || ! $text($row['host'] ?? null)) !== [],
            'anchor_design_missing_mandatory' => ($source['identity']['must_preserve'] ?? []) === [],
            'anchor_design_missing_masses' => ($geometry['primary_masses'] ?? []) === [],
            'anchor_design_moving_part_state_missing' => array_filter((array) ($geometry['configuration_states'] ?? []), static fn (array $row): bool => ! $text($row['canonical_state'] ?? null)) !== [],
        ]));
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @return array<string, true>
     */
    private static function anchorHiddenIds(array $sheet, string $farRelation): array
    {
        $hidden = [];
        $relationships = self::rows($sheet['geometric_relationships'] ?? null);
        $surfaces = self::rows($sheet['surfaces'] ?? null);

        foreach ($relationships as $row) {
            if (($row['relation'] ?? null) === $farRelation && is_string($row['subject'] ?? null)) {
                $hidden[$row['subject']] = true;
            }
        }

        foreach ($surfaces as $row) {
            if (($row['relation'] ?? null) === $farRelation && is_string($row['id'] ?? null)) {
                $hidden[$row['id']] = true;
            }
        }

        do {
            $grew = false;

            foreach ($relationships as $row) {
                $subject = $row['subject'] ?? null;

                if (is_string($subject) && ! isset($hidden[$subject]) && isset($hidden[$row['object'] ?? null])
                    && in_array($row['relation'] ?? null, ['contained_by', 'below', 'within'], true)) {
                    $hidden[$subject] = $grew = true;
                }
            }

            foreach ($surfaces as $row) {
                $id = $row['id'] ?? null;

                if (is_string($id) && ! isset($hidden[$id]) && isset($hidden[$row['relative_to'] ?? null])) {
                    $hidden[$id] = $grew = true;
                }
            }
        } while ($grew);

        return $hidden;
    }

    /** @param array<string, mixed> $surface */
    public static function declaredSide(array $surface): ?string
    {
        $side = $surface[self::SIDE_KEY] ?? null;

        return in_array($side, self::SIDES, true) && $side !== self::SIDE_UNSPECIFIED ? $side : null;
    }

}
