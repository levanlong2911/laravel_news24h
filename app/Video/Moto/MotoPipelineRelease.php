<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Models\VideoProject;
use App\Services\Admin\ClaudeWriterService;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Superyacht\Spec\ResolvedPhase;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

final class MotoPipelineRelease
{
    public const KEY = 'moto_pipeline_release';

    public const LEGACY = 'harley-custom-legacy-v1';

    public const CINEMATIC = 'moto-cinematic-3s-v1';

    public const CINEMATIC_V2 = 'moto-cinematic-3s-v2';

    public const CINEMATIC_V3 = 'moto-cinematic-3s-v3';

    /** @var string the release whose design always has the five fixed roles and whose script one character for each, in their order */
    public const CINEMATIC_V4 = 'moto-cinematic-3s-v4';

    /** @var string the release whose design prompt agrees with the refs policy of MotoDesignRefs: refs name only ids the answer defines, and no text holds an id */
    public const CINEMATIC_V5 = 'moto-cinematic-3s-v5';

    /** @var string the release whose design tells seven stages, each physical one with the checkpoints it passes through (moto-design-v3); every later step reads the states through MotoDesignStates */
    public const CINEMATIC_V7 = 'moto-cinematic-3s-v7';

    /** @var string the release that extends the seven-stage release with the set design dossier (moto-locations-v4): Phase 5 designs the set of each place once and each plate as a use of it, and the scene, shot and video prompt steps read that design; its DNA, design and script revisions are those of the release it extends */
    public const CINEMATIC_V8 = 'moto-cinematic-3s-v8';

    /** @var string the release that extends the set design release with staged scenes (MotoScenes 3.1.0): every scene states its pace and the emotion it opens and ends on, read from the theme, spine and emotional goal of the script and staged in the measured space of its place, and the shot step is handed both; every other revision is that of the release it extends */
    public const CINEMATIC_V9 = 'moto-cinematic-3s-v9';

    /** @var string the release that extends the staged-scene release with a DNA chosen among several directions and readable on film (its concept history also compares colour, motif placement and emotion, moto-dna-input-v3), a design at the density its DNA chose, a script whose amount of action is planned against the takes, a shot plan that gives each event the time it takes, and a keyframe prompt that states the camera azimuth; its policy and every other revision are those of the release it extends */
    public const CINEMATIC_V10 = 'moto-cinematic-3s-v10';

    /** @var string the release that extends the release of chosen directions with Phase 1, 2 and 3 answered through the API in the JSON Schema each phase links as api_output_template (Structured Outputs); the stored answers keep their formats and schemas, and its policy and every other revision are those of the release it extends */
    public const CINEMATIC_V11 = 'moto-cinematic-3s-v11';

    /** @var string the release that extends the Structured Outputs release with a Phase 3 that designs only the finished motorcycle and its three roles (moto-design-v4): one schema, MotoDesign 4.1.0 (revision 22; a run of revision 21 keeps the 4.0.0 it pinned), is sent to the API, checked by PHP and stored as the answer is; it has no build state or checkpoint, so the steps after Phase 3 do not run from its design yet; its policy and every other revision are those of the release it extends */
    public const CINEMATIC_V12 = 'moto-cinematic-3s-v12';

    /** @var string the release that extends the finished-motorcycle release with a Phase 4 that tells one 20-second film from that design (moto-script-v4, revision 21): design and assembly take 10000 ms, reveal and ride 10000 ms; PHP sends a film subject selected from the design and the style reference the release pins, and one schema, MotoScript 4.0.0, is sent to the API, checked by PHP and stored as the answer is; the steps after Phase 4 do not run from such a script yet; every other revision is that of the release it extends */
    public const CINEMATIC_V13 = 'moto-cinematic-3s-v13';

    /** @var string the release that extends the 20-second film release with a Phase 4 in two steps: Claude Haiku proposes three directions (phase-4-ideas revision 1, MotoScriptIdeas 1.0.0, stage script_ideas), then Claude Sonnet chooses one and writes the script (phase-4 revision 22, MotoScript 4.1.0, which names the chosen idea); both read the film subject, the execution constraints and the approved scripts of the same owner as story history; every other revision is that of the release it extends */
    public const CINEMATIC_V14 = 'moto-cinematic-3s-v14';

    /** @var string the key of the project metadata that keeps every change of release made to the project after it was pinned, oldest first */
    public const HISTORY_KEY = 'moto_pipeline_release_history';

    /** @var list<string> the releases of three-second takes made from references: every one runs the same eventful pipeline, each with its own catalogue of revisions and its own check policy */
    public const CINEMATIC_RELEASES = [self::CINEMATIC, self::CINEMATIC_V2, self::CINEMATIC_V3, self::CINEMATIC_V4, self::CINEMATIC_V5, self::CINEMATIC_V7, self::CINEMATIC_V8, self::CINEMATIC_V9, self::CINEMATIC_V10, self::CINEMATIC_V11, self::CINEMATIC_V12, self::CINEMATIC_V13, self::CINEMATIC_V14, self::CINEMATIC_V15, self::CINEMATIC_V16, self::CINEMATIC_V17, self::CINEMATIC_V18, self::CINEMATIC_V19, self::CINEMATIC_V20, self::CINEMATIC_V21, self::CINEMATIC_V22, self::CINEMATIC_V24, self::CINEMATIC_V25, self::CINEMATIC_V26, self::CINEMATIC_V27, self::CURRENT_DB, self::CURRENT_DB_CRUISER, self::CURRENT_DB_STORY_WORLD, self::CURRENT_DB_STORY_WORLD_V2, self::CURRENT_DB_STORY_WORLD_V3, self::CURRENT_DB_FILM_CONTINUOUS, self::CURRENT_DB_REFERENCE_VIDEO, self::CURRENT_DB_CAMERA_CHOREOGRAPHY, self::CURRENT_DB_ENVIRONMENT];

    /** @var string the release that extends the two-step release with a film of at most 20 seconds whose design and assembly take half of its actual length (script.film duration_mode maximum), Claude Haiku ideas revision 2 (MotoScriptIdeas 1.0.1) and Claude Sonnet script revision 23 (MotoScript 4.2.0); the answer formats and every other revision are those of the release it extends */
    public const CINEMATIC_V15 = 'moto-cinematic-3s-v15';

    /** @var string the release that extends the release of films of at most 20 seconds with a Phase 5 that reads the approved moto-script-v4 (phase-5 revision 9, moto-locations-input-v6): PHP sends selected fields of the script and nothing of the design, and one schema, MotoLocations 5.0.0 (moto-locations-v5), is sent to the API, checked by PHP and stored as the answer is; its backgrounds render under the shared reference of each place; every other revision is that of the release it extends */
    public const CINEMATIC_V16 = 'moto-cinematic-3s-v16';

    /** Phase 5 compact records; preserves v16's input, image workflow and all other phases. */
    public const CINEMATIC_V17 = 'moto-cinematic-3s-v17';

    /** @var string the release that extends the compact locations release with a Phase 6 that stages an approved moto-script-v4 (phase-6 revision 17, moto-scenes-input-v9): PHP sends selected fields of the script, of the design the script pinned and of the approved location text, the uses and the evidence index it builds and the operation catalog the release pins; one schema, MotoScenes 4.0.0 (moto-scenes-v4), is sent to the API, checked by PHP and stored as the answer is; every other revision is that of the release it extends */
    public const CINEMATIC_V18 = 'moto-cinematic-3s-v18';

    /** @var string the release that extends the film staging release with a Phase 6 sent the whole design the script pinned (phase-6 revision 19, moto-scenes-input-v10), one call whose staging is approved on its structure check with status ok; the answer format, its schema MotoScenes 4.0.0 and the operation catalog are those of the release it extends */
    public const CINEMATIC_V19 = 'moto-cinematic-3s-v19';

