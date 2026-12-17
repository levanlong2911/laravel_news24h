/**
 * The checks of a Moto3DExecution document (moto-3d-execution-v1) on the JS side, the same rules, codes and paths as
 * Moto3DExecutionCheck (PHP): the problem format of CONTRACT §4 (executionProblem), the data layer (validateExecution:
 * the released schema, pins, ids written once, one binding for each approved (step, actor), references, times, derived
 * writes) and the executable layer (checkExecution: behaviors of the catalogue at their version, parameters by the
 * parameter schema of each behavior, roles, durations and stage shares, writes of the behavior, promised results,
 * results seen in at least min_frames exported frames inside the step, write conflicts, props of the prop catalogue).
 * The tolerances are read by key from their document (tolerance, toleranceViolations). Pure: no DOM, no Three.js.
 * What JS cannot know it reads from the options and skips without them: the plan hash (options.plan_sha256), the
 * libraries (options.behaviors / props / tolerances with <name>_sha256 and <name>_version), the compiler version
 * (options.compiler, else COMPILER).
 *
 * Units: metres, degrees, milliseconds (integers). Frame n of an export is at n * 1000 / fps ms; a shot of d ms has
 * floor(d * fps / 1000) frames.
 */

import { COUNTED_VERSIONS, REQUIREMENT_VERSIONS } from './contract.js';
import { EXECUTION_SCHEMA_1_1 } from './execution-schema-1.1.js';
import { EXECUTION_SCHEMA_1_5 } from './execution-schema-1.5.js';
import { EXECUTION_SCHEMA_1_6 } from './execution-schema-1.6.js';
import { EXECUTION_SCHEMA_1_7 } from './execution-schema-1.7.js';
export { EXECUTION_SCHEMA_1_5 };

/** @var {object} execution schema 1.2.0: the structure of 1.1.0; held things sit in the palm pocket of the rendered hand (character-rig.js pockets) */
const EXECUTION_SCHEMA_1_2 = { ...EXECUTION_SCHEMA_1_1, properties: { ...EXECUTION_SCHEMA_1_1.properties, schema_version: { ...EXECUTION_SCHEMA_1_1.properties.schema_version, const: '1.2.0' } } };
const EXECUTION_SCHEMA_1_3 = { ...EXECUTION_SCHEMA_1_1, properties: { ...EXECUTION_SCHEMA_1_1.properties, schema_version: { ...EXECUTION_SCHEMA_1_1.properties.schema_version, const: '1.3.0' } } };
const EXECUTION_SCHEMA_1_4 = { ...EXECUTION_SCHEMA_1_1, properties: { ...EXECUTION_SCHEMA_1_1.properties, schema_version: { ...EXECUTION_SCHEMA_1_1.properties.schema_version, const: '1.4.0' } } };
export { EXECUTION_SCHEMA_1_1 };

/** @var {string} */
export const FORMAT = 'moto-3d-execution-v1';

/** @var {string} */
export const SCHEMA_VERSION = '1.0.0';

/** @var {string} the version of these checks, which an execution pins as pins.checker */
export const CHECKER = 'moto-3d-execution-check-v1';

/** @var {string} the compiler an execution pins unless options.compiler names another */
export const COMPILER = 'moto-3d-behavior-compiler-v7';

/** @var {string[]} every code a problem of the execution checks can carry */
export const CODES = [
    'execution.schema', 'execution.ref_missing', 'execution.pin_mismatch', 'execution.binding_missing', 'execution.binding_extra',
    'execution.unsupported_behavior', 'execution.parameter_invalid', 'execution.duration_conflict', 'execution.segment_order',
    'execution.write_conflict', 'execution.resource_unfounded', 'execution.contact_lost', 'execution.result_not_visible',
    'execution.continuity_mismatch', 'execution.source_changed', 'execution.runtime_unsupported',
    'execution.step_mismatch', 'execution.time_order', 'execution.id_duplicate', 'execution.writes_mismatch', 'execution.result_missing',
    'camera.zone_exit', 'camera.obstructed', 'camera.subject_unreadable', 'camera.detail_unreadable', 'camera.speed', 'camera.jerk', 'camera.source_changed',
    'props.catalog_invalid', 'environment.mechanism_missing',
];

/** @var {string[]} the lists whose items carry an id written once in the list */
export const ID_LISTS = ['resources', 'interaction_points', 'deformations', 'surface_events', 'hand_actions', 'mechanisms', 'constraints', 'expected_results'];

/** @var {Object<string, string>} the lists whose items belong to a binding, with what an item is called in a message */
export const ITEM_LISTS = Object.freeze({
    deformations: 'biến dạng', surface_events: 'dấu bề mặt', hand_actions: 'dáng tay', mechanisms: 'cơ cấu', constraints: 'ràng buộc', expected_results: 'kết quả',
});

/** @var {string[]} the keywords the parameter schema of a behavior may use */
export const PARAMETER_KEYWORDS = ['type', 'properties', 'required', 'enum', 'minimum', 'maximum', 'items', 'minItems', 'maxItems', 'additionalProperties', 'default', 'description', 'title', 'unit', '$comment'];

/** @var {number} below it two times or shares are the same */
export const EPSILON = 1e-9;

/** @var {string[]} the keys of a tolerances document that are not an entry */
export const TOLERANCE_HEADER = ['format', 'version', 'description'];

/** @var {string[]} how a measured value is held to its limit: le not above it, ge not below it */
export const TOLERANCE_OPERATORS = ['le', 'ge'];

/** @var {number} the most schema violations reported, as Moto3DStructure::MAX_ERRORS */
const MAX_SCHEMA_ERRORS = 40;

/** @var {RegExp} */
const OBJECT_ID = /^[A-Z]{2}[0-9]{2,3}$/;

/**
 * The released schema Moto3DExecution-1.0.0.schema.json without its annotations (title, description, $schema, $id):
 * execution-contract.test.mjs holds it equal to the file.
 * @var {object}
 */
