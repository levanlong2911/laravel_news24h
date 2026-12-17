<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Services\Video\StageAnswerRejected;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use App\Video\Schema\JsonStructureSchema;
use App\Video\Schema\JsonStructureSchemaException;
use Opis\JsonSchema\Exceptions\SchemaException;

final class MotoContract
{
    public const WORKFLOW = 'harley_custom_v1';

    public const ARTICLE_INPUT = 'phase1-article-v1';

    public const EVIDENCE_FORMAT = 'moto-evidence-v1';

    /** @var string the Phase 1 answer as the API holds it in MotoEvidenceApiOutput 2.x: the single values as inspiration.facts, the five feature lists as inspiration.features */
    public const EVIDENCE_ENTRIES_FORMAT = 'moto-evidence-entries-v1';

    /** @var string the code that turns an answer of EVIDENCE_ENTRIES_FORMAT into the record EVIDENCE_FORMAT; a run pins it in its input */
    public const EVIDENCE_API_CONVERTER = 'moto-evidence-api-entries-v1';

    /** @var array<string, ?string> the converter a Phase 1 run pins for each schema the API holds its answer to, by the label of that schema; null stores the answer as it came */
    private const EVIDENCE_API_CONVERTERS = [
        'moto/MotoEvidenceApiOutput@1.0.0' => null,
        'moto/MotoEvidenceApiOutput@2.0.0' => self::EVIDENCE_API_CONVERTER,
    ];

    /** @var array<string, string> the object of the record each field of inspiration.facts goes to */
    private const EVIDENCE_FACTS = [
        'name' => 'source_identity',
        'builder' => 'source_identity',
        'designers' => 'source_identity',
        'style' => 'source_identity',
        'silhouette' => 'source_identity',
        'colors' => 'source_identity',
        'make' => 'base',
        'model' => 'base',
        'model_year' => 'base',
        'engine_family' => 'base',
        'engine' => 'base',
        'intent' => 'inspiration',
    ];

    /** @var array<string, string> the id prefix of each group of inspiration.features */
    private const EVIDENCE_FEATURE_GROUPS = [
        'signature' => 'S',
        'styling' => 'X',
        'chassis' => 'K',
        'powertrain' => 'P',
        'technology' => 'T',
    ];

    public const DNA_INPUT = 'moto-dna-input-v1';

    public const DNA_FORMAT = 'moto-dna-v1';

    public const DNA_INPUT_V2 = 'moto-dna-input-v2';

    /** @var string the Phase 2 input whose concept_history also gives every earlier concept its colour direction, motif placement and emotion, so the new concept can differ from it in palette and ornament as well as in theme and silhouette */
    public const DNA_INPUT_V3 = 'moto-dna-input-v3';

    public const DNA_FORMAT_V2 = 'moto-dna-v2';

    public const DESIGN_INPUT = 'moto-design-input-v1';

    public const DESIGN_FORMAT = 'moto-design-v1';

    public const DESIGN_INPUT_V2 = 'moto-design-input-v2';

    public const DESIGN_FORMAT_V2 = 'moto-design-v2';

    /** @var string the answer of a design of seven stages whose physical stages pass through checkpoints (MotoDesign 3.x, MotoDesignStates) */
    public const DESIGN_FORMAT_V3 = 'moto-design-v3';

    /** @var string the design of the finished motorcycle alone, written as rows by kind: the answer the API holds to MotoDesign 4.x, checked by PHP against that same schema and stored as it is; it has no stages, checkpoints or part lifespans and three fixed roles */
    public const DESIGN_FORMAT_V4 = 'moto-design-v4';

    public const SCRIPT_INPUT = 'moto-script-input-v3';

    public const SCRIPT_FORMAT = 'moto-script-v1';

    public const SCRIPT_INPUT_V4 = 'moto-script-input-v4';

    public const SCRIPT_FORMAT_V2 = 'moto-script-v2';

    /** @var string the input of a script written from a design of moto-design-v3: the design with its seven stages and their checkpoints, and film_facts by checkpoint */
    public const SCRIPT_INPUT_V5 = 'moto-script-input-v5';

    /** @var string the input of a script written within the film limits of its release (MotoPipelineRelease::filmLimits): the fifth input with variables.film in place of shot_duration_ms and target_film_duration_ms; its answer is a MotoScript 3.1 document */
    public const SCRIPT_INPUT_V6 = 'moto-script-input-v6';

    /** @var string the answer of such a script: the beats of moto-script-v2, each also naming the checkpoint it opens on and the one it ends on (MotoDesignStates) */
    public const SCRIPT_FORMAT_V3 = 'moto-script-v3';

    /** @var string the input of a script written from a design of moto-design-v4: variables with the film of the release, the film_subject PHP selects field by field from the approved design (never the whole design) and the style_reference the release pins */
    public const SCRIPT_INPUT_V7 = 'moto-script-input-v7';

    /** @var string the answer of such a script (MotoScript 4.x): one story of a 20-second film in four acts — design, assembly, reveal, ride — told in beats with their screen time in milliseconds, three characters by role and a music brief; no build state, checkpoint, inventory or operating procedure */
    public const SCRIPT_FORMAT_V4 = 'moto-script-v4';

    /** @var string the input of the script a two-step release writes from one of three proposed directions: the seventh input with execution_constraints, story_history and the idea_candidates of the script_ideas run it pins; its answer is a MotoScript 4.1 document that names the chosen idea */
    public const SCRIPT_INPUT_V8 = 'moto-script-input-v8';

    /** @var string the input of the step that proposes three directions for such a script: variables, film_subject and style_reference as the seventh input gives them, with execution_constraints and story_history */
    public const SCRIPT_IDEAS_INPUT_V1 = 'moto-script-ideas-input-v1';

