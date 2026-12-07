<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use App\Video\Script\ProjectsScriptDocument;
use App\Video\Script\ScriptWorkflow;
use App\Video\Script\StructureChecked;
use App\Video\Superyacht\Spec\ResolvedPhase;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

final class MotoScript implements ProjectsScriptDocument, ReleaseBound, ScriptWorkflow, StructureChecked
{
    use ChecksJsonStructure {
        schemaViolations as private structureViolations;
    }

    /**
     * The structure of the answer (ChecksJsonStructure) and, once it holds, the act of every beat against the acts the pinned
     * schema declares. The act is an identifier code reads — which beats are the main progress, which one is the ending — and the
     * only thing that tells a release without a hook beat from the one before it, so an act the pinned schema does not declare is
     * reported under MotoScriptCheck::UNDECLARED_ACT: the check holds the script back by a rule of its own, never as a fault of
     * the structure.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    public function schemaViolations(object $decoded, ResolvedPhase $bundle, string $projectId): array
    {
        $apiOutput = $bundle->apiOutputSchema();
        $checkedSchemas = $this->answerSchemas($bundle);

        if ($apiOutput !== null && (count($checkedSchemas) !== 1 || ! hash_equals((string) ($checkedSchemas[0]['sha256'] ?? ''), $apiOutput['sha256']))) {
            return [['code' => StructureChecked::CONFIG_FAULT, 'path' => '', 'message' => "Schema gửi API {$apiOutput['label']} không phải schema duy nhất PHP kiểm câu trả lời của lượt này (".implode(', ', array_column($checkedSchemas, 'label')).').']];
        }

        $violations = $this->structureViolations($decoded, $bundle, $projectId);
        $schema = json_decode((string) ($this->answerSchemas($bundle)[0]['content'] ?? ''), true);
        $declared = is_array($schema) ? ($schema['$defs']['beat']['properties']['act']['enum'] ?? null) : null;
        $beats = is_object($decoded->data ?? null) ? ($decoded->data->beats ?? null) : null;

        if ($violations !== [] || ! is_array($declared) || ! is_array($beats)) {
            return $violations;
        }

        foreach (array_values($beats) as $index => $beat) {
            $act = is_object($beat) ? ($beat->act ?? null) : null;

            if (is_string($act) && ! in_array($act, $declared, true)) {
                $violations[] = [
                    'code' => MotoScriptCheck::UNDECLARED_ACT,
                    'path' => "/data/beats/{$index}/act",
                    'message' => (is_string($beat->id ?? null) ? $beat->id : 'Beat thứ '.($index + 1)).": act {$act} không có trong các act mà hợp đồng kịch bản này khai (".implode(', ', $declared).').',
                ];
            }
        }

        return $violations;
    }

    public const PROJECTION_VERSION = 'moto-script-timeline-v1';

    public const EVENT_PROJECTION_VERSION = 'moto-script-events-v1';

    public const SHOT_DURATION_MS = 3000;

    /** @var string the projection of a moto-script-v4 answer: each beat with the milliseconds it starts and ends at in the edited film, the totals of the film and of its two halves, and the beats whose motion Three.js gives */
    public const FILM_STORY_PROJECTION_VERSION = 'moto-script-film-timeline-v1';

    /** @var string the version of the code that selects the film subject of a moto-script-v4 run from the approved moto-design-v4 design, pinned with every run it prepares */
    public const FILM_SUBJECT_VERSION = 'moto-film-subject-v1';

    /** @var string the frame a moto-script-v4 story is written for; another frame is made by the edit step */
    public const FILM_STORY_ASPECT_RATIO = '9:16';

    /** @var string the scope an identity rule names for the whole motorcycle rather than a part */
    private const WHOLE_MOTORCYCLE_SCOPE = 'MOTORCYCLE';

    /** @var list<string> the roles a moto-design-v4 design and a moto-script-v4 story have, in their order */
    private const FILM_STORY_ROLE_IDS = ['ROLE01', 'ROLE02', 'ROLE03'];

    /** @var bool whether the project tells its story as events, with screen time set by the shot plan */
    private bool $eventful = false;

    /** @var ?array<string, int|string> the film of a release whose script is moto-script-v4 (MotoPipelineRelease::storyFilm): its fixed lengths, or its longest length and shares (duration_mode maximum); null for a release of another script format */
    private ?array $storyFilm = null;