    /** @var string the release that extends the release of one staging call with a Phase 7 that plans the shots of an approved moto-scenes-v4 handoff (phase-7 revision 24, moto-shots-input-v15): PHP sends the film, story, beats, characters, the scene plan, the design fields a shot shows, the locations, the operation vocabulary and the evidence the scene run cited; one schema, MotoShots 4.0.0 (moto-shots-v4), is sent to the API, checked by PHP and stored as the answer is; every other revision is that of the release it extends */
    public const CINEMATIC_V20 = 'moto-cinematic-3s-v20';

    /** @var string the release that extends the film shot release with a Phase 7 answered as moto-shots-v5 (phase-7 revision 25, moto-shots-input-v16, MotoShots 5.0.0): the model schedules every use and action once on the film timeline and states where the film cuts and how each shot is filmed; PHP decodes the answer strictly, checks its schedule, converts it to the shot structure of moto-shots-v4 and hands on moto-shots-handoff-v1. The input drops the repeated evidence index and carries the policy and the source facts; every other phase is that of the release it extends */
    public const CINEMATIC_V21 = 'moto-cinematic-3s-v21';

    /** @var string the release that extends the release of one schedule with a Phase 7 answered as moto-shots-v6 (phase-7 revision 26, moto-shots-input-v17, MotoShots 6.0.0): the camera of every shot is typed — an opening camera in a stated frame of reference or on a rig, path segments and effects each with a technique of the camera catalog the release pins (moto-camera-catalog-v1), a direction, a path shape, a look mode, numeric parameters and references. PHP decodes the answer (moto-shots-compact-codec-v2), checks its schedule and its camera, converts it to moto-shots-canonical-v1 and hands on moto-shots-handoff-v2; every other phase is that of the release it extends */
    public const CINEMATIC_V22 = 'moto-cinematic-3s-v22';

    /** @var string the release that extends the typed camera release with a Phase 7 answered as moto-shots-v8 (phase-7 revision 29, moto-shots-input-v17, MotoShots 8.0.0): the camera choices stay typed enums and every other camera value is a string cell in a fixed order, so the schema the API compiles holds no union; PHP checks the answer by the whole pinned schema, reads its cells back to the typed camera of moto-shots-v6 (moto-shots-compact-codec-v4) under the camera catalog the release pins, checks its schedule and its camera, converts it to moto-shots-canonical-v1 and hands on moto-shots-handoff-v2; every other phase is that of the release it extends */
    public const CINEMATIC_V24 = 'moto-cinematic-3s-v24';

    /** @var string the release that extends the cellular shot release with a Phase 11 that cuts the transition continuous: the film policy of phase-11 revision 2 (MotoFilmPolicy 1.1.0, plans in MotoFilmPlan 1.2.0) joins it straight, and the edit policy of phase-11-edit revision 2 (MotoFilmEditPolicy 1.1.0) writes edit plans in MotoFilmEditPlan 1.1.0, whose segments may come in continuous; the shot opens on the layout and the state the shot before ends on, which is checked where the shots are made. Its policy, its design format and every other phase are those of the release it extends */
    public const CINEMATIC_V25 = 'moto-cinematic-3s-v25';

    /** @var string the release that adds MAGI-2 reference to video on the 3D motion reference input of Phase 10: phase-10 revision 26 (moto-clip-prompt-input-v13, MotoClipPlan 3.2.0) appended to the revisions CINEMATIC_V25 lists, the actions spec.clips and spec.clip_prompt that read them, and the policy of CINEMATIC_V25 with clip_prompt on the thirteenth input and sand:magi-2 offered for video_3d; every other phase, action and policy step is that of CINEMATIC_V25. A project that already ran Phase 10 moves to it only through PHASE10_MAGI_UPGRADES */
    public const CINEMATIC_V26 = 'moto-cinematic-3s-v26';

    /** @var string the release that sends the 3D motion reference video of Phase 10 to Omni as a reference video: phase-10 revision 27 (moto-clip-prompt-input-v13, MotoClipPlan 3.3.0) appended to the revisions CINEMATIC_V26 lists, the actions spec.clips and spec.clip_prompt that read them, and the policy of CINEMATIC_V26 whose offers for video_3d keep one way to send per model — Omni reference_video as reference_to_video, sand:magi-2 as it was; every other phase, action and policy step is that of CINEMATIC_V26. A project that already ran Phase 10 moves to it only through PHASE10_MAGI_UPGRADES */
    public const CINEMATIC_V27 = 'moto-cinematic-3s-v27';

    /** @var array<string, string> the only moves that change the Phase 10 revision of a project that already ran Phase 10: from the release a project pinned to the one release that adds a reference video model or way of sending to it. The move appends one revision to the catalogue of Phase 10 and changes no other phase, action or policy step than those of Phase 10, with no run of Phase 10 waiting or running (phase10UpgradeProblems()); earlier runs keep the contract each pinned, only new runs read the new one */
    public const PHASE10_MAGI_UPGRADES = [self::CINEMATIC_V25 => self::CINEMATIC_V26, self::CINEMATIC_V26 => self::CINEMATIC_V27];

    /** @var list<string> the policy steps and actions a Phase 10 upgrade may change */
    private const PHASE10_POLICY_STEPS = ['clip_prompt', 'clip_execution'];

    /** @var list<string> */
    private const PHASE10_ACTIONS = ['spec.clips', 'spec.clip_prompt'];

    /** @var string the release of new projects pinned to the published DB set of 2026-12-09: each of its 17 phases names its one revision by id and content hash, its actions and policy are written out in full, and it extends no release */
    public const CURRENT_DB = 'moto-current-db-20261209';

    /** @var string the release of the muscular cruiser direction: CURRENT_DB as it is, design_format, actions and policy included, with Phase 2 revision 8 and Phase 3 revision 23 pinned anew; it extends CURRENT_DB, and a project moves to it only through the controlled DNA restart (RESTART_DNA) */
    public const CURRENT_DB_CRUISER = 'moto-current-db-20261210-cruiser-v1';

    /** @var array<string, array{to: string, phases: list<string>}> the only moves the controlled DNA restart (video:moto-release --restart-dna) allows: from the release a project pinned, to the one release it may move to, and the phases whose pinned revision that move may change. Every other move keeps the policy of moveProblems() */
    public const RESTART_DNA = [
        self::CURRENT_DB => ['to' => self::CURRENT_DB_CRUISER, 'phases' => ['phase-2', 'phase-3']],
    ];

    /** @var string the release of the story world: CURRENT_DB_CRUISER as it is, with Phase 4 ideas revision 3 (MotoScriptIdeas 1.1.0), Phase 4 revision 24 (MotoScript 4.3.0) and Phase 5 revision 11 (MotoLocations 6.0.1) pinned anew, their three actions, and the script and locations policy that send the story context, the location history and story.world; it extends CURRENT_DB_CRUISER, and a project moves to it only through the controlled story restart (RESTART_STORY) */
    public const CURRENT_DB_STORY_WORLD = 'moto-current-db-20261210-story-world-v1';

    /** @var string the second edition of the story world: CURRENT_DB_STORY_WORLD as it is, policy and Phase 5 included, with Phase 4 ideas revision 4 (MotoScriptIdeas 1.1.1) and Phase 4 revision 25 (MotoScript 4.3.1) pinned anew and their two actions; both schemas change descriptions only. It extends CURRENT_DB_STORY_WORLD directly, so a project moves to it by the ordinary change of release (moveProblems()) */
    public const CURRENT_DB_STORY_WORLD_V2 = 'moto-current-db-20261210-story-world-v2';

    /** @var string the third edition of the story world: CURRENT_DB_STORY_WORLD_V2 as it is, its schemas, actions, policy and Phase 5 included, with Phase 4 ideas revision 5 and Phase 4 revision 26 pinned anew — each replaces the sentence that stated the creative freedom too narrowly. It extends CURRENT_DB_STORY_WORLD_V2 directly, so a project moves to it by the ordinary change of release (moveProblems()) */
    public const CURRENT_DB_STORY_WORLD_V3 = 'moto-current-db-20261210-story-world-v3';