    /** @var string the answer of that step (MotoScriptIdeas 1.x): exactly three ideas IDEA01–IDEA03, each grounded in the film subject, and no script */
    public const SCRIPT_IDEAS_FORMAT = 'moto-script-ideas-v1';

    /** @var string the input of the script of a release whose film has a maximum length (MotoPipelineRelease::DURATION_MODE_MAXIMUM): the eighth input with variables.film giving the longest film and the share of design and assembly in the actual length, in place of fixed lengths */
    public const SCRIPT_INPUT_V9 = 'moto-script-input-v9';

    /** @var string the input of the ideas step of such a release: the first ideas input with variables.film giving the longest film and the shares, in place of fixed lengths */
    public const SCRIPT_IDEAS_INPUT_V2 = 'moto-script-ideas-input-v2';

    public const LOCATIONS_INPUT = 'moto-locations-input-v1';

    public const LOCATIONS_FORMAT = 'moto-locations-v1';

    public const LOCATIONS_INPUT_V2 = 'moto-locations-input-v2';

    public const LOCATIONS_FORMAT_V2 = 'moto-locations-v2';

    /** @var string the input of locations made from a script of moto-script-v3: each beat with the checkpoints it runs through and the temporary equipment they hold, each build state a checkpoint with its stage and label; the answer stays moto-locations-v2 */
    public const LOCATIONS_INPUT_V3 = 'moto-locations-input-v3';

    /** @var string the input of a location dossier (MotoLocations 3.x): the third input with the look code gives every plate, the theme and emotional goal of the story, the characters by role, each beat's act, time jump and sound effects, each event's vehicle motion, the size of the motorcycle and the flags the script left open */
    public const LOCATIONS_INPUT_V4 = 'moto-locations-input-v4';

    /** @var string the answer of such a dossier: places with their function, zones, access routes and coordinate system, the connections between places, and plates that carry the conditions of their use */
    public const LOCATIONS_FORMAT_V3 = 'moto-locations-v3';

    /** @var string the input of a set design dossier (MotoLocations 4.x): the fourth input with temporary_equipment, every temporary item the checkpoints of the design allow, which an object that holds the subject names as its support_kind */
    public const LOCATIONS_INPUT_V5 = 'moto-locations-input-v5';

    /** @var string the answer of such a dossier: each place states the one design of its set — architecture, materials and objects with their base state — and each plate states only its use: a camera, a lighting plan, the state of the set as changes from the base state, and a continuity that says what plates of one place keep and what may differ */
    public const LOCATIONS_FORMAT_V4 = 'moto-locations-v4';

    /** @var string the input of the locations of a script of moto-script-v4 (MotoLocations 5.x): variables with the aspect ratio, the actual length of the film from its stored timeline and the visual style; the main idea, hero beat and final payoff of the story; and each beat with its id, act, length, purpose, visual intent, action, result, transition and sound intent in the order of the script. Nothing of the design is sent */
    public const LOCATIONS_INPUT_V6 = 'moto-locations-input-v6';

    /** @var string the input of the locations of a release of the story world: the sixth input whose story also carries story.world of the approved script, and the location history that script pinned (location_history). Nothing of the design is sent */
    public const LOCATIONS_INPUT_V7 = 'moto-locations-input-v7';

    /** @var string the input of the script of a release of the story world: the ninth input with the story context copied from the pinned design and its DNA (story_context) and the location history the ideas run pinned (location_history) */
    public const SCRIPT_INPUT_V10 = 'moto-script-input-v10';

    /** @var string the input of the ideas step of such a release: the second ideas input with story_context and location_history */
    public const SCRIPT_IDEAS_INPUT_V3 = 'moto-script-ideas-input-v3';

    /** @var string the answer of such locations: places with their zones and the one design of their set, empty background views that each map the beat portions they serve (beat, part, sequence, zone), the continuity of connected views and the beat portions no view serves */
    public const LOCATIONS_FORMAT_V5 = 'moto-locations-v5';

    public const LOCATIONS_FORMAT_V6 = 'moto-locations-v6';

    /** @var string the input of the locations of an environment release: the seventh input whose variables also carry the frame of a background — the shape of the plate and the centred crop that is delivered — and, when the pinned design states it, the size of the finished motorcycle */
    public const LOCATIONS_INPUT_V8 = 'moto-locations-input-v8';

    /** @var string the answer of such locations: each place as a floor plan in metres — its size, zones, openings, terrain, objects and lighting states — and each background as one camera in it with the space its action needs (MotoLocationPlanner::layoutData()) */
    public const LOCATIONS_FORMAT_V7 = 'moto-locations-v7';

    /** @var string the answer of such locations without a measured camera: each place as a floor plan whose objects are one row each and whose materials are stated once and shared, and each background with one sentence for its viewpoint, the objects its image shows and the space its action needs (MotoLocationPlanner::environmentData()) */
    public const LOCATIONS_FORMAT_V8 = 'moto-locations-v8';

    /** @var array<string, string> what kind of document each moto-locations format is, from which every reader chooses its branch: `layout` a floor plan, `compact` the same places in words as rows, `film` in words as records, then the formats of the retired flow */
    private const LOCATION_FAMILIES = [
        self::LOCATIONS_FORMAT => 'plain',
        self::LOCATIONS_FORMAT_V2 => 'plain',
        self::LOCATIONS_FORMAT_V3 => 'dossier',
        self::LOCATIONS_FORMAT_V4 => 'set_design',
        self::LOCATIONS_FORMAT_V5 => 'film',
        self::LOCATIONS_FORMAT_V6 => 'compact',
        self::LOCATIONS_FORMAT_V7 => 'layout',
        self::LOCATIONS_FORMAT_V8 => 'layout',
    ];