    /** @var ?array{ideas: array<string, mixed>, writer: array<string, mixed>} the two calls of a release whose Phase 4 runs in two steps (MotoPipelineRelease::scriptSteps); null for a release whose Phase 4 is one call */
    private ?array $scriptSteps = null;

    /** @var bool whether the release designs seven stages with checkpoints, so the beats name the checkpoints they run through */
    private bool $checkpointed = false;

    /** @var array<string, mixed> what the release of the project adds to the check policy of a new run; a run keeps the policy it was made with in its context */
    private array $releasePolicy = [];

    /** @var ?array<string, int> the film limits of the release (MotoPipelineRelease::filmLimits): sent to the model as variables.film and pinned with the check policy of the run; null for a release that sets none */
    private ?array $film = null;

    /** @var list<string> */
    private const MOTORCYCLE_COORDINATES = ['coordinate_system', 'profile_curve'];

    /** @var list<string> */
    private const PART_COORDINATES = ['extent', 'points'];

    /** @var list<string> */
    private const CONNECTION_COORDINATES = ['point'];

    /** @var list<string> */
    private const RIDER_COORDINATES = ['seat_point', 'grip_points', 'peg_points'];

    public function __construct(
        private readonly ModelSheetService $sheets,
        private readonly VideoPlanningStageRepositoryInterface $stages,
    ) {}

    public function bind(VideoProject $project): void
    {
        $this->eventful = MotoPipelineRelease::cinematic($project);
        $this->checkpointed = $this->eventful && MotoPipelineRelease::checkpointed($project);
        $this->releasePolicy = MotoPipelineRelease::policy($project, 'script');
        $this->film = $this->eventful ? MotoPipelineRelease::filmLimits($project) : null;
        $this->storyFilm = $this->eventful ? MotoPipelineRelease::storyFilm($project) : null;
        $this->scriptSteps = $this->storyFilm !== null ? MotoPipelineRelease::scriptSteps($project) : null;
    }

    /** @return bool whether the release of the project writes its script in two steps: three ideas from one model, then the script from one of them by another */
    public function twoStep(): bool
    {
        return $this->scriptSteps !== null;
    }

    /**
     * @return array{execution: string, model: string, effort: ?string, max_tokens: int, timeout_seconds: int, estimate_output_tokens: int, brief: array<string, mixed>, brief_options: array<string, mixed>, history_enabled: bool} the settings of the step that proposes the ideas, in the shape of settings()
     *
     * @throws RuntimeException when the release of the project writes its script in one call
     */
    public function ideasSettings(): array
    {
        if ($this->scriptSteps === null) {
            throw new RuntimeException('Bản phát hành của dự án viết kịch bản trong một lượt — không có bước đề xuất ý tưởng.');
        }

        return array_replace($this->settings(), $this->scriptSteps['ideas']);
    }

    public function format(): string
    {
        return match (true) {
            $this->storyFilm !== null => MotoContract::SCRIPT_FORMAT_V4,
            $this->checkpointed => MotoContract::SCRIPT_FORMAT_V3,
            $this->eventful => MotoContract::SCRIPT_FORMAT_V2,
            default => MotoContract::SCRIPT_FORMAT,
        };
    }

    public function checkVersion(): string
    {
        return match (true) {
            $this->storyFilm !== null && array_key_exists('duration_mode', $this->storyFilm) => MotoScriptCheck::FILM_STORY_MAXIMUM_VERSION,
            $this->scriptSteps !== null => MotoScriptCheck::FILM_STORY_IDEA_VERSION,
            $this->storyFilm !== null => MotoScriptCheck::FILM_STORY_VERSION,
            default => MotoScriptCheck::VERSION,
        };
    }

    public function projectionVersion(): string
    {
        return match (true) {
            $this->storyFilm !== null => self::FILM_STORY_PROJECTION_VERSION,
            $this->eventful => self::EVENT_PROJECTION_VERSION,
            default => self::PROJECTION_VERSION,
        };
    }