    /** @var string the release of places with floor plans: CURRENT_DB_STORY_WORLD_V3 as it is, with Phase 5 revision 15 (MotoLocations 7.2.0) pinned anew, its action and the locations policy that send the frame of a background and read the answer as floor plans built in 3D and approved with the text. It extends CURRENT_DB_STORY_WORLD_V3 directly, so a project moves to it by the ordinary change of release (moveProblems()) — one that has chosen no location set yet */
    public const CURRENT_DB_ENVIRONMENT = 'moto-current-db-20261216-environment-v1';

    /** @var string the continuous transition on the story world: CURRENT_DB_STORY_WORLD_V3 as it is, its design format, policy and every other phase and action included, with phase-11 revision 2 and phase-11-edit revision 2 and the actions spec.film (MotoFilmPlan 1.2.0) and spec.film_edit (MotoFilmEditPlan 1.1.0) that read them pinned as CINEMATIC_V25 pins them. It extends CURRENT_DB_STORY_WORLD_V3 directly, so a project that never ran the film plan nor the edit plan moves to it by the ordinary change of release (moveProblems()) */
    public const CURRENT_DB_FILM_CONTINUOUS = 'moto-current-db-20261212-film-continuous-v1';

    /** @var string the 3D motion reference video on the continuous transition: CURRENT_DB_FILM_CONTINUOUS as it is, its design format, policy and every other phase and action included, with the Phase 10 of CINEMATIC_V27 — its catalogue of revisions up to revision 27, the actions spec.clips and spec.clip_prompt and the policy steps clip_prompt and clip_execution. It extends CURRENT_DB_FILM_CONTINUOUS directly, so a project that never ran Phase 10 moves to it by the ordinary change of release (moveProblems()) */
    public const CURRENT_DB_REFERENCE_VIDEO = 'moto-current-db-20261213-reference-video-v1';

    /** @var string the trial release of the directed camera: CURRENT_DB_REFERENCE_VIDEO as it is, its design format, policy, schemas and every other phase and action included, with phase-7 revision 31 listed beside revision 30 in the catalogue of Phase 7 — the same input format moto-shots-input-v17, answer format moto-shots-v8, schema MotoShots 8.0.0 and camera catalog. It extends CURRENT_DB_REFERENCE_VIDEO directly; no project is pinned to it by default, and a project that already ran Phase 7 keeps reading its plan by the contract that plan pinned (moveProblems()) */
    public const CURRENT_DB_CAMERA_CHOREOGRAPHY = 'moto-current-db-20261213-camera-choreography-v1';

    /** @var array<string, array{to: string, phases: list<string>, actions: list<string>, policy: list<string>}> the only moves the controlled story restart (video:moto-release --restart-story) allows: from the release a project pinned, to the one release it may move to, the phases whose pinned revision, the actions whose schema and the policy steps that move may change. Every other move keeps the policy of moveProblems() */
    public const RESTART_STORY = [
        self::CURRENT_DB_CRUISER => [
            'to' => self::CURRENT_DB_STORY_WORLD,
            'phases' => ['phase-4-ideas', 'phase-4', 'phase-5'],
            'actions' => ['spec.script_ideas', 'spec.script', 'spec.locations'],
            'policy' => ['script', 'locations'],
        ],
    ];

    /** @var string the key of a history entry written by the controlled story restart */
    public const RESTART_STORY_KEY = 'restart_story';

    /** @var string the key of a history entry that undid a controlled story restart */
    public const UNDO_RESTART_STORY_KEY = 'undo_restart_story';

    /**
     * @param  array<string, mixed>  $metadata  the metadata of a project
     * @return ?array{to: string, phases: list<string>, plan_hash: ?string} the controlled DNA restart the project is still under: the newest
     *                                                                       history entry that is none of the moves below is a DNA restart, and following the moves after it — each a
     *                                                                       story restart, its undo or an ordinary change that keeps every Phase 2 and Phase 3 pin (keepsRestartedPhases()),
     *                                                                       each from the release the move before it reached — leads to the release the project pins now; null otherwise.
     *                                                                       None of these moves changes a Phase 2 or Phase 3 pin, so each keeps a DNA restart in force
     */
    public static function activeRestart(array $metadata): ?array
    {
        $history = array_values(array_filter((array) ($metadata[self::HISTORY_KEY] ?? []), 'is_array'));
        $reached = $metadata[self::KEY] ?? null;

        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];

            if (! is_string($entry['to'] ?? null) || $entry['to'] !== $reached) {
                return null;
            }

            if (is_array($entry[self::RESTART_STORY_KEY] ?? null) || is_array($entry[self::UNDO_RESTART_STORY_KEY] ?? null) || self::keepsRestartedPhases($entry)) {
                $reached = $entry['from'] ?? null;

                continue;
            }

            $phases = $entry['restart_dna']['phases'] ?? null;

            if (! is_array($phases)) {
                return null;
            }

            return ['to' => $entry['to'], 'phases' => array_values(array_filter($phases, 'is_string')), 'plan_hash' => is_string($entry['restart_dna']['plan_hash'] ?? null) ? $entry['restart_dna']['plan_hash'] : null];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entry  one entry of the history of releases of a project
     * @return bool whether the entry is an ordinary change of release (record(): no restart or undo of one) to the direct successor
     *              of the release left, both declared and pinning the same revisions for every phase a controlled DNA restart may change: such a move, like a
     *              story restart, leaves the DNA restart before it in force. A release that does not write those phases out is
     *              never taken as keeping them
     */
    private static function keepsRestartedPhases(array $entry): bool
    {
        if (is_array($entry['restart_dna'] ?? null) || ! is_string($entry['from'] ?? null) || ! is_string($entry['to'] ?? null)) {
            return false;
        }

        $releases = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW.'.releases');

        // Only the move moveProblems() allows: to the direct successor of the release left.
        if (($releases[$entry['to']]['extends'] ?? null) !== $entry['from']) {
            return false;
        }

        foreach (array_unique(array_merge(...array_column(self::RESTART_DNA, 'phases'))) as $code) {
            $from = $releases[$entry['from']]['phases'][$code] ?? null;

            if ($from === null || $from != ($releases[$entry['to']]['phases'][$code] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $metadata  the metadata of a project
     * @return ?array{at: ?string, selections: array<string, mixed>} the script and background selections the newest controlled story restart of the project kept in its history entry, while no undo of a story restart came after it; null otherwise. The histories of Phase 4 read the version they name as the earlier version of this film, never as its selection
     */
    public static function keptStorySelections(array $metadata): ?array
    {
        $history = array_values(array_filter((array) ($metadata[self::HISTORY_KEY] ?? []), 'is_array'));

        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];

            if (is_array($entry[self::UNDO_RESTART_STORY_KEY] ?? null)) {
                return null;
            }

            if (is_array($entry[self::RESTART_STORY_KEY] ?? null)) {
                $selections = $entry[self::RESTART_STORY_KEY]['selections'] ?? null;

                return is_array($selections) ? ['at' => is_string($entry['at'] ?? null) ? $entry['at'] : null, 'selections' => $selections] : null;
            }
        }

        return null;
    }

    /**
     * @return ?array{version: string} the story context the release of the project sends to both steps of Phase 4 (policy script.story_context); null for a release that sends none
     *
     * @throws RuntimeException when the release declares a story context without a version
     */
    public static function storyContext(VideoProject $project): ?array
    {
        $declared = self::policy($project, 'script')['story_context'] ?? null;

        if ($declared === null) {
            return null;
        }

        if (! is_string($declared['version'] ?? null) || $declared['version'] === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai script.story_context không có version — không gọi model.');
        }

        return ['version' => $declared['version']];
    }

    /**
     * @return ?array{version: string, scope: string, limit: int, project_max_chars: int} the location history the release of the project sends to both steps of Phase 4 and, as the script pinned it, to Phase 5 (policy script.location_history); null for a release that sends none
     *
     * @throws RuntimeException when the release declares it without a version, with another scope than owner_workflow or without positive limits
     */
    public static function locationHistory(VideoProject $project): ?array
    {
        $declared = self::policy($project, 'script')['location_history'] ?? null;

        if ($declared === null) {
            return null;
        }

        if (! is_string($declared['version'] ?? null) || $declared['version'] === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai script.location_history không có version — không gọi model.');
        }

        if (($declared['scope'] ?? null) !== self::HISTORY_SCOPE_OWNER_WORKFLOW) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai script.location_history.scope '.json_encode($declared['scope'] ?? null).'; lịch sử bối cảnh chỉ đọc phạm vi '.self::HISTORY_SCOPE_OWNER_WORKFLOW.' — không gọi model.');
        }

        foreach (['limit', 'project_max_chars'] as $number) {
            if (! is_int($declared[$number] ?? null) || $declared[$number] < 1) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai script.location_history.{$number} không phải số nguyên dương — không gọi model.");
            }
        }