    /** @return ?string the family of a moto-locations format (LOCATION_FAMILIES), null for a format this code does not know */
    public static function locationFamily(mixed $format): ?string
    {
        return is_string($format) ? (self::LOCATION_FAMILIES[$format] ?? null) : null;
    }

    /** @return bool whether a locations format comes after every one this code knows: a set of it was written by a later release, so it is refused by name and never shown as an older one */
    public static function isLaterLocations(string $format): bool
    {
        return strnatcmp($format, (string) array_key_last(self::LOCATION_FAMILIES)) > 0;
    }

    /** @return bool whether the locations were made from a script of moto-script-v4: moto-locations-v5 and every later format */
    public static function isFilmLocations(mixed $format): bool
    {
        return in_array(self::locationFamily($format), ['film', 'compact', 'layout'], true);
    }

    public const SCENES_INPUT = 'moto-scenes-input-v2';

    public const SCENES_FORMAT = 'moto-scenes-v1';

    public const SCENES_INPUT_V3 = 'moto-scenes-input-v3';

    public const SCENES_FORMAT_V2 = 'moto-scenes-v2';

    /** @var string the input of a scene plan whose work is followed under MotoWork::LAW_V2: the third input with work_tracking_version */
    public const SCENES_INPUT_V4 = 'moto-scenes-input-v4';

    /** @var string the answer of such a scene plan: no detached parts written by the model, work evidenced by event id, connection changes */
    public const SCENES_FORMAT_V3 = 'moto-scenes-v3';

    /** @var string the input of such a scene plan made from a script of moto-script-v3: each beat with the checkpoints it runs through, and design_states by checkpoint with its stage and label; the answer stays moto-scenes-v3 */
    public const SCENES_INPUT_V5 = 'moto-scenes-input-v5';

    /** @var string the input of such a scene plan made from a location dossier of moto-locations-v3: the fifth input whose places carry their setting, function, zones and access routes, with the connections between places and the conditions of each plate; the answer stays moto-scenes-v3 */
    public const SCENES_INPUT_V6 = 'moto-scenes-input-v6';

    /** @var string the input of such a scene plan made from a set design dossier of moto-locations-v4: the sixth input whose places carry the objects of their set, whose plates carry the state of the set as it stands for them and the conditions of their use, and whose continuity says what plates of one place keep; the answer stays moto-scenes-v3 */
    public const SCENES_INPUT_V7 = 'moto-scenes-input-v7';

    /** @var string the input of a scene plan that states the pace of each scene and the emotion it opens and ends on (MotoScenes 3.1.0): the seventh input whose story also carries its theme, spine and emotional goal, and whose places also carry their size, their coordinate system, the footprint of each zone, the clear width of each access route and the footprint and facing of each object of the set; the answer stays moto-scenes-v3 */
    public const SCENES_INPUT_V8 = 'moto-scenes-input-v8';

    /** @var string the input of the staging of a script of moto-script-v4 (MotoScenes 4.x): selected fields of the script, of the design the script pinned and of the approved location text, the uses (U001, …) and the evidence index (SRC_…) PHP builds, and the operation catalog the release pins */
    public const SCENES_INPUT_V9 = 'moto-scenes-input-v9';

    /** @var string the ninth input with the whole design the script pinned: every part and every connection of it, each as the design holds it, and the features the beats reference; never only the parts the beats reference. An answer to it may be asked again once with a repair block: the answer it gave and the findings of its content review */
    public const SCENES_INPUT_V10 = 'moto-scenes-input-v10';

    /** @var string the answer of such a staging: resources, scenes with their staging, actions with operation and roles, placements, states, connection changes, incoming transition and assumptions, and conflicts, its repeated records in compact string rows */
    public const SCENES_FORMAT_V4 = 'moto-scenes-v4';

    public const SHOTS_INPUT = 'moto-shots-input-v4';

    public const SHOTS_FORMAT = 'moto-shots-v1';

    public const SHOTS_INPUT_V5 = 'moto-shots-input-v5';

    public const SHOTS_FORMAT_V2 = 'moto-shots-v2';

    /** @var string the input of a shot plan made within a shot budget: the fifth input with film.shot_budget */
    public const SHOTS_INPUT_V6 = 'moto-shots-input-v6';

    /** @var string the input of a shot plan made from a scene plan followed under MotoWork::LAW_V2: the sixth input with work_tracking_version, the detached parts code derived and the connection changes of the work */
    public const SHOTS_INPUT_V7 = 'moto-shots-input-v7';

    /** @var string the input of a shot plan that also carries the signature moments of the design: the seventh input with motorcycle.signature_moments, each record as the design holds it, and no confirmation of procedures */
    public const SHOTS_INPUT_V8 = 'moto-shots-input-v8';

    /** @var string the input of a shot plan that plays every event of the source within the shot budget (MotoShotsCheck::COVERAGE): the eighth input with film.coverage_policy; its answer is a MotoShots 2.3.0 document */
    public const SHOTS_INPUT_V9 = 'moto-shots-input-v9';

    /** @var string the input of a shot plan made from a design of moto-design-v3: the ninth input with each beat's checkpoints and design_states by checkpoint; its answer is a MotoShots 3.0 document */
    public const SHOTS_INPUT_V10 = 'moto-shots-input-v10';