    public function settings(): array
    {
        $config = (array) config('video.moto.script');

        if ($this->eventful) {
            $config['brief_options'] = array_replace((array) $config['brief_options'], (array) $config['eventful_brief_options']);
        }

        $settings = [
            'execution' => (string) $config['execution'],
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'max_tokens' => (int) $config['max_tokens'],
            'timeout_seconds' => (int) $config['timeout_seconds'],
            'brief' => (array) $config['brief'],
            'brief_options' => (array) $config['brief_options'],
            'history_enabled' => (bool) $config['history']['enabled'],
        ];

        return $this->scriptSteps === null ? $settings : array_replace($settings, $this->scriptSteps['writer']);
    }

    public function inputs(VideoProject $project, array $brief, array $history, string $prompt): array
    {
        if ($this->storyFilm !== null) {
            return $this->filmStoryInputs($project, $brief, $this->storyFilm);
        }

        $projectId = (string) $project->id;
        // One chain of source reads: the approved sheet is found from the approved design, which is then read once for its hash.
        [$sheet, $designHash] = ModelSheetService::readOnce(fn (): array => [$this->sheets->approvedSheet($projectId, true), $this->sheets->approvedSource($projectId)[1]]);
        [$design, $data, $rawSha256] = $this->pinnedDesign($projectId, $sheet);

        $designFormat = match (true) {
            $this->checkpointed => MotoContract::DESIGN_FORMAT_V3,
            $this->eventful => MotoContract::DESIGN_FORMAT_V2,
            default => MotoContract::DESIGN_FORMAT,
        };

        $writtenFormat = JsonAnswer::object((string) $design->raw_response)['format'] ?? null;

        if ($writtenFormat === MotoContract::DESIGN_FORMAT_V4) {
            throw new RuntimeException('Kịch bản (Phase 4) chưa hỗ trợ Design '.MotoContract::DESIGN_FORMAT_V4.' (thiết kế xe hoàn chỉnh, không có giai đoạn hay checkpoint) — không viết kịch bản moto từ bản thiết kế này.');
        }

        if ($writtenFormat !== $designFormat) {
            throw new RuntimeException('Bản thiết kế đã duyệt không theo định dạng '.$designFormat.' — không viết kịch bản moto từ nó.');
        }

        $dnaStage = $this->stage($projectId, $design->input_json['dna_stage_id'] ?? null, PlanningStageName::DESIGN_DNA, 'Design DNA của bản thiết kế');
        $phaseOne = $this->stage($projectId, $dnaStage->input_json['inspiration_stage_id'] ?? null, PlanningStageName::INSPIRATION, 'Phase 1 của Design DNA');
        $identity = PhaseOneEvidence::inspiration(JsonAnswer::object((string) ($phaseOne->output_json['raw_text'] ?? '')))['source_identity'] ?? null;

        if (! is_array($identity) || array_is_list($identity)) {
            throw new RuntimeException('Không đọc được source_identity trong chuỗi nguồn của bản thiết kế.');
        }

        // The check reads the states as later steps do (a v3 design by its checkpoints); the model reads the design as it was written.
        $selected = self::select(MotoDesignStates::normalize(['format' => $designFormat, 'data' => $data]));
        $facts = MotoScriptCheck::facts($selected);
        $config = (array) config('video.moto.script');
        $baseCard = ! $this->eventful && (bool) $config['base_card'];

        return [
            'payload' => [
                'variables' => (match (true) {
                    $this->film !== null => ['timing_policy' => 'per_shot', 'film' => $this->film],
                    $this->eventful => ['timing_policy' => 'per_shot', 'shot_duration_ms' => self::SHOT_DURATION_MS, 'target_film_duration_ms' => null],
                    default => ['video_length' => $brief['video_length']],
                }) + [
                        'aspect_ratio' => $brief['aspect_ratio'],
                        'platform' => $brief['platform'],
                        'tone_notes' => $brief['tone_notes'],
                        'base_card' => $baseCard,
                    ],
                'design' => $this->checkpointed ? self::select($data) : $selected,
                'film_facts' => MotoScriptCheck::filmFacts($facts),
                'channel_history' => $history,
            ],
            'source' => [
                'design_stage_id' => (string) $design->id,
                'design_raw_sha256' => $rawSha256,
                'design_hash' => (string) $designHash,
            ],
            'context' => [
                'format' => $this->format(),
                'video_length' => $this->eventful ? null : $brief['video_length'],
                'base_card' => $baseCard,
                'design' => $facts,
                'source_names' => self::sourceNames($identity),
                'policy' => array_replace((array) $config['check'], $this->releasePolicy, $this->film === null ? [] : ['film' => $this->film]),
            ] + ($this->eventful ? [MotoScriptValidation::KEY => MotoScriptValidation::current()] : []),
        ];
    }

