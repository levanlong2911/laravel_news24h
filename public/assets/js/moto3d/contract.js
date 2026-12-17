/**
 * The runtime contract of the 3D module (Moto3DModel@1.0.0 and @1.1.0, Moto3DShotPlan@1.0.0, moto-3d-environment-catalog-v1), as the
 * engine enforces it before it plays or renders anything: the closed list of track (target kind, property) pairs with the
 * value type of each, the interpolations and easings, typed references resolved against the model, the people and the set
 * of the plan, attachment rules, the states at the first and the last instant, every change of state (a key of a state
 * track, an attachment) at or before the last frame an export renders, and the set as an instance of a catalogue
 * template. A problem is {code, path, message}: the code is the key the PHP checks use for the same rule, the path a JSON
 * pointer, the message Vietnamese. Nothing here evaluates the plan in time: what needs the executed state (final_state
 * against stateAt(duration_ms), the path against the speed) lives in timeline-evaluator.js. Pure: no DOM, no Three.js.
 * For a model it also holds every size a mesh is built from to its least value (`model.generator_size`: the table of
 * GENERATOR_SIZE_RULES, each side of a box above 0, each radius of a lathe profile from 0) and a scale away from 0
 * (`model.transform_scale`), the same rules as Moto3DModelCheck. What only the builder can tell — a mesh that cannot be
 * built from a generator this contract reads — is `model.mesh_unbuildable` of model-builder.js (inputProblems).
 *
 * Units: metres, milliseconds, degrees. rotation_deg = Euler [x, y, z], intrinsic XYZ. World: +Y up, heading 0 = +Z, 90 = +X.
 * World values: vehicle, character, effector and camera tracks, characters of initial_state / final_state, environment
 * components, zones, lights, vehicle_motion.path. Vehicle space: the model. Local to the parent: part_state.position /
 * rotation_deg and part tracks.
 */

/** @var {string[]} */
export const INTERPOLATIONS = ['step', 'linear', 'smooth', 'catmull'];

/** @var {string[]} the easings of a camera function; left out means linear time */
export const EASINGS = ['linear', 'smooth'];

/** @var {string[]} properties that hold a state: step only, starting from initial_state */
export const STATE_PROPERTIES = ['visible', 'engine', 'light', 'variant'];

/** @var {string[]} action kinds whose result the engine derives itself (engine on, rider seated or off): one that begins after the last frame shows nothing of it in the exported frames */
export const SETTLED_ACTION_KINDS = ['start', 'mount', 'dismount'];

/** @var {Object<string, Object<string, string>>} value type by target kind and property; any other pair is refused */
export const TRACK_PAIRS = Object.freeze({
    vehicle: { position: 'vec3', heading_deg: 'number', engine: 'boolean' },
    part: { position: 'vec3', rotation_deg: 'vec3', visible: 'boolean', variant: 'variant', light: 'boolean' },
    character: { position: 'vec3', heading_deg: 'number', visible: 'boolean' },
    effector: { position: 'vec3', look_at: 'vec3' },
    joint: { value: 'number' },
    camera: { position: 'vec3', look_at: 'vec3', focal_mm: 'number', focus_m: 'number', aperture: 'number' },
});

/**
 * Time of the last frame an export renders: a shot of d ms has floor(d * fps / 1000) frames, frame n at n * 1000 / fps ms,
 * so the instant d itself is never a frame. The last instant a change of state can be seen.
 * @param {number} durationMs
 * @param {number} fps
 * @return {number} ms (not rounded); 0 for a shot shorter than one frame
 */
export function lastFrameMs(durationMs, fps) {
    return (Math.max(0, Math.floor((durationMs * fps) / 1000) - 1) * 1000) / fps;
}

/**
 * @param {object} plan Moto3DShotPlan
 * @return {number} the frame rate the plan pins in output.fps, the rate of the approved film it was planned on
 * @throws {TypeError} when the plan pins none: a shot is never timed at a guessed rate
 */
export function planFps(plan) {
    const fps = plan && plan.output ? plan.output.fps : undefined;
    if (!Number.isFinite(fps) || fps <= 0) throw new TypeError(`plan ${plan && plan.shot_id ? plan.shot_id : ''} has no output.fps: a shot is never timed at a guessed rate`);
    return fps;
}

/** @var {Object<string, number[]>} inclusive range of a camera number; a lower bound of 0 is exclusive */
export const CAMERA_RANGES = Object.freeze({ focal_mm: [4, 1200], focus_m: [0, 1000], aperture: [0.7, 64] });

/** @var {string[]} the component types of the environment catalogue; environment-builder.js has one builder for each */
export const COMPONENT_TYPES = ['floor', 'wall', 'door', 'window', 'table', 'jig', 'lift', 'lamp', 'shelf', 'screen', 'machine', 'tool', 'obstacle', 'mill', 'cradle'];

/** @var {Object<string, Object<string, object>>} the params the builders read, used when no catalogue is given */
export const COMPONENT_PARAMS = Object.freeze({
    door: { open_deg: { type: 'number', min: 0, max: 120, default: 0 } },
    lamp: { on: { type: 'enum', values: [true, false], default: true } },
    screen: { shows: { type: 'enum', values: ['vehicle_model', 'vehicle_fit_model', 'drawing', null], default: null } },
});

/** @var {string[]} the generator types of Moto3DModel@1.0.0, then those 1.1.0 adds; generators.js builds one mesh for each */
export const GENERATOR_TYPES = ['tube', 'lathe', 'extrude', 'loft', 'wheel', 'assembly', 'box', 'skin', 'rotor', 'coil', 'repeat'];

/**
 * The least value of each number the builder needs, by generator type: ['above', n] = greater than n, ['from', n] = at
 * least n, ['whole_from', n] = a whole number of at least n. The same table as Moto3DModelCheck::SIZE_RULES; a number
 * below it is `model.generator_size`. A key ending in "?" may be left out.
 * @var {Object<string, Object<string, Array>>}
 */
export const GENERATOR_SIZE_RULES = Object.freeze({
    tube: { radius_m: ['above', 0], 'radial_segments?': ['whole_from', 3], 'bend_m?': ['from', 0] },
    lathe: { segments: ['whole_from', 3] },
    extrude: { depth_m: ['above', 0], bevel_m: ['from', 0], 'bevel_segments?': ['whole_from', 1] },
    wheel: { rim_radius_m: ['above', 0], tyre_section_m: ['from', 0], width_m: ['above', 0], spokes: ['whole_from', 0], hub_radius_m: ['above', 0] },
    rotor: { radius_m: ['above', 0], inner_m: ['from', 0], thickness_m: ['above', 0], 'holes?': ['whole_from', 0], 'rows?': ['whole_from', 0], 'hole_m?': ['from', 0] },
    coil: { radius_m: ['above', 0], wire_m: ['above', 0], turns: ['above', 0], length_m: ['above', 0] },
    repeat: { count: ['whole_from', 1] },
});

/** @var {Object<string, Array>} the numbers of the disc of a wheel */
export const DISC_SIZE_RULES = Object.freeze({ radius_m: ['above', 0], thickness_m: ['above', 0] });

/** @var {string[]} the kinds of a model part that are a wheel: code turns one by its entry in vehicle.wheels (Moto3DModelDraft::WHEEL_KINDS) */
export const WHEEL_KINDS = ['front_wheel', 'rear_wheel'];

/** @var {string[]} */
export const WALL_IDS = ['WALL_S', 'WALL_E', 'WALL_N', 'WALL_W'];

/** @var {string[]} */
export const ACTION_KINDS = ['walk', 'stand', 'observe', 'crouch_inspect', 'reach', 'grasp', 'lift', 'carry', 'place', 'attach', 'detach',
    'use_tool', 'mount', 'start', 'ride', 'stop', 'dismount', 'tap', 'point'];

/** @var {string[]} */
export const CAMERA_KINDS = ['static', 'pan', 'tilt', 'dolly', 'truck', 'pedestal', 'orbit', 'tracking', 'crane', 'follow', 'pov',
    'macro_slide', 'rack_focus', 'handheld', 'zoom'];

/** @var {string[]} */
export const POSES = ['stand', 'crouch', 'sit_vehicle', 'walk'];

/** @var {string[]} */
export const EFFECTORS = ['hand_l', 'hand_r', 'foot_l', 'foot_r', 'head'];

/** @var {RegExp} */
const OBJECT_ID = /^[A-Z]{2}\d{2,3}$/;