export const EXECUTION_SCHEMA = {
    "type": "object",
    "additionalProperties": false,
    "required": ["format","schema_version","project_id","shot_id","pins","bindings","resources","interaction_points","deformations","surface_events","hand_actions","mechanisms","constraints","expected_results","assumptions"],
    "properties": {
        "format": {"const":"moto-3d-execution-v1"},
        "schema_version": {"const":"1.0.0"},
        "project_id": {"$ref":"#/$defs/uuid"},
        "shot_id": {"type":"string","pattern":"^SC[0-9]+_SH[0-9]+$"},
        "pins": {"type":"object","additionalProperties":false,"required":["plan_id","plan_sha256","model_id","model_sha256","source_fingerprint","behaviors","props","tolerances","compiler","checker"],"properties":{"plan_id":{"type":["string","null"],"pattern":"^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$"},"plan_sha256":{"type":["string","null"],"pattern":"^sha256:[0-9a-f]{64}$"},"model_id":{"$ref":"#/$defs/uuid"},"model_sha256":{"$ref":"#/$defs/fingerprint"},"source_fingerprint":{"$ref":"#/$defs/text"},"behaviors":{"$ref":"#/$defs/library_pin"},"props":{"$ref":"#/$defs/library_pin"},"tolerances":{"$ref":"#/$defs/library_pin"},"compiler":{"type":"string","pattern":"^moto-3d-behavior-compiler-v[0-9]+$"},"checker":{"type":"string","pattern":"^moto-3d-execution-check-v[0-9]+$"}}},
        "bindings": {"type":"array","items":{"$ref":"#/$defs/binding"}},
        "resources": {"type":"array","items":{"$ref":"#/$defs/resource"}},
        "interaction_points": {"type":"array","items":{"$ref":"#/$defs/point"}},
        "deformations": {"type":"array","items":{"$ref":"#/$defs/deformation"}},
        "surface_events": {"type":"array","items":{"$ref":"#/$defs/surface"}},
        "hand_actions": {"type":"array","items":{"$ref":"#/$defs/hand"}},
        "mechanisms": {"type":"array","items":{"$ref":"#/$defs/mechanism"}},
        "constraints": {"type":"array","items":{"$ref":"#/$defs/constraint"}},
        "expected_results": {"type":"array","items":{"$ref":"#/$defs/result"}},
        "assumptions": {"type":"array","items":{"type":"object","additionalProperties":false,"required":["path","basis"],"properties":{"path":{"type":"string","pattern":"^/","maxLength":512},"basis":{"$ref":"#/$defs/text"}}}}
    },
    "$defs": {
        "text": {"type":"string","pattern":"\\S","maxLength":2000},
        "uuid": {"type":"string","pattern":"^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$"},
        "ms": {"type":"integer","minimum":0,"maximum":600000},
        "progress": {"type":"number","minimum":0,"maximum":1},
        "fingerprint": {"type":"string","pattern":"^sha256:[0-9a-f]{64}$"},
        "color": {"type":"string","pattern":"^#[0-9a-fA-F]{6}$"},
        "vec3": {"type":"array","minItems":3,"maxItems":3,"items":{"type":"number"}},
        "item_id": {"type":"string","pattern":"^[A-Za-z][A-Za-z0-9_.:-]*$","maxLength":128},
        "binding_id": {"type":"string","pattern":"^STEP[0-9]{2,3}\\.(CH[0-9]{2}|vehicle)$"},
        "event_id": {"type":"string","pattern":"^EV[0-9]{2,3}$"},
        "tool": {"type":"string","pattern":"^tool:[a-z][a-z0-9_]*$"},
        "ref": {"type":"string","pattern":"^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"},
        "effector": {"type":"string","pattern":"^CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)$"},
        "effector_or_ref": {"type":"string","pattern":"^(CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)|vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"},
        "frame": {"type":"string","pattern":"^(world|vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|hand:CH[0-9]{2}\\.(hand_l|hand_r))$"},
        "parent": {"type":"string","pattern":"^(vehicle|world|part:P[0-9]{2,3}|hand:CH[0-9]{2}\\.(l|r)|object:[A-Z]{2}[0-9]{2,3})$"},
        "property_key": {"type":"string","pattern":"^(effector:CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)\\.position|effector:CH[0-9]{2}\\.head\\.look_at|character:CH[0-9]{2}\\.(position|heading_deg|visible)|part:P[0-9]{2,3}\\.(position|rotation_deg|visible|variant|light|parent)|tool:[a-z][a-z0-9_]*\\.(parent|position|heading_deg|joint:[a-z][a-z0-9_]*)|object:[A-Z]{2}[0-9]{2,3}\\.(position|heading_deg|joint:[a-z][a-z0-9_]*)|joint:P[0-9]{2,3}\\.[a-z][a-z0-9_]*\\.value|vehicle\\.(position|heading_deg|engine)|camera\\.(position|look_at|focal_mm|focus_m|aperture)|hand:CH[0-9]{2}\\.(hand_l|hand_r)\\.grip|deformation:(tool:[a-z][a-z0-9_]*|part:P[0-9]{2,3})|surface:(part:P[0-9]{2,3}|tool:[a-z][a-z0-9_]*|object:[A-Z]{2}[0-9]{2,3})|wear:CH[0-9]{2}\\.(head|hand_l|hand_r))$"},
        "library_pin": {"type":"object","additionalProperties":false,"required":["version","sha256"],"properties":{"version":{"type":"string","pattern":"^[0-9]+\\.[0-9]+\\.[0-9]+$"},"sha256":{"$ref":"#/$defs/fingerprint"}}},
        "evidence": {"type":"array","minItems":1,"items":{"type":"object","additionalProperties":false,"required":["source","pointer","value"],"properties":{"source":{"enum":["shot","scene","work_item","design","location","environment"]},"pointer":{"type":"string","pattern":"\\S","maxLength":512},"value":{"type":["string","number","boolean","null"]}}}},
        "control_params": {"type":"object","propertyNames":{"pattern":"^[a-z][a-z0-9_]*$"},"additionalProperties":{"type":["number","boolean","null","string","array"],"pattern":"^[A-Za-z0-9_.:#-]*$","items":{"type":"number"},"maxItems":3}},
        "binding": {"type":"object","additionalProperties":false,"required":["binding_id","step_id","actor","event_ids","behavior_id","behavior_version","start_ms","end_ms","phase","objects","parameters","segments","writes","evidence","continues"],"properties":{"binding_id":{"$ref":"#/$defs/binding_id"},"step_id":{"type":"string","pattern":"^STEP[0-9]{2,3}$"},"actor":{"type":"string","pattern":"^(CH[0-9]{2}|vehicle)$"},"event_ids":{"type":"array","items":{"$ref":"#/$defs/event_id"}},"behavior_id":{"type":"string","pattern":"^[a-z][a-z0-9_]*$","maxLength":64},"behavior_version":{"type":"integer","minimum":1},"start_ms":{"$ref":"#/$defs/ms"},"end_ms":{"$ref":"#/$defs/ms"},"phase":{"type":"string","pattern":"^[a-z][a-z0-9_]*$","maxLength":64},"objects":{"type":"object","propertyNames":{"pattern":"^[a-z][a-z0-9_]*$"},"additionalProperties":{"$ref":"#/$defs/ref"}},"parameters":{"type":"object"},"segments":{"type":"array","items":{"type":"object","additionalProperties":false,"required":["stage","start_ms","end_ms"],"properties":{"stage":{"enum":["approach","grasp","operate","finish","release","hold","travel"]},"start_ms":{"$ref":"#/$defs/ms"},"end_ms":{"$ref":"#/$defs/ms"}}}},"writes":{"type":"array","items":{"$ref":"#/$defs/property_key"}},"evidence":{"$ref":"#/$defs/evidence"},"continues":{"type":["object","null"],"additionalProperties":false,"required":["shot_id","binding_id","progress_from"],"properties":{"shot_id":{"type":"string","pattern":"^SC[0-9]+_SH[0-9]+$"},"binding_id":{"$ref":"#/$defs/binding_id"},"progress_from":{"$ref":"#/$defs/progress"}}}}},
        "resource": {"type":"object","additionalProperties":false,"required":["id","prop_id","parent_at_start","position","rotation_deg","scale","evidence","assumption"],"properties":{"id":{"$ref":"#/$defs/tool"},"prop_id":{"type":"string","pattern":"^[a-z][a-z0-9_]*$","maxLength":64},"parent_at_start":{"$ref":"#/$defs/parent"},"position":{"$ref":"#/$defs/vec3"},"rotation_deg":{"$ref":"#/$defs/vec3"},"scale":{"type":"number","exclusiveMinimum":0,"maximum":100},"evidence":{"$ref":"#/$defs/evidence"},"assumption":{"type":["string","null"],"pattern":"\\S","maxLength":2000}}},
        "point": {"type":"object","additionalProperties":false,"required":["id","frame","position","normal","kind","evidence"],"properties":{"id":{"type":"string","pattern":"^point:[A-Za-z0-9_]+$","maxLength":128},"frame":{"$ref":"#/$defs/frame"},"position":{"$ref":"#/$defs/vec3"},"normal":{"type":["array","null"],"minItems":3,"maxItems":3,"items":{"type":"number"}},"kind":{"enum":["grip","mount","support","pivot","contact","socket","tool_tip","surface","seat","foot_rest"]},"evidence":{"$ref":"#/$defs/evidence"}}},
        "deformation": {"type":"object","additionalProperties":false,"required":["id","binding_id","target","kind","params","keys","writes"],"properties":{"id":{"$ref":"#/$defs/item_id"},"binding_id":{"$ref":"#/$defs/binding_id"},"target":{"type":"string","pattern":"^(tool:[a-z][a-z0-9_]*|part:P[0-9]{2,3})$"},"kind":{"enum":["tube_bend","sheet_curve"]},"params":{"type":"object"},"keys":{"type":"array","minItems":1,"maxItems":512,"items":{"type":"object","additionalProperties":false,"required":["t_ms","progress"],"properties":{"t_ms":{"$ref":"#/$defs/ms"},"progress":{"$ref":"#/$defs/progress"}}}},"writes":{"type":"string","pattern":"^deformation:(tool:[a-z][a-z0-9_]*|part:P[0-9]{2,3})$"}},"allOf":[{"if":{"required":["kind"],"properties":{"kind":{"const":"tube_bend"}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false,"required":["bend_start_m","radius_m","angle_deg","plane_normal"],"properties":{"bend_start_m":{"type":"number","minimum":0,"maximum":20},"radius_m":{"type":"number","exclusiveMinimum":0,"maximum":20},"angle_deg":{"type":"number","minimum":-360,"maximum":360},"plane_normal":{"$ref":"#/$defs/vec3"}}}}}},{"if":{"required":["kind"],"properties":{"kind":{"const":"sheet_curve"}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false,"required":["axis","radius_m","direction"],"properties":{"axis":{"enum":["x","z"]},"radius_m":{"type":"number","exclusiveMinimum":0,"maximum":100},"direction":{"enum":[1,-1]}}}}}}]},
        "surface": {"type":"object","additionalProperties":false,"required":["id","binding_id","target","kind","path","width_m","depth_m","color","start_ms","end_ms","reveal","drawn_by","params"],"properties":{"id":{"$ref":"#/$defs/item_id"},"binding_id":{"$ref":"#/$defs/binding_id"},"target":{"type":"string","pattern":"^(part:P[0-9]{2,3}|tool:[a-z][a-z0-9_]*|object:[A-Z]{2}[0-9]{2,3})$"},"kind":{"enum":["stroke","signature","stitch","groove","torque_mark","wipe_sheen","measure_mark","screen_model"]},"path":{"type":"array","maxItems":2048,"items":{"$ref":"#/$defs/vec3"}},"width_m":{"type":"number","exclusiveMinimum":0,"maximum":1},"depth_m":{"type":["number","null"],"minimum":0,"maximum":0.1},"color":{"$ref":"#/$defs/color"},"start_ms":{"$ref":"#/$defs/ms"},"end_ms":{"$ref":"#/$defs/ms"},"reveal":{"enum":["along_path","fade","at_end"]},"drawn_by":{"type":["string","null"],"pattern":"^(CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)|tool:[a-z][a-z0-9_]*)$"},"params":{"type":"object"}},"allOf":[{"if":{"required":["kind"],"properties":{"kind":{"const":"screen_model"}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false,"required":["yaw_from_deg","yaw_to_deg","show_centres","measure"],"properties":{"yaw_from_deg":{"type":"number"},"yaw_to_deg":{"type":"number"},"show_centres":{"type":"boolean"},"measure":{"type":["object","null"],"additionalProperties":false,"required":["from","to"],"properties":{"from":{"$ref":"#/$defs/vec3"},"to":{"$ref":"#/$defs/vec3"}}}}}}},"else":{"properties":{"path":{"minItems":2}}}},{"if":{"required":["kind"],"properties":{"kind":{"const":"stitch"}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false,"required":["spacing_m"],"properties":{"spacing_m":{"type":"number","exclusiveMinimum":0,"maximum":1}}}}}},{"if":{"required":["kind"],"properties":{"kind":{"const":"groove"}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false,"required":["rings"],"properties":{"rings":{"type":"integer","minimum":1,"maximum":64}}}}}},{"if":{"required":["kind"],"properties":{"kind":{"enum":["stroke","signature","torque_mark","wipe_sheen","measure_mark"]}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false}}}}]},
        "hand": {"type":"object","additionalProperties":false,"required":["id","binding_id","actor","hand","grip","start_ms","end_ms","blend_ms","holds"],"properties":{"id":{"$ref":"#/$defs/item_id"},"binding_id":{"$ref":"#/$defs/binding_id"},"actor":{"type":"string","pattern":"^CH[0-9]{2}$"},"hand":{"enum":["hand_l","hand_r"]},"grip":{"enum":["open","relaxed","point","pinch","pen","power","cylinder","flat","push","key","button","hook","glove_pull"]},"start_ms":{"$ref":"#/$defs/ms"},"end_ms":{"$ref":"#/$defs/ms"},"blend_ms":{"type":"integer","minimum":0,"maximum":10000},"holds":{"type":["string","null"],"pattern":"^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"}}},
        "mechanism": {"type":"object","additionalProperties":false,"required":["id","binding_id","target","property","interpolation","keys","writes"],"properties":{"id":{"$ref":"#/$defs/item_id"},"binding_id":{"$ref":"#/$defs/binding_id"},"target":{"type":"string","pattern":"^(object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*)$"},"property":{"type":"string","pattern":"^(joint:[a-z][a-z0-9_]*|position|heading_deg)$"},"interpolation":{"enum":["step","linear","smooth"]},"keys":{"type":"array","minItems":1,"maxItems":512,"items":{"type":"object","additionalProperties":false,"required":["t_ms","value"],"properties":{"t_ms":{"$ref":"#/$defs/ms"},"value":{"type":["number","array"],"minItems":3,"maxItems":3,"items":{"type":"number"}}}}},"writes":{"type":"string","pattern":"^(object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*)\\.(joint:[a-z][a-z0-9_]*|position|heading_deg)$"}},"allOf":[{"if":{"required":["property"],"properties":{"property":{"const":"position"}}},"then":{"properties":{"keys":{"items":{"properties":{"value":{"type":"array"}}}}}},"else":{"properties":{"keys":{"items":{"properties":{"value":{"type":"number"}}}}}}}]},
        "constraint": {"type":"object","additionalProperties":false,"required":["id","binding_id","kind","start_ms","end_ms","subject","target","tolerance","params"],"properties":{"id":{"$ref":"#/$defs/item_id"},"binding_id":{"$ref":"#/$defs/binding_id"},"kind":{"enum":["contact","support","foot_lock","two_hand_hold","wear","handover","joint_limit","keep_clear"]},"start_ms":{"$ref":"#/$defs/ms"},"end_ms":{"$ref":"#/$defs/ms"},"subject":{"$ref":"#/$defs/effector_or_ref"},"target":{"type":["string","null"],"pattern":"^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"},"tolerance":{"type":"string","pattern":"^[a-z][a-z0-9_]*$","maxLength":64},"params":{"$ref":"#/$defs/control_params"}},"allOf":[{"if":{"required":["kind"],"properties":{"kind":{"const":"wear"}}},"then":{"properties":{"params":{"type":"object","additionalProperties":false,"required":["slot","item"],"properties":{"slot":{"enum":["head","hand_l","hand_r"]},"item":{"$ref":"#/$defs/tool"}}}}}}]},
        "result": {"type":"object","additionalProperties":false,"required":["id","binding_id","event_ids","kind","subject","value","visible_from_ms","visible_until_ms","min_frames","check","evidence"],"properties":{"id":{"$ref":"#/$defs/item_id"},"binding_id":{"$ref":"#/$defs/binding_id"},"event_ids":{"type":"array","items":{"$ref":"#/$defs/event_id"}},"kind":{"enum":["part_at","part_attached","deformation_reached","surface_visible","engine_state","light_state","joint_value","actor_pose","object_state","held_by","worn"]},"subject":{"$ref":"#/$defs/effector_or_ref"},"value":{},"visible_from_ms":{"$ref":"#/$defs/ms"},"visible_until_ms":{"type":["integer","null"],"minimum":0,"maximum":600000},"min_frames":{"type":"integer","minimum":1,"maximum":1440},"check":{"enum":["state","state+render"]},"evidence":{"$ref":"#/$defs/evidence"}}}
    },
};

/**
 * One problem with every field of the format, in its order (the same as Moto3DExecutionCheck::problem()).
 * @param {object} fields any of code, severity, shot_id, step_id, actor, event_ids, binding_id, t_ms, frame, path, expected, actual, message; requirement_id (a requirement of composition.required the problem fails) with mandatory; contact_required true (a contact an action needs to be performed) with constraint_id and tolerance
 * @return {{code:string, severity:string, shot_id:?string, step_id:?string, actor:?string, event_ids:string[], binding_id:?string, t_ms:?number, frame:?number, path:string, expected:*, actual:*, message:string, requirement_id?:string, mandatory?:boolean, contact_required?:boolean, constraint_id?:?string, tolerance?:?string}}
 */