        return ['version' => $declared['version'], 'scope' => self::HISTORY_SCOPE_OWNER_WORKFLOW, 'limit' => $declared['limit'], 'project_max_chars' => $declared['project_max_chars']];
    }

    /** @var string the scope of the story history of a two-step script: the approved scripts of projects of the same owner in the same workflow; never the channel history */
    public const HISTORY_SCOPE_OWNER_WORKFLOW = 'owner_workflow';

    /** @var string the duration mode of a film with a longest length: the script chooses its length up to it, and each half takes its share of the actual length */
    public const DURATION_MODE_MAXIMUM = 'maximum';

    /** @return string the release the project pinned, the legacy release when it pinned none */
    public static function of(VideoProject $project): string
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        return is_string($pinned) && $pinned !== '' ? $pinned : self::LEGACY;
    }

    /** @var list<string> the fields of brief.direction the Phase 2 prompt of the cinematic release names; every one is sent as null, so the model decides it */
    public const DIRECTION_FIELDS = ['theme', 'form', 'materials', 'graphics', 'change_level', 'presentation'];

    public static function cinematic(VideoProject $project): bool
    {
        return in_array(self::of($project), self::CINEMATIC_RELEASES, true);
    }

    /**
     * @return bool whether the release of the project designs seven stages with checkpoints: its design_format, read from the pinned release alone like its policy, is moto-design-v3
     */
    public static function checkpointed(VideoProject $project): bool
    {
        return config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW.'.releases.'.self::of($project).'.design_format') === MotoContract::DESIGN_FORMAT_V3;
    }

    /**
     * @param  string  $step  the step whose check asks: script or shots
     * @return array<string, mixed> what the release of the project adds to the check policy of that step, pinned in the context of a run when the run is made; empty for a release that adds nothing, so a run made under it is checked as before
     */
    public static function policy(VideoProject $project, string $step): array
    {
        return (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW.'.releases.'.self::of($project).'.policy.'.$step, []);
    }

    /**
     * @param  string  $action  the action of the run, such as spec.design
     * @param  ResolvedPhase  $bundle  the contract the run is prepared under
     * @param  string  $model  the catalog key of the model the run is sent to
     * @return ?array{id: string, label: string, json_schema_id: string, sha256: string, content: string} the schema the phase links as api_output_template, when the release of the project, read from the pinned release alone like its policy, lists the action under structured_output; null when the release lists it not and the phase links none, so the run sends the prompt alone as before
     *
     * @throws RuntimeException when the release lists the action and the phase links no such schema, the phase links one the release does not list, or the model takes no JSON Schema: no model is called
     */
    public static function structuredOutput(VideoProject $project, string $action, ResolvedPhase $bundle, string $model): ?array
    {
        $declared = in_array($action, (array) (self::policy($project, 'structured_output')['actions'] ?? []), true);
        $schema = $bundle->apiOutputSchema();
        $phase = $bundle->manifest()['phase'];

        if (! $declared && $schema === null) {
            return null;
        }

        if ($schema === null) {
            throw new RuntimeException('Bản phát hành '.self::of($project)." khai {$action} trả qua API theo JSON Schema nhưng {$phase['code']} revision {$phase['revision']} chưa liên kết schema ".ResolvedPhase::API_OUTPUT_SLOT.' — chạy php artisan db:seed --class=AiPhaseSeeder trước, không gọi model.');
        }

        if (! $declared) {
            throw new RuntimeException("{$phase['code']} revision {$phase['revision']} liên kết schema API {$schema['label']} mà bản phát hành ".self::of($project)." không khai {$action} trả qua API — cấu hình và dữ liệu phát hành lệch nhau, không gọi model.");
        }

        if (! ClaudeWriterService::supportsStructuredOutput($model)) {
            throw new RuntimeException("Model {$model} không nhận JSON Schema qua API (Structured Outputs) mà bản phát hành ".self::of($project)." khai {$action} trả theo cách đó — không gọi model.");
        }

        return $schema;
    }

    /**
     * @return bool whether the release of the project plans its places as a location dossier (moto-locations-v3), read from the pinned release alone like its policy; a run keeps the format it was made with in its own context
     */
    public static function dossier(VideoProject $project): bool
    {
        return in_array(self::policy($project, 'locations')['format'] ?? null, [MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V4], true);
    }

    /**
     * @return bool whether the release of the project plans its places as a set design dossier (moto-locations-v4), read from the pinned release alone like its policy; such a release is also a dossier release, and a run keeps the format it was made with in its own context
     */
    public static function setDesign(VideoProject $project): bool
    {
        return (self::policy($project, 'locations')['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V4;
    }

    /**
     * @return bool whether the release of the project makes its locations from a script of moto-script-v4 (moto-locations-v5), read from the pinned release alone like its policy; a run keeps the format it was made with in its own context
     */
    public static function filmLocations(VideoProject $project): bool
    {
        return MotoContract::isFilmLocations(self::policy($project, 'locations')['format'] ?? null);
    }

    /**
     * @return bool whether the release of the project stages a script of moto-script-v4 (moto-scenes-v4), read from the pinned release alone like its policy; a run keeps the format it was made with in its own context
     */
    public static function filmScenes(VideoProject $project): bool
    {
        return (self::policy($project, 'scenes')['format'] ?? null) === MotoContract::SCENES_FORMAT_V4;
    }

    /**
     * @return bool whether the release of the project plans the shots of a moto-scenes-v4 handoff (moto-shots-v4), read from the pinned release alone like its policy; a run keeps the format it was made with in its own context
     */
    public static function filmShots(VideoProject $project): bool
    {
        return in_array(self::policy($project, 'shots')['format'] ?? null, [MotoContract::SHOTS_FORMAT_V4, MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true);
    }

    /**
     * @return bool whether the model answers the shot plan of the release as moto-shots-v5, uses and actions scheduled once, which PHP converts to the shot structure of moto-shots-v4; read from the pinned release alone, a run keeps the format it was made with in its own context
     */
    public static function compactShots(VideoProject $project): bool
    {
        return (self::policy($project, 'shots')['format'] ?? null) === MotoContract::SHOTS_FORMAT_V5;
    }

    /**
     * @return bool whether the model answers the shot plan of the release with a typed camera held to the camera catalog the release pins — moto-shots-v6, or moto-shots-v8 whose camera values are cells read back to the camera of moto-shots-v6 — and the shots are handed on as moto-shots-handoff-v2; read from the pinned release alone, a run keeps the format it was made with in its own context
     */
    public static function cameraShots(VideoProject $project): bool
    {
        return in_array(self::policy($project, 'shots')['format'] ?? null, [MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true);
    }

    /**
     * @return bool whether the model answers the shot plan of the release as moto-shots-v8, its camera values written as string cells; read from the pinned release alone, a run keeps the format it was made with in its own context
     */
    public static function cellShots(VideoProject $project): bool
    {
        return (self::policy($project, 'shots')['format'] ?? null) === MotoContract::SHOTS_FORMAT_V8;
    }

    /**
     * @param  array<string, mixed>  $pin  the pin a handoff keeps of its camera catalog (MotoCameraCatalog::pin())
     * @return ?array<string, mixed> the catalog that pin names, among the catalogs the releases of the workflow declare; null when none of them has the pinned content
     */
    public static function cameraCatalogOf(array $pin): ?array
    {
        foreach ((array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW.'.releases', []) as $release) {
            $file = $release['policy']['shots']['camera_catalog']['file'] ?? null;

            if (! is_string($file) || ! is_file(base_path($file))) {
                continue;
            }

            $content = json_decode((string) file_get_contents(base_path($file)), true);

            if (is_array($content) && MotoCameraCatalog::problems($content) === [] && MotoCameraCatalog::pin($content)['sha256'] === ($pin['sha256'] ?? null)) {
                return $content;
            }
        }

        return null;
    }

    /**
     * @return array{version: string, file: string, sha256: string, content: array<string, mixed>} the camera catalog the release pins for a moto-shots-v6 or moto-shots-v8 run, read from the file the release names and held to the hash it declares
     *
     * @throws RuntimeException when the release declares no camera catalog, its file is missing, its text does not match the pinned hash, it is not a JSON object of the declared version, or MotoCameraCatalog::problems() finds it is not a catalog this code reads: no run, no model call
     */
    public static function cameraCatalog(VideoProject $project): array
    {
        $catalog = (array) (self::policy($project, 'shots')['camera_catalog'] ?? []);
        $version = $catalog['version'] ?? null;
        $file = $catalog['file'] ?? null;
        $sha256 = $catalog['sha256'] ?? null;

        if (! is_string($version) || $version === '' || ! is_string($file) || $file === '' || ! is_string($sha256) || $sha256 === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' không khai catalog camera (version, file, sha256) cho kế hoạch shot '.(string) (self::policy($project, 'shots')['format'] ?? MotoContract::SHOTS_FORMAT_V6).' — không gọi model.');
        }

        $path = base_path($file);
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false) {
            throw new RuntimeException("Không đọc được catalog camera {$version} ở {$file} — không gọi model.");
        }

        $text = str_replace("\r\n", "\n", $text);

        if (! hash_equals($sha256, hash('sha256', $text))) {
            throw new RuntimeException("Catalog camera {$version} ở {$file} không khớp sha256 bản phát hành ghim — không gọi model.");
        }

        $content = json_decode($text, true);

        if (! is_array($content) || array_is_list($content) || ($content['version'] ?? null) !== $version) {
            throw new RuntimeException("Catalog camera ở {$file} không phải object JSON phiên bản {$version} — không gọi model.");
        }

        if (($problems = MotoCameraCatalog::problems($content)) !== []) {
            throw new RuntimeException("Catalog camera {$version} ở {$file} không đọc được: ".implode('; ', $problems).' — không gọi model.');
        }

        return ['version' => $version, 'file' => $file, 'sha256' => $sha256, 'content' => $content];
    }

    /**
     * @return string the input of a moto-scenes-v4 run the release of the project names (policy scenes.input_format), moto-scenes-input-v9 for a release that names none
     *
     * @throws RuntimeException when the release names an input MotoSceneFilmInput does not build: no run, no model call
     */
    public static function sceneInputFormat(VideoProject $project): string
    {
        $format = self::policy($project, 'scenes')['input_format'] ?? MotoContract::SCENES_INPUT_V9;

        if (! in_array($format, MotoSceneFilmInput::INPUT_FORMATS, true)) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai đầu vào dàn dựng '.json_encode($format).' mà code không dựng — không gọi model.');
        }

        return $format;
    }

    /**
     * @return array{version: string, file: string, sha256: string, content: array<string, mixed>} the operation catalog the release pins for a moto-scenes-v4 run, read from the file the release names and held to the hash it declares
     *
     * @throws RuntimeException when the release declares no operation catalog, its file is missing, its text does not match the pinned hash, it is not a JSON object or its version is not the one declared: no run, no model call
     */
    public static function sceneOperations(VideoProject $project): array
    {
        $catalog = (array) (self::policy($project, 'scenes')['operations'] ?? []);
        $version = $catalog['version'] ?? null;
        $file = $catalog['file'] ?? null;
        $sha256 = $catalog['sha256'] ?? null;

        if (! is_string($version) || $version === '' || ! is_string($file) || $file === '' || ! is_string($sha256) || $sha256 === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' không khai catalog operation (version, file, sha256) cho dàn dựng '.MotoContract::SCENES_FORMAT_V4.' — không gọi model.');
        }

        $path = base_path($file);
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false) {
            throw new RuntimeException("Không đọc được catalog operation {$version} ở {$file} — không gọi model.");
        }

        $text = str_replace("\r\n", "\n", $text);

        if (! hash_equals($sha256, hash('sha256', $text))) {
            throw new RuntimeException("Catalog operation {$version} ở {$file} không khớp sha256 bản phát hành ghim — không gọi model.");
        }

        $content = json_decode($text, true);

        if (! is_array($content) || array_is_list($content) || ($content['version'] ?? null) !== $version) {
            throw new RuntimeException("Catalog operation ở {$file} không phải object JSON phiên bản {$version} — không gọi model.");
        }

        return ['version' => $version, 'file' => $file, 'sha256' => $sha256, 'content' => $content];
    }

    /**
     * @return ?array{body_duration_ms: int, shot_duration_ms: int, shots_max: int, events_max: int, shot_events_max: int, shot_people_max: int} the limits the release of the project sets for its film — the length of its main part after the edit, the source shots it is filmed in, the events of its script, and the events and people one shot shows — each read from the one place the release declares it; null for a release that sets none, so a run made under it is prepared and checked as before
     *
     * @throws RuntimeException when the release declares film limits without one of them as a positive whole number
     */
    public static function filmLimits(VideoProject $project): ?array
    {
        $film = self::policy($project, 'film');

        if ($film === []) {
            return null;
        }

        $limits = [
            'body_duration_ms' => $film['body_duration_ms'] ?? null,
            'shot_duration_ms' => MotoContract::SHOT_MS,
            'shots_max' => self::policy($project, 'shots')['shot_budget']['max'] ?? null,
            'events_max' => $film['script_events_max'] ?? null,
            'shot_events_max' => $film['shot_events_max'] ?? null,
            'shot_people_max' => $film['shot_people_max'] ?? null,
        ];

        foreach ($limits as $name => $value) {
            if (! is_int($value) || $value < 1) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai giới hạn phim nhưng {$name} không phải số nguyên dương — không gọi model.");
            }
        }

        return $limits;
    }

    /**
     * @return ?array{total_duration_ms: int, design_assembly_duration_ms: int, reveal_ride_duration_ms: int}|array{duration_mode: string, max_total_duration_ms: int, design_assembly_share_percent: int, reveal_ride_share_percent: int} the film whose script is moto-script-v4, read from the one place the release declares it (policy script.film): the fixed edited length and its two halves, design with assembly and reveal with ride; or, for a release that declares duration_mode maximum, the longest edited length and the share of each half in the actual length; null for a release whose script is of another format, so its runs are prepared and checked as before
     *
     * @throws RuntimeException when the release declares moto-script-v4 without each length as a positive whole number, with halves that do not add up to the whole film, with a duration_mode other than maximum, or with shares that are not positive whole numbers adding up to 100
     */
    public static function storyFilm(VideoProject $project): ?array
    {
        $script = self::policy($project, 'script');

        if (($script['format'] ?? null) !== MotoContract::SCRIPT_FORMAT_V4) {
            return null;
        }

        $film = (array) ($script['film'] ?? []);

        if (array_key_exists('duration_mode', $film)) {
            return self::maximumFilm($project, $film);
        }

        $lengths = [
            'total_duration_ms' => $film['total_duration_ms'] ?? null,
            'design_assembly_duration_ms' => $film['design_assembly_duration_ms'] ?? null,
            'reveal_ride_duration_ms' => $film['reveal_ride_duration_ms'] ?? null,
        ];

        foreach ($lengths as $name => $value) {
            if (! is_int($value) || $value < 1) {
                throw new RuntimeException('Bản phát hành '.self::of($project).' khai kịch bản '.MotoContract::SCRIPT_FORMAT_V4." nhưng {$name} không phải số nguyên dương — không gọi model.");
            }
        }

        if ($lengths['design_assembly_duration_ms'] + $lengths['reveal_ride_duration_ms'] !== $lengths['total_duration_ms']) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai hai nửa phim '.$lengths['design_assembly_duration_ms'].' ms và '.$lengths['reveal_ride_duration_ms'].' ms không cộng đúng '.$lengths['total_duration_ms'].' ms — không gọi model.');
        }

        return $lengths;
    }

    /**
     * @param  array<string, mixed>  $film  policy script.film of a release that declares duration_mode
     * @return array{duration_mode: string, max_total_duration_ms: int, design_assembly_share_percent: int, reveal_ride_share_percent: int}
     *
     * @throws RuntimeException when the mode is not maximum, the longest length is not a positive whole number, or the shares are not positive whole numbers adding up to 100: the run is refused, never checked by another rule
     */
    private static function maximumFilm(VideoProject $project, array $film): array
    {
        if ($film['duration_mode'] !== self::DURATION_MODE_MAXIMUM) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai script.film.duration_mode '.json_encode($film['duration_mode']).'; chỉ hỗ trợ '.self::DURATION_MODE_MAXIMUM.' — không gọi model.');
        }

        $policy = [
            'duration_mode' => self::DURATION_MODE_MAXIMUM,
            'max_total_duration_ms' => $film['max_total_duration_ms'] ?? null,
            'design_assembly_share_percent' => $film['design_assembly_share_percent'] ?? null,
            'reveal_ride_share_percent' => $film['reveal_ride_share_percent'] ?? null,
        ];

        foreach (['max_total_duration_ms', 'design_assembly_share_percent', 'reveal_ride_share_percent'] as $name) {
            if (! is_int($policy[$name]) || $policy[$name] < 1) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai script.film.{$name} không phải số nguyên dương — không gọi model.");
            }
        }

        if ($policy['design_assembly_share_percent'] + $policy['reveal_ride_share_percent'] !== 100) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai tỷ lệ hai nửa phim '.$policy['design_assembly_share_percent'].'% và '.$policy['reveal_ride_share_percent'].'% không cộng đúng 100% — không gọi model.');
        }

        return $policy;
    }

    /**
     * @return array{version: string, sha256: string, content: array<string, mixed>} the style reference the release pins for a moto-script-v4 run: principles of cinematic product presentation, read from the file the release names and held to the hash it declares
     *
     * @throws RuntimeException when the release declares no style reference, its file is missing, its text does not match the pinned hash or is not a JSON object
     */
    public static function storyStyleReference(VideoProject $project): array
    {
        $reference = (array) (self::policy($project, 'script')['style_reference'] ?? []);
        $version = $reference['version'] ?? null;
        $file = $reference['file'] ?? null;
        $sha256 = $reference['sha256'] ?? null;

        if (! is_string($version) || $version === '' || ! is_string($file) || $file === '' || ! is_string($sha256) || $sha256 === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' không khai style_reference (version, file, sha256) cho kịch bản '.MotoContract::SCRIPT_FORMAT_V4.' — không gọi model.');
        }

        $path = base_path($file);
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false) {
            throw new RuntimeException("Không đọc được style reference {$version} ở {$file} — không gọi model.");
        }

        $text = str_replace("\r\n", "\n", $text);

        if (! hash_equals($sha256, hash('sha256', $text))) {
            throw new RuntimeException("Style reference {$version} ở {$file} không khớp sha256 bản phát hành ghim — không gọi model.");
        }

        $content = json_decode($text, true);

        if (! is_array($content) || array_is_list($content)) {
            throw new RuntimeException("Style reference {$version} ở {$file} không phải object JSON — không gọi model.");
        }

        return ['version' => $version, 'sha256' => $sha256, 'content' => $content];
    }

    /**
     * @return ?array{ideas: array{model: string, effort: ?string, max_tokens: int, timeout_seconds: int, estimate_output_tokens: int, word_budget: ?array{min: int, max: int}}, writer: array{model: string, effort: ?string, max_tokens: int, timeout_seconds: int, estimate_output_tokens: int}} the two calls of a release whose Phase 4 runs in two steps (policy script.ideas and script.writer): the model that proposes the ideas and the model that chooses one and writes the script, each with its effort, output ceiling, timeout and the output the estimate counts on; null for a release whose Phase 4 is one call
     *
     * @throws RuntimeException when the release declares one step without the other, a model the catalog does not have, or a number that is not a positive whole number
     */
    public static function scriptSteps(VideoProject $project): ?array
    {
        $script = self::policy($project, 'script');

        if (! isset($script['ideas']) && ! isset($script['writer'])) {
            return null;
        }

        $steps = [];

        foreach (['ideas', 'writer'] as $step) {
            $declared = $script[$step] ?? null;

            if (! is_array($declared)) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai Phase 4 hai bước nhưng thiếu script.{$step} — không gọi model.");
            }

            $model = $declared['model'] ?? null;

            if (! is_string($model) || ! ClaudeWriterService::supports($model)) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai script.{$step}.model ".json_encode($model).' không có trong ClaudeWriterService::MODEL_CATALOG — không gọi model.');
            }

            $effort = $declared['effort'] ?? null;

            if ($effort !== null && ! is_string($effort)) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai script.{$step}.effort không phải chuỗi hay null — không gọi model.");
            }

            $settings = ['model' => $model, 'effort' => $effort];

            foreach (['max_tokens', 'timeout_seconds', 'estimate_output_tokens'] as $number) {
                $value = $declared[$number] ?? null;

                if (! is_int($value) || $value < 1) {
                    throw new RuntimeException('Bản phát hành '.self::of($project)." khai script.{$step}.{$number} không phải số nguyên dương — không gọi model.");
                }

                $settings[$number] = $value;
            }

            $steps[$step] = $settings;
        }

        $steps['ideas']['word_budget'] = self::wordBudget($project, $script['ideas']['word_budget'] ?? null);

        return $steps;
    }

    /**
     * @param  mixed  $declared  policy script.ideas.word_budget
     * @return ?array{min: int, max: int} the words the text of one idea is written in, which the check of the ideas warns about and never holds an idea back for; null for a release that declares none
     *
     * @throws RuntimeException when the release declares a budget whose bounds are not positive whole numbers with min not above max
     */
    private static function wordBudget(VideoProject $project, mixed $declared): ?array
    {
        if ($declared === null) {
            return null;
        }

        $min = is_array($declared) ? ($declared['min'] ?? null) : null;
        $max = is_array($declared) ? ($declared['max'] ?? null) : null;

        if (! is_int($min) || ! is_int($max) || $min < 1 || $max < $min) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai script.ideas.word_budget không phải {min, max} nguyên dương với min ≤ max — không gọi model.');
        }

        return ['min' => $min, 'max' => $max];
    }

    /**
     * @return array{version: string, sha256: string, behavior_catalog: array{version: string, sha256: string}, content: array{assembly: string, supported_actions: list<array{id: string, actors: list<string>}>, limited: list<string>, camera: string, frame: string}} what the production of a two-step script can show, as both steps read it: the statements the release declares (policy script.execution_constraints) and, as the actions it can animate, every behavior of the 3D behavior catalog this code holds; its hash and the catalog pin are kept with each run
     *
     * @throws RuntimeException when the release declares no version or one of the statements is missing
     */
    public static function scriptExecutionConstraints(VideoProject $project): array
    {
        $declared = (array) (self::policy($project, 'script')['execution_constraints'] ?? []);
        $version = $declared['version'] ?? null;

        if (! is_string($version) || $version === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' không khai script.execution_constraints.version — không gọi model.');
        }

        foreach (['assembly', 'camera', 'frame'] as $statement) {
            if (! is_string($declared[$statement] ?? null) || trim($declared[$statement]) === '') {
                throw new RuntimeException('Bản phát hành '.self::of($project)." không khai script.execution_constraints.{$statement} — không gọi model.");
            }
        }

        $limited = $declared['limited'] ?? null;

        if (! is_array($limited) || ! array_is_list($limited) || $limited === [] || array_filter($limited, static fn (mixed $line): bool => ! is_string($line) || trim($line) === '') !== []) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' không khai script.execution_constraints.limited thành danh sách câu — không gọi model.');
        }

        $supportedActions = [];

        foreach (Moto3DBehaviorCatalog::ids() as $behaviorId) {
            $supportedActions[] = [
                'id' => $behaviorId,
                'actors' => array_values(array_map('strval', (array) (Moto3DBehaviorCatalog::behavior($behaviorId)['actor_kinds'] ?? []))),
            ];
        }

        $content = [
            'assembly' => $declared['assembly'],
            'supported_actions' => $supportedActions,
            'limited' => $limited,
            'camera' => $declared['camera'],
            'frame' => $declared['frame'],
        ];

        return [
            'version' => $version,
            'sha256' => CanonicalJson::hash($content),
            'behavior_catalog' => Moto3DBehaviorCatalog::pin(),
            'content' => $content,
        ];
    }

    /**
     * @return array{version: string, scope: string, limit: int, text_max_chars: int} how a two-step script reads its story history (policy script.history): the version of the extraction, the scope, the most projects it reads and the longest text it keeps of one field
     *
     * @throws RuntimeException when the release declares another scope than owner_workflow, or a limit that is not a positive whole number
     */
    public static function scriptHistory(VideoProject $project): array
    {
        $declared = (array) (self::policy($project, 'script')['history'] ?? []);
        $version = $declared['version'] ?? null;

        if (! is_string($version) || $version === '') {
            throw new RuntimeException('Bản phát hành '.self::of($project).' không khai script.history.version — không gọi model.');
        }

        if (($declared['scope'] ?? null) !== self::HISTORY_SCOPE_OWNER_WORKFLOW) {
            throw new RuntimeException('Bản phát hành '.self::of($project).' khai script.history.scope '.json_encode($declared['scope'] ?? null).'; Phase 4 hai bước chỉ đọc lịch sử '.self::HISTORY_SCOPE_OWNER_WORKFLOW.' — không gọi model.');
        }

        foreach (['limit', 'text_max_chars'] as $number) {
            if (! is_int($declared[$number] ?? null) || $declared[$number] < 1) {
                throw new RuntimeException('Bản phát hành '.self::of($project)." khai script.history.{$number} không phải số nguyên dương — không gọi model.");
            }
        }

        return ['version' => $version, 'scope' => self::HISTORY_SCOPE_OWNER_WORKFLOW, 'limit' => $declared['limit'], 'text_max_chars' => $declared['text_max_chars']];
    }

    /**
     * A project that pinned no release is one that existed before releases were pinned at creation (VideoProjectRepository
     * pins every new moto project with default_release): it keeps the release of the policy it was opened under,
     * unpinned_release, never the default of new projects.
     *
     * @param  bool|\Closure(): bool  $hasRuns  whether the project already ran Phase 2 under no pinned release; a closure is asked only when the project pinned none
     * @return string the release the project keeps: the one it pinned, the legacy release when it already ran, otherwise the configured release of existing unpinned projects. Reads only, nothing is stored
     *
     * @throws RuntimeException when that release is not declared
     */
    public static function chosen(VideoProject $project, bool|\Closure $hasRuns): string
    {
        return self::choose($project, $hasRuns, 'unpinned_release');
    }

    /**
     * @param  bool  $hasRuns  whether the project already ran Phase 2 under no pinned release
     * @return string the release of a project being created, stored with it when it pinned none: default_release, the release of new projects; the caller holds the project as it is stored now, since every other key of its metadata is written back from this copy
     *
     * @throws RuntimeException when the configured release of new projects is not declared
     */
    public static function pin(VideoProject $project, bool $hasRuns): string
    {
        $release = self::choose($project, $hasRuns, 'default_release');
        self::keep($project, $release);

        return $release;
    }

    /**
     * @param  string  $key  the workflow key naming the release of a project that pinned none: default_release for a project being created, unpinned_release for one that already exists
     *
     * @throws RuntimeException when the release is not declared
     */
    private static function choose(VideoProject $project, bool|\Closure $hasRuns, string $key): string
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        if (is_string($pinned) && $pinned !== '') {
            return $pinned;
        }

        $workflow = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW);
        $release = ($hasRuns instanceof \Closure ? $hasRuns() : $hasRuns) ? self::LEGACY : (string) ($workflow[$key] ?? self::LEGACY);

        if (! isset($workflow['releases'][$release])) {
            throw new RuntimeException("Release {$release} chưa được khai trong cấu hình moto — không ghim, không gọi model.");
        }

        return $release;
    }

    /**
     * @param  string  $release  what chosen() gave for this project
     * @return ?array<string, mixed> the whole metadata of a project that pinned no release, with that release kept; null for a project that pinned one, which is not written. Writes nothing: the caller stores it
     */
    public static function withRelease(VideoProject $project, string $release): ?array
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        return ! is_string($pinned) || $pinned === '' ? [...(array) $project->metadata_json, self::KEY => $release] : null;
    }

    /** the release is stored with a project that pinned none; called by pin() from the repository that creates a project */
    private static function keep(VideoProject $project, string $release): void
    {
        if (($metadata = self::withRelease($project, $release)) !== null) {
            $project->forceFill(['metadata_json' => $metadata])->save();
        }
    }

    /**
     * @param  bool  $hasRuns  whether the project already ran Phase 2
     * @return ?string the release a project opened before the current default keeps when it pinned none: the legacy release when it already ran, otherwise the release new projects took before; null for a project that pinned one
     */
    public static function inherited(VideoProject $project, bool $hasRuns): ?string
    {
        $pinned = $project->metadata_json[self::KEY] ?? null;

        if (is_string($pinned) && $pinned !== '') {
            return null;
        }

        $workflow = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW);

        return $hasRuns ? self::LEGACY : (string) ($workflow['previous_default_release'] ?? self::LEGACY);
    }

    /** @var array<string, array{stage: string, selection: ?string}> the steps a change of release may move: the phase whose revision the new release replaces, the planning stage of its runs and the project metadata key of its selection; the design has no selection of its own, its approval with the model sheet is what holds it. A set of locations is in use from the moment its text is approved, which the selection of backgrounds records: a project whose runs of locations were never put in use moves, its earlier runs stay as history and are read under the contract each pinned */
    private const MOVABLE = [
        'phase-3' => ['stage' => 'yacht_design', 'selection' => null],
        'phase-4' => ['stage' => 'script', 'selection' => 'script_selection'],
        'phase-4-ideas' => ['stage' => 'script_ideas', 'selection' => 'script_selection'],
        'phase-5' => ['stage' => 'locations', 'selection' => 'backgrounds_selection'],
        'phase-6' => ['stage' => 'scenes', 'selection' => 'scenes_selection'],
        'phase-7' => ['stage' => 'shots', 'selection' => 'shots_selection'],
    ];

    /** @var list<string> the movable phases whose stored runs are read again by the contract each run pinned, never by the release the project has now: the plan the project selected stays readable and selected after the move, so its selection does not hold the project back; a run waiting or running still does */
    private const READ_BY_PINNED_CONTRACT = ['phase-7'];

    /** @var array<string, list<string>> the phases a change of release moves only for a project that never ran them, with the planning stages their runs are kept in: a run of any status, waiting, running, failed or finished, holds the phase */
    private const UNSTARTED = [
        'phase-1' => ['inspiration'],
        'phase-2' => ['design_dna'],
        'phase-8' => ['reference_review'],
        'phase-9' => ['keyframe_prompt'],
        'phase-10' => ['clip_plan', 'clip_prompt'],
        'phase-11' => ['film_plan'],
        'phase-11-edit' => ['film_edit_plan'],
    ];

    /** @return list<string> the planning stages whose runs keep a project from moving while one waits or runs: those of the movable phases, and those of Phase 10, which a Phase 10 upgrade (PHASE10_MAGI_UPGRADES) moves only with none of them waiting or running */
    public static function movableStages(): array
    {
        return array_values(array_unique([...array_column(self::MOVABLE, 'stage'), ...self::UNSTARTED['phase-10']]));
    }

    /**
     * @param  string  $to  the release the project moves to
     * @param  array<string, ?array<string, mixed>>  $rulesNow  for every phase of the workflow, the catalogue rule of the release the project has
     * @param  array<string, ?array<string, mixed>>  $rulesNext  the same for the release it moves to
     * @param  list<string>  $busy  the planning stages of the project with a run waiting or running
     * @param  bool  $designApproved  the design of the project was approved with its model sheet, read under the project lock
     * @param  ?list<string>  $ran  the planning stages the project has any run of, read under the project lock; null when the caller did not read them, and then a phase other than design, locations, scenes and shots never moves
     * @return list<string> why the project cannot move: it pinned no release, the release is not declared or does not extend the one it has, it replaces a phase other than design, locations, scenes and shots that the project already ran (or whose stages this code does not know), or a step it replaces is held — a design approved with its model sheet, a selection (for locations, a set whose text was approved or whose plates are in use) — or has a run in progress
     */
    public static function moveProblems(VideoProject $project, string $to, array $rulesNow, array $rulesNext, array $busy, bool $designApproved = false, ?array $ran = null): array
    {
        $workflow = (array) config('video.superyacht.contracts.workflows.'.MotoContract::WORKFLOW);
        $pinned = $project->metadata_json[self::KEY] ?? null;

        if (! is_string($pinned) || $pinned === '') {
            return ['Dự án chưa ghim bản phát hành nào — ghim trước rồi mới chuyển.'];
        }

        if (! isset($workflow['releases'][$to])) {
            return ["Bản phát hành {$to} chưa được khai trong cấu hình moto."];
        }

        if (($workflow['releases'][$to]['extends'] ?? null) !== $pinned) {
            return ["{$to} không mở rộng trực tiếp {$pinned} — chỉ chuyển sang bản kế tiếp của bản dự án đang ghim."];
        }

        if ((self::PHASE10_MAGI_UPGRADES[$pinned] ?? null) === $to) {
            return self::phase10UpgradeProblems($workflow, $pinned, $to, $rulesNow, $rulesNext, $busy);
        }

        $problems = [];

        foreach (array_keys($rulesNow + $rulesNext) as $code) {
            if (($rulesNow[$code] ?? null) == ($rulesNext[$code] ?? null)) {
                continue;
            }

            $step = self::MOVABLE[$code] ?? null;

            if ($step === null) {
                $held = $ran === null || ! isset(self::UNSTARTED[$code]) ? null : array_values(array_intersect(self::UNSTARTED[$code], $ran));

                if ($held === null) {
                    $problems[] = "{$to} đổi revision của {$code} — nguồn đã có của dự án ở bước này sẽ không còn khớp; lệnh này chỉ chuyển Design, Locations, Scene và Shot.";
                } elseif ($held !== []) {
                    $problems[] = "{$to} đổi revision của {$code} và dự án đã có lượt ".implode(', ', $held).' ở bước này — nguồn đã có sẽ không còn khớp; bước này chỉ chuyển khi dự án chưa chạy nó.';
                }
            } elseif ($step['selection'] === null && $designApproved) {
                $problems[] = 'Bản thiết kế của dự án đã duyệt cùng model sheet — các bước sau đã dựng trên nó, không chuyển sang revision Design khác.';
            } elseif ($step['selection'] !== null && ! in_array($code, self::READ_BY_PINNED_CONTRACT, true) && is_array($project->metadata_json[$step['selection']] ?? null)) {
                $problems[] = "Dự án đang chọn một bản {$step['stage']} — chuyển bản phát hành sẽ làm bản đó không dùng được.";
            } elseif (in_array($step['stage'], $busy, true)) {
                $problems[] = "Đang có lượt {$step['stage']} chờ hoặc đang chạy.";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $workflow  the moto workflow of config
     * @param  array<string, ?array<string, mixed>>  $rulesNow  for every phase, the catalogue rule of the release the project has
     * @param  array<string, ?array<string, mixed>>  $rulesNext  the same for the release of the upgrade
     * @param  list<string>  $busy  the planning stages of the project with a run waiting or running
     * @return list<string> why the Phase 10 upgrade of PHASE10_MAGI_UPGRADES cannot be made: a phase other than Phase 10 changes its rule; the catalogue of Phase 10 does not keep every revision it listed, in order, with exactly one appended; the release declares another design format, a phase or an action other than those of Phase 10, or a policy step other than clip_prompt and clip_execution changes; or a run of Phase 10 waits or runs. A run Phase 10 already made never holds it: it keeps the contract it pinned
     */
    private static function phase10UpgradeProblems(array $workflow, string $from, string $to, array $rulesNow, array $rulesNext, array $busy): array
    {
        $problems = [];
        $changed = array_values(array_filter(array_keys($rulesNow + $rulesNext), static fn (string $code): bool => ($rulesNow[$code] ?? null) != ($rulesNext[$code] ?? null)));
        $others = array_values(array_diff($changed, ['phase-10']));
        $listed = array_values((array) ($rulesNow['phase-10']['revisions'] ?? []));
        $next = array_values((array) ($rulesNext['phase-10']['revisions'] ?? []));
        $releaseNow = (array) $workflow['releases'][$from];
        $releaseNext = (array) $workflow['releases'][$to];
        $policyNow = $releaseNow['policy'] ?? null;
        $policyNext = $releaseNext['policy'] ?? null;
        $outside = static fn (array $policy): array => array_diff_key($policy, array_flip(self::PHASE10_POLICY_STEPS));
        $running = array_values(array_intersect(self::UNSTARTED['phase-10'], $busy));

        if ($others !== []) {
            $problems[] = "{$to} đổi revision của ".implode(', ', $others).' — nâng Phase 10 chỉ được khi mọi phase khác giữ nguyên hợp đồng.';
        }

        if ($listed === [] || count($next) !== count($listed) + 1 || array_slice($next, 0, count($listed)) !== $listed) {
            $problems[] = "{$to} không giữ nguyên danh mục revision Phase 10 của {$from} rồi thêm đúng một revision — không nâng.";
        }

        if (array_diff(array_keys((array) ($releaseNext['phases'] ?? [])), ['phase-10']) !== [] || array_diff(array_keys((array) ($releaseNext['actions'] ?? [])), self::PHASE10_ACTIONS) !== []
            || ($releaseNext['design_format'] ?? null) !== ($releaseNow['design_format'] ?? null)) {
            $problems[] = "{$to} khai phase, action hoặc định dạng thiết kế ngoài Phase 10 — nâng Phase 10 không đổi bước nào khác.";
        }

        if (! is_array($policyNow) || ! is_array($policyNext) || $outside($policyNow) != $outside($policyNext)) {
            $problems[] = "Chính sách của {$to} khác {$from} ở bước ngoài ".implode(', ', self::PHASE10_POLICY_STEPS).' — không nâng.';
        }

        if ($running !== []) {
            $problems[] = 'Đang có lượt '.implode(', ', $running).' chờ hoặc đang chạy — chờ lượt Phase 10 xong rồi mới nâng.';
        }

        return $problems;
    }

    /**
     * @param  string  $to  the release the project keeps from now on
     * @param  string  $reason  why
     * @param  ?string  $actor  who decided
     * @return array{from: ?string, to: string, reason: string, actor: ?string, at: string} the change, stored with the project after the changes it had before; the caller checked moveProblems() or inherited() first
     */
    public static function record(VideoProject $project, string $to, string $reason, ?string $actor): array
    {
        $metadata = (array) $project->metadata_json;
        $pinned = $metadata[self::KEY] ?? null;
        $change = ['from' => is_string($pinned) && $pinned !== '' ? $pinned : null, 'to' => $to, 'reason' => $reason, 'actor' => $actor, 'at' => now()->toIso8601String(), 'selection_snapshot' => ['shots' => $metadata['shots_selection'] ?? null]];
        $project->forceFill(['metadata_json' => [...$metadata, self::KEY => $to, self::HISTORY_KEY => [...array_values((array) ($metadata[self::HISTORY_KEY] ?? [])), $change]]])->save();

        return $change;
    }
}