    /** @var string the input of a shot plan made within the film limits of its release (MotoPipelineRelease::filmLimits): the tenth input with film.shot_limits, the most events one shot plays and the most people it shows; its answer stays a MotoShots 3.0 document */
    public const SHOTS_INPUT_V11 = 'moto-shots-input-v11';

    /** @var string the input of such a shot plan made from a location dossier of moto-locations-v3: the eleventh input whose places carry their setting, coordinate system, zones and access routes, with the connections between places and the conditions of each plate; its answer stays a MotoShots 3.0 document */
    public const SHOTS_INPUT_V12 = 'moto-shots-input-v12';

    /** @var string the input of such a shot plan made from a set design dossier of moto-locations-v4: the twelfth input whose places carry their architecture and objects with where they stand, and whose plates carry their camera, lighting plan, the state of the set and the continuity they keep; its answer stays a MotoShots 3.0 document */
    public const SHOTS_INPUT_V13 = 'moto-shots-input-v13';

    /** @var string the input of such a shot plan made from a scene plan that states pace and emotion: the thirteenth input whose scenes also carry their pace and the emotion they open and end on; its answer stays a MotoShots 3.0 document */
    public const SHOTS_INPUT_V14 = 'moto-shots-input-v14';

    /** @var string the answer of such a shot plan: every shot of moto-shots-v2 also pins the checkpoint its first frame shows and the one its last frame shows */
    public const SHOTS_FORMAT_V3 = 'moto-shots-v3';

    /** @var string the input of a shot plan made from the scene handoff of a moto-scenes-v4 plan: film, story, beats, characters, roles, the scene plan, the design fields a shot shows, the locations and plates, the operation vocabulary and the evidence the scene run cited */
    public const SHOTS_INPUT_V15 = 'moto-shots-input-v15';

    /** @var string the answer of such a shot plan: shots by scene with the uses and action spans each one plays, what is in and out of frame, what it must show, its camera, composition, first and end frame, the results it shows and its incoming transition, and conflicts; its repeated records in compact string rows */
    public const SHOTS_FORMAT_V4 = 'moto-shots-v4';

    /** @var string the input of a shot plan answered as moto-shots-v5: the input of moto-shots-input-v15 without the repeated evidence index, with the policy PHP sets (shots_max, concurrency) and the source facts no other group holds; every evidence id the source cites is sent as the IN: path of the field that holds its value */
    public const SHOTS_INPUT_V16 = 'moto-shots-input-v16';

    /** @var string the answer of a shot plan as the model sends it: uses and actions scheduled once on the film timeline, and every shot with its end, what it frames, its camera, composition, first and end frame, results, cut and evidence; PHP decodes it, checks its schedule and converts it to the shot structure of moto-shots-v4 that the check, the planner and every later step read. The stored answer keeps this format */
    public const SHOTS_FORMAT_V5 = 'moto-shots-v5';

    /** @var string the input of a shot plan answered as moto-shots-v6: the input of moto-shots-input-v16 with the camera policy PHP sets — the techniques of the pinned camera catalog with the directions, path shapes, look modes, parameters and references each takes — and the result policy (the read times a warning is given under and the results marked hero or payoff) */
    public const SHOTS_INPUT_V17 = 'moto-shots-input-v17';

    /** @var string the answer of a shot plan whose camera is typed: the schedule of moto-shots-v5, and for every shot an opening camera object, camera path segments and camera effects with a technique of the camera catalog, a direction, a path shape, a look mode, numeric parameters and references. The stored answer keeps this format */
    public const SHOTS_FORMAT_V6 = 'moto-shots-v6';

    /** @var string the answer of moto-shots-v6 with each of its eight nullable camera fields — frame_ref, distance_m, azimuth_deg, vertical_mode, vertical_value, focus_ref and aperture_f of the opening camera, look_at_ref of a path segment — written as a slot: [] for null, [value] for one value of its type. Its schema holds no union. The stored answer keeps this format */
    public const SHOTS_FORMAT_V7 = 'moto-shots-v7';

    /** @var string the answer of moto-shots-v6 whose opening camera, path segments and effects keep their choices as typed enums — pose_mode, scale, vertical_mode as [] or [mode]; technique, framing, look_mode, direction, path_shape, easing, join and param_keys — and write every other value as a string cell in a fixed order: nine cells for the camera, then for a segment its end, framing_ref, look_at_ref, description, one value per param key and the references its technique requires, for an effect its start, end, description, parameters and references. PHP reads it (moto-shots-compact-codec-v4) back to the typed objects of moto-shots-v6. Its schema holds no union. The stored answer keeps this format */
    public const SHOTS_FORMAT_V8 = 'moto-shots-v8';

    /** @var string the document PHP converts an answer of moto-shots-v6 to: the shot structure of moto-shots-v4 for everything but the camera, the camera kept as the typed objects of the answer with the ids and starts PHP derives; the check, the planner and nothing else read it, and it is never stored in place of the answer */
    public const SHOTS_CANONICAL_V1 = 'moto-shots-canonical-v1';

    /** @var string the way of making the clip of a shot from reference images, with no keyframe */
    public const REFERENCE_TO_VIDEO = 'reference_to_video';

    /** @var int the milliseconds every shot of an eventful plan renders and keeps */
    public const SHOT_MS = 3000;

    public const REFERENCE_INPUT = 'moto-reference-input-v2';

    public const REFERENCE_FORMAT = 'moto-reference-prompt-v3';

    public const REFERENCE_PLAN_EXECUTION = 'moto-reference-plan-v2';

    public const REFERENCE_EXECUTION = 'db-moto-phase-8-v3';

    /** @var string the input a new keyframe prompt is written from: the fourth with the composition of the shot and the description of every character the script gives, whichever shape its characters have */
    public const KEYFRAME_PROMPT_INPUT = 'moto-keyframe-prompt-input-v5';