/** @var {RegExp} */
const HEX_COLOR = /^#[0-9a-f]{6}$/;

/** @var {RegExp} */
const PART_ID = /^P\d{2,3}$/;

/** @var {RegExp} */
const CHARACTER_ID = /^CH\d{2}$/;

/** @var {RegExp} */
const LOCAL_ID = /^[a-z][a-z0-9_]*$/;

/** @var {number} */
const ZONE_SLACK_M = 0.01;

/**
 * @param {string} code
 * @param {string} path JSON pointer
 * @param {string} message
 * @param {object} extra
 * @return {{code:string, path:string, message:string}}
 */
export function problem(code, path, message, extra = {}) {
    return { code, path, message, ...extra };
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
function finite(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * @param {*} value
 * @param {number} n
 * @return {boolean}
 */
function vec(value, n) {
    return Array.isArray(value) && value.length === n && value.every(finite);
}

/**
 * @param {*} value
 * @return {string}
 */
function show(value) {
    const text = JSON.stringify(value);
    return text === undefined ? 'undefined' : (text.length > 60 ? `${text.slice(0, 57)}…` : text);
}

/**
 * Checks a value against a small shape description: a type name ("number", "int", "string", "boolean", "vec2", "vec3",
 * "path", "object", "any", "enum:a|b"), with "|null" when null is a value; [shape] for a list; {key: shape} for an object,
 * a key ending in "?" may be left out. Keys the shape does not name are not read (the PHP schema check owns them).
 * @param {*} value
 * @param {*} spec
 * @param {string} path
 * @param {Array<object>} out
 * @return {void}
 */
function shape(value, spec, path, out) {
    if (typeof spec === 'string') {
        const nullable = spec.endsWith('|null');
        const type = nullable ? spec.slice(0, -5) : spec;
        if (value === undefined) {
            out.push(problem('schema.invalid', path, 'thiếu trường bắt buộc'));
            return;
        }
        if (value === null) {
            if (!nullable && type !== 'any') out.push(problem('schema.invalid', path, 'không được null'));
            return;
        }
        let ok = true;
        let wanted = type;
        if (type === 'number') ok = finite(value);
        else if (type === 'int') ok = Number.isInteger(value);
        else if (type === 'string') ok = typeof value === 'string' && value !== '';
        else if (type === 'boolean') ok = typeof value === 'boolean';
        else if (type === 'vec2') ok = vec(value, 2);
        else if (type === 'vec3') ok = vec(value, 3);
        else if (type === 'path') ok = Array.isArray(value) && value.length >= 2 && value.every((p) => vec(p, 3));
        else if (type === 'object') ok = isObject(value);
        else if (type.startsWith('enum:')) {
            wanted = type.slice(5).split('|').join(' | ');
            ok = type.slice(5).split('|').includes(String(value)) && typeof value === 'string';
        }
        if (!ok) {
            const numbers = Array.isArray(value) ? value.flat() : [value];
            const unbounded = numbers.some((item) => typeof item === 'number' && !Number.isFinite(item));
            out.push(problem(unbounded ? 'number.not_finite' : 'schema.invalid', path, unbounded ? 'số không hữu hạn' : `cần ${wanted}, nhận ${show(value)}`));
        }
        return;
    }
    if (Array.isArray(spec)) {
        if (!Array.isArray(value)) {
            out.push(problem('schema.invalid', path, value === undefined ? 'thiếu trường bắt buộc' : `cần một danh sách, nhận ${show(value)}`));
            return;
        }
        value.forEach((item, index) => shape(item, spec[0], `${path}/${index}`, out));
        return;
    }
    if (!isObject(value)) {
        out.push(problem('schema.invalid', path, value === undefined ? 'thiếu trường bắt buộc' : `cần một object, nhận ${show(value)}`));
        return;
    }
    for (const [key, inner] of Object.entries(spec)) {
        const optional = key.endsWith('?');
        const name = optional ? key.slice(0, -1) : key;
        if (optional && value[name] === undefined) continue;
        shape(value[name], inner, `${path}/${name}`, out);
    }
}

/**
 * @param {*} value
 * @param {string} path
 * @param {Array<object>} out
 * @return {void}
 */
function finiteNumbers(value, path, out) {
    if (typeof value === 'number') {
        if (!Number.isFinite(value)) out.push(problem('number.not_finite', path, 'số không hữu hạn'));
        return;
    }
    if (Array.isArray(value)) {
        value.forEach((item, index) => finiteNumbers(item, `${path}/${index}`, out));
        return;
    }
    if (isObject(value)) for (const [key, item] of Object.entries(value)) finiteNumbers(item, `${path}/${key}`, out);
}

/** @var {object} */
const PART_STATE = { part_id: 'string', parent: 'string', 'position?': 'vec3', 'rotation_deg?': 'vec3', variant: 'string|null', visible: 'boolean' };

/** @var {object} */
const CHARACTER_STATE = { id: 'string', position: 'vec3', heading_deg: 'number', pose: `enum:${POSES.join('|')}` };

/** @var {object} */
const ZONE = { id: 'string', kind: 'string', center: 'vec2', size: 'vec2' };

/** @var {object} */
const TIMED_DEG = [{ t_ms: 'number', deg: 'number' }];

/** @var {object} where a carried row comes from (plan 1.3.0) */
const CARRIED_FROM = { source: 'enum:first_frame|shot_before', shot_id: 'string', binding_id: 'string|null', item_id: 'string|null', at_ms: 'number', pointer: 'string' };

/** @var {object} what a shot opens with that no binding of it makes (initial_state.carried, plan 1.3.0) */
const CARRIED = {
    worn: [{ character: 'string', slot: 'enum:head|hand_l|hand_r', item: 'string', from: CARRIED_FROM }],
    held: [{ character: 'string', hand: 'enum:l|r', item: 'string', from: CARRIED_FROM }],
    surfaces: [{ id: 'string', target: 'string', kind: 'string', path: ['vec3'], width_m: 'number', depth_m: 'number|null', color: 'string', params: 'any', normal: 'vec3|null', from: CARRIED_FROM }],
};

/** @var {string[]} the plan versions whose composition.required holds the requirements of visibility of the source (Moto3DShotDraft::REQUIREMENT_VERSIONS): the target is the semantic reference of the source, runtime_ref what the runtime builds for it, the window is from_frame–to_frame_exclusive */
export const REQUIREMENT_VERSIONS = ['1.4.0', '1.5.0', '1.6.0', '1.8.0'];

/** @var {string[]} the plan versions whose every requirement is met on min_frames frames really measured, by the camera check and the ID pass alike, never on fewer (visibility rules v3, Moto3DShotDraft::SCHEMA_VERSION_FILM) */
export const COUNTED_VERSIONS = ['1.6.0', '1.8.0'];

/** @var {string} the plan version of a shot played in a floor plan (Moto3DShotDraft::SCHEMA_VERSION_LAYOUT): it serves typed cameras, shots of before and the studio alike, and is of the newest film contract only when it carries camera.plan */
const FLOOR_PLAN_VERSION = '1.7.0';

/**
 * @param {object} plan
 * @param {string[]} versions REQUIREMENT_VERSIONS or COUNTED_VERSIONS
 * @return {boolean} whether the plan is of one of them, or of a floor plan with a typed camera
 */
export function planHolds(plan, versions) {
    return versions.includes(plan.schema_version) || (plan.schema_version === FLOOR_PLAN_VERSION && isObject(plan.camera) && 'plan' in plan.camera);
}

/** @var {string} the part regions contract of the visibility rules v3: the region of a part requirement (span, lens, exposed) */
export const PART_REGION_CONTRACT = 'moto-3d-part-regions-v1';

/** @var {object} */
const PLAN_SHAPE = {
    format: 'enum:moto-3d-shot-plan-v1',
    shot_id: 'string',
    output: { duration_ms: 'number', fps: 'number', width: 'number', height: 'number', seed: 'int' },
    environment: {
        template_id: 'string',
        template_version: 'string',
        catalog_sha256: 'string',
        instance: {
            location_id: 'string|null',
            background_id: 'string|null',
            parameters: 'object',
            components: [{ id: 'string', type: 'string', position: 'vec3', size: 'vec3', heading_deg: 'number', params: 'object' }],
            zones: { subject: [ZONE], camera: [ZONE], routes: [ZONE], obstacles: [ZONE] },
            lights: [{ kind: 'enum:directional|hemisphere|point', position: 'vec3|null', intensity: 'number', color: 'string' }],
        },
    },
    vehicle: { presentation: 'enum:physical|screen_model|drawing|absent', position: 'vec3', heading_deg: 'number', 'distance_m?': 'number' },
    initial_state: {
        parts: [PART_STATE],
        characters: [CHARACTER_STATE],
        operating: { engine: 'enum:off|on', lights: [{ part_id: 'string', on: 'boolean' }] },
        'carried?': CARRIED,
    },
    tracks: [{ target: 'string', property: 'string', interpolation: 'string', keys: [{ t_ms: 'number', value: 'any' }] }],
    actions: [{
        id: 'string', actor: 'string', kind: `enum:${ACTION_KINDS.join('|')}`, object: 'string|null', start_ms: 'number', end_ms: 'number',
        contacts: [{ effector: 'string', anchor: 'string', t_ms: 'number', release_ms: 'number|null' }],
    }],
    attachments: [{ t_ms: 'number', child: 'string', parent: 'string', keep_world: 'boolean' }],
    vehicle_motion: { path: 'path|null', speed_keys: [{ t_ms: 'number', mps: 'number' }], lean_keys: TIMED_DEG, steer_keys: TIMED_DEG },
    camera: {
        film_gauge_mm: 'number',
        start: { position: 'vec3', look_at: 'vec3', focal_mm: 'number', focus_m: 'number|null', aperture: 'number|null' },
        functions: [{ kind: `enum:${CAMERA_KINDS.join('|')}`, start_ms: 'number', end_ms: 'number', params: 'object', segment_id: 'string|null' }],
    },
    composition: {
        required: [{ target: 'string', from_ms: 'number', to_ms: 'number', min_visible: 'number' }],
        safe_area: { x: 'number', y: 'number', w: 'number', h: 'number' },
    },
    final_state: { parts: [PART_STATE], characters: [CHARACTER_STATE] },
};

/** @var {object} */
const MODEL_SHAPE = {
    format: 'enum:moto-3d-model-v1',
    coordinate: { x_anchor_mm: 'number' },
    vehicle: {
        wheels: [{ part_id: 'string', axle: 'vec3', rolling_radius_m: 'number', spin_joint: 'string' }],
        steering: 'object|null',
    },
    parts: [{
        part_id: 'string',
        present: 'boolean',
        generator: 'object|null',
        'transform?': { position: 'vec3', rotation_deg: 'vec3', scale: 'vec3' },
        'extent_mm?': 'object|null',
        anchors: [{ id: 'string', kind: 'string', position: 'vec3', normal: 'vec3|null' }],
        joints: [{
            id: 'string', kind: 'enum:revolute|prismatic', pivot: 'vec3', axis: 'vec3', min: 'number|null', max: 'number|null',
            unit: 'enum:deg|m', role: 'enum:wheel_spin|steer|fork_travel|shock_travel|kickstand|other',
        }],
        variants: [{ state_id: 'string', generator: 'object|null', material: 'object|null', visible: 'boolean' }],
    }],
};

/**
 * A track target or reference by kind.
 * @param {string} ref
 * @return {{kind:string, part?:string, character?:string, effector?:string, side?:string, joint?:string, object?:string, tool?:string}|null}
 */
export function parseRef(ref) {
    if (typeof ref !== 'string') return null;
    if (ref === 'vehicle' || ref === 'world' || ref === 'camera') return { kind: ref };
    const colon = ref.indexOf(':');
    if (colon < 0) return null;
    const kind = ref.slice(0, colon);
    const rest = ref.slice(colon + 1);
    if (kind === 'part') return PART_ID.test(rest) ? { kind, part: rest } : null;
    if (kind === 'character') return CHARACTER_ID.test(rest) ? { kind, character: rest } : null;
    if (kind === 'object') return OBJECT_ID.test(rest) ? { kind, object: rest } : null;
    if (kind === 'tool') return LOCAL_ID.test(rest) ? { kind, tool: rest } : null;
    const [head, tail, ...more] = rest.split('.');
    if (more.length > 0 || tail === undefined) return null;
    if (kind === 'hand') return CHARACTER_ID.test(head) && (tail === 'l' || tail === 'r') ? { kind, character: head, side: tail } : null;
    if (kind === 'effector') return CHARACTER_ID.test(head) && EFFECTORS.includes(tail) ? { kind, character: head, effector: tail } : null;
    if (kind === 'joint') return PART_ID.test(head) && LOCAL_ID.test(tail) ? { kind, part: head, joint: tail } : null;
    return null;
}

/**
 * The set of a plan read from the instance of its environment: the one floor, the walls, every other component (what
 * `object:<id>` and a contact anchor `<id>` name), the lights and, for the environment of a floor plan, what is only
 * drawn: the openings cut in its walls, its ceiling and frames, its terrain. The instance is the only representation of the set.
 * @param {object|null|undefined} environment plan.environment
 * @return {{template_id:string|null, template_version:string|null, catalog_sha256:string|null, floor:object|null, walls:Array<object>, objects:Array<object>, components:Array<object>, lights:Array<object>, zones:object, parameters:object, planned:boolean, openings:Array<object>, structure:Array<object>, terrain:Array<object>}} planned: built from a floor plan in metres (moto-environment-v1)
 */
export function environmentLayout(environment) {
    const instance = isObject(environment) && isObject(environment.instance) ? environment.instance : {};
    const components = Array.isArray(instance.components) ? instance.components.filter(isObject) : [];
    return {
        template_id: isObject(environment) ? environment.template_id ?? null : null,
        template_version: isObject(environment) ? environment.template_version ?? null : null,
        catalog_sha256: isObject(environment) ? environment.catalog_sha256 ?? null : null,
        floor: components.find((component) => component.type === 'floor') || null,
        walls: components.filter((component) => component.type === 'wall'),
        objects: components.filter((component) => component.type !== 'floor' && component.type !== 'wall'),
        components,
        lights: Array.isArray(instance.lights) ? instance.lights : [],
        zones: isObject(instance.zones) ? instance.zones : {},
        parameters: isObject(instance.parameters) ? instance.parameters : {},
        planned: Array.isArray(instance.structure),
        openings: Array.isArray(instance.openings) ? instance.openings : [],
        structure: Array.isArray(instance.structure) ? instance.structure : [],
        terrain: Array.isArray(instance.terrain) ? instance.terrain : [],
    };
}

/**
 * The params a component type takes: from the catalogue when one is given, else the ones the builders read.
 * @param {string} type
 * @param {object|null} catalog
 * @return {Object<string, object>}
 */
export function componentParams(type, catalog = null) {
    const fromCatalog = catalog && isObject(catalog.components) && isObject(catalog.components[type]) ? catalog.components[type].params : null;
    return isObject(fromCatalog) ? fromCatalog : (COMPONENT_PARAMS[type] || {});
}

/**
 * A param of a component with the default of its type.
 * @param {object} component
 * @param {string} name
 * @param {object|null} catalog
 * @return {*}
 */
export function componentParam(component, name, catalog = null) {
    const params = isObject(component.params) ? component.params : {};
    if (params[name] !== undefined) return params[name];
    const rule = componentParams(component.type, catalog)[name];
    return rule ? rule.default : undefined;
}

/**
 * @param {object} model
 * @return {{parts:Map<string, object>, anchors:Set<string>, joints:Map<string, object>, variants:Map<string, Set<string>>}}
 */
function modelIds(model) {
    const parts = new Map();
    const anchors = new Set();
    const joints = new Map();
    const variants = new Map();
    for (const part of (isObject(model) && Array.isArray(model.parts) ? model.parts : [])) {
        if (!isObject(part) || part.present !== true || !part.generator) continue;
        parts.set(part.part_id, part);
        for (const anchor of part.anchors || []) anchors.add(`${part.part_id}.${anchor.id}`);
        for (const joint of part.joints || []) joints.set(`${part.part_id}.${joint.id}`, joint);
        variants.set(part.part_id, new Set((part.variants || []).map((variant) => variant.state_id)));
    }
    return { parts, anchors, joints, variants };
}

/**
 * The wheels of a model code cannot turn: every part present in it that is a wheel (WHEEL_KINDS) and that no entry of
 * `vehicle.wheels` names. A plan may not move the vehicle on such a model (`motion.wheel_unrigged`).
 * @param {object} model Moto3DModel manifest
 * @return {string[]} part ids, in the order of the parts
 */
export function unriggedWheels(model) {
    const wheels = isObject(model) && isObject(model.vehicle) && Array.isArray(model.vehicle.wheels) ? model.vehicle.wheels : [];
    const rigged = new Set(wheels.filter(isObject).map((wheel) => wheel.part_id));
    return (isObject(model) && Array.isArray(model.parts) ? model.parts : [])
        .filter((part) => isObject(part) && part.present === true && WHEEL_KINDS.includes(part.kind) && !rigged.has(part.part_id))
        .map((part) => String(part.part_id));
}

/**
 * The problems of a Moto3DModel manifest the engine cannot build or rig from: its shape, ids written twice, a part
 * present without a generator, a generator with a size below what the builder needs, a scale of 0, joints, wheels and
 * the steering group. Whether each mesh can then be built is meshProblems() of model-builder.js.
 * @param {object} model
 * @return {Array<{code:string, path:string, message:string}>}
 */
export function validateModel(model) {
    const out = [];
    if (!isObject(model)) return [problem('schema.invalid', '', 'mô hình 3D không phải một object')];
    shape(model, MODEL_SHAPE, '', out);
    if (out.length > 0) return out;
    finiteNumbers(model, '', out);
    const byId = new Map();
    model.parts.forEach((part, index) => {
        const at = `/parts/${index}`;
        const id = part.part_id;
        if (byId.has(id)) out.push(problem('model.part_duplicate', `${at}/part_id`, `part ${id} có hai lần trong mô hình`));
        byId.set(id, part);
        for (const [list, key] of [['anchors', 'id'], ['joints', 'id'], ['variants', 'state_id']]) {
            const values = part[list].map((item) => item[key]);
            if (new Set(values).size !== values.length) out.push(problem('model.id_duplicate', `${at}/${list}`, `${key} trùng nhau trong part ${id}`));
        }
        if (part.present !== true) {
            if (part.generator !== null || part.variants.length > 0) {
                out.push(problem('model.absent_part', at, `part ${id} vắng mặt phải có generator null và không có biến thể`));
            }
            return;
        }
        if (part.generator === null) {
            out.push(problem('model.generator_missing', `${at}/generator`, `part ${id} có mặt nhưng chưa có generator`));
            return;
        }
        if (!isObject(part.transform)) out.push(problem('schema.invalid', `${at}/transform`, `part ${id} có mặt cần transform`));
        else scaleProblems(part.transform, `${at}/transform`, out);
        for (const joint of part.joints) {
            const jointAt = `${at}/joints/${joint.id}`;
            if (Math.hypot(joint.axis[0], joint.axis[1], joint.axis[2]) < 1e-9) out.push(problem('model.joint_axis', `${jointAt}/axis`, 'trục khớp có độ dài 0'));
            if ((joint.min === null || joint.max === null) && joint.role !== 'wheel_spin') out.push(problem('model.joint_range', jointAt, 'chỉ khớp wheel_spin được bỏ min/max'));
            if (joint.min !== null && joint.max !== null && joint.min > joint.max) out.push(problem('model.joint_range', jointAt, 'min lớn hơn max'));
            if ((joint.kind === 'revolute') !== (joint.unit === 'deg')) out.push(problem('model.joint_unit', `${jointAt}/unit`, 'khớp revolute dùng deg, khớp prismatic dùng m'));
        }
        const generators = [[part.generator, `${at}/generator`], ...part.variants.filter((variant) => variant.generator).map((variant) => [variant.generator, `${at}/variants/${variant.state_id}/generator`])];
        for (const [generator, generatorAt] of generators) generatorProblems(generator, generatorAt, out);
    });
    model.parts.forEach((part, index) => {
        const parent = part.design_parent;
        if (parent === null || parent === undefined) return;
        if (parent === part.part_id || !byId.has(parent)) {
            out.push(problem('ref.part_unknown', `/parts/${index}/design_parent`, `design_parent ${show(parent)} của part ${part.part_id} không phải một part khác của mô hình`));
        }
    });
    const present = (id) => byId.has(id) && byId.get(id).present === true && byId.get(id).generator !== null;
    const jointsOf = (id) => (byId.has(id) ? byId.get(id).joints.map((joint) => joint.id) : []);
    model.vehicle.wheels.forEach((wheel, index) => {
        const at = `/vehicle/wheels/${index}`;
        if (!present(wheel.part_id)) {
            out.push(problem('model.wheel_ref', at, `bánh ${wheel.part_id} không có mặt trong mô hình`));
        } else if (!jointsOf(wheel.part_id).includes(String(wheel.spin_joint).replace(`${wheel.part_id}.`, ''))) {
            out.push(problem('model.wheel_ref', `${at}/spin_joint`, `part ${wheel.part_id} không có khớp ${wheel.spin_joint}`));
        }
        if (!(wheel.rolling_radius_m > 0)) out.push(problem('model.wheel_ref', `${at}/rolling_radius_m`, 'bán kính lăn phải lớn hơn 0'));
        for (const follower of Array.isArray(wheel.followers) ? wheel.followers : []) {
            if (!present(follower)) out.push(problem('model.wheel_ref', `${at}/followers`, `part ${follower} không có mặt trong mô hình`));
        }
    });
    const steering = model.vehicle.steering;
    if (steering !== null) {
        const inner = [];
        shape(steering, { part_ids: ['string'], axis_point: 'vec3', axis_dir: 'vec3', joint: 'string' }, '/vehicle/steering', inner);
        out.push(...inner);
        if (inner.length === 0) {
            for (const id of steering.part_ids) {
                if (!present(id)) out.push(problem('model.steering_ref', '/vehicle/steering/part_ids', `part ${id} không có mặt trong mô hình`));
            }
            const [partId, jointId] = steering.joint.split('.', 2);
            if (!jointsOf(partId).includes(jointId)) out.push(problem('model.steering_ref', '/vehicle/steering/joint', `không có khớp ${steering.joint}`));
            if (Math.hypot(steering.axis_dir[0], steering.axis_dir[1], steering.axis_dir[2]) < 1e-9) out.push(problem('model.joint_axis', '/vehicle/steering/axis_dir', 'trục lái có độ dài 0'));
        }
    }
    return out;
}

/**
 * A number of a generator against the least value the builder needs (`model.generator_size`); a value that is no
 * number is a schema problem.
 * @param {*} value
 * @param {Array} rule ['above' | 'from' | 'whole_from', least]
 * @param {string} path
 * @param {string} label what the number is, for the message
 * @param {Array<object>} out
 * @return {void}
 */
function sized(value, rule, path, label, out) {
    if (typeof value !== 'number') {
        out.push(problem('schema.invalid', path, value === undefined ? 'thiếu trường bắt buộc' : `cần một số, nhận ${show(value)}`));
        return;
    }
    if (!Number.isFinite(value)) return;
    const [kind, least] = rule;
    const fits = kind === 'above' ? value > least : (kind === 'from' ? value >= least : Number.isInteger(value) && value >= least);
    if (fits) return;
    const wanted = kind === 'above' ? `phải lớn hơn ${least}` : (kind === 'from' ? `không được nhỏ hơn ${least}` : `phải là số nguyên từ ${least} trở lên`);
    out.push(problem('model.generator_size', path, `${label} ${wanted}, nhận ${show(value)} — không dựng được hình`));
}

/**
 * A scale with a component of 0 leaves a mesh without one of its dimensions (`model.transform_scale`).
 * @param {object} transform {position, rotation_deg, scale}
 * @param {string} at
 * @param {Array<object>} out
 * @return {void}
 */
function scaleProblems(transform, at, out) {
    if (!vec(transform.scale, 3)) return;
    transform.scale.forEach((factor, index) => {
        if (factor === 0) out.push(problem('model.transform_scale', `${at}/scale/${index}`, 'scale không được bằng 0 — hình mất một chiều'));
    });
}

/**
 * What the builder cannot build a mesh from, in a generator or in a child of an assembly: a type it does not have, a
 * list of points too short for its type, a size below its least value (GENERATOR_SIZE_RULES, each side of a box above
 * 0, each radius of a lathe profile from 0, each row of a skin above 0 in width and height), loft sections of different sizes, a child scaled by 0.
 * @param {object} generator
 * @param {string} at
 * @param {Array<object>} out
 * @return {void}
 */
function generatorProblems(generator, at, out) {
    const params = isObject(generator.params) ? generator.params : null;
    if (typeof generator.type !== 'string' || params === null) {
        out.push(problem('schema.invalid', at, 'generator cần type và params'));
        return;
    }
    const type = generator.type;
    if (!GENERATOR_TYPES.includes(type)) {
        out.push(problem('schema.invalid', `${at}/type`, `loại generator ${show(type)} không thuộc ${GENERATOR_TYPES.join(' | ')}`));
        return;
    }
    const base = `${at}/params`;
    /**
     * @param {*} value
     * @param {number} n the size of a point
     * @param {number} least the fewest points
     * @param {string} path
     * @return {boolean}
     */
    const points = (value, n, least, path) => {
        const ok = Array.isArray(value) && value.length >= least && value.every((point) => vec(point, n));
        if (!ok) out.push(problem('schema.invalid', path, `cần ít nhất ${least} điểm ${n === 2 ? '[u, v]' : '[x, y, z]'}, nhận ${show(value)}`));
        return ok;
    };
    if (type === 'box') {
        if (!vec(params.size, 3)) out.push(problem('schema.invalid', `${base}/size`, `cần [sx, sy, sz], nhận ${show(params.size)}`));
        else params.size.forEach((side, index) => sized(side, ['above', 0], `${base}/size/${index}`, `cạnh ${index} của box`, out));
    }
    if (type === 'tube') points(params.path, 3, 2, `${base}/path`);
    if (type === 'lathe' && points(params.profile, 2, 2, `${base}/profile`)) {
        params.profile.forEach((point, index) => sized(point[0], ['from', 0], `${base}/profile/${index}/0`, `bán kính điểm ${index} của profile lathe`, out));
    }
    if (type === 'extrude') {
        points(params.shape, 2, 3, `${base}/shape`);
        if (params.holes !== undefined) {
            if (!Array.isArray(params.holes)) out.push(problem('schema.invalid', `${base}/holes`, `cần một danh sách, nhận ${show(params.holes)}`));
            else params.holes.forEach((hole, index) => points(hole, 2, 3, `${base}/holes/${index}`));
        }
    }
    for (const [key, rule] of Object.entries(GENERATOR_SIZE_RULES[type] || {})) {
        const name = key.endsWith('?') ? key.slice(0, -1) : key;
        if (name !== key && params[name] === undefined) continue;
        sized(params[name], rule, `${base}/${name}`, `${name} của ${type}`, out);
    }
    if (type === 'wheel' && params.disc !== null) {
        if (!isObject(params.disc)) out.push(problem('schema.invalid', `${base}/disc`, params.disc === undefined ? 'thiếu trường bắt buộc' : `cần một object hoặc null, nhận ${show(params.disc)}`));
        else for (const [name, rule] of Object.entries(DISC_SIZE_RULES)) sized(params.disc[name], rule, `${base}/disc/${name}`, `disc.${name} của wheel`, out);
    }
    if (type === 'loft') {
        const sections = Array.isArray(params.sections) ? params.sections : [];
        const counts = new Set(sections.map((section) => (isObject(section) && Array.isArray(section.points) ? section.points.length : -1)));
        if (sections.length < 2 || counts.size > 1 || counts.has(-1)) out.push(problem('model.loft_sections', at, 'loft cần ít nhất hai mặt cắt cùng số điểm'));
        else sections.forEach((section, index) => {
            if (!finite(section.at)) out.push(problem('schema.invalid', `${base}/sections/${index}/at`, `cần một số, nhận ${show(section.at)}`));
            points(section.points, 2, 3, `${base}/sections/${index}/points`);
        });
    }
    if (type === 'skin') {
        const rows = Array.isArray(params.rows) ? params.rows : [];
        if (rows.length < 2) out.push(problem('schema.invalid', `${base}/rows`, 'skin cần ít nhất hai mặt cắt'));
        rows.forEach((row, index) => {
            const inner = [];
            shape(row, { at: 'number', half: 'number', top: 'number', bottom: 'number' }, `${base}/rows/${index}`, inner);
            out.push(...inner);
            if (inner.length > 0) return;
            sized(row.half, ['above', 0], `${base}/rows/${index}/half`, `half của mặt cắt ${index}`, out);
            sized(row.top - row.bottom, ['above', 0], `${base}/rows/${index}/top`, `chiều cao của mặt cắt ${index}`, out);
        });
    }
    if (type === 'rotor' && finite(params.radius_m) && finite(params.inner_m)) {
        sized(params.radius_m - params.inner_m, ['above', 0], `${base}/inner_m`, 'bề rộng vành đĩa (radius_m trừ inner_m)', out);
    }
    if (type === 'coil' && finite(params.length_m) && finite(params.wire_m)) {
        sized(params.length_m - 2 * params.wire_m, ['above', 0], `${base}/length_m`, 'chiều dài lò xo trừ hai lần bán kính dây', out);
    }
    if (type === 'repeat') {
        if (!isObject(params.generator)) out.push(problem('schema.invalid', `${base}/generator`, 'repeat cần generator'));
        else generatorProblems(params.generator, `${at}/repeat`, out);
        transformProblems(params.transform, `${at}/repeat/transform`, out);
    }
    if (type === 'assembly') {
        const children = Array.isArray(params.children) ? params.children : [];
        if (children.length === 0) out.push(problem('schema.invalid', `${base}/children`, 'assembly cần ít nhất một phần tử'));
        children.forEach((child, index) => {
            if (!isObject(child) || !isObject(child.generator)) {
                out.push(problem('schema.invalid', `${at}/children/${index}`, 'phần tử của assembly cần generator'));
                return;
            }
            generatorProblems(child.generator, `${at}/children/${index}`, out);
            transformProblems(child.transform, `${at}/children/${index}/transform`, out);
        });
    }
}

/**
 * @param {object|null|undefined} transform of a child or of the copies of a repeat; left out means the origin
 * @param {string} at
 * @param {Array<object>} out
 * @return {void}
 */
function transformProblems(transform, at, out) {
    if (transform === undefined || transform === null) return;
    const inner = [];
    shape(transform, { position: 'vec3', rotation_deg: 'vec3', scale: 'vec3' }, at, inner);
    out.push(...inner);
    if (inner.length === 0) scaleProblems(transform, at, out);
}

/**
 * The problems of the set of a plan: the template and its version, the pinned catalogue, component types and params,
 * ids, zones. Without a catalogue the template cannot be read: component types and params are then checked against the
 * builders of the engine only.
 * @param {object} environment plan.environment (shape already checked)
 * @param {{catalog?:object|null, catalogSha256?:string|null}} options
 * @return {Array<{code:string, path:string, message:string}>}
 */
export function environmentProblems(environment, options = {}) {
    const out = [];
    const catalog = isObject(options.catalog) ? options.catalog : null;
    const layout = environmentLayout(environment);
    let supports = null;
    if (catalog) {
        const templates = Array.isArray(catalog.templates) ? catalog.templates : [];
        const named = templates.filter((template) => template.template_id === environment.template_id);
        const template = named.find((item) => item.version === environment.template_version) || null;
        if (named.length === 0) {
            out.push(problem('environment.template_unknown', '/environment/template_id', `thư viện bối cảnh 3D không có mẫu ${show(environment.template_id)}`));
        } else if (!template) {
            out.push(problem('environment.template_version', '/environment/template_version', `mẫu ${environment.template_id} không có phiên bản ${show(environment.template_version)} (thư viện có ${named.map((item) => item.version).join(', ')})`));
        } else {
            supports = Array.isArray(template.supports) ? template.supports : [];
        }
    }
    if (typeof options.catalogSha256 === 'string' && options.catalogSha256 !== environment.catalog_sha256) {
        out.push(problem('environment.catalog_changed', '/environment/catalog_sha256', `thư viện bối cảnh 3D đã đổi từ lúc lập kế hoạch (ghim ${String(environment.catalog_sha256).slice(0, 19)}…, hiện ${options.catalogSha256.slice(0, 19)}…) — cần lập kế hoạch mới`));
    }
    const known = catalog && isObject(catalog.components) ? Object.keys(catalog.components) : COMPONENT_TYPES;
    const ids = new Set();
    let floors = 0;
    layout.components.forEach((component, index) => {
        const at = `/environment/instance/components/${index}`;
        const id = component.id;
        if (ids.has(id)) out.push(problem('environment.component_duplicate', `${at}/id`, `thành phần ${id} có hai lần trong bối cảnh`));
        ids.add(id);
        if (!known.includes(component.type) || !COMPONENT_TYPES.includes(component.type)) {
            out.push(problem('environment.component_unsupported', `${at}/type`, `loại thành phần ${show(component.type)} không có trong thư viện bối cảnh 3D (${COMPONENT_TYPES.join(', ')})`));
            return;
        }
        if (supports && !supports.includes(component.type)) {
            out.push(problem('environment.component_unsupported', `${at}/type`, `mẫu ${environment.template_id} không dựng thành phần loại ${component.type}`));
        }
        if (component.type === 'floor') {
            floors += 1;
            if (id !== 'FLOOR') out.push(problem('schema.invalid', `${at}/id`, 'thành phần floor phải có id FLOOR'));
        } else if (component.type === 'wall') {
            if (!WALL_IDS.includes(id)) out.push(problem('schema.invalid', `${at}/id`, `tường phải có id ${WALL_IDS.join(' | ')}`));
        } else if (!OBJECT_ID.test(String(id))) {
            out.push(problem('schema.invalid', `${at}/id`, `id ${show(id)} không theo mẫu hai chữ hoa và 2–3 chữ số`));
        }
        if (component.size.some((side) => side < 0)) out.push(problem('schema.invalid', `${at}/size`, 'kích thước không được âm'));
        const rules = componentParams(component.type, catalog);
        for (const [name, value] of Object.entries(component.params)) {
            const rule = rules[name];
            const fits = rule && (rule.type === 'number'
                ? finite(value) && (rule.min === undefined || value >= rule.min) && (rule.max === undefined || value <= rule.max)
                : (rule.type === 'color' ? value === null || HEX_COLOR.test(String(value)) : Array.isArray(rule.values) && rule.values.includes(value)));
            if (!fits) out.push(problem('environment.param_invalid', `${at}/params/${name}`, `thành phần loại ${component.type} không nhận ${name} = ${show(value)}`));
        }
    });
    if (floors !== 1) out.push(problem('environment.component_duplicate', '/environment/instance/components', `bối cảnh phải có đúng một thành phần floor, đang có ${floors}`));
    const floor = layout.floor;
    const sized = finite(layout.parameters.length_m) && finite(layout.parameters.width_m);
    if (floor && sized && floors === 1 && vec(floor.position, 3) && vec(floor.size, 3)) {
        const turned = Math.abs(Math.round((floor.heading_deg || 0) / 90)) % 2 === 1;
        const half = turned ? [floor.size[2] / 2, floor.size[0] / 2] : [floor.size[0] / 2, floor.size[2] / 2];
        for (const [group, zones] of Object.entries(layout.zones)) {
            (Array.isArray(zones) ? zones : []).forEach((zone, index) => {
                if (!vec(zone.center, 2) || !vec(zone.size, 2)) return;
                const outside = Math.abs(zone.center[0] - floor.position[0]) + zone.size[0] / 2 > half[0] + ZONE_SLACK_M
                    || Math.abs(zone.center[1] - floor.position[2]) + zone.size[1] / 2 > half[1] + ZONE_SLACK_M;
                if (outside) out.push(problem('environment.zone_outside', `/environment/instance/zones/${group}/${index}`, `vùng ${zone.id} nằm ngoài sàn của bối cảnh`));
            });
        }
    }
    return out;
}

/**
 * The value type of a track, or null when the engine has no such (target kind, property) pair.
 * @param {{target:string, property:string}} track
 * @return {string|null} "vec3" | "number" | "boolean" | "variant"
 */
export function trackValueType(track) {
    const target = isObject(track) ? parseRef(track.target) : null;
    const types = target ? TRACK_PAIRS[target.kind] : null;
    const type = types && typeof track.property === 'string' ? types[track.property] : undefined;
    if (!type || (target.kind === 'effector' && track.property === 'look_at' && target.effector !== 'head')) return null;
    return type;
}

/**
 * @param {string} type value type of a track
 * @param {*} value
 * @return {boolean}
 */
export function valueFits(type, value) {
    if (type === 'vec3') return vec(value, 3);
    if (type === 'number') return finite(value);
    if (type === 'boolean') return typeof value === 'boolean';
    return value === null || typeof value === 'string';
}

/**
 * The problems of the closed list of tracks, named whatever else is wrong with the plan: a pair the engine does not
 * have, two tracks of one pair, an interpolation the property does not take, a value of another type.
 * @param {*} tracks plan.tracks
 * @return {Array<{code:string, path:string, message:string}>}
 */
export function trackProblems(tracks) {
    const out = [];
    const seen = new Set();
    (Array.isArray(tracks) ? tracks : []).forEach((track, index) => {
        const at = `/tracks/${index}`;
        if (!isObject(track)) return;
        const type = trackValueType(track);
        if (!type) {
            out.push(problem('track.pair_unsupported', at, `engine không có track ${show(track.target)} × ${show(track.property)}`));
            return;
        }
        const pair = `${track.target}|${track.property}`;
        if (seen.has(pair)) out.push(problem('track.duplicate', at, `đã có một track ${track.target} × ${track.property}`));
        seen.add(pair);
        const stateful = STATE_PROPERTIES.includes(track.property);
        if (!INTERPOLATIONS.includes(track.interpolation) || (stateful && track.interpolation !== 'step')) {
            out.push(problem('track.interpolation_unsupported', `${at}/interpolation`, stateful
                ? `thuộc tính ${track.property} chỉ đổi theo step, nhận ${show(track.interpolation)}`
                : `nội suy ${show(track.interpolation)} không thuộc ${INTERPOLATIONS.join(' | ')}`));
        }
        const wanted = { vec3: '[x, y, z]', number: 'một số', boolean: 'true/false', variant: 'tên biến thể hoặc null' }[type];
        (Array.isArray(track.keys) ? track.keys : []).forEach((key, keyIndex) => {
            if (isObject(key) && !valueFits(type, key.value)) {
                out.push(problem('track.value_type', `${at}/keys/${keyIndex}/value`, `thuộc tính ${track.property} cần ${wanted}, nhận ${show(key.value)}`));
            }
        });
    });
    return out;
}

/**
 * The problems of a Moto3DShotPlan against the model it runs on, found without evaluating it in time. An empty list means
 * the engine reads every value of the plan the way the contract says; anything else and the plan is not played or rendered.
 * @param {object} model Moto3DModel manifest (checked apart by validateModel)
 * @param {object} plan Moto3DShotPlan
 * @param {{catalog?:object|null, catalogSha256?:string|null}} options the environment catalogue the page was given
 * @return {Array<{code:string, path:string, message:string}>}
 */
export function validatePlan(model, plan, options = {}) {
    const out = [];
    if (!isObject(plan)) return [problem('schema.invalid', '', 'kế hoạch 3D không phải một object')];
    shape(plan, PLAN_SHAPE, '', out);
    if (out.length > 0) return [...out, ...trackProblems(plan.tracks)];
    finiteNumbers(plan, '', out);
    const duration = plan.output.duration_ms;
    if (!(duration > 0)) out.push(problem('schema.invalid', '/output/duration_ms', 'thời lượng của shot phải lớn hơn 0'));
    if (!(plan.output.fps > 0) || !(plan.output.width > 0) || !(plan.output.height > 0)) out.push(problem('schema.invalid', '/output', 'fps, width và height phải lớn hơn 0'));
    const ids = modelIds(model);
    const characters = new Set(plan.initial_state.characters.map((character) => character.id));
    const layout = environmentLayout(plan.environment);
    const objects = new Set(layout.objects.map((component) => component.id));
    const last = lastFrameMs(duration, plan.output.fps);
    const lastFrame = Math.max(0, Math.floor((duration * plan.output.fps) / 1000) - 1);

    /**
     * @param {number} ms
     * @param {string} path
     * @return {void}
     */
    const inside = (ms, path) => {
        if (ms < 0 || ms > duration) out.push(problem('time.out_of_range', path, `${ms} ms nằm ngoài shot 0–${duration} ms`));
    };

    /**
     * A change of state inside the shot but later than the last frame is never in the exported frames.
     * @param {number} ms
     * @param {string} path
     * @param {string} what
     * @return {void}
     */
    const shown = (ms, path, what) => {
        if (!(ms > last) || ms > duration) return;
        out.push(problem('timeline.after_last_frame', path, `${what} ở ${ms} ms nằm sau khung cuối (khung ${lastFrame} ở ${Math.round(last * 1000) / 1000} ms; mốc ${duration} ms không được dựng thành khung) nên không hiện trong video — đặt ở ${Math.floor(last)} ms hoặc sớm hơn`, {
            t_ms: ms, last_frame: lastFrame, last_frame_ms: last,
        }));
    };

    /**
     * Resolves a typed reference; kinds = the reference kinds the field takes.
     * @param {*} ref
     * @param {string[]} kinds
     * @param {string} path
     * @return {object|null} the parsed reference when it exists
     */
    const resolve = (ref, kinds, path) => {
        const parsed = parseRef(ref);
        if (!parsed || !kinds.includes(parsed.kind)) {
            out.push(problem('schema.invalid', path, `tham chiếu ${show(ref)} không thuộc loại ${kinds.join(' | ')}`));
            return null;
        }
        if (parsed.part !== undefined && !ids.parts.has(parsed.part)) {
            out.push(problem('ref.part_unknown', path, `part ${parsed.part} không có mặt trong mô hình 3D`));
            return null;
        }
        if (parsed.character !== undefined && !characters.has(parsed.character)) {
            out.push(problem('ref.character_unknown', path, `người ${parsed.character} không có trong initial_state.characters`));
            return null;
        }
        if (parsed.object !== undefined && !objects.has(parsed.object)) {
            out.push(problem('ref.object_unknown', path, `bối cảnh không có thành phần ${parsed.object}`));
            return null;
        }
        if (parsed.joint !== undefined && !ids.joints.has(`${parsed.part}.${parsed.joint}`)) {
            out.push(problem('ref.joint_unknown', path, `part ${parsed.part} không có khớp ${parsed.joint}`));
            return null;
        }
        return parsed;
    };

    /**
     * @param {string} partId
     * @param {*} variant
     * @param {string} path
     * @return {boolean}
     */
    const variantKnown = (partId, variant, path) => {
        if (variant === null) return true;
        if (ids.variants.has(partId) && ids.variants.get(partId).has(variant)) return true;
        out.push(problem('ref.variant_unknown', path, `part ${partId} không có biến thể ${show(variant)}`));
        return false;
    };

    out.push(...environmentProblems(plan.environment, options));

    out.push(...trackProblems(plan.tracks));
    plan.tracks.forEach((track, index) => {
        const at = `/tracks/${index}`;
        const target = parseRef(track.target);
        const type = trackValueType(track);
        if (!type) return;
        resolve(track.target, [target.kind], `${at}/target`);
        if (track.keys.length === 0) out.push(problem('schema.invalid', `${at}/keys`, 'track cần ít nhất một khoá'));
        let previous = -Infinity;
        track.keys.forEach((key, keyIndex) => {
            const keyAt = `${at}/keys/${keyIndex}`;
            inside(key.t_ms, `${keyAt}/t_ms`);
            if (key.t_ms <= previous) out.push(problem('time.order', `${keyAt}/t_ms`, 'các khoá của một track phải tăng dần, không trùng thời điểm'));
            previous = key.t_ms;
            if (STATE_PROPERTIES.includes(track.property)) shown(key.t_ms, keyAt, `khoá ${track.property} của ${track.target}`);
            const value = key.value;
            if (!valueFits(type, value)) return;
            if (type === 'variant' && target.part && ids.parts.has(target.part)) variantKnown(target.part, value, `${keyAt}/value`);
            const range = target.kind === 'camera' ? CAMERA_RANGES[track.property] : null;
            if (range && (value > range[1] || (range[0] === 0 ? value <= 0 : value < range[0]))) {
                out.push(problem('schema.invalid', `${keyAt}/value`, `${track.property} = ${value} nằm ngoài ${range[0]}–${range[1]}`));
            }
        });
    });

    plan.actions.forEach((action, index) => {
        const at = `/actions/${index}`;
        inside(action.start_ms, `${at}/start_ms`);
        inside(action.end_ms, `${at}/end_ms`);
        if (action.start_ms > action.end_ms) out.push(problem('time.order', at, `bước ${action.id} kết thúc trước khi bắt đầu`));
        if (SETTLED_ACTION_KINDS.includes(action.kind)) shown(action.start_ms, `${at}/start_ms`, `bước ${action.id} (${action.kind}) bắt đầu`);
        if (action.actor !== 'vehicle') {
            if (!CHARACTER_ID.test(action.actor)) out.push(problem('schema.invalid', `${at}/actor`, `người làm ${show(action.actor)} không phải CHnn hoặc vehicle`));
            else if (!characters.has(action.actor)) out.push(problem('ref.character_unknown', `${at}/actor`, `người ${action.actor} không có trong initial_state.characters`));
        }
        if (action.object !== null) resolve(action.object, ['vehicle', 'part', 'object', 'tool', 'character'], `${at}/object`);
        action.contacts.forEach((contact, contactIndex) => {
            const contactAt = `${at}/contacts/${contactIndex}`;
            const effector = parseRef(`effector:${contact.effector}`);
            if (!effector) out.push(problem('schema.invalid', `${contactAt}/effector`, `${show(contact.effector)} không phải CHnn.hand_l | hand_r | foot_l | foot_r | head`));
            else if (!characters.has(effector.character)) out.push(problem('ref.character_unknown', `${contactAt}/effector`, `người ${effector.character} không có trong initial_state.characters`));
            const anchor = String(contact.anchor);
            const dot = anchor.indexOf('.');
            if (dot > 0) {
                const partId = anchor.slice(0, dot);
                if (!PART_ID.test(partId) || !LOCAL_ID.test(anchor.slice(dot + 1))) out.push(problem('schema.invalid', `${contactAt}/anchor`, `${show(contact.anchor)} không phải Pnn.<điểm neo> hay id thành phần bối cảnh`));
                else if (!ids.parts.has(partId)) out.push(problem('ref.part_unknown', `${contactAt}/anchor`, `part ${partId} không có mặt trong mô hình 3D`));
                else if (!ids.anchors.has(anchor)) out.push(problem('ref.anchor_unknown', `${contactAt}/anchor`, `part ${partId} không có điểm neo ${anchor.slice(dot + 1)}`));
            } else if (!OBJECT_ID.test(anchor)) {
                out.push(problem('schema.invalid', `${contactAt}/anchor`, `${show(contact.anchor)} không phải Pnn.<điểm neo> hay id thành phần bối cảnh`));
            } else if (!objects.has(anchor)) {
                out.push(problem('ref.anchor_unknown', `${contactAt}/anchor`, `bối cảnh không có thành phần ${anchor} để chạm vào`));
            }
            const release = contact.release_ms;
            if (contact.t_ms < action.start_ms || contact.t_ms > action.end_ms || (release !== null && (release < contact.t_ms || release > action.end_ms))) {
                out.push(problem('action.contact_time', contactAt, `chạm lúc ${contact.t_ms} ms và nhả lúc ${release ?? '—'} ms phải nằm trong bước ${action.start_ms}–${action.end_ms} ms, nhả sau khi chạm`));
            }
        });
    });

    for (const moment of ['initial_state', 'final_state']) {
        const seen = new Set();
        plan[moment].parts.forEach((entry, index) => {
            const at = `/${moment}/parts/${index}`;
            if (seen.has(entry.part_id)) out.push(problem('state.part_duplicate', at, `part ${entry.part_id} có hai trạng thái trong ${moment}`));
            seen.add(entry.part_id);
            if (!ids.parts.has(entry.part_id)) {
                out.push(problem('ref.part_unknown', `${at}/part_id`, `part ${entry.part_id} không có mặt trong mô hình 3D`));
                return;
            }
            const parent = resolve(entry.parent, ['vehicle', 'world', 'part', 'hand', 'object'], `${at}/parent`);
            if (parent && parent.part === entry.part_id) out.push(problem('attachment.self', `${at}/parent`, `part ${entry.part_id} không gắn vào chính nó`));
            variantKnown(entry.part_id, entry.variant, `${at}/variant`);
        });
        const missing = [...ids.parts.keys()].filter((id) => !seen.has(id));
        if (missing.length > 0) out.push(problem('state.part_missing', `/${moment}/parts`, `mỗi part có mặt trong mô hình phải có đúng một trạng thái (thiếu ${missing.join(', ')})`));
    }
    const initialPeople = plan.initial_state.characters.map((character) => character.id);
    const finalPeople = plan.final_state.characters.map((character) => character.id);
    for (const [moment, people] of [['initial_state', initialPeople], ['final_state', finalPeople]]) {
        people.forEach((id, index) => {
            if (!CHARACTER_ID.test(id)) out.push(problem('schema.invalid', `/${moment}/characters/${index}/id`, `${show(id)} không phải CHnn`));
        });
        if (new Set(people).size !== people.length) out.push(problem('state.character_set', `/${moment}/characters`, 'mỗi người chỉ có một trạng thái'));
    }
    if (finalPeople.some((id) => !characters.has(id)) || initialPeople.some((id) => !finalPeople.includes(id))) {
        out.push(problem('state.character_set', '/final_state/characters', `final_state phải có đúng những người của initial_state (${initialPeople.join(', ') || 'không có ai'})`));
    }
    plan.initial_state.operating.lights.forEach((light, index) => {
        if (!ids.parts.has(light.part_id)) out.push(problem('ref.part_unknown', `/initial_state/operating/lights/${index}/part_id`, `part ${light.part_id} không có mặt trong mô hình 3D`));
    });
    const carried = plan.initial_state.carried;
    if (carried) {
        for (const list of ['worn', 'held']) {
            carried[list].forEach((row, index) => {
                if (!characters.has(row.character)) out.push(problem('ref.character_unknown', `/initial_state/carried/${list}/${index}/character`, `người ${row.character} không có trong initial_state.characters`));
                resolve(row.item, ['tool'], `/initial_state/carried/${list}/${index}/item`);
            });
        }
        carried.surfaces.forEach((row, index) => resolve(row.target, ['part', 'tool', 'object'], `/initial_state/carried/surfaces/${index}/target`));
    }

    const parents = new Map(plan.initial_state.parts.map((entry) => [`part:${entry.part_id}`, entry.parent]));
    for (const id of ids.parts.keys()) if (!parents.has(`part:${id}`)) parents.set(`part:${id}`, 'vehicle');
    let latest = -Infinity;
    const switched = new Set();
    const applied = [];
    plan.attachments.forEach((row, index) => {
        const at = `/attachments/${index}`;
        inside(row.t_ms, `${at}/t_ms`);
        shown(row.t_ms, at, `lần gắn/tháo ${row.child}`);
        if (row.t_ms < latest) out.push(problem('attachment.order', at, 'các lần gắn/tháo phải theo thứ tự thời gian'));
        latest = Math.max(latest, row.t_ms);
        if (row.keep_world !== true) out.push(problem('schema.invalid', `${at}/keep_world`, 'keep_world luôn là true: transform thế giới của vật được giữ tại t_ms'));
        const child = resolve(row.child, ['part', 'tool'], `${at}/child`);
        const parent = resolve(row.parent, ['vehicle', 'world', 'part', 'hand', 'object'], `${at}/parent`);
        if (!child || !parent) return;
        if (switched.has(`${row.child}@${row.t_ms}`)) out.push(problem('attachment.duplicate', at, `${row.child} được gắn hai lần tại ${row.t_ms} ms`));
        switched.add(`${row.child}@${row.t_ms}`);
        if (row.child === row.parent) {
            out.push(problem('attachment.self', at, `${row.child} không gắn vào chính nó`));
            return;
        }
        applied.push({ row, index, at });
    });
    applied.sort((a, b) => (a.row.t_ms - b.row.t_ms) || (a.index - b.index));
    applied.forEach(({ row, at }) => {
        let current = row.parent;
        const walked = new Set();
        while (typeof current === 'string' && current.startsWith('part:') && !walked.has(current)) {
            walked.add(current);
            current = parents.get(current);
            if (current === row.child) {
                out.push(problem('attachment.cycle', at, `${row.parent} đang gắn dưới ${row.child} tại ${row.t_ms} ms — không gắn ngược lại được`));
                return;
            }
        }
        parents.set(row.child, row.parent);
    });
    plan.final_state.parts.forEach((entry, index) => {
        const reached = parents.get(`part:${entry.part_id}`);
        if (reached !== undefined && ids.parts.has(entry.part_id) && reached !== entry.parent) {
            out.push(problem('state.final_parent', `/final_state/parts/${index}/parent`, `final_state ghi part ${entry.part_id} ở ${show(entry.parent)} nhưng các lần gắn/tháo đưa nó tới ${show(reached)} lúc ${duration} ms`, {
                target: `part:${entry.part_id}`, expected: entry.parent, actual: reached, t_ms: duration,
            }));
        }
    });

    for (const list of ['speed_keys', 'lean_keys', 'steer_keys']) {
        let before = -Infinity;
        plan.vehicle_motion[list].forEach((key, index) => {
            inside(key.t_ms, `/vehicle_motion/${list}/${index}/t_ms`);
            if (key.t_ms < before) out.push(problem('time.order', `/vehicle_motion/${list}/${index}/t_ms`, 'các khoá phải theo thứ tự thời gian'));
            before = key.t_ms;
            if (list === 'speed_keys' && key.mps < 0) out.push(problem('schema.invalid', `/vehicle_motion/${list}/${index}/mps`, 'tốc độ không được âm'));
        });
    }

    const start = plan.camera.start;
    if (!(plan.camera.film_gauge_mm > 0)) out.push(problem('schema.invalid', '/camera/film_gauge_mm', 'film_gauge_mm phải lớn hơn 0'));
    if (!(start.focal_mm >= CAMERA_RANGES.focal_mm[0] && start.focal_mm <= CAMERA_RANGES.focal_mm[1])) out.push(problem('schema.invalid', '/camera/start/focal_mm', `focal_mm = ${start.focal_mm} nằm ngoài ${CAMERA_RANGES.focal_mm.join('–')}`));
    plan.camera.functions.forEach((fn, index) => {
        const at = `/camera/functions/${index}`;
        inside(fn.start_ms, `${at}/start_ms`);
        inside(fn.end_ms, `${at}/end_ms`);
        if (fn.start_ms > fn.end_ms) out.push(problem('time.order', at, 'hàm camera kết thúc trước khi bắt đầu'));
        if (fn.params.ease !== undefined && !EASINGS.includes(fn.params.ease)) out.push(problem('schema.invalid', `${at}/params/ease`, `ease ${show(fn.params.ease)} không thuộc ${EASINGS.join(' | ')} (bỏ trống = linear)`));
        if (fn.params.target !== undefined) resolve(fn.params.target, ['vehicle', 'part', 'character', 'effector'], `${at}/params/target`);
        if (fn.params.rig !== undefined) resolve(fn.params.rig, ['vehicle', 'part', 'character'], `${at}/params/rig`);
    });
    const frames = Math.floor((Number(plan.output.duration_ms) * Number(plan.output.fps)) / 1000);
    plan.composition.required.forEach((item, index) => {
        const at = `/composition/required/${index}`;
        inside(item.from_ms, `${at}/from_ms`);
        inside(item.to_ms, `${at}/to_ms`);
        if (item.from_ms > item.to_ms) out.push(problem('time.order', at, 'khoảng bố cục kết thúc trước khi bắt đầu'));
        if (!planHolds(plan, REQUIREMENT_VERSIONS)) {
            resolve(item.target, ['vehicle', 'part', 'character', 'object'], `${at}/target`);
            return;
        }
        if (!(Number.isInteger(item.from_frame) && Number.isInteger(item.to_frame_exclusive) && item.from_frame >= 0 && item.from_frame < item.to_frame_exclusive && item.to_frame_exclusive <= frames)) {
            out.push(problem('time.out_of_range', at, `khung ${show(item.from_frame)}–${show(item.to_frame_exclusive)} của ${show(item.id)} phải là khoảng không rỗng trong 0–${frames} khung của shot`));
        }
        if (item.mandatory === true && typeof item.runtime_ref === 'string') resolve(item.runtime_ref, ['vehicle', 'part', 'character', 'object', 'tool', 'effector'], `${at}/runtime_ref`);
        if (item.mandatory === true && item.region && Array.isArray(item.region.parts)) item.region.parts.forEach((part, k) => resolve(part, ['part'], `${at}/region/parts/${k}`));
    });
    return out;
}

/**
 * Model and plan together, as preview and capture check them before they build a scene.
 * @param {object} model
 * @param {object|null} plan null for the model alone
 * @param {{catalog?:object|null, catalogSha256?:string|null}} options
 * @return {Array<{code:string, path:string, message:string, document:string}>} each problem with the document it is in
 */
export function validateInput(model, plan, options = {}) {
    const inModel = validateModel(model).map((item) => ({ ...item, document: 'model' }));
    if (inModel.length > 0 || plan === null || plan === undefined) return inModel;
    return validatePlan(model, plan, options).map((item) => ({ ...item, document: 'plan' }));
}

/**
 * One line of a problem for a list a person reads.
 * @param {{code:string, path?:string, message:string, document?:string}} item
 * @return {string}
 */
export function problemText(item) {
    const where = item.path ? `${item.document === 'model' ? 'mô hình' : ''}${item.path}: ` : '';
    return `${where}${item.message} [${item.code}]`;
}