export function executionProblem(fields = {}) {
    const text = (value) => (value === null || value === undefined ? null : String(value));
    return {
        code: String(fields.code ?? ''),
        severity: fields.severity === 'warning' ? 'warning' : 'error',
        shot_id: text(fields.shot_id),
        step_id: text(fields.step_id),
        actor: text(fields.actor),
        event_ids: Array.isArray(fields.event_ids) ? fields.event_ids.map(String) : [],
        binding_id: text(fields.binding_id),
        t_ms: fields.t_ms ?? null,
        frame: fields.frame === null || fields.frame === undefined ? null : Math.trunc(fields.frame),
        path: String(fields.path ?? ''),
        expected: fields.expected ?? null,
        actual: fields.actual ?? null,
        message: String(fields.message ?? ''),
        ...(typeof fields.requirement_id === 'string' ? { requirement_id: fields.requirement_id, mandatory: fields.mandatory === true } : {}),
        ...(fields.contact_required === true ? { contact_required: true, constraint_id: text(fields.constraint_id), tolerance: text(fields.tolerance) } : {}),
    };
}

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function isNumber(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * @param {*} value
 * @return {string}
 */
function show(value) {
    const text = JSON.stringify(value);
    if (text === undefined) return 'undefined';
    return [...text].length > 60 ? `${[...text].slice(0, 57).join('')}…` : text;
}

/**
 * @param {string|number} key
 * @return {string} a JSON pointer step for a key
 */
function step(key) {
    return String(key).replace(/~/g, '~0').replace(/\//g, '~1');
}

/**
 * Two decoded JSON values the same, as Moto3DStructure::same(): numbers within 1e-9 of their size, objects key by
 * key, lists in order.
 * @param {*} a
 * @param {*} b
 * @return {boolean}
 */
function same(a, b) {
    if (typeof a === 'number' && typeof b === 'number') return Math.abs(a - b) <= 1e-9 * Math.max(1, Math.abs(a));
    if ((Array.isArray(a) || isObject(a)) && (Array.isArray(b) || isObject(b))) {
        const aKeys = Object.keys(a);
        const bKeys = Object.keys(b);
        if (aKeys.length !== bKeys.length) return false;
        if (Array.isArray(a) !== Array.isArray(b) && aKeys.length > 0) return false;
        return aKeys.every((key) => Object.prototype.hasOwnProperty.call(b, key) && same(a[key], b[key]));
    }
    return a === b;
}

/**
 * @param {?string} hash
 * @return {string} a hash without its sha256: prefix, in lower case
 */
function bare(hash) {
    return String(hash ?? '').replace(/^sha256:/i, '').toLowerCase();
}

/**
 * The JSON type of a value as the schema validator of PHP (Opis) reads it: a whole number is an integer.
 * @param {*} value
 * @return {string}
 */
function jsonType(value) {
    if (value === null) return 'null';
    if (Array.isArray(value)) return 'array';
    if (typeof value === 'number') return Number.isInteger(value) ? 'integer' : 'number';
    return typeof value;
}

/**
 * @param {*} value
 * @param {string|string[]} allowed
 * @return {boolean}
 */
function schemaTypeMatches(value, allowed) {
    const type = jsonType(value);
    return (Array.isArray(allowed) ? allowed : [allowed]).some((one) => one === type || (one === 'number' && type === 'integer'));
}

/**
 * @param {string} ref
 * @return {*} the schema a $ref of the execution schema points at
 */
function resolveRef(ref, rootSchema) {
    let node = rootSchema;
    for (const part of String(ref).replace(/^#\/?/, '').split('/').filter((piece) => piece !== '')) {
        node = isObject(node) ? node[part.replace(/~1/g, '/').replace(/~0/g, '~')] : undefined;
    }
    return node;
}

/**
 * One node of the execution schema held to a value the way the PHP validator (Opis) does, so a violation is reported
 * at the same pointer: the keywords of one node are read in its order (type, const, enum; then minLength, maxLength,
 * pattern; minimum, maximum, exclusiveMinimum, exclusiveMaximum; minItems, maxItems, items; required, propertyNames,
 * properties, additionalProperties; then if/then/else, allOf, anyOf, oneOf; $ref last) and the first that fails ends
 * the node; items and properties report every member that fails.
 * @param {*} value
 * @param {*} schema
 * @param {string} path
 * @param {Array<{path:string, message:string}>} out
 * @return {boolean} whether the value holds
 */
function schemaNode(value, schema, path, out, rootSchema = EXECUTION_SCHEMA) {
    if (schema === true || schema === undefined) return true;
    if (schema === false) {
        out.push({ path, message: 'không được có giá trị này' });
        return false;
    }
    const fail = (message, at = path) => {
        out.push({ path: at, message });
        return false;
    };
    if (schema.type !== undefined && !schemaTypeMatches(value, schema.type)) {
        return fail(`cần kiểu ${[].concat(schema.type).join(' | ')}, nhận ${show(value)}`);
    }
    if (Object.prototype.hasOwnProperty.call(schema, 'const') && !(same(schema.const, value) && Array.isArray(schema.const) === Array.isArray(value))) {
        return fail(`phải là ${show(schema.const)}, nhận ${show(value)}`);
    }
    if (Array.isArray(schema.enum) && !schema.enum.some((one) => same(one, value) && Array.isArray(one) === Array.isArray(value))) {
        return fail(`phải là một trong ${show(schema.enum)}, nhận ${show(value)}`);
    }
    const type = jsonType(value);
    if (type === 'string') {
        const length = [...value].length;
        if (Number.isInteger(schema.minLength) && length < schema.minLength) return fail(`cần ít nhất ${schema.minLength} ký tự`);
        if (Number.isInteger(schema.maxLength) && length > schema.maxLength) return fail(`nhiều nhất ${schema.maxLength} ký tự`);
        if (typeof schema.pattern === 'string' && !new RegExp(schema.pattern, 'u').test(value)) return fail(`${show(value)} không khớp mẫu ${schema.pattern}`);
    }
    if (type === 'integer' || type === 'number') {
        if (isNumber(schema.minimum) && value < schema.minimum) return fail(`không được nhỏ hơn ${schema.minimum}, nhận ${value}`);
        if (isNumber(schema.maximum) && value > schema.maximum) return fail(`không được lớn hơn ${schema.maximum}, nhận ${value}`);
        if (isNumber(schema.exclusiveMinimum) && value <= schema.exclusiveMinimum) return fail(`phải lớn hơn ${schema.exclusiveMinimum}, nhận ${value}`);
        if (isNumber(schema.exclusiveMaximum) && value >= schema.exclusiveMaximum) return fail(`phải nhỏ hơn ${schema.exclusiveMaximum}, nhận ${value}`);
    }
    if (type === 'array') {
        if (Number.isInteger(schema.minItems) && value.length < schema.minItems) return fail(`cần ít nhất ${schema.minItems} phần tử, có ${value.length}`);
        if (Number.isInteger(schema.maxItems) && value.length > schema.maxItems) return fail(`nhiều nhất ${schema.maxItems} phần tử, có ${value.length}`);
        if (schema.items !== undefined) {
            let held = true;
            value.forEach((item, index) => {
                held = schemaNode(item, schema.items, `${path}/${index}`, out, rootSchema) && held;
            });
            if (!held) return false;
        }
    }
    if (type === 'object') {
        if (Array.isArray(schema.required)) {
            const missing = schema.required.filter((key) => !Object.prototype.hasOwnProperty.call(value, key));
            if (missing.length > 0) return fail(`thiếu trường bắt buộc ${missing.join(', ')}`);
        }
        if (schema.propertyNames !== undefined) {
            const bad = Object.keys(value).find((key) => !schemaNode(key, schema.propertyNames, path, [], rootSchema));
            if (bad !== undefined) return fail(`tên khoá ${show(bad)} không hợp lệ`);
        }
        const properties = isObject(schema.properties) ? schema.properties : {};
        let held = true;
        for (const [key, inner] of Object.entries(properties)) {
            if (Object.prototype.hasOwnProperty.call(value, key)) held = schemaNode(value[key], inner, `${path}/${step(key)}`, out, rootSchema) && held;
        }
        if (!held) return false;
        if (schema.additionalProperties !== undefined) {
            const extra = Object.keys(value).filter((key) => !Object.prototype.hasOwnProperty.call(properties, key));
            if (schema.additionalProperties === false && extra.length > 0) return fail(`không nhận trường ${extra.join(', ')}`);
            if (isObject(schema.additionalProperties)) {
                for (const key of extra) held = schemaNode(value[key], schema.additionalProperties, `${path}/${step(key)}`, out, rootSchema) && held;
                if (!held) return false;
            }
        }
    }
    if (schema.if !== undefined) {
        const branch = schemaNode(value, schema.if, path, [], rootSchema) ? schema.then : schema.else;
        if (branch !== undefined && !schemaNode(value, branch, path, out, rootSchema)) return false;
    }
    if (Array.isArray(schema.allOf)) {
        for (const inner of schema.allOf) if (!schemaNode(value, inner, path, out, rootSchema)) return false;
    }
    if (Array.isArray(schema.anyOf) && !schema.anyOf.some((inner) => schemaNode(value, inner, path, [], rootSchema))) return fail('không khớp dạng nào được phép');
    if (Array.isArray(schema.oneOf) && schema.oneOf.filter((inner) => schemaNode(value, inner, path, [], rootSchema)).length !== 1) return fail('phải khớp đúng một dạng được phép');
    if (typeof schema.$ref === 'string' && !schemaNode(value, resolveRef(schema.$ref, rootSchema), path, out, rootSchema)) return false;
    return true;
}

/**
 * The violations of the released execution schema, each at the pointer of the value that breaks it.
 * @param {*} execution
 * @param {?string} shotId
 * @return {Array<object>} problems with code execution.schema
 */
export function schemaProblems(execution, shotId = null) {
    const out = [];
    const rootSchema = ({ '1.1.0': EXECUTION_SCHEMA_1_1, '1.2.0': EXECUTION_SCHEMA_1_2, '1.3.0': EXECUTION_SCHEMA_1_3, '1.4.0': EXECUTION_SCHEMA_1_4, '1.5.0': EXECUTION_SCHEMA_1_5, '1.6.0': EXECUTION_SCHEMA_1_6, '1.7.0': EXECUTION_SCHEMA_1_7 })[execution?.schema_version] || EXECUTION_SCHEMA;
    schemaNode(execution, rootSchema, '', out, rootSchema);
    return out.slice(0, MAX_SCHEMA_ERRORS).map((error) => executionProblem({ code: 'execution.schema', shot_id: shotId, path: error.path, message: `Sai schema execution: ${error.message}` }));
}

/**
 * A tolerance entry by key (top-level key of the tolerances document).
 * @param {object|null} tolerances the tolerances document
 * @param {string} key
 * @return {object|null}
 */
export function tolerance(tolerances, key) {
    if (!isObject(tolerances) || TOLERANCE_HEADER.includes(key)) return null;
    return isObject(tolerances[key]) ? tolerances[key] : null;
}

/**
 * The measured values of a sample its tolerance refuses, as Moto3DTolerances::violations().
 * @param {object|null} tolerances the tolerances document
 * @param {string} key
 * @param {Object<string, number>} sample measured values by the names of the checks of the entry
 * @return {Array<{measure:string, operator:string, limit:string, expected:?number, actual:*}>} also every value the entry does not check or that is not a number (limit '' then)
 */
export function toleranceViolations(tolerances, key, sample) {
    const entry = tolerance(tolerances, key);
    if (!entry) throw new Error(`Bộ dung sai 3D không có mục ${key}.`);
    const out = [];
    for (const [measure, value] of Object.entries(sample)) {
        const rule = isObject(entry.checks) ? entry.checks[measure] : undefined;
        const operator = isObject(rule) ? (Object.keys(rule)[0] ?? '') : '';
        const limit = isObject(rule) ? String(rule[operator] ?? '') : '';
        const bound = entry[limit];
        if (!TOLERANCE_OPERATORS.includes(operator) || !isNumber(bound) || !isNumber(value)) {
            out.push({ measure, operator, limit: '', expected: isNumber(bound) ? bound : null, actual: value });
            continue;
        }
        if (operator === 'le' ? value > bound : value < bound) out.push({ measure, operator, limit, expected: bound, actual: value });
    }
    return out;
}

/**
 * How many exported frames n (at n * 1000 / fps ms) lie at or after `from`, before the end of the step, at or before
 * `until` and at or before the last frame, and the first of them.
 * @param {number} from
 * @param {number} end the end of the step
 * @param {?number} until
 * @param {number} fps
 * @param {number} frameCount
 * @return {[number, number]}
 */
export function framesInside(from, end, until, fps, frameCount) {
    if (frameCount <= 0 || fps <= 0) return [0, 0];
    const first = Math.max(0, Math.ceil((from * fps) / 1000 - EPSILON));
    let last = Math.min(frameCount - 1, Math.ceil((end * fps) / 1000 - EPSILON) - 1);
    if (until !== null && until !== undefined) last = Math.min(last, Math.floor((until * fps) / 1000 + EPSILON));
    return [Math.max(0, last - first + 1), first];
}

/**
 * @param {*} value
 * @param {string} type
 * @return {boolean} whether a value has the type a parameter schema names
 */
function parameterTyped(value, type) {
    if (type === 'object') return isObject(value);
    if (type === 'array') return Array.isArray(value);
    if (type === 'string') return typeof value === 'string';
    if (type === 'boolean') return typeof value === 'boolean';
    if (type === 'null') return value === null;
    if (type === 'integer') return Number.isInteger(value);
    if (type === 'number') return isNumber(value);
    return false;
}

/**
 * A small JSON Schema validator for the parameter schema of a behavior, the same as
 * Moto3DExecutionCheck::parameterErrors(): type, properties, required, enum, minimum, maximum, items, minItems,
 * maxItems, additionalProperties (false only); default, description, title, unit, $comment as annotations; any other
 * keyword is a violation of the schema itself. Defaults are not applied.
 * @param {*} value
 * @param {*} schema
 * @param {string} path
 * @return {Array<{path:string, message:string, expected:*, actual:*}>}
 */
export function parameterErrors(value, schema, path) {
    const out = [];
    validateParameter(value, schema, path, out);
    return out;
}

/**
 * @param {*} value
 * @param {*} schema
 * @param {string} path
 * @param {Array<object>} out
 * @return {void}
 */
function validateParameter(value, schema, path, out) {
    const fail = (message, expected = null, actual = null, at = path) => out.push({ path: at, message, expected, actual });
    if (!isObject(schema)) {
        fail('schema tham số của động tác không hợp lệ.');
        return;
    }
    const unknown = Object.keys(schema).filter((keyword) => !PARAMETER_KEYWORDS.includes(keyword));
    if (unknown.length > 0) {
        fail(`schema tham số của động tác dùng từ khoá ngoài tập hỗ trợ: ${unknown.join(', ')}.`, PARAMETER_KEYWORDS, unknown);
        return;
    }
    if (schema.type !== undefined) {
        const types = [].concat(schema.type);
        if (!types.some((type) => parameterTyped(value, String(type)))) {
            fail(`cần kiểu ${types.join(' | ')}, nhận ${show(value)}.`, types, value);
            return;
        }
    }
    if (Array.isArray(schema.enum) && !schema.enum.some((one) => same(one, value) && (Array.isArray(one) || isObject(one)) === (Array.isArray(value) || isObject(value)))) {
        fail(`phải là một trong ${show(schema.enum)}, nhận ${show(value)}.`, schema.enum, value);
        return;
    }
    if (isNumber(value)) {
        if (isNumber(schema.minimum) && value < schema.minimum) fail(`không được nhỏ hơn ${schema.minimum}, nhận ${show(value)}.`, schema.minimum, value);
        if (isNumber(schema.maximum) && value > schema.maximum) fail(`không được lớn hơn ${schema.maximum}, nhận ${show(value)}.`, schema.maximum, value);
        return;
    }
    if (Array.isArray(value)) {
        if (Number.isInteger(schema.minItems) && value.length < schema.minItems) fail(`cần ít nhất ${schema.minItems} phần tử, nhận ${value.length}.`, schema.minItems, value.length);
        if (Number.isInteger(schema.maxItems) && value.length > schema.maxItems) fail(`nhiều nhất ${schema.maxItems} phần tử, nhận ${value.length}.`, schema.maxItems, value.length);
        if (schema.items !== undefined) value.forEach((item, index) => validateParameter(item, schema.items, `${path}/${index}`, out));
    }
    if (isObject(value)) {
        for (const key of Array.isArray(schema.required) ? schema.required : []) {
            if (!Object.prototype.hasOwnProperty.call(value, key)) fail(`thiếu tham số ${key}.`, key, null);
        }
        const properties = isObject(schema.properties) ? schema.properties : {};
        for (const [key, item] of Object.entries(value)) {
            if (Object.prototype.hasOwnProperty.call(properties, key)) validateParameter(item, properties[key], `${path}/${step(key)}`, out);
            else if (schema.additionalProperties === false) fail(`động tác không nhận tham số ${key}.`, Object.keys(properties), key, `${path}/${step(key)}`);
        }
    }
}

/**
 * @param {object|null} model
 * @return {string[]} the parts present in the manifest
 */
function presentParts(model) {
    return (isObject(model) && Array.isArray(model.parts) ? model.parts : [])
        .filter((part) => isObject(part) && part.present === true)
        .map((part) => String(part.part_id));
}

/**
 * @param {object|null} plan
 * @return {string[]} every tool:<id> the plan names in its actions and attachments, and the gear and props its people wear and hold from the start (initial_state.carried)
 */
function planTools(plan) {
    const tools = [];
    const carried = isObject(plan) && isObject(plan.initial_state) && isObject(plan.initial_state.carried) ? plan.initial_state.carried : {};
    for (const list of ['worn', 'held']) {
        for (const row of Array.isArray(carried[list]) ? carried[list] : []) if (isObject(row) && typeof row.item === 'string') tools.push(row.item);
    }
    for (const action of isObject(plan) && Array.isArray(plan.actions) ? plan.actions : []) {
        if (isObject(action) && typeof action.object === 'string' && action.object.startsWith('tool:')) tools.push(action.object);
    }
    for (const row of isObject(plan) && Array.isArray(plan.attachments) ? plan.attachments : []) {
        if (isObject(row) && typeof row.child === 'string' && row.child.startsWith('tool:')) tools.push(row.child);
    }
    return [...new Set(tools)];
}

/**
 * @param {Array<object>} steps
 * @return {Array<{step_id:string, start_ms:number, end_ms:number, event_ids:string[], actor_ids:string[]}>}
 */
function normalSteps(steps) {
    return steps.filter(isObject).map((item) => ({
        step_id: String(item.step_id ?? item.id ?? ''),
        start_ms: Math.trunc(Number(item.start_ms ?? 0)),
        end_ms: Math.trunc(Number(item.end_ms ?? 0)),
        event_ids: (Array.isArray(item.event_ids) ? item.event_ids : []).map(String),
        actor_ids: (Array.isArray(item.actor_ids) ? item.actor_ids : []).map(String),
    }));
}

/**
 * @param {object|null} plan
 * @return {Array<object>} the steps the actions of the plan give, when the approved steps are not handed in
 */
function planSteps(plan) {
    const steps = new Map();
    for (const action of isObject(plan) && Array.isArray(plan.actions) ? plan.actions : []) {
        if (!isObject(action) || typeof action.id !== 'string') continue;
        if (!steps.has(action.id)) {
            steps.set(action.id, { step_id: action.id, start_ms: Math.trunc(action.start_ms), end_ms: Math.trunc(action.end_ms), event_ids: [...(action.event_ids || [])], actor_ids: [] });
        }
        const entry = steps.get(action.id);
        if ((action.actor ?? 'vehicle') !== 'vehicle' && !entry.actor_ids.includes(action.actor)) entry.actor_ids.push(String(action.actor));
    }
    return [...steps.values()];
}

/**
 * @param {string} name behaviors | props | tolerances
 * @param {object} options
 * @return {{document:?object, sha256:?string, version:?string}} a library as the options hand it in
 */
function library(name, options) {
    const document = isObject(options[name]) ? options[name] : null;
    const sha256 = typeof options[`${name}_sha256`] === 'string' ? options[`${name}_sha256`] : null;
    const given = typeof options[`${name}_version`] === 'string' ? options[`${name}_version`] : null;
    return { document, sha256, version: given ?? (document && typeof document.version === 'string' ? document.version : null) };
}

/**
 * @param {object|null} plan
 * @return {boolean} whether the expected results of the plan are read over the windows of the source (a plan of REQUIREMENT_VERSIONS): a result a requirement links over its window (visible_from_ms to visible_until_ms, never cut at the end of its step), any other result as a state reached on a frame before its step ends
 */
export function sourceWindows(plan) {
    return isObject(plan) && REQUIREMENT_VERSIONS.includes(plan.schema_version);
}

/**
 * @param {object|null} plan
 * @return {boolean} whether every requirement of the plan is met on its min_frames frames really measured (a plan of COUNTED_VERSIONS, visibility rules v3): the camera check and the ID pass measure every frame of its window, and fewer frames measured fail it; a plan of before lowers min_frames to the frames measured, as it was checked
 */
export function countedFrames(plan) {
    return isObject(plan) && COUNTED_VERSIONS.includes(plan.schema_version);
}

/**
 * @param {object|null} plan
 * @return {Map<string, {requirement_id:string, mandatory:boolean}>} for each expected result a requirement of composition.required links (links.expected_results), the first such requirement in the order of the plan (Moto3DExecutionCheck::resultRequirements())
 */
export function resultRequirements(plan) {
    const found = new Map();
    const required = isObject(plan) && isObject(plan.composition) && Array.isArray(plan.composition.required) ? plan.composition.required : [];
    for (const requirement of required) {
        if (!isObject(requirement) || typeof requirement.id !== 'string') continue;
        const links = isObject(requirement.links) && Array.isArray(requirement.links.expected_results) ? requirement.links.expected_results : [];
        for (const id of links) if (!found.has(String(id))) found.set(String(id), { requirement_id: requirement.id, mandatory: requirement.mandatory === true });
    }
    return found;
}

/**
 * @param {object} execution
 * @param {object|null} plan
 * @param {object|null} model
 * @param {object} options
 * @return {object} what the checks read besides the document, as Moto3DExecutionCheck::world()
 */
function world(execution, plan, model, options) {
    const output = isObject(plan) && isObject(plan.output) ? plan.output : {};
    const fps = Math.trunc(Number(options.fps ?? output.fps ?? 24));
    const duration = Math.trunc(Number(options.duration_ms ?? output.duration_ms ?? 0));
    const frameCount = Math.floor((duration * Math.max(1, fps)) / 1000);
    const parts = new Set((Array.isArray(options.model_parts) ? options.model_parts : presentParts(model)).map((part) => String(part).replace(/^part:/, '')));
    const components = isObject(plan) && isObject(plan.environment) && isObject(plan.environment.instance) && Array.isArray(plan.environment.instance.components)
        ? plan.environment.instance.components.map((component) => component && component.id) : [];
    const objects = new Set((Array.isArray(options.environment_objects) ? options.environment_objects : components)
        .map((object) => String(object).replace(/^object:/, '')).filter((id) => OBJECT_ID.test(id)));
    const people = isObject(plan) && isObject(plan.initial_state) && Array.isArray(plan.initial_state.characters) ? plan.initial_state.characters.map((person) => person && person.id) : [];
    const characters = new Set((Array.isArray(options.characters) ? options.characters : people).map((person) => String(person).replace(/^character:/, '')));
    const tools = [...new Set((Array.isArray(options.plan_tools) ? options.plan_tools : planTools(plan)).map((tool) => (String(tool).startsWith('tool:') ? String(tool) : `tool:${tool}`)))];
    const componentTypes = new Map();
    for (const component of isObject(plan) && isObject(plan.environment) && isObject(plan.environment.instance) && Array.isArray(plan.environment.instance.components) ? plan.environment.instance.components : []) {
        if (isObject(component) && typeof component.id === 'string' && typeof component.type === 'string') componentTypes.set(component.id, component.type);
    }
    return {
        component_types: componentTypes,
        source_windows: sourceWindows(plan),
        result_requirements: resultRequirements(plan),
        shot_id: typeof execution.shot_id === 'string' ? execution.shot_id : null,
        fps,
        duration_ms: duration,
        frame_count: frameCount,
        last_frame_ms: isNumber(options.last_frame_ms) ? options.last_frame_ms : (Math.max(0, frameCount - 1) * 1000) / Math.max(1, fps),
        steps: Array.isArray(options.approved_steps) ? normalSteps(options.approved_steps) : planSteps(plan),
        parts,
        tools,
        objects,
        characters,
        draft: options.draft === true,
        plan_id: typeof options.plan_id === 'string' ? options.plan_id : null,
        plan_sha256: typeof options.plan_sha256 === 'string' ? options.plan_sha256 : null,
        source_fingerprint: typeof options.source_fingerprint === 'string' ? options.source_fingerprint : null,
        compiler: typeof options.compiler === 'string' ? options.compiler : COMPILER,
        behaviors: library('behaviors', options),
        props: library('props', options),
        tolerances: library('tolerances', options),
    };
}

/**
 * @param {object} execution
 * @return {{bindings:Map<string, {index:number, binding:object}>, duplicates:Set<number>, points:Set<string>, resources:Map<string, object>}}
 */
function indexOf(execution) {
    const index = { bindings: new Map(), duplicates: new Set(), points: new Set(), resources: new Map() };
    execution.bindings.forEach((binding, i) => {
        if (index.bindings.has(binding.binding_id)) index.duplicates.add(i);
        else index.bindings.set(binding.binding_id, { index: i, binding });
    });
    for (const point of execution.interaction_points) index.points.add(point.id);
    for (const resource of execution.resources) if (!index.resources.has(resource.id)) index.resources.set(resource.id, resource);
    return index;
}

/**
 * @param {object} w
 * @param {?object} binding
 * @param {?string} bindingId
 * @return {object} the fields of a problem that name the binding, its step, its actor and its events
 */
function about(w, binding, bindingId = null) {
    return binding
        ? { shot_id: w.shot_id, step_id: binding.step_id, actor: binding.actor, event_ids: binding.event_ids, binding_id: binding.binding_id }
        : { shot_id: w.shot_id, binding_id: bindingId };
}

/**
 * @param {object} execution
 * @param {object|null} plan
 * @param {object} w
 * @return {Array<object>}
 */
function pinProblems(execution, plan, w) {
    const out = [];
    const pins = execution.pins;
    const mismatch = (path, expected, actual, message, code = 'execution.pin_mismatch') => out.push(executionProblem({ shot_id: w.shot_id, code, path, expected, actual, message }));
    const given = isObject(plan) ? plan : {};
    if (typeof given.project_id === 'string' && given.project_id !== execution.project_id) mismatch('/project_id', given.project_id, execution.project_id, 'execution thuộc dự án khác với kế hoạch.');
    if (typeof given.shot_id === 'string' && given.shot_id !== execution.shot_id) mismatch('/shot_id', given.shot_id, execution.shot_id, 'execution thuộc shot khác với kế hoạch.');
    if (typeof given.model_id === 'string' && given.model_id !== pins.model_id) mismatch('/pins/model_id', given.model_id, pins.model_id, 'execution ghim mô hình 3D khác với mô hình kế hoạch dùng.');
    if (typeof given.model_sha256 === 'string' && bare(given.model_sha256) !== bare(pins.model_sha256)) mismatch('/pins/model_sha256', given.model_sha256, pins.model_sha256, 'hash mô hình 3D execution ghim khác hash kế hoạch ghim.');
    for (const key of ['plan_id', 'plan_sha256']) {
        if (pins[key] === null && !w.draft) mismatch(`/pins/${key}`, 'đã ghim', null, `execution đã lưu phải ghim ${key} của kế hoạch (chỉ bản nháp trước khi áp dụng mới để null).`);
    }
    if (pins.plan_id !== null && w.plan_id !== null && pins.plan_id !== w.plan_id) mismatch('/pins/plan_id', w.plan_id, pins.plan_id, 'execution ghim một revision kế hoạch khác.');
    if (pins.plan_sha256 !== null && w.plan_sha256 !== null && bare(pins.plan_sha256) !== bare(w.plan_sha256)) mismatch('/pins/plan_sha256', `sha256:${bare(w.plan_sha256)}`, pins.plan_sha256, 'hash kế hoạch execution ghim khác hash của kế hoạch hiện tại.');
    if (w.source_fingerprint !== null && bare(w.source_fingerprint) !== bare(pins.source_fingerprint)) {
        mismatch('/pins/source_fingerprint', w.source_fingerprint, pins.source_fingerprint, 'nguồn đã duyệt của shot đã đổi từ lúc lập execution — cần lập lại.', 'execution.source_changed');
    }
    for (const [name, label] of [['behaviors', 'thư viện động tác'], ['props', 'thư viện đạo cụ'], ['tolerances', 'bộ dung sai']]) {
        const known = w[name];
        if (known.version !== null && pins[name].version !== known.version) mismatch(`/pins/${name}/version`, known.version, pins[name].version, `execution ghim ${label} phiên bản khác bản hiện hành.`);
        if (known.sha256 !== null && bare(known.sha256) !== bare(pins[name].sha256)) mismatch(`/pins/${name}/sha256`, `sha256:${bare(known.sha256)}`, pins[name].sha256, `${label} đã đổi từ lúc lập execution (hash khác).`);
    }
    if (pins.compiler !== w.compiler) mismatch('/pins/compiler', w.compiler, pins.compiler, 'execution được biên dịch bằng bộ biên dịch khác bản hiện hành.');
    if (pins.checker !== CHECKER) mismatch('/pins/checker', CHECKER, pins.checker, 'execution ghim bộ kiểm khác bản hiện hành.');
    return out;
}

/**
 * @param {object} execution
 * @param {object} w
 * @return {Array<object>} an id written twice in its list
 */
function duplicateProblems(execution, w) {
    const out = [];
    for (const list of ID_LISTS) {
        const seen = new Set();
        execution[list].forEach((item, i) => {
            if (seen.has(item.id)) out.push(executionProblem({ code: 'execution.id_duplicate', shot_id: w.shot_id, binding_id: item.binding_id ?? null, path: `/${list}/${i}/id`, actual: item.id, message: `id ${item.id} đã có trong ${list} — mỗi id chỉ một lần.` }));
            seen.add(item.id);
        });
    }
    return out;
}

/**
 * @param {object} execution
 * @param {object} w
 * @param {object} index
 * @return {Array<object>} bindings against the approved (step, actor) pairs; a phase used twice for one event
 */
function bindingProblems(execution, w, index) {
    const out = [];
    const wanted = new Map();
    for (const item of w.steps) {
        for (const actor of item.actor_ids.length === 0 ? ['vehicle'] : item.actor_ids) wanted.set(`${item.step_id}.${actor}`, { ...item, actor });
    }
    const present = new Set();
    execution.bindings.forEach((binding, i) => {
        const fields = about(w, binding);
        if (index.duplicates.has(i)) {
            out.push(executionProblem({ ...fields, code: 'execution.binding_extra', path: `/bindings/${i}`, actual: binding.binding_id, message: `binding ${binding.binding_id} đã có — mỗi cặp step–actor đúng một binding.` }));
            return;
        }
        if (binding.binding_id !== `${binding.step_id}.${binding.actor}`) {
            out.push(executionProblem({ ...fields, code: 'execution.step_mismatch', path: `/bindings/${i}/binding_id`, expected: `${binding.step_id}.${binding.actor}`, actual: binding.binding_id, message: 'binding_id phải là <step_id>.<actor>.' }));
        }
        const key = `${binding.step_id}.${binding.actor}`;
        const item = wanted.get(key);
        if (!item) {
            out.push(executionProblem({ ...fields, code: 'execution.binding_extra', path: `/bindings/${i}`, actual: key, message: `action timeline đã duyệt không có cặp ${binding.step_id}–${binding.actor}.` }));
            return;
        }
        present.add(key);
        if (binding.start_ms !== item.start_ms || binding.end_ms !== item.end_ms || !same(binding.event_ids, item.event_ids)) {
            out.push(executionProblem({
                ...fields,
                code: 'execution.step_mismatch',
                path: `/bindings/${i}`,
                t_ms: item.start_ms,
                expected: { start_ms: item.start_ms, end_ms: item.end_ms, event_ids: item.event_ids },
                actual: { start_ms: binding.start_ms, end_ms: binding.end_ms, event_ids: binding.event_ids },
                message: `binding phải giữ đúng ${item.start_ms}–${item.end_ms} ms và sự kiện ${item.event_ids.join(', ') || '—'} của bước ${item.step_id}.`,
            }));
        }
    });
    for (const [key, item] of wanted) {
        if (!present.has(key)) {
            out.push(executionProblem({ code: 'execution.binding_missing', shot_id: w.shot_id, step_id: item.step_id, actor: item.actor, event_ids: item.event_ids, binding_id: key, t_ms: item.start_ms, path: '/bindings', expected: key, message: `thiếu binding của ${item.actor} cho bước ${item.step_id} (${item.start_ms}–${item.end_ms} ms).` }));
        }
    }
    const phases = new Map();
    execution.bindings.forEach((binding, i) => {
        if (index.duplicates.has(i)) return;
        for (const event of binding.event_ids) {
            const key = `${event}|${binding.phase}`;
            if (phases.has(key) && phases.get(key) !== binding.binding_id) {
                out.push(executionProblem({ ...about(w, binding), code: 'execution.id_duplicate', path: `/bindings/${i}/phase`, actual: binding.phase, message: `phase ${binding.phase} của sự kiện ${event} đã dùng cho ${phases.get(key)} — mỗi phần diễn của một sự kiện một phase.` }));
                break;
            }
            phases.set(key, binding.binding_id);
        }
    });
    return out;
}

/**
 * @param {string} ref
 * @param {string[]} kinds the reference kinds the field takes
 * @param {object} w
 * @param {object} index
 * @return {?string} why the reference names nothing; null when it resolves
 */
function unresolved(ref, kinds, w, index) {
    if (ref === 'vehicle' || ref === 'world') return kinds.includes(ref) ? null : `${ref} không dùng được ở đây.`;
    const effector = /^(CH[0-9]{2})\.(hand_l|hand_r|foot_l|foot_r|head)$/.exec(ref);
    if (effector) return !kinds.includes('effector') ? `${ref} không dùng được ở đây.` : (w.characters.has(effector[1]) ? null : `${effector[1]} không phải người của shot.`);
    const colon = ref.indexOf(':');
    const kind = colon < 0 ? ref : ref.slice(0, colon);
    const rest = colon < 0 ? '' : ref.slice(colon + 1);
    if (!kinds.includes(kind)) return `${ref} không dùng được ở đây.`;
    if (kind === 'part') return w.parts.has(rest) ? null : `mô hình 3D không có part ${rest} (hoặc part vắng mặt).`;
    if (kind === 'object') return w.objects.has(rest) ? null : `bối cảnh không có thành phần ${rest}.`;
    if (kind === 'tool') return index.resources.has(ref) ? null : `execution không có resource ${ref}.`;
    if (kind === 'character') return w.characters.has(rest) ? null : `${rest} không phải người của shot.`;
    if (kind === 'point') return index.points.has(ref) ? null : `execution không có điểm tương tác ${ref}.`;
    if (kind === 'hand') {
        const hand = /^(CH[0-9]{2})\.(l|r|hand_l|hand_r)$/.exec(rest);
        return hand && w.characters.has(hand[1]) ? null : `${ref}: không phải tay của người trong shot.`;
    }
    return `${ref} không phải một tham chiếu của hợp đồng.`;
}

/**
 * @param {object} execution
 * @param {object} w
 * @param {object} index
 * @return {Array<object>} every reference that names nothing; a plan prop without its resource; an item whose actor or events are not its binding's
 */
function referenceProblems(execution, w, index) {
    const out = [];
    const ref = ['vehicle', 'part', 'object', 'tool', 'character', 'point'];
    const check = (value, kinds, path, fields) => {
        if (value === null || value === undefined) return;
        const why = unresolved(String(value), kinds, w, index);
        if (why !== null) out.push(executionProblem({ ...fields, code: 'execution.ref_missing', path, actual: value, message: why }));
    };
    execution.bindings.forEach((binding, i) => {
        if (index.duplicates.has(i)) return;
        const fields = about(w, binding);
        for (const [role, value] of Object.entries(binding.objects)) check(String(value), ref, `/bindings/${i}/objects/${role}`, fields);
        if (isObject(binding.continues) && binding.continues.shot_id === w.shot_id) {
            out.push(executionProblem({ ...fields, code: 'execution.ref_missing', path: `/bindings/${i}/continues/shot_id`, actual: binding.continues.shot_id, message: 'continues phải trỏ tới binding của một shot khác.' }));
        }
    });
    execution.resources.forEach((resource, k) => check(resource.parent_at_start, ['vehicle', 'world', 'part', 'hand', 'object'], `/resources/${k}/parent_at_start`, { shot_id: w.shot_id }));
    execution.interaction_points.forEach((point, k) => check(point.frame, ['vehicle', 'world', 'part', 'object', 'tool', 'hand'], `/interaction_points/${k}/frame`, { shot_id: w.shot_id }));
    const tolerances = isObject(w.tolerances.document) ? w.tolerances.document : {};
    for (const [list, label] of Object.entries(ITEM_LISTS)) {
        execution[list].forEach((item, k) => {
            const owner = index.bindings.has(item.binding_id) ? index.bindings.get(item.binding_id).binding : null;
            const fields = about(w, owner, item.binding_id);
            const at = `/${list}/${k}`;
            if (owner === null) out.push(executionProblem({ ...fields, code: 'execution.ref_missing', path: `${at}/binding_id`, actual: item.binding_id, message: `${label} ${item.id} thuộc binding ${item.binding_id} không có trong execution.` }));
            let checks;
            if (list === 'deformations' || list === 'mechanisms') checks = [['target', item.target, ref]];
            else if (list === 'surface_events') checks = [['target', item.target, ref], ['drawn_by', item.drawn_by, ['effector', 'tool']]];
            else if (list === 'hand_actions') checks = [['actor', `character:${item.actor}`, ['character']], ['holds', item.holds, ref]];
            else if (list === 'constraints') checks = [['subject', item.subject, [...ref, 'effector']], ['target', item.target, ref], ['params/item', isObject(item.params) && typeof item.params.item === 'string' ? item.params.item : null, ['tool']]];
            else checks = [['subject', item.subject, [...ref, 'effector']]];
            for (const [field, value, kinds] of checks) check(value, kinds, `${at}/${field}`, fields);
            if (list === 'constraints' && !TOLERANCE_HEADER.includes(item.tolerance) && !isObject(tolerances[item.tolerance])) {
                out.push(executionProblem({ ...fields, code: 'execution.ref_missing', path: `${at}/tolerance`, actual: item.tolerance, message: `bộ dung sai không có mục ${item.tolerance}.` }));
            }
            if (owner === null) return;
            if (list === 'hand_actions' && item.actor !== owner.actor) {
                out.push(executionProblem({ ...fields, code: 'execution.step_mismatch', path: `${at}/actor`, expected: owner.actor, actual: item.actor, message: `dáng tay ${item.id} phải là tay của ${owner.actor}, người của binding.` }));
            }
            if (list === 'expected_results' && item.event_ids.some((event) => !owner.event_ids.includes(event))) {
                out.push(executionProblem({ ...fields, code: 'execution.step_mismatch', path: `${at}/event_ids`, expected: owner.event_ids, actual: item.event_ids, message: `kết quả ${item.id} chỉ được nêu sự kiện của bước mình.` }));
            }
        });
    }
    for (const tool of w.tools) {
        if (!index.resources.has(tool)) out.push(executionProblem({ code: 'execution.ref_missing', shot_id: w.shot_id, path: '/resources', expected: tool, message: `kế hoạch dùng ${tool} nhưng execution không có resource dựng nó.` }));
    }
    return out;
}

/**
 * @param {object} execution
 * @param {object} w
 * @param {object} index
 * @return {Array<object>} spans that run backwards or leave their binding or the shot, keys out of order, segments not contiguous inside their binding
 */
function timeProblems(execution, w, index) {
    const out = [];
    const order = (fields, path, t, message, code = 'execution.time_order') => out.push(executionProblem({ ...fields, code, path, t_ms: t, message }));
    execution.bindings.forEach((binding, i) => {
        if (index.duplicates.has(i)) return;
        const fields = about(w, binding);
        const start = binding.start_ms;
        const end = binding.end_ms;
        if (start >= end || (w.duration_ms > 0 && end > w.duration_ms)) order(fields, `/bindings/${i}`, start, `binding ${start}–${end} ms phải có độ dài và nằm trong shot 0–${w.duration_ms} ms.`);
        let previous = null;
        binding.segments.forEach((segment, k) => {
            let why = null;
            if (segment.start_ms >= segment.end_ms) why = `chặng ${segment.stage} ${segment.start_ms}–${segment.end_ms} ms không có độ dài.`;
            else if (previous === null && segment.start_ms < start) why = `chặng ${segment.stage} bắt đầu trước binding (${start} ms).`;
            else if (previous !== null && segment.start_ms !== previous) why = `chặng ${segment.stage} phải bắt đầu đúng lúc chặng trước kết thúc (${previous} ms).`;
            else if (segment.end_ms > end) why = `chặng ${segment.stage} kết thúc sau binding (${end} ms).`;
            if (why !== null) order(fields, `/bindings/${i}/segments/${k}`, segment.start_ms, why, 'execution.segment_order');
            previous = segment.end_ms;
        });
    });
    for (const [list, label] of Object.entries(ITEM_LISTS)) {
        execution[list].forEach((item, k) => {
            const owner = index.bindings.has(item.binding_id) ? index.bindings.get(item.binding_id).binding : null;
            if (owner === null) return;
            const fields = about(w, owner);
            const at = `/${list}/${k}`;
            const [start, end] = itemSpan(w, owner, list, item);
            const span = `binding ${owner.binding_id} (${start}–${end} ms)`;
            if (list === 'deformations' || list === 'mechanisms') {
                let before = null;
                item.keys.forEach((key, j) => {
                    if (key.t_ms < start || key.t_ms > end) order(fields, `${at}/keys/${j}/t_ms`, key.t_ms, `khoá ${key.t_ms} ms của ${label} ${item.id} nằm ngoài ${span}.`);
                    else if (before !== null && key.t_ms <= before) order(fields, `${at}/keys/${j}/t_ms`, key.t_ms, `các khoá của ${label} ${item.id} phải tăng dần, không trùng thời điểm.`);
                    before = key.t_ms;
                });
                return;
            }
            if (list === 'expected_results') {
                if (item.visible_from_ms < start || item.visible_from_ms > end) order(fields, `${at}/visible_from_ms`, item.visible_from_ms, `kết quả ${item.id} phải bắt đầu hiện trong ${span}.`);
                if (item.visible_until_ms !== null && item.visible_until_ms < item.visible_from_ms) order(fields, `${at}/visible_until_ms`, item.visible_until_ms, `kết quả ${item.id} hết hiện trước khi bắt đầu hiện.`);
                return;
            }
            let why = null;
            if (item.start_ms > item.end_ms) why = [at, `${label} ${item.id} kết thúc trước khi bắt đầu.`];
            else if (item.start_ms < start) why = [`${at}/start_ms`, `${label} ${item.id} bắt đầu trước ${span}.`];
            else if (item.end_ms > end) why = [`${at}/end_ms`, `${label} ${item.id} kết thúc sau ${span}.`];
            else if (list === 'surface_events' && item.start_ms === item.end_ms && item.reveal !== 'at_end') why = [`${at}/end_ms`, `dấu bề mặt ${item.id} hiện dần (${item.reveal}) cần thời lượng lớn hơn 0.`];
            else if (list === 'hand_actions' && item.blend_ms > item.end_ms - item.start_ms) why = [`${at}/blend_ms`, `dáng tay ${item.id} chuyển dáng lâu hơn chính khoảng của nó.`];
            if (why !== null) order(fields, why[0], item.start_ms, why[1]);
            if (list === 'hand_actions' && Array.isArray(item.rotation_keys)) {
                let before = null;
                item.rotation_keys.forEach((key, j) => {
                    if (key.t_ms < item.start_ms || key.t_ms > item.end_ms - item.blend_ms || (before !== null && key.t_ms <= before)) {
                        order(fields, `${at}/rotation_keys/${j}/t_ms`, key.t_ms, 'Khóa hướng tay phải tăng dần trong khoảng dáng tay, chừa blend_ms ở cuối để trả hướng tự nhiên.');
                    }
                    before = key.t_ms;
                });
            }
        });
    }
    return out;
}

/**
 * @param {string} list
 * @param {object} item
 * @return {?string} the property key an item of a binding drives, null for one that drives none
 */
function itemKey(list, item) {
    if (list === 'deformations') return `deformation:${item.target}`;
    if (list === 'mechanisms') return `${item.target}.${item.property}`;
    if (list === 'hand_actions') return `hand:${item.actor}.${item.hand}.grip`;
    if (list === 'surface_events') return `surface:${item.target}`;
    if (list === 'constraints') {
        const person = /^(CH[0-9]{2})\./.exec(String(item.subject));
        return item.kind === 'wear' && isObject(item.params) && typeof item.params.slot === 'string' && person ? `wear:${person[1]}.${item.params.slot}` : null;
    }
    return null;
}

/**
 * @param {object} execution
 * @param {object} w
 * @param {object} index
 * @return {Array<object>} a writes field of a deformation or a mechanism other than its target and property, an item driving a key its binding does not write
 */
function derivedWriteProblems(execution, w, index) {
    const out = [];
    for (const [list, label] of Object.entries(ITEM_LISTS)) {
        execution[list].forEach((item, k) => {
            const owner = index.bindings.has(item.binding_id) ? index.bindings.get(item.binding_id).binding : null;
            const key = itemKey(list, item);
            if (owner === null || key === null) return;
            const fields = about(w, owner);
            if ((list === 'deformations' || list === 'mechanisms') && item.writes !== key) {
                out.push(executionProblem({ ...fields, code: 'execution.writes_mismatch', path: `/${list}/${k}/writes`, expected: key, actual: item.writes, message: `${label} ${item.id} ghi ${key}, không phải ${item.writes}.` }));
                return;
            }
            if (!owner.writes.includes(key)) {
                out.push(executionProblem({ ...fields, code: 'execution.writes_mismatch', path: `/${list}/${k}`, expected: key, actual: owner.writes, message: `${label} ${item.id} điều khiển ${key} nhưng binding ${owner.binding_id} không khai báo ghi thuộc tính này.` }));
            }
        });
    }
    return out;
}

/**
 * @param {{document:?object}} lib
 * @param {string} list
 * @param {string} id
 * @return {?object} the entry of an id in a library document (a list of entries with an id, or entries by id)
 */
function entryOf(lib, list, id) {
    const entries = isObject(lib.document) ? lib.document[list] : null;
    if (isObject(entries)) return isObject(entries[id]) ? entries[id] : null;
    if (!Array.isArray(entries)) return null;
    return entries.find((entry) => isObject(entry) && (entry.id ?? entry.prop_id ?? null) === id) || null;
}

/**
 * @param {string} name
 * @param {object} binding
 * @param {object} behavior
 * @return {*} the value of a parameter of the binding, the default of the parameter schema when the binding leaves it out, null when neither is there
 */
function parameterOf(name, binding, behavior) {
    if (isObject(binding.parameters) && Object.prototype.hasOwnProperty.call(binding.parameters, name)) return binding.parameters[name];
    const schema = isObject(behavior.parameters) && isObject(behavior.parameters.properties) ? behavior.parameters.properties[name] : null;
    return isObject(schema) && schema.default !== undefined ? schema.default : null;
}

/**
 * @param {*} value
 * @return {?string} a scalar as a template writes it, null for anything else
 */
function scalar(value) {
    if (typeof value === 'string') return value;
    if (typeof value === 'boolean') return value ? 'true' : 'false';
    if (isNumber(value)) return String(value);
    return null;
}

/**
 * A template of the catalogue for one binding, as Moto3DExecutionCheck::expand(): {actor}; {objects.<role>} the
 * reference of the role; {objects.<role>#id} that reference without its kind; {parameters.<name>} the parameter (or
 * its default); {parameters.<list>[]} one text for each item of a list parameter.
 * @param {string} template
 * @param {object} binding
 * @param {object} behavior
 * @return {?string[]} every text the template expands to; null when it names a role or a parameter the binding does not give
 */
function expand(template, binding, behavior) {
    let texts = [''];
    for (const part of String(template).split(/(\{[a-z_]+(?:\.[a-z0-9_]+)?(?:#id|\[\])?\})/).filter((piece) => piece !== '')) {
        let values = [part];
        const m = /^\{([a-z_]+)(?:\.([a-z0-9_]+))?(#id|\[\])?\}$/.exec(part);
        if (m) {
            const name = m[2] ?? '';
            const suffix = m[3] ?? '';
            let value = null;
            if (m[1] === 'actor') value = name === '' ? binding.actor : null;
            else if (m[1] === 'objects') value = isObject(binding.objects) && binding.objects[name] !== undefined ? binding.objects[name] : null;
            else if (m[1] === 'parameters') value = parameterOf(name, binding, behavior);
            if (suffix === '[]') values = Array.isArray(value) && value.every((item) => scalar(item) !== null) ? value.map(scalar) : null;
            else if (suffix === '#id') values = typeof value === 'string' ? [value.includes(':') ? value.slice(value.indexOf(':') + 1) : value] : null;
            else values = scalar(value) === null ? null : [scalar(value)];
        }
        if (values === null) return null;
        texts = texts.flatMap((text) => values.map((value) => text + value));
    }
    return [...new Set(texts)];
}

/**
 * @param {object} template a result template of the catalogue
 * @param {object} binding
 * @param {object} behavior
 * @return {boolean} whether its `when` (parameter => the values it applies to) holds for the binding
 */
function applies(template, binding, behavior) {
    for (const [name, values] of Object.entries(isObject(template.when) ? template.when : {})) {
        const value = parameterOf(name, binding, behavior);
        const container = (item) => Array.isArray(item) || isObject(item);
        if (![].concat(values).some((one) => same(one, value) && container(one) === container(value))) return false;
    }
    return true;
}

/**
 * @param {object} behavior
 * @param {object} binding
 * @return {Object<string, string>} the blend the behavior declares, by the property key it expands to for the binding
 */
function blendsOf(behavior, binding) {
    const out = {};
    for (const [template, mode] of Object.entries(isObject(behavior.blend) ? behavior.blend : {})) {
        if (mode !== 'additive' && mode !== 'handoff') continue;
        for (const key of expand(template, binding, behavior) ?? []) out[key] = mode;
    }
    return out;
}

/**
 * @param {string} ref
 * @return {string} the kind of a reference as the roles of a behavior name it
 */
function refKind(ref) {
    return ref === 'vehicle' ? 'vehicle' : String(ref).split(':')[0];
}

/**
 * @param {object} binding
 * @param {object} behavior
 * @param {object} fields
 * @param {string} at
 * @param {object} index
 * @return {Array<object>} roles the behavior does not have, required roles left out, references of a kind or a prop the role does not take
 */
function roleProblems(binding, behavior, fields, at, index) {
    const out = [];
    const roles = isObject(behavior.objects) ? behavior.objects : {};
    for (const [role, value] of Object.entries(binding.objects)) {
        const rule = roles[role];
        if (!isObject(rule)) {
            out.push(executionProblem({ ...fields, code: 'execution.parameter_invalid', path: `${at}/objects/${role}`, actual: role, message: `động tác ${binding.behavior_id} không có vai ${role}.` }));
            continue;
        }
        const kind = refKind(value);
        const kinds = Array.isArray(rule.kinds) ? rule.kinds : [];
        if (kinds.length > 0 && !kinds.includes(kind) && !(kind === 'tool' && kinds.includes('prop'))) {
            out.push(executionProblem({ ...fields, code: 'execution.parameter_invalid', path: `${at}/objects/${role}`, expected: kinds, actual: value, message: `vai ${role} nhận ${kinds.join(', ')}, không nhận ${value}.` }));
            continue;
        }
        const prop = index.resources.has(value) ? index.resources.get(value).prop_id : null;
        if (kind === 'tool' && Array.isArray(rule.prop_ids) && prop !== null && !rule.prop_ids.includes(prop)) {
            out.push(executionProblem({ ...fields, code: 'execution.parameter_invalid', path: `${at}/objects/${role}`, expected: rule.prop_ids, actual: prop, message: `vai ${role} cần đạo cụ ${rule.prop_ids.join(', ')}, ${value} dựng từ ${prop}.` }));
        }
    }
    for (const [role, rule] of Object.entries(roles)) {
        if (isObject(rule) && rule.required === true && !Object.prototype.hasOwnProperty.call(binding.objects, role)) {
            out.push(executionProblem({ ...fields, code: 'execution.parameter_invalid', path: `${at}/objects`, expected: role, message: `động tác ${binding.behavior_id} cần vai ${role}.` }));
        }
    }
    return out;
}

/**
 * @param {object} binding
 * @param {object} behavior
 * @param {object} fields
 * @param {string} at
 * @param {object} w
 * @return {Array<object>} a duration the behavior does not allow, stages it does not have or out of its order, a required stage left out, a stage share outside its range
 */
function stageProblems(binding, behavior, fields, at, w) {
    const out = [];
    const duration = binding.end_ms - binding.start_ms;
    const limits = isObject(behavior.duration_ms) ? behavior.duration_ms : {};
    if ((isNumber(limits.min) && duration < limits.min) || (isNumber(limits.max) && duration > limits.max)) {
        out.push(executionProblem({ ...fields, code: 'execution.duration_conflict', path: at, t_ms: binding.start_ms, expected: { min: limits.min ?? null, max: limits.max ?? null }, actual: duration, message: `bước ${binding.step_id} dài ${duration} ms, chính sách hoạt hình của ${binding.behavior_id} cần ${limits.min ?? 0}–${limits.max ?? '∞'} ms — đây là giới hạn thư viện, chưa chứng minh nguồn sai; không tự tăng tốc, bỏ chặng hoặc sửa ShotSpec.` }));
    }
    const stages = (Array.isArray(behavior.stages) ? behavior.stages : []).filter(isObject);
    if (stages.length === 0) return out;
    if (binding.segments.length === 0) {
        if (!w.draft) out.push(executionProblem({ ...fields, code: 'execution.segment_order', path: `${at}/segments`, expected: stages.map((rule) => rule.stage), message: 'binding chưa có chặng — bộ biên dịch phải ghi các chặng của động tác.' }));
        return out;
    }
    const order = stages.map((rule) => rule.stage);
    let previous = -1;
    const present = new Set();
    binding.segments.forEach((segment, k) => {
        const position = order.indexOf(segment.stage);
        if (position < 0 || position <= previous) {
            out.push(executionProblem({ ...fields, code: 'execution.segment_order', path: `${at}/segments/${k}`, t_ms: segment.start_ms, expected: order, actual: segment.stage, message: position < 0 ? `động tác ${binding.behavior_id} không có chặng ${segment.stage}.` : `chặng ${segment.stage} sai thứ tự của động tác (${order.join(' → ')}).` }));
            return;
        }
        previous = position;
        present.add(segment.stage);
        const rule = stages[position];
        const share = duration > 0 ? (segment.end_ms - segment.start_ms) / duration : 0;
        const min = Number(rule.share_min ?? 0);
        const max = Number(rule.share_max ?? 1);
        if (duration > 0 && (share < min - EPSILON || share > max + EPSILON)) {
            out.push(executionProblem({ ...fields, code: 'execution.duration_conflict', path: `${at}/segments/${k}`, t_ms: segment.start_ms, expected: { share_min: min, share_max: max }, actual: Math.round(share * 1e6) / 1e6, message: `chặng ${segment.stage} chiếm ${Math.round(share * 1000) / 10}% bước, động tác cho phép ${Math.round(min * 1000) / 10}–${Math.round(max * 1000) / 10}%.` }));
        }
    });
    for (const rule of stages) {
        if (!present.has(rule.stage)) {
            out.push(executionProblem({ ...fields, code: 'execution.segment_order', path: `${at}/segments`, expected: rule.stage, message: `thiếu chặng ${rule.stage} của động tác ${binding.behavior_id} — binding diễn mọi chặng, không được bỏ chặng.` }));
        }
    }
    return out;
}

/**
 * @param {object} execution
 * @param {object} w
 * @param {object} index
 * @param {Map<number, object>} behaviors the behavior of each binding that has one, by binding index
 * @return {Array<object>} a property key two bindings write over overlapping time without the same blend declared by both behaviors
 */
function conflictProblems(execution, w, index, behaviors) {
    const out = [];
    const list = [];
    execution.bindings.forEach((binding, i) => {
        if (!index.duplicates.has(i)) list.push([i, binding, behaviors.has(i) ? blendsOf(behaviors.get(i), binding) : {}]);
    });
    list.forEach(([j, later, laterBlends], b) => {
        for (const [, earlier, earlierBlends] of list.slice(0, b)) {
            if (!(earlier.start_ms < later.end_ms && later.start_ms < earlier.end_ms)) continue;
            later.writes.forEach((key, k) => {
                if (!earlier.writes.includes(key) || (laterBlends[key] !== undefined && earlierBlends[key] !== undefined && laterBlends[key] === earlierBlends[key])) return;
                const from = Math.max(earlier.start_ms, later.start_ms);
                out.push(executionProblem({ ...about(w, later), code: 'execution.write_conflict', path: `/bindings/${j}/writes/${k}`, t_ms: from, actual: { key, bindings: [earlier.binding_id, later.binding_id] }, message: `${key} bị ${earlier.binding_id} và ${later.binding_id} cùng điều khiển từ ${from} ms mà hai động tác không khai báo cùng một cách phối hợp (blend).` }));
            });
        }
    });
    return out;
}

/**
 * @param {object} execution
 * @param {object} w
 * @return {Array<object>} a prop with no entry in the prop catalogue, a scale its entry does not allow, a resource nothing uses (warning)
 */
function resourceProblems(execution, w) {
    const out = [];
    const lib = w.props;
    if (execution.resources.length > 0 && lib.document === null) {
        return [executionProblem({ code: 'execution.resource_unfounded', shot_id: w.shot_id, path: '/resources', message: 'chưa có thư viện đạo cụ để dựng các resource.' })];
    }
    const used = new Set(w.tools);
    for (const binding of execution.bindings) for (const value of Object.values(binding.objects)) used.add(value);
    for (const list of Object.keys(ITEM_LISTS)) {
        for (const item of execution[list]) {
            for (const field of ['target', 'holds', 'drawn_by', 'subject', 'value']) if (typeof item[field] === 'string') used.add(item[field]);
            if (isObject(item.params) && typeof item.params.item === 'string') used.add(item.params.item);
        }
    }
    for (const point of execution.interaction_points) used.add(point.frame);
    execution.resources.forEach((resource, k) => {
        const at = `/resources/${k}`;
        const prop = entryOf(lib, 'props', resource.prop_id);
        if (prop === null) {
            out.push(executionProblem({ code: 'execution.resource_unfounded', shot_id: w.shot_id, path: `${at}/prop_id`, actual: resource.prop_id, message: `thư viện đạo cụ không có ${resource.prop_id} để dựng ${resource.id}.` }));
            return;
        }
        const scale = Number(resource.scale);
        const rule = prop.scale;
        const allowed = Math.abs(scale - 1) <= EPSILON
            || prop.scalable === true
            || (isObject(rule) && scale >= Number(rule.min ?? 1) - EPSILON && scale <= Number(rule.max ?? 1) + EPSILON);
        if (!allowed) out.push(executionProblem({ code: 'execution.resource_unfounded', shot_id: w.shot_id, path: `${at}/scale`, expected: isObject(rule) ? rule : 1, actual: resource.scale, message: `đạo cụ ${resource.prop_id} không cho đổi tỉ lệ ${resource.scale}.` }));
        if (!used.has(resource.id)) out.push(executionProblem({ code: 'execution.resource_unfounded', severity: 'warning', shot_id: w.shot_id, path: at, actual: resource.id, message: `resource ${resource.id} không được binding, kế hoạch hay mục nào dùng.` }));
    });
    return [...out, ...jointProblems(execution, w)];
}

/**
 * @param {{duration_ms:number}} w
 * @param {object} owner the binding the item belongs to
 * @param {string} list
 * @param {object} item
 * @return {number[]} [start, end] the span an item of a binding lies in (Moto3DExecutionCheck::itemSpan): the span of the binding, but a seated support (posture sit_chair, persistent) of the person who sits down in it lasts to the end of the shot, and one carried from the shot before (carried) from its start; the persistent contact of the hand a rest_hand binding rests, and the hand action of that hand, last from its start to the end of the shot at most; those of a rider on the grips of a ride_through last while the vehicle rolls on after it (continue_ms)
 */
function itemSpan(w, owner, list, item) {
    const seat = list === 'constraints' && item.kind === 'support' && item.params?.persistent === true && item.params?.posture === 'sit_chair';
    const carried = seat && item.params?.carried === true;
    if (carried || (seat && owner.behavior_id === 'sit_down' && item.subject === `character:${owner.actor}`)) return [carried ? 0 : owner.start_ms, w.duration_ms];
    if (['rest_hand', 'ride_through'].includes(owner.behavior_id) && ((list === 'constraints' && item.kind === 'contact' && item.params?.persistent === true && String(item.subject || '').startsWith(`${owner.actor}.hand_`)) || (list === 'hand_actions' && item.actor === owner.actor))) {
        const rolls = owner.behavior_id === 'ride_through' ? owner.end_ms + Math.max(0, Number(owner.parameters?.continue_ms) || 0) : w.duration_ms;
        return [owner.start_ms, Math.min(rolls, w.duration_ms)];
    }
    return [owner.start_ms, owner.end_ms];
}

/**
 * @param {*} joints
 * @return {string[]} the names of the joints of a prop or a component entry: the keys of a map, the name or id of each item of a list
 */
function jointNames(joints) {
    if (Array.isArray(joints)) return joints.map((joint) => (isObject(joint) ? joint.name ?? joint.id ?? null : null)).filter((name) => typeof name === 'string');
    return isObject(joints) ? Object.keys(joints) : [];
}

/**
 * @param {object} execution
 * @param {object} w
 * @return {Array<object>} a mechanism on joint:<name> its prop or its set component does not have in the prop catalogue; nothing when the entry is not known
 */
function jointProblems(execution, w) {
    const out = [];
    const lib = w.props;
    const owners = new Map(execution.bindings.map((binding) => [binding.binding_id, binding]));
    const resources = new Map();
    for (const resource of execution.resources) if (!resources.has(resource.id)) resources.set(resource.id, resource);
    execution.mechanisms.forEach((mechanism, k) => {
        if (lib.document === null || !String(mechanism.property).startsWith('joint:')) return;
        const target = String(mechanism.target);
        let entry = null;
        if (target.startsWith('tool:')) entry = resources.has(target) ? entryOf(lib, 'props', resources.get(target).prop_id) : null;
        else if (w.component_types.has(target.slice(7))) entry = entryOf(lib, 'components', w.component_types.get(target.slice(7)));
        const joint = String(mechanism.property).slice(6);
        const names = jointNames(entry ? entry.joints : null);
        if (entry !== null && !names.includes(joint)) {
            out.push(executionProblem({ ...about(w, owners.get(mechanism.binding_id) ?? null, mechanism.binding_id), code: 'execution.ref_missing', path: `/mechanisms/${k}/property`, expected: names, actual: joint, message: `${target} không có khớp ${joint} trong thư viện đạo cụ${names.length === 0 ? '.' : ` (có: ${names.join(', ')}).`}` }));
        }
    });
    return out;
}

/**
 * @param {object} execution
 * @param {object} w
 * @param {object} index
 * @return {Array<object>} the problems of the executable layer
 */
function executableProblems(execution, w, index) {
    let out = [];
    const catalog = w.behaviors;
    const behaviors = new Map();
    const resultTolerance = isObject(w.tolerances.document) && isObject(w.tolerances.document.result) ? w.tolerances.document.result : {};
    const floor = Math.trunc(Number(resultTolerance.min_frames ?? 1));
    if (catalog.document === null) out.push(executionProblem({ code: 'execution.unsupported_behavior', shot_id: w.shot_id, path: '/bindings', message: 'chưa có thư viện động tác để kiểm khả năng thực thi.' }));
    execution.bindings.forEach((binding, i) => {
        if (index.duplicates.has(i) || catalog.document === null) return;
        const fields = about(w, binding);
        const at = `/bindings/${i}`;
        const behavior = entryOf(catalog, 'behaviors', binding.behavior_id);
        const actorKind = binding.actor === 'vehicle' ? 'vehicle' : 'person';
        if (behavior === null) {
            out.push(executionProblem({ ...fields, code: 'execution.unsupported_behavior', path: `${at}/behavior_id`, actual: binding.behavior_id, message: `thư viện động tác không có ${binding.behavior_id}.` }));
            return;
        }
        if (Math.trunc(Number(behavior.version ?? 0)) !== binding.behavior_version) {
            out.push(executionProblem({ ...fields, code: 'execution.unsupported_behavior', path: `${at}/behavior_version`, expected: behavior.version ?? null, actual: binding.behavior_version, message: `động tác ${binding.behavior_id} không có phiên bản ${binding.behavior_version}.` }));
            return;
        }
        if (Array.isArray(behavior.actor_kinds) && !behavior.actor_kinds.includes(actorKind)) {
            out.push(executionProblem({ ...fields, code: 'execution.unsupported_behavior', path: `${at}/actor`, expected: behavior.actor_kinds, actual: actorKind, message: `động tác ${binding.behavior_id} không dành cho ${actorKind === 'vehicle' ? 'xe' : 'người'}.` }));
            return;
        }
        behaviors.set(i, behavior);
        for (const error of parameterErrors(binding.parameters, behavior.parameters ?? { type: 'object', additionalProperties: false }, `${at}/parameters`)) {
            out.push(executionProblem({ ...fields, code: 'execution.parameter_invalid', path: error.path, expected: error.expected, actual: error.actual, message: error.message }));
        }
        out = [...out, ...roleProblems(binding, behavior, fields, at, index), ...stageProblems(binding, behavior, fields, at, w)];
        if (Array.isArray(behavior.writes)) {
            const declared = behavior.writes.flatMap((template) => expand(template, binding, behavior) ?? []);
            binding.writes.forEach((key, k) => {
                if (!declared.includes(key)) out.push(executionProblem({ ...fields, code: 'execution.writes_mismatch', path: `${at}/writes/${k}`, expected: [...new Set(declared)], actual: key, message: `động tác ${binding.behavior_id} không khai báo ghi ${key} (chỉ ghi được các thuộc tính trong writes của động tác).` }));
            });
        }
        for (const template of Array.isArray(behavior.results) ? behavior.results : []) {
            if (!isObject(template) || typeof template.kind !== 'string' || !applies(template, binding, behavior)) continue;
            const subjects = typeof template.subject === 'string' ? expand(template.subject, binding, behavior) : [null];
            for (const subject of subjects ?? []) {
                const found = execution.expected_results.some((result) => result.binding_id === binding.binding_id && result.kind === template.kind && (subject === null || result.subject === subject));
                if (!found) out.push(executionProblem({ ...fields, code: 'execution.result_missing', path: at, expected: { kind: template.kind, subject }, message: `động tác ${binding.behavior_id} cần kết quả ${template.kind}${subject === null ? '' : ` của ${subject}`} trong expected_results.` }));
            }
        }
    });
    out = [...out, ...conflictProblems(execution, w, index, behaviors)];
    execution.expected_results.forEach((result, k) => {
        const owner = index.bindings.get(result.binding_id);
        if (!owner) return;
        const binding = owner.binding;
        const fields = about(w, binding);
        const at = `/expected_results/${k}`;
        if (w.source_windows) {
            const linked = result.check === 'state+render' && result.visible_until_ms !== null;
            const [shown, start] = framesInside(result.visible_from_ms, linked ? w.duration_ms + 1000 : binding.end_ms, linked ? result.visible_until_ms : null, w.fps, w.frame_count);
            const needed = linked ? Math.max(1, result.min_frames) : 1;
            if (shown < needed) {
                const requirement = linked ? w.result_requirements.get(result.id) : null;
                out.push(executionProblem({ ...fields, ...(requirement || {}), code: 'execution.duration_conflict', path: `${at}/visible_from_ms`, t_ms: result.visible_from_ms, frame: shown > 0 ? start : null, expected: needed, actual: shown, message: linked
                    ? `kết quả ${result.id} chỉ hiện ${shown} khung xuất trong cửa sổ nguồn ${result.visible_from_ms}–${result.visible_until_ms} ms (khung n ở n × 1000 / ${w.fps} ms), cần ${needed} — không cắt cửa sổ nguồn tại cuối bước, không tăng tốc.`
                    : `kết quả ${result.id} chưa đạt trên khung xuất nào trước khi bước ${binding.step_id} kết thúc (${result.visible_from_ms} ms, bước tới ${binding.end_ms} ms) — trạng thái của bước không đạt trong video.` }));
            }
            return;
        }
        let required = floor;
        const behavior = behaviors.get(owner.index);
        for (const template of behavior && Array.isArray(behavior.results) ? behavior.results : []) {
            if (isObject(template) && template.kind === result.kind && Number.isInteger(template.min_frames)) required = Math.max(required, template.min_frames);
        }
        if (result.min_frames < required) {
            out.push(executionProblem({ ...fields, code: 'execution.parameter_invalid', path: `${at}/min_frames`, expected: required, actual: result.min_frames, message: `kết quả ${result.id} phải hiện ít nhất ${required} khung (dung sai result và động tác), không được nới.` }));
        }
        const [count, first] = framesInside(result.visible_from_ms, binding.end_ms, result.visible_until_ms, w.fps, w.frame_count);
        if (count < result.min_frames) {
            out.push(executionProblem({ ...fields, code: 'execution.duration_conflict', path: `${at}/visible_from_ms`, t_ms: result.visible_from_ms, frame: count > 0 ? first : null, expected: result.min_frames, actual: count, message: `kết quả ${result.id} chỉ hiện ${count} khung xuất trong bước ${binding.step_id} (từ ${result.visible_from_ms} ms tới ${binding.end_ms} ms, khung n ở n × 1000 / ${w.fps} ms), cần ${result.min_frames} — thời lượng nguồn không đủ, phải sửa ShotSpec chứ không tăng tốc.` }));
        }
    });
    return [...out, ...resourceProblems(execution, w)];
}

/**
 * @param {Array<object>} problems
 * @return {{ok:boolean, problems:Array<object>}} ok when no problem is an error
 */
function layer(problems) {
    return { ok: !problems.some((item) => item.severity === 'error'), problems };
}

/**
 * Both layers of the check of an execution, as Moto3DExecutionCheck::check(): never one flag for both. The executable
 * layer is skipped (ok false, no problems, skipped true) while the schema refuses the document.
 * @param {object|null} model the manifest of the 3D model the plan pins
 * @param {object|null} plan the plan the execution belongs to
 * @param {*} execution the execution document
 * @param {object} options approved_steps, fps, duration_ms, last_frame_ms, model_parts, plan_tools, environment_objects, characters, draft, plan_id, plan_sha256, source_fingerprint, compiler, behaviors / props / tolerances (documents) with <name>_sha256 and <name>_version; a key left out is read from the plan and the model, or skipped
 * @return {{layers:{data:{ok:boolean, problems:Array<object>}, executable:{ok:boolean, problems:Array<object>, skipped?:boolean}}, problems:Array<object>}}
 */
export function checkExecution(model, plan, execution, options = {}) {
    const shotId = isObject(execution) && typeof execution.shot_id === 'string' ? execution.shot_id : null;
    const schema = schemaProblems(execution, shotId);
    if (schema.length > 0) return { layers: { data: layer(schema), executable: { ok: false, problems: [], skipped: true } }, problems: schema };
    const w = world(execution, plan, model, isObject(options) ? options : {});
    const index = indexOf(execution);
    const data = [
        ...pinProblems(execution, plan, w),
        ...duplicateProblems(execution, w),
        ...bindingProblems(execution, w, index),
        ...referenceProblems(execution, w, index),
        ...timeProblems(execution, w, index),
        ...derivedWriteProblems(execution, w, index),
    ];
    const executable = executableProblems(execution, w, index);
    return { layers: { data: layer(data), executable: layer(executable) }, problems: [...data, ...executable] };
}

/**
 * The data layer of the check of an execution: what the engine needs before it can read the document at all.
 * @param {object|null} model
 * @param {object|null} plan
 * @param {*} execution
 * @param {object} options see checkExecution
 * @return {Array<object>} the problems of the data layer; empty when the document may be read
 */
export function validateExecution(model, plan, execution, options = {}) {
    return checkExecution(model, plan, execution, options).layers.data.problems;
}

/** @var {string} the format of the render policy document (Moto3DRenderPolicy-1.2.0.json, and 1.0.0 and 1.1.0 as released) */
export const RENDER_POLICY_FORMAT = 'moto-3d-render-policy-v1';

/** @var {string} the mode in which every error refuses the export: the behaviour of an input without a policy */
export const POLICY_STRICT = 'strict';

/** @var {string} the mode of a motion reference: only the block list refuses, every other deviation is a warning with its evidence */
export const POLICY_RELAXED = 'reference_relaxed';

/** @var {string[]} what no policy relaxes, whatever its block list says: a document the runtime cannot read, an execution it cannot play, a timeline it cannot place, a pinned asset that is missing or off its hash, a part whose mesh cannot be built */
export const POLICY_ALWAYS_BLOCKED = Object.freeze(['execution.schema', 'execution.runtime_unsupported', 'execution.sequence_invalid', 'asset.*', 'model.mesh_unbuildable']);

/**
 * @param {string[]} patterns exact codes, or a prefix written `asset.*`
 * @param {*} code
 * @return {boolean} whether one of the patterns names the code; a code that is not a string is named by every list (fail closed)
 */
function policyMatches(patterns, code) {
    if (typeof code !== 'string' || code === '') return true;
    return patterns.some((pattern) => pattern === code || (pattern.endsWith('.*') && code.startsWith(pattern.slice(0, -1))));
}

/**
 * The render policy of a runtime input, read fail closed by the keys of Moto3DRenderPolicy (PHP): `pin` is what the
 * input pins (`input.policy`: a mode, or {id, version, sha256, mode} with the document under `document`), `document` the
 * policy document (moto-3d-render-policy-v1: modes.<mode>.relaxed, warnings[{code, as?, class, measure}]) when the
 * input carries it apart (`input.policy_document`). No pin, the mode "strict" or a mode whose `relaxed` is not true is
 * strict: every error refuses, exactly as before policies existed. A relaxed mode without a sound document is strict
 * too and says why (`problem`): the caller refuses the input instead of guessing a policy. In a relaxed mode an error
 * whose code the document lists under warnings is a warning (policyProblem()); every other error refuses, and so does
 * every code of POLICY_ALWAYS_BLOCKED whatever the document lists, and the problem of a mandatory requirement of the
 * source (requirement_id, mandatory true) when the document has a block class whose requirements is "mandatory"
 * (`mandatory`, Moto3DRenderPolicy::mandatory()), and a contact an action needs to be performed (contact_required
 * true) when the document has a block class whose contacts is "required" (`contacts`,
 * Moto3DRenderPolicy::requiredContact()).
 * @param {*} pin
 * @param {*} document
 * @return {{id:string|null, version:string|null, sha256:string|null, mode:string, relaxed:boolean, rules:Object<string, {code:string, as?:string, class:string, measure:string}>, mandatory:boolean, contacts:boolean, problem:string|null}}
 */
export function renderPolicy(pin, document = null) {
    const given = isObject(pin) ? pin : {};
    const mode = typeof pin === 'string' ? pin : (typeof given.mode === 'string' ? given.mode : null);
    const text = (value) => (typeof value === 'string' && value !== '' ? value : null);
    const base = { id: text(given.id), version: text(given.version), sha256: text(given.sha256), mode: mode ?? POLICY_STRICT, relaxed: false, rules: {}, mandatory: false, contacts: false, problem: null };
    if (mode === null || mode === POLICY_STRICT) return base;
    const source = isObject(document) ? document : (isObject(given.document) ? given.document : null);
    if (!source || source.format !== RENDER_POLICY_FORMAT || !isObject(source.modes) || !Array.isArray(source.warnings)) {
        return { ...base, problem: `chế độ ${mode} được ghim nhưng runtime input không có tài liệu chính sách ${RENDER_POLICY_FORMAT}` };
    }
    if (!isObject(source.modes[mode])) return { ...base, problem: `chính sách render 3D không có chế độ ${mode}` };
    if (source.modes[mode].relaxed !== true) return base;
    const rules = {};
    for (const rule of source.warnings) {
        if (isObject(rule) && typeof rule.code === 'string' && rule.code !== '' && !policyMatches(POLICY_ALWAYS_BLOCKED, rule.code)) rules[rule.code] = rule;
    }
    // Only this explicit reference-camera choice is overridable. Events, times, people, schema and pins still block.
    for (const rule of source.modes[mode].warning_overrides || []) {
        if (isObject(rule) && rule.code === 'camera.azimuth') rules[rule.code] = rule;
    }
    const classes = isObject(source.block) && Array.isArray(source.block.classes) ? source.block.classes : [];
    const mandatory = classes.some((row) => isObject(row) && row.requirements === 'mandatory');
    const contacts = classes.some((row) => isObject(row) && row.contacts === 'required');
    return { ...base, version: base.version ?? text(source.version), relaxed: true, rules, mandatory, contacts };
}

/**
 * @param {object} policy renderPolicy()
 * @param {object} problem a problem of CONTRACT §4
 * @return {boolean} whether the problem is of the block classes content or action_contact of the policy (Moto3DRenderPolicy::contentSplit()): the error of a mandatory requirement of the source when the policy keeps those (policy.mandatory), or a contact an action needs when the policy keeps those (policy.contacts); its file is rendered as the diagnostic of a blocked shot, never a pass
 */
export function policyContent(policy, problem) {
    if (!isObject(policy) || !isObject(problem) || problem.severity === 'warning') return false;
    if (policy.mandatory === true && typeof problem.requirement_id === 'string' && problem.mandatory === true) return true;
    return policy.contacts === true && problem.contact_required === true;
}

/**
 * @param {object} policy renderPolicy()
 * @param {object} problem a problem of CONTRACT §4
 * @return {boolean} whether the problem refuses under the policy (Moto3DRenderPolicy::blocks()): an error in a strict mode; in a relaxed mode an error whose code the policy does not list as a warning, or an error of the block classes content or action_contact (policyContent())
 */
export function policyBlocks(policy, problem) {
    if (isObject(problem) && problem.severity === 'warning') return false;
    if (!isObject(policy) || policy.relaxed !== true) return true;
    const code = isObject(problem) ? problem.code : null;
    if (policyContent(policy, problem)) return true;
    return typeof code !== 'string' || !isObject(policyRuleForProblem(policy, problem));
}

function policyRuleForProblem(policy, problem) {
    const azimuth = policy.mode === 'reference_readable' && problem.code === 'camera.source_changed' && problem.expected?.field === 'azimuth_deg';
    return policy.rules[azimuth ? 'camera.azimuth' : problem.code];
}

/**
 * @param {object} problem a duration problem of the compiler, the solver or the planner
 * @return {number|null} how many times faster than its natural limit the action is played inside its step (the time it needs over the time it is given), as Moto3DRenderPolicy::speedFactor(); null when the problem gives no such pair of numbers
 */
export function policySpeedFactor(problem) {
    const expected = isObject(problem) ? problem.expected : null;
    const actual = isObject(problem) ? problem.actual : null;
    if (isObject(actual) && isObject(actual.check)) {
        const inner = policySpeedFactor(actual.check);
        if (inner !== null) return inner;
    }
    const e = isObject(expected) ? expected : {};
    const a = isObject(actual) ? actual : {};
    const most = (x, y) => Math.max(Number(x) || 0, Number(y) || 0) || null;
    const pairs = [
        [e.min_ms ?? null, a.ms ?? a.step_ms ?? null],
        [e.min ?? null, isObject(actual) ? (a.step_ms ?? null) : actual],
        [a.need_ms ?? null, e.window_ms ?? null],
        [isObject(actual) ? most(a.walk_ms, a.carry_ms) : null, isObject(expected) ? most(e.approach_ms, e.travel_ms) : null],
    ];
    const numeric = (value) => (typeof value === 'number' && Number.isFinite(value)) || (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value)));
    for (const [needed, given] of pairs) {
        if (numeric(needed) && numeric(given) && Number(given) > 0 && Number(needed) > 0) return Math.round((Number(needed) / Number(given)) * 1000) / 1000;
    }
    return null;
}

/**
 * A problem as the policy treats it, by the rule of Moto3DRenderPolicy::apply(): in a relaxed mode an error whose
 * code the policy lists becomes a warning — its code the policy code (`as`) when the rule gives one — that keeps its
 * frame and its numbers and says what the policy did under `policy` (id, mode, class, `was`: the code it came with,
 * and speed_factor for a compressed action). Any other problem is returned as it is, an error still refusing.
 * @param {object} problem a problem of CONTRACT §4
 * @param {object} policy renderPolicy()
 * @return {object}
 */
export function policyProblem(problem, policy) {
    if (!isObject(problem) || problem.severity === 'warning' || policyBlocks(policy, problem)) return problem;
    const rule = policyRuleForProblem(policy, problem);
    const note = { id: policy.id, mode: policy.mode, class: String(rule.class ?? ''), was: problem.code };
    if (rule.class === 'timing') note.speed_factor = policySpeedFactor(problem);
    return { ...problem, code: typeof rule.as === 'string' && rule.as !== '' ? rule.as : problem.code, severity: 'warning', policy: note };
}

/**
 * @param {Array<object>} problems
 * @param {object} policy renderPolicy()
 * @return {Array<object>} policyProblem() of each; the same array under a strict policy
 */
export function applyPolicy(problems, policy) {
    if (!isObject(policy) || policy.relaxed !== true) return problems;
    return problems.map((problem) => policyProblem(problem, policy));
}

/**
 * @param {string} code a warning the runtime raises by itself (camera.cutaway, prompt.unmapped)
 * @param {object} policy renderPolicy()
 * @param {object} fields the fields of the problem
 * @return {object} the warning in the format of CONTRACT §4, with what the policy says of its code under `policy`
 */
export function policyWarning(code, policy, fields = {}) {
    const rule = isObject(policy) && isObject(policy.rules) && isObject(policy.rules[code]) ? policy.rules[code] : null;
    return { ...executionProblem({ ...fields, code, severity: 'warning' }), policy: { id: isObject(policy) ? policy.id : null, mode: isObject(policy) ? policy.mode : POLICY_STRICT, class: rule ? String(rule.class ?? '') : null, was: code } };
}

/**
 * @param {object} input a runtime input (a shot, or a shot of a sequence with the sequence input as `fallback`)
 * @param {object|null} fallback the input whose policy applies when the first names none
 * @return {object} renderPolicy() of what the input pins: `policy` with the document under `policy.document` or `policy_document`
 */
export function inputPolicy(input, fallback = null) {
    const own = isObject(input) && input.policy !== undefined && input.policy !== null ? input : (isObject(fallback) ? fallback : {});
    const document = isObject(own.policy_document) ? own.policy_document : (isObject(fallback) && isObject(fallback.policy_document) ? fallback.policy_document : null);
    return renderPolicy(own.policy ?? null, document);
}