    /** @var string the input the keyframe prompts before Phase 9 revision 7 were written from; a stored run that pinned it is prepared again exactly as it was */
    public const KEYFRAME_PROMPT_INPUT_V4 = 'moto-keyframe-prompt-input-v4';

    /** @var string the input a release names in its keyframe_prompt policy: the fifth with the operating state the shot opens in, the whole record of the background as the shot plan pinned it, the emotion of the scene as story context, the framing of the master and of the image handed to the video, and the way the image is made — composed from the references or edited from a chosen candidate */
    public const KEYFRAME_PROMPT_INPUT_V6 = 'moto-keyframe-prompt-input-v6';

    public const KEYFRAME_PROMPT_FORMAT = 'moto-keyframe-prompt-v1';

    public const KEYFRAME_PROMPT_EXECUTION = 'db-moto-phase-9-v1';

    public const CLIP_PROMPT_INPUT = 'moto-clip-prompt-input-v3';

    public const CLIP_PROMPT_INPUT_V4 = 'moto-clip-prompt-input-v4';

    /** @var string the input of a clip prompt of the cinematic releases from phase-10 revision 16: as v4, with what the shot plan assumed for the shot, the ids the prompt must not hold, and for a person either the cell of a look or the whole identity master with the cells it holds */
    public const CLIP_PROMPT_INPUT_V5 = 'moto-clip-prompt-input-v5';

    /** @var string the input of a video prompt for a project whose shots are planned under MotoShotsCheck::COVERAGE: the fifth input with the shot's composition and event progress, the scene the shot belongs to and the events it plays as the approved script wrote them */
    public const CLIP_PROMPT_INPUT_V7 = 'moto-clip-prompt-input-v7';

    /** @var string the input of a video prompt a release names in its clip_prompt policy: the shot, its composition and event progress as the plan stored them or null, the scene it belongs to, every event of its coverage once as the approved script wrote it, and the source map as ids and paths with no copy of the values; a shot plan of any eventful schema is read by it */
    public const CLIP_PROMPT_INPUT_V8 = 'moto-clip-prompt-input-v8';

    /** @var string the input of a video prompt of a release whose design tells seven stages with checkpoints: the eighth input with design_context.build_state_end, the checkpoint the shot's end frame shows, beside build_state, the one its first frame shows */
    public const CLIP_PROMPT_INPUT_V9 = 'moto-clip-prompt-input-v9';

    /** @var string the input of a video prompt of a release that plans its places as a location dossier: the ninth input with environment, the conditions the dossier gives the plate the shot stands on — time of day, weather, atmosphere and the ambient sound of the place — as the shot run pinned them */
    public const CLIP_PROMPT_INPUT_V10 = 'moto-clip-prompt-input-v10';

    /** @var string the input of a video prompt of a release that plans its places as a set design dossier: the tenth input whose environment also carries the light of the plate in the picture — its sources, where the frame is bright and dark — and the state of the set for that plate, as the shot run pinned them */
    public const CLIP_PROMPT_INPUT_V11 = 'moto-clip-prompt-input-v11';

    /** @var string the input of a video prompt of a release whose clips follow an execution policy (CLIP_EXECUTION): the eleventh input with the pace and the emotion of the scene as the shot run pinned it, and the group execution — how the clip is moved and from which images, the length of the content, the length of the file the model renders and the part of it the film keeps, the frame of the film and every image actually sent with its role as first frame or reference; its answer is a MotoClipPrompt 1.0.1 document */
    public const CLIP_PROMPT_INPUT_V12 = 'moto-clip-prompt-input-v12';

    /** @var string the input of a video prompt from phase-10 revision 26: the twelfth input whose group execution also names the model and how the request goes (render: mode, transport, adapter), and for MAGI-2 the reference video as sent — its length, the motion it keeps and the last frame held after it — so another model or another reference asks for the prompt again; its answer is a MotoClipPrompt 1.0.1 document */
    public const CLIP_PROMPT_INPUT_V13 = 'moto-clip-prompt-input-v13';

    public const CLIP_PROMPT_FORMAT = 'moto-clip-prompt-v1';

    public const CLIP_PROMPT_EXECUTION = 'db-moto-phase-10-v1';

    /** @var string the execution policy a release declares in policy.clip_execution: the length of the approved content, the default way of moving a clip and of choosing its opening, the audio policy of each way, the models each pair of them may offer with their evidence, and the output of a dynamic crop */
    public const CLIP_EXECUTION = 'moto-clip-execution-v1';

    /** @var string the metadata a person's content review of a clip is stored with */
    public const CLIP_REVIEW = 'moto-clip-review-v1';

    /** @var string the local processor that makes a clip by moving a 9:16 window over the approved 16:9 master of a keyframe set */
    public const DYNAMIC_CROP_PROCESSOR = 'moto-dynamic-crop-v1';

    /** @var string the clip plan of a release with an execution policy: each clip says how it is moved, from which images, with which model, how long the file is and which part of it the film keeps */
    public const CLIP_PLAN_FORMAT_V3 = 'moto-clip-plan-v3';

    /** @var string the schema of that plan */
    public const CLIP_PLAN_SCHEMA_V3 = 'MotoClipPlan@3.0.0';

    /** @var string the schema of that plan from phase-10 revision 25: 3.0.0 with the input video_3d, where an approved motion reference video of the shot is edited by the model with identity images, its source_video pin and the checks of that video in the media policy */
    public const CLIP_PLAN_SCHEMA_V31 = 'MotoClipPlan@3.1.0';