    public function sourceProblem(string $projectId, array $source): ?string
    {
        // One chain of source reads, begun and ended inside this check: a caller that holds a lock gets what is stored at that moment.
        return ModelSheetService::readOnce(function () use ($projectId, $source): ?string {
            try {
                $sheet = $this->sheets->approvedSheet($projectId, true);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            if ($sheet['design_stage_id'] !== ($source['design_stage_id'] ?? null)) {
                return 'Bản thiết kế nguồn đã đổi so với lúc viết kịch bản này.';
            }

            if (array_key_exists('model_sheet_set_id', $source)
                && ($sheet['set_id'] !== $source['model_sheet_set_id'] || $sheet['master_image_id'] !== ($source['model_sheet_master_image_id'] ?? null) || ! hash_equals($sheet['master_artifact_sha256'], (string) ($source['model_sheet_master_sha256'] ?? '')))) {
                return 'Model sheet đã duyệt của bản thiết kế đã đổi so với lúc viết kịch bản này.';
            }

            try {
                [, , $rawSha256] = $this->pinnedDesign($projectId, $sheet);
                [, $designHash] = $this->sheets->approvedSource($projectId);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            if (! hash_equals((string) ($source['design_raw_sha256'] ?? ''), $rawSha256) || $designHash !== ($source['design_hash'] ?? null)) {
                return 'Bản thiết kế nguồn đã ghim không còn nguyên vẹn.';
            }

            if (array_key_exists('script_ideas_stage_id', $source)) {
                $ideas = $this->stages->findSucceededStageOfKind($projectId, (string) $source['script_ideas_stage_id'], PlanningStageName::SCRIPT_IDEAS);

                if ($ideas === null) {
                    return 'Lượt đề xuất ý tưởng mà kịch bản này viết từ đó không còn.';
                }

                if (! hash_equals((string) ($source['script_ideas_raw_sha256'] ?? ''), hash('sha256', (string) $ideas->raw_response))) {
                    return 'Bộ ý tưởng mà kịch bản này viết từ đó không còn nguyên vẹn.';
                }
            }

            return null;
        });
    }

    public function check(?array $response, array $context, array $schema): array
    {
        return MotoScriptCheck::evaluate($response, $context, $schema, (array) $context['policy']);
    }

    public function derive(array $document, array $context): array
    {
        if (($context['format'] ?? null) === MotoContract::SCRIPT_FORMAT_V4) {
            return self::filmStoryTimeline($document);
        }

        if (in_array($context['format'] ?? null, [MotoContract::SCRIPT_FORMAT_V2, MotoContract::SCRIPT_FORMAT_V3], true)) {
            $derived = [
                'version' => self::EVENT_PROJECTION_VERSION,
                'duration_s' => null,
                'hero_beat' => (string) ($document['data']['story']['hero_beat'] ?? ''),
                'beats' => array_map(static fn (array $beat): array => ['id' => (string) $beat['id'], 'act' => (string) $beat['act'], 'events' => array_column((array) $beat['events'], 'id')], (array) ($document['data']['beats'] ?? [])),
            ];

            // Only a run that pinned a projecting policy gets one: the derived data of an older run stays as it was stored.
            if (MotoScriptValidation::projectsReferences($context)) {
                $derived['references'] = [
                    'version' => MotoScriptReferences::VERSION,
                    'beats' => MotoScriptReferences::project(array_values((array) ($document['data']['beats'] ?? [])), (array) ($context['design'] ?? []))['references'],
                ];
            }

            return $derived;
        }

        $start = 0.0;
        $beats = [];

        foreach ((array) ($document['data']['beats'] ?? []) as $beat) {
            $end = $start + (float) $beat['duration_s'];
            $beats[] = ['id' => (string) $beat['id'], 'act' => (string) $beat['act'], 'start_s' => round($start, 3), 'end_s' => round($end, 3)];
            $start = $end;
        }

        return [
            'version' => self::PROJECTION_VERSION,
            'duration_s' => round($start, 3),
            'hero_beat' => (string) ($document['data']['story']['hero_beat'] ?? ''),
            'beats' => $beats,
        ];
    }

    public function consumerDocument(array $document, array $derived): array
    {
        $references = $derived['references'] ?? null;

        if (! is_array($references) || ($references['version'] ?? null) !== MotoScriptReferences::VERSION || ! is_array($references['beats'] ?? null)) {
            return $document;
        }

        return MotoScriptReferences::apply($document, $references['beats']);
    }

    public function validation(array $context): array
    {
        return MotoScriptValidation::of($context);
    }

    public function validationInput(array $context): array
    {
        return MotoScriptValidation::input($context);
    }

    public function systemText(array $parts, array $schemas): string
    {
        $heading = (string) config('video.moto.script.schema_heading');

        return implode("\n\n", [
            ...$parts,
            ...array_map(static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".MotoContract::compactSchema((string) $schema['content'])."\n```", $schemas),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  the data block of the approved design
     * @return array<string, mixed> the whole design for the film, without its model sheet and coordinates
     */
    public static function select(array $data): array
    {
        $without = static fn (array $record, array $keys): array => array_diff_key($record, array_flip($keys));

        return array_replace($without($data, ['model_sheet']), [
            'motorcycle' => $without((array) ($data['motorcycle'] ?? []), self::MOTORCYCLE_COORDINATES),
            'parts' => array_map(static fn (array $part): array => $without($part, self::PART_COORDINATES), (array) ($data['parts'] ?? [])),
            'connections' => array_map(static fn (array $connection): array => $without($connection, self::CONNECTION_COORDINATES), (array) ($data['connections'] ?? [])),
            'rider_interface' => $without((array) ($data['rider_interface'] ?? []), self::RIDER_COORDINATES),
        ]);
    }

    /**
     * @param  array{video_length: int, aspect_ratio: string, platform: string, tone_notes: string}  $brief
     * @param  array<string, int|string>  $film  the film of the release (MotoPipelineRelease::storyFilm), sent as variables.film and pinned in the context the check reads
     * @return array{payload: array<string, mixed>, source: array<string, mixed>, context: array<string, mixed>} the input of a moto-script-v4 run: variables, the film subject selected from the approved design and the style reference of the release; the run pins the design, its model sheet and the hashes of what it sends
     *
     * @throws RuntimeException when the approved design is not moto-design-v4, its film subject lacks the visual data a story needs, or the release pins no readable style reference: no model is called
     */
    private function filmStoryInputs(VideoProject $project, array $brief, array $film): array
    {
        $projectId = (string) $project->id;
        [$sheet, $designHash] = ModelSheetService::readOnce(fn (): array => [$this->sheets->approvedSheet($projectId, true), $this->sheets->approvedSource($projectId)[1]]);
        [$design, $data, $rawSha256] = $this->pinnedDesign($projectId, $sheet);
        $writtenFormat = JsonAnswer::object((string) $design->raw_response)['format'] ?? null;

        if ($writtenFormat !== MotoContract::DESIGN_FORMAT_V4) {
            throw new RuntimeException('Kịch bản '.MotoContract::SCRIPT_FORMAT_V4.' chỉ viết từ bản thiết kế '.MotoContract::DESIGN_FORMAT_V4.'; bản thiết kế đã duyệt theo định dạng '.json_encode($writtenFormat).' — không gọi model.');
        }

        $filmSubject = self::filmSubjectV4($data);
        $missing = self::filmSubjectProblems($filmSubject);

        if ($missing !== []) {
            throw new RuntimeException('Bản thiết kế đã duyệt thiếu dữ liệu hình ảnh để viết kịch bản: '.implode('; ', $missing).' — không gọi model.');
        }

        $styleReference = MotoPipelineRelease::storyStyleReference($project);
        $designInput = is_array($design->input_json) ? $design->input_json : [];

        return [
            'payload' => [
                'variables' => [
                    'film' => $film,
                    'aspect_ratio' => self::FILM_STORY_ASPECT_RATIO,
                    'platform' => $brief['platform'],
                    'tone_notes' => $brief['tone_notes'],
                ],
                'film_subject' => $filmSubject,
                'style_reference' => $styleReference['content'],
            ],
            'source' => [
                'design_stage_id' => (string) $design->id,
                'design_raw_sha256' => $rawSha256,
                'design_hash' => (string) $designHash,
                'design_schema_label' => (string) ($designInput['output_schema_label'] ?? ''),
                'model_sheet_set_id' => $sheet['set_id'],
                'model_sheet_master_image_id' => $sheet['master_image_id'],
                'model_sheet_master_sha256' => $sheet['master_artifact_sha256'],
            ],
            'context' => [
                'format' => MotoContract::SCRIPT_FORMAT_V4,
                'release' => MotoPipelineRelease::of($project),
                'film' => $film,
                'film_subject' => [
                    'extractor' => self::FILM_SUBJECT_VERSION,
                    'sha256' => CanonicalJson::hash($filmSubject),
                    'part_ids' => array_column($filmSubject['part_index'], 'id'),
                    'feature_ids' => array_column($filmSubject['visual_features'], 'id'),
                ],
                'style_reference' => ['version' => $styleReference['version'], 'sha256' => $styleReference['sha256']],
                'policy' => ['film' => $film],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $design  the data block of an approved moto-design-v4 design, decoded in the schema version its run pinned
     * @return array{name: string, silhouette: string, palette: list<array{id: string, name: string, hex: string}>, visual_features: list<array{id: string, name: string, visible_expression: string, parts: list<string>}>, signature_parts: list<array{id: string, name: string, kind: string, description: string, faces: list<array{facing: string, description: string}>, surfaces: list<array{element: mixed, color_id: mixed, material: mixed, finish: mixed}>}>, markings: list<array<string, mixed>>, lighting_signature: array{text: string}, visual_rules: list<array{id: string, kind: string, scope: list<string>, description: string}>, part_index: list<array{id: string, kind: string, name: string}>, roles: list<array{id: string, name: string}>} the visual subject of the film, built field by field from the design and nothing else of it: the signature parts are the parts of the features and the parts a must_keep rule scopes, present on the motorcycle, once each in the order of the design; the visual rules are those of the whole motorcycle or of a signature part, without their refs; the id of a part that is not on the motorcycle is never sent
     */
    private static function filmSubjectV4(array $design): array
    {
        $motorcycle = (array) ($design['motorcycle'] ?? []);
        $presentParts = [];

        foreach ((array) ($design['parts'] ?? []) as $part) {
            if (is_array($part) && is_string($part['id'] ?? null) && ($part['present'] ?? null) === true) {
                $presentParts[$part['id']] = $part;
            }
        }

        $features = array_values(array_filter((array) ($design['features'] ?? []), 'is_array'));
        $rules = array_values(array_filter((array) ($design['identity_rules'] ?? []), 'is_array'));
        $namedParts = [];

        foreach ($features as $feature) {
            foreach ((array) ($feature['parts'] ?? []) as $partId) {
                $namedParts[(string) $partId] = true;
            }
        }

        foreach ($rules as $rule) {
            if (($rule['kind'] ?? null) === 'must_keep') {
                foreach ((array) ($rule['scope'] ?? []) as $partId) {
                    $namedParts[(string) $partId] = true;
                }
            }
        }

        $signatureParts = [];

        foreach ($presentParts as $partId => $part) {
            if (! isset($namedParts[$partId])) {
                continue;
            }

            $signatureParts[] = [
                'id' => $partId,
                'name' => (string) ($part['name'] ?? ''),
                'kind' => (string) ($part['kind'] ?? ''),
                'description' => (string) ($part['description'] ?? ''),
                'faces' => array_map(static fn (array $face): array => [
                    'facing' => (string) ($face['facing'] ?? ''),
                    'description' => (string) ($face['description'] ?? ''),
                ], array_values(array_filter((array) ($part['faces'] ?? []), 'is_array'))),
                'surfaces' => array_map(static fn (array $surface): array => [
                    'element' => $surface['element'] ?? null,
                    'color_id' => $surface['color_id'] ?? null,
                    'material' => $surface['material'] ?? null,
                    'finish' => $surface['finish'] ?? null,
                ], array_values(array_filter((array) ($part['surfaces'] ?? []), 'is_array'))),
            ];
        }

        $signatureIds = array_column($signatureParts, 'id');
        $visualRules = [];

        foreach ($rules as $rule) {
            $scope = array_values(array_map('strval', (array) ($rule['scope'] ?? [])));

            if (! in_array(self::WHOLE_MOTORCYCLE_SCOPE, $scope, true) && array_intersect($scope, $signatureIds) === []) {
                continue;
            }

            $visualRules[] = [
                'id' => (string) ($rule['id'] ?? ''),
                'kind' => (string) ($rule['kind'] ?? ''),
                'scope' => array_values(array_filter($scope, static fn (string $partId): bool => $partId === self::WHOLE_MOTORCYCLE_SCOPE || isset($presentParts[$partId]))),
                'description' => (string) ($rule['description'] ?? ''),
            ];
        }

        $markings = [];

        foreach ((array) ($motorcycle['markings'] ?? []) as $marking) {
            if (! is_array($marking) || ! in_array($marking['part'] ?? null, $signatureIds, true)) {
                continue;
            }

            $markings[] = [
                'part' => (string) $marking['part'],
                'kind' => $marking['kind'] ?? null,
                'description' => $marking['description'] ?? null,
                'technique' => $marking['technique'] ?? null,
                'placement' => $marking['placement'] ?? null,
                'coverage' => $marking['coverage'] ?? null,
                'color_ids' => array_values((array) ($marking['color_ids'] ?? [])),
            ];
        }

        return [
            'name' => (string) ($motorcycle['name'] ?? ''),
            'silhouette' => (string) ($motorcycle['silhouette'] ?? ''),
            'palette' => array_map(static fn (array $color): array => [
                'id' => (string) ($color['id'] ?? ''),
                'name' => (string) ($color['name'] ?? ''),
                'hex' => (string) ($color['hex'] ?? ''),
            ], array_values(array_filter((array) ($motorcycle['palette'] ?? []), 'is_array'))),
            'visual_features' => array_map(static fn (array $feature): array => [
                'id' => (string) ($feature['id'] ?? ''),
                'name' => (string) ($feature['name'] ?? ''),
                'visible_expression' => (string) ($feature['visible_expression'] ?? ''),
                'parts' => array_values(array_filter(array_map('strval', (array) ($feature['parts'] ?? [])), static fn (string $partId): bool => isset($presentParts[$partId]))),
            ], $features),
            'signature_parts' => $signatureParts,
            'markings' => $markings,
            'lighting_signature' => ['text' => (string) ($motorcycle['lighting_signature']['text'] ?? '')],
            'visual_rules' => $visualRules,
            'part_index' => array_map(static fn (array $part): array => [
                'id' => (string) $part['id'],
                'kind' => (string) ($part['kind'] ?? ''),
                'name' => (string) ($part['name'] ?? ''),
            ], array_values($presentParts)),
            'roles' => array_map(static fn (array $role): array => [
                'id' => (string) ($role['id'] ?? ''),
                'name' => (string) ($role['name'] ?? ''),
            ], array_values(array_filter((array) ($design['participant_roles'] ?? []), 'is_array'))),
        ];
    }

    /**
     * @param  array<string, mixed>  $filmSubject  what filmSubjectV4() selected
     * @return list<string> the visual data a story needs that the film subject lacks: the name and silhouette of the motorcycle, a colour, a signature part and the three roles; empty when it holds them all
     */
    private static function filmSubjectProblems(array $filmSubject): array
    {
        $problems = [];

        if (trim((string) $filmSubject['name']) === '') {
            $problems[] = 'không có tên xe (motorcycle.name)';
        }

        if (trim((string) $filmSubject['silhouette']) === '') {
            $problems[] = 'không có dáng xe (motorcycle.silhouette)';
        }

        if ($filmSubject['palette'] === []) {
            $problems[] = 'không có màu nào trong palette';
        }

        if ($filmSubject['signature_parts'] === []) {
            $problems[] = 'không có bộ phận nhận diện nào (bộ phận của feature hoặc của luật must_keep, có mặt trên xe)';
        }

        if (array_column($filmSubject['roles'], 'id') !== self::FILM_STORY_ROLE_IDS) {
            $problems[] = 'vai không phải đúng '.implode(', ', self::FILM_STORY_ROLE_IDS).' (đang có '.implode(', ', array_column($filmSubject['roles'], 'id')).')';
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $document  a moto-script-v4 answer whose structure holds
     * @return array{version: string, hero_beat: string, total_duration_ms: int, design_assembly_total_ms: int, reveal_ride_total_ms: int, beats: list<array{id: string, act: string, start_ms: int, end_ms: int, motion_source: ?string}>} each beat with where it starts and ends in the edited film, the totals of the film and of its two halves, and the input of the clip of each assembly beat: the motion Three.js gives
     */
    private static function filmStoryTimeline(array $document): array
    {
        $startMs = 0;
        $designAssemblyMs = 0;
        $revealRideMs = 0;
        $beats = [];

        foreach ((array) ($document['data']['beats'] ?? []) as $beat) {
            $durationMs = (int) $beat['duration_ms'];
            $act = (string) $beat['act'];
            $endMs = $startMs + $durationMs;
            $beats[] = [
                'id' => (string) $beat['id'],
                'act' => $act,
                'start_ms' => $startMs,
                'end_ms' => $endMs,
                'motion_source' => $act === 'assembly' ? MotoContract::INPUT_VIDEO_3D : null,
            ];

            if (in_array($act, ['design', 'assembly'], true)) {
                $designAssemblyMs += $durationMs;
            } else {
                $revealRideMs += $durationMs;
            }

            $startMs = $endMs;
        }

        return [
            'version' => self::FILM_STORY_PROJECTION_VERSION,
            'hero_beat' => (string) ($document['data']['story']['hero_beat'] ?? ''),
            'total_duration_ms' => $startMs,
            'design_assembly_total_ms' => $designAssemblyMs,
            'reveal_ride_total_ms' => $revealRideMs,
            'beats' => $beats,
        ];
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return list<string> the names of the source motorcycle, its builder and its designers, as Phase 1 recorded them
     */
    private static function sourceNames(array $identity): array
    {
        $names = [];

        foreach (['name', 'builder', 'designers'] as $field) {
            foreach ((array) (is_array($identity[$field] ?? null) ? ($identity[$field]['value'] ?? null) : ($identity[$field] ?? null)) as $value) {
                if (is_string($value) && trim($value) !== '') {
                    $names[] = trim($value);
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array{set_id: string, design_stage_id: string}  $sheet
     * @return array{0: VideoPlanningStage, 1: array<string, mixed>, 2: string}
     */
    private function pinnedDesign(string $projectId, array $sheet): array
    {
        $design = $this->stage($projectId, $sheet['design_stage_id'], PlanningStageName::YACHT_DESIGN, 'bản thiết kế mà model sheet đã duyệt tham chiếu');
        $set = $this->stage($projectId, $sheet['set_id'], PlanningStageName::MODEL_SHEET, 'bộ model sheet đã duyệt');
        $rawSha256 = hash('sha256', (string) $design->raw_response);

        if (! hash_equals((string) ($set->input_json['design_raw_sha256'] ?? ''), $rawSha256)) {
            throw new RuntimeException('Phản hồi gốc của bản thiết kế không khớp sha256 mà bộ model sheet đã duyệt ghim — nguồn đã duyệt bị hỏng.');
        }

        $answer = MotoDesign::decodedRows((string) $design->raw_response, is_array($design->input_json) ? $design->input_json : []) ?? JsonAnswer::object((string) $design->raw_response);
        $data = $answer['data'] ?? null;

        if (! is_array($data) || ! is_array($data['motorcycle'] ?? null) || ! is_array($data['parts'] ?? null)) {
            throw new RuntimeException('Phản hồi gốc của bản thiết kế không có data.motorcycle và data.parts.');
        }

        return [$design, $data, $rawSha256];
    }

    private function stage(string $projectId, mixed $stageId, PlanningStageName $name, string $label): VideoPlanningStage
    {
        // The answer, input and output of the run are read; the request it was queued with is not.
        $stage = is_string($stageId) && $stageId !== '' ? $this->stages->findSucceededStageOfKind($projectId, $stageId, $name) : null;

        return $stage ?? throw new RuntimeException("Không tìm thấy {$label} đã chạy thành công cho dự án này.");
    }
}