    /** @var string the schema of that plan from phase-10 revision 26: 3.1.0 with MAGI-2 reference to video on the input video_3d — render mode reference_to_video over sandGenerations, the source video pinned as sent as reference_video and the reference video prepared from it (its length, motion range, held last frame and the part kept), which the media policy also checks */
    public const CLIP_PLAN_SCHEMA_V32 = 'MotoClipPlan@3.2.0';

    /** @var string the schema of that plan from phase-10 revision 27: 3.2.0 with Omni reference to video on the input video_3d — render mode reference_to_video over interactions, the approved source video sent whole as reference_video with the images, no longer than the content and never padded, the file asked for at the length the registry gives; each pair of input and model keeps exactly one way to send */
    public const CLIP_PLAN_SCHEMA_V33 = 'MotoClipPlan@3.3.0';

    /** @var string the clip input whose motion comes from the approved 3D motion reference video of the shot ("Video tham chiếu chuyển động"), sent to the model for video editing with identity images */
    public const INPUT_VIDEO_3D = 'video_3d';

    /** @var string the marker a phase-10 revision declares ("Video input: `…`") when its text tells the writer how to write a video prompt for the input video_3d; a revision without it never writes one */
    public const CLIP_VIDEO_3D_INPUT = 'moto-clip-video-3d-input-v1';

    /** @var string video_renders.source_kind of an AI clip edited from a 3D motion reference render (source_render_id names that render); the column holds 12 characters */
    public const SOURCE_KIND_MOTION_REFERENCE = 'motion_ref';

    /** @var string the structure of the settings a person saves for the clip of one shot under an execution policy (project metadata moto_clip_inputs) */
    public const CLIP_SETTINGS = 'moto-clip-settings-v1';

    /** @var string a clip whose subject and camera a video model moves */
    public const MOTION_AI_VIDEO = 'ai_video';

    /** @var string a clip made by moving a window over a still image, with no model */
    public const MOTION_DYNAMIC_CROP = 'dynamic_crop';

    /** @var string a clip that may come without an audio stream; whether it has one is still recorded */
    public const AUDIO_ALLOW_SILENT = 'allow_silent';

    /** @var string a clip that must carry a valid audio stream */
    public const AUDIO_REQUIRE = 'require_audio';

    public const EVIDENCE_EXECUTION = 'db-moto-phase-1-v1';

    public const DNA_EXECUTION = 'db-moto-phase-2-v1';

    public const DESIGN_EXECUTION = 'db-moto-phase-3-v1';

    public const SCRIPT_EXECUTION = 'db-moto-phase-4-v1';

    public const LOCATIONS_EXECUTION = 'db-moto-phase-5-v1';

    public const SCENES_EXECUTION = 'db-moto-phase-6-v1';

    public const SHOTS_EXECUTION = 'db-moto-phase-7-v1';

    private const MAKE_PREFIX = '/^(?:Harley-Davidson|Harley Davidson|Harley|H-D)\s+/iu';

    public static function is(?string $workflow): bool
    {
        return $workflow === self::WORKFLOW;
    }

    /**
     * @param  array<string, mixed>  $manifest  the manifest a run pinned
     * @param  string  $schema  the key of one of its schemas
     * @return int the major version of that schema in the manifest, 1 when the manifest does not carry it
     */
    public static function generation(array $manifest, string $schema): int
    {
        foreach ((array) ($manifest['schemas'] ?? []) as $row) {
            if (is_array($row) && ($row['key'] ?? null) === $schema) {
                return max(1, (int) strtok((string) ($row['version'] ?? '1'), '.'));
            }
        }

        return 1;
    }

    /**
     * @param  string  $content  an output schema as the pinned bundle stores it
     * @return string the schema re-encoded without whitespace between tokens
     *
     * @throws \RuntimeException when the schema is not valid JSON
     */
    public static function compactSchema(string $content): string
    {
        try {
            $schema = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Schema đầu ra không phải JSON hợp lệ: '.$e->getMessage());
        }

        return (string) json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @var string the check of a moto AI answer against its pinned schema: structure only (JsonStructureSchema); v1 left out the counts of creative content alone */
    public const TECHNICAL_SCHEMA_VERSION = 'moto-technical-schema-v2';

    /**
     * The one check every moto AI answer (Phase 1 to 10) is held to: its JSON structure — types,
     * fields, required fields, extra fields, nested shapes — never what a value says. Plans code builds
     * (clip plan, film plan) are not checked through here.
     *
     * @param  list<array{json_schema_id: string, content: string, label?: string}>  $schemas  the output schemas a run pinned, as released
     * @return list<array{json_schema_id: string, content: string}> the same set, each reduced to its structure in memory; the released schemas, their hashes and the manifest are not touched
     *
     * @throws JsonStructureSchemaException when a pinned schema holds a form the structure check does not support: a fault of the check, never of the answer
     */
    public static function technicalSchemas(array $schemas): array
    {
        return array_map(
            static fn (array $schema): array => ['content' => JsonStructureSchema::content((string) $schema['content'], (string) ($schema['label'] ?? basename((string) ($schema['json_schema_id'] ?? '?'))))] + $schema,
            $schemas,
        );
    }

    /**
     * The structure errors of an answer: building the structure and running the validator both read
     * the pinned schemas, so a fault in either is a fault of the check (thrown, see structureFault()).
     *
     * @param  list<array{json_schema_id: string, content: string, label?: string}>  $schemas  the pinned schemas the answer is held to, its own first
     * @return list<string> the violations of the answer, by path
     *
     * @throws \Throwable a configuration fault of the check (structureFault() names it) or any other error
     */
    public static function structureErrors(object $decoded, array $schemas): array
    {
        return PhaseOneEvidence::schemaErrors($decoded, self::technicalSchemas($schemas));
    }

    /**
     * @param  list<array{json_schema_id?: string, label?: string}>  $schemas  the schemas the check read
     * @return ?string why the check could not run, when the error is a fault of its configuration — a schema form it does not support, a reference it cannot resolve, a schema it cannot parse — never a verdict on the answer; null for any other error
     */
    public static function structureFault(\Throwable $e, array $schemas = []): ?string
    {
        if ($e instanceof JsonStructureSchemaException) {
            return $e->getMessage();
        }

        if (! $e instanceof SchemaException) {
            return null;
        }

        $labels = implode(', ', array_map(static fn (array $schema): string => (string) ($schema['label'] ?? basename((string) ($schema['json_schema_id'] ?? '?'))), $schemas));

        return 'Bộ kiểm cấu trúc không chạy được trên schema đã ghim'.($labels === '' ? '' : " ({$labels})").': '.$e->getMessage().' — lỗi cấu hình bộ kiểm, không phải lỗi câu trả lời AI.';
    }

    /**
     * @param  string  $label  the label of the schema Phase 1 links as api_output_template, such as moto/MotoEvidenceApiOutput@2.0.0
     * @return ?string the converter a run answered through that schema pins; null when its answer is stored as it came
     *
     * @throws \RuntimeException when the code has no converter decided for that schema: no model is called
     */
    public static function evidenceApiConverter(string $label): ?string
    {
        if (! array_key_exists($label, self::EVIDENCE_API_CONVERTERS)) {
            throw new \RuntimeException("Code chưa có cách đổi phản hồi theo schema API {$label} về bản ghi ".self::EVIDENCE_FORMAT.' — không gọi model.');
        }

        return self::EVIDENCE_API_CONVERTERS[$label];
    }

    /**
     * @param  string  $raw  the answer the API held to MotoEvidenceApiOutput 2.x
     * @return string the record moto-evidence-v1 of that answer: each fact in its place in source_identity, base or intent, a fact the answer does not give as null; the names of designers in the order of their entries with their quotes joined, a quote given twice kept once; each feature in the list of its group, in the order of the answer, without its group; subject, specs, visuals, claims, issues and self_check as they came
     *
     * @throws StageAnswerRejected when the answer is not an object of format moto-evidence-entries-v1 with lists of facts and features, holds a key the format does not have, gives a fact of an unknown field, a field other than designers twice, a fact with an empty value or no quote, or a feature of an unknown group or with an id without the prefix of its group: nothing of it is dropped, merged or left empty to make it fit
     */
    public static function evidenceFromApiEntries(string $raw): string
    {
        [$answer, $parseError] = JsonAnswer::parse($raw);
        $prefix = 'Không đổi được phản hồi API về bản ghi '.self::EVIDENCE_FORMAT.': ';

        if ($parseError !== null || ! is_object($answer)) {
            throw new StageAnswerRejected($prefix.'phản hồi của model không phải một object JSON đọc được'.($parseError === null ? '' : " ({$parseError})").'.');
        }

        if (($answer->format ?? null) !== self::EVIDENCE_ENTRIES_FORMAT) {
            throw new StageAnswerRejected($prefix.'format phải là '.self::EVIDENCE_ENTRIES_FORMAT.', phản hồi ghi '.json_encode($answer->format ?? null, JSON_UNESCAPED_UNICODE).'.');
        }

        $inspiration = $answer->inspiration ?? null;

        if (! is_object($inspiration) || ! is_array($inspiration->facts ?? null) || ! is_array($inspiration->features ?? null)) {
            throw new StageAnswerRejected($prefix.'inspiration phải có danh sách facts và features.');
        }

        $problems = [];
        self::unknownKeys($problems, '', $answer, ['format', 'subject', 'inspiration', 'issues', 'self_check']);
        self::unknownKeys($problems, 'inspiration', $inspiration, ['facts', 'features', 'specs', 'visuals', 'claims']);
        [$identity, $base, $intent] = self::evidenceFacts($problems, $inspiration->facts);
        $lists = self::evidenceFeatures($problems, $inspiration->features);

        if ($problems !== []) {
            throw new StageAnswerRejected($prefix.implode('; ', $problems).'.');
        }

        $identity->signatures = $lists['signature'];
        $record = (object) ['format' => self::EVIDENCE_FORMAT];

        if (property_exists($answer, 'subject')) {
            $record->subject = $answer->subject;
        }

        $record->inspiration = (object) [
            'source_identity' => $identity,
            'base' => $base,
            'styling' => $lists['styling'],
            'chassis' => $lists['chassis'],
            'powertrain' => $lists['powertrain'],
            'technology' => $lists['technology'],
        ];

        if (property_exists($inspiration, 'specs')) {
            $record->inspiration->specs = $inspiration->specs;
        }

        $record->inspiration->intent = $intent;

        foreach (['visuals', 'claims'] as $key) {
            if (property_exists($inspiration, $key)) {
                $record->inspiration->{$key} = $inspiration->{$key};
            }
        }

        foreach (['issues', 'self_check'] as $key) {
            if (property_exists($answer, $key)) {
                $record->{$key} = $answer->{$key};
            }
        }

        return (string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<string>  $problems  receives each fact that cannot take its place
     * @param  array<int, mixed>  $facts  inspiration.facts of the answer
     * @return array{0: object, 1: object, 2: ?object} source_identity without its signatures, base and intent of the record
     */
    private static function evidenceFacts(array &$problems, array $facts): array
    {
        $identity = (object) ['name' => null, 'builder' => null, 'designers' => null, 'style' => null, 'silhouette' => null, 'colors' => null];
        $base = (object) ['make' => null, 'model' => null, 'model_year' => null, 'engine_family' => null, 'engine' => null];
        $intent = null;
        $given = [];
        $designerQuotes = [];

        foreach ($facts as $index => $fact) {
            $path = "inspiration.facts[{$index}]";

            if (! is_object($fact)) {
                $problems[] = "{$path} phải là một object {field, value, evidence}";

                continue;
            }

            self::unknownKeys($problems, $path, $fact, ['field', 'value', 'evidence']);
            $field = $fact->field ?? null;
            $value = $fact->value ?? null;
            $evidence = $fact->evidence ?? null;

            if (! is_string($field) || ! array_key_exists($field, self::EVIDENCE_FACTS)) {
                $problems[] = "{$path}.field ".json_encode($field, JSON_UNESCAPED_UNICODE).' không phải trường nào của bản ghi';

                continue;
            }

            if (! is_string($value) || trim($value) === '') {
                $problems[] = "{$path} ({$field}) có value rỗng";

                continue;
            }

            if (! is_array($evidence) || $evidence === []) {
                $problems[] = "{$path} ({$field}) không có trích dẫn";

                continue;
            }

            if ($field === 'designers') {
                $identity->designers ??= (object) ['value' => [], 'evidence' => []];
                $identity->designers->value[] = $value;

                foreach ($evidence as $quote) {
                    $key = (string) json_encode($quote, JSON_UNESCAPED_UNICODE);

                    if (! isset($designerQuotes[$key])) {
                        $designerQuotes[$key] = true;
                        $identity->designers->evidence[] = $quote;
                    }
                }

                continue;
            }

            if (isset($given[$field])) {
                $problems[] = "trường {$field} có hai entry trong inspiration.facts (".$given[$field]." và {$path})";

                continue;
            }

            $given[$field] = $path;
            $place = self::EVIDENCE_FACTS[$field];

            if ($place === 'source_identity') {
                $identity->{$field} = (object) ['value' => $value, 'evidence' => $evidence];
            } elseif ($place === 'base') {
                $base->{$field} = (object) ['value' => $value, 'evidence' => $evidence];
            } else {
                $intent = (object) ['text' => $value, 'evidence' => $evidence];
            }
        }

        return [$identity, $base, $intent];
    }

    /**
     * @param  list<string>  $problems  receives each feature that cannot take its place
     * @param  array<int, mixed>  $features  inspiration.features of the answer
     * @return array<string, list<object>> the items of each group, in the order of the answer, without their group
     */
    private static function evidenceFeatures(array &$problems, array $features): array
    {
        $lists = array_fill_keys(array_keys(self::EVIDENCE_FEATURE_GROUPS), []);

        foreach ($features as $index => $feature) {
            $path = "inspiration.features[{$index}]";

            if (! is_object($feature)) {
                $problems[] = "{$path} phải là một object có group";

                continue;
            }

            self::unknownKeys($problems, $path, $feature, ['group', 'id', 'feature', 'applies_to', 'evidence']);
            $group = $feature->group ?? null;

            if (! is_string($group) || ! isset(self::EVIDENCE_FEATURE_GROUPS[$group])) {
                $problems[] = "{$path}.group ".json_encode($group, JSON_UNESCAPED_UNICODE).' không phải nhóm nào của bản ghi';

                continue;
            }

            $id = $feature->id ?? null;

            if (! is_string($id) || ! str_starts_with($id, self::EVIDENCE_FEATURE_GROUPS[$group])) {
                $problems[] = "{$path} thuộc nhóm {$group} mà id ".json_encode($id, JSON_UNESCAPED_UNICODE).' không mang tiền tố '.self::EVIDENCE_FEATURE_GROUPS[$group];

                continue;
            }

            $item = clone $feature;
            unset($item->group);
            $lists[$group][] = $item;
        }

        return $lists;
    }

    /**
     * @param  list<string>  $problems  receives each key of the object the format does not have
     * @param  list<string>  $known  the keys the format has there
     */
    private static function unknownKeys(array &$problems, string $path, object $object, array $known): void
    {
        foreach (array_diff(array_keys(get_object_vars($object)), $known) as $key) {
            $problems[] = ($path === '' ? '' : "{$path}.")."{$key} không có trong format ".self::EVIDENCE_ENTRIES_FORMAT;
        }
    }

    /** @return list<string> the name with its spaces collapsed and, when it starts with the make, the same name without it */
    public static function sourceNameForms(string $name): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $rest = trim((string) preg_replace(self::MAKE_PREFIX, '', $name));

        return array_values(array_unique(array_filter([$name, $rest], static fn (string $form): bool => mb_strlen($form) >= 3)));
    }

    public static function mentions(string $text, string $name): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
    }

    /**
     * @param  list<string>  $names
     * @param  list<?string>  $allowed  the base model names a field may use; the make is always allowed
     * @return list<string> every form of the names, apart from a name that is the make or a base model, with or without the make before it
     */
    public static function blockedForms(array $names, array $allowed): array
    {
        $allowed = array_map(static fn (string $name): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name))), array_filter([...$allowed, 'Harley-Davidson', 'Harley Davidson'], 'is_string'));
        $forms = [];

        foreach ($names as $name) {
            $nameForms = self::sourceNameForms($name);

            if (array_intersect(array_map('mb_strtolower', $nameForms), $allowed) !== []) {
                continue;
            }

            foreach ($nameForms as $form) {
                $forms[$form] = true;
            }
        }

        return array_map('strval', array_keys($forms));
    }
}
