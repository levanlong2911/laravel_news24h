import { compileShot, subjectFromModel, subjectFromBox } from './camera-shots.js';
import { stateAt, planErrors } from './timeline-evaluator.js';
import { hasPieceMaterials, inputProblems } from './model-builder.js';
import { cameraProblems } from './camera-check.js';
import { terrainProblems } from './studio-terrain-check.js';
import { cityLayout } from './studio-city.js';
import { studioEffects } from './studio-effects-policy.js';

/**
 * The 3D animation studio: a draft (format studio-draft, edited by the user) compiled into one Moto3DShotPlan@1.0.0 per
 * scene, the input the capture page renders in sequence mode (shots cut into one another). Pure: no DOM, no network.
 *
 * A scene names a kit of the studio catalog (resources/ai/studio/StudioSceneCatalog-*.json: an instance of a template of
 * the environment catalog plus a backdrop only looked at), a light set the kit allows, the vehicle (at a mark, or
 * running a route of the kit at a speed), the people (at marks) and their actions — only the actions the catalog marks
 * ready — and the camera: a preset of the camera catalog (camera-shots.js) aimed at the subject, one of its focus areas
 * or a person. compileStudio() writes every plan, takes final_state from the engine itself (stateAt at the duration),
 * then holds the plan to the same checks the capture page runs (inputProblems, planErrors); a scene that fails gives
 * its problems in Vietnamese and no plan. The look (reference, design materials, toon), the backdrop and the material
 * of every part travel beside the plan in `studio` (studio-look.js draws them); they never change what the plan does.
 *
 * A scene may play in an approved environment of the project instead of a kit (scene.environment: {background,
 * environment_id, manifest_sha256}): its set, light and sky are those of that background as PHP gives them
 * (LocationEnvironmentService::inUse()), and projectKit() reads the marks and the camera space of a kit off them.
 */

/** @var {string} */
export const STUDIO_DRAFT_FORMAT = 'studio-draft';

/** @var {string} */
export const STUDIO_COMPILER_VERSION = 'studio-scenes-v1';

/** @var {{x:number, y:number, w:number, h:number}} */
const SAFE_AREA = { x: 0.05, y: 0.05, w: 0.9, h: 0.9 };

/** @var {number[]} the box of a standing person from the point between the feet */
const PERSON = [0.5, 1.8, 0.4];

const r6 = (v) => Math.round(v * 1e6) / 1e6 + 0;
const r3 = (a) => a.map(r6);
const headingOf = (from, to) => r6(((Math.atan2(to[0] - from[0], to[2] - from[2]) * 180) / Math.PI + 360) % 360);
const distance = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);

/** @var {number} metres a run starts and ends from the edge of the set */
const RUN_EDGE_M = 2;

/** @var {number} metres a run goes to each side of where the motorcycle stands */
const RUN_REACH_M = 20;

/**
 * An approved environment of the project as a scene reads a kit. Everything comes from the numbers of the floor plan: where
 * the motorcycle stands (`center`), the two ends of a run along what carries it, the middle of every zone, and the walls.
 * @param {{pin:object, label:string, view:object, stand:object|null, supports:string[]}} place LocationEnvironmentService::inUse()
 * @return {object} a kit of the studio catalog with `place` beside it: no light set and no backdrop of its own
 */
export function projectKit(place) {
    const { instance } = place.view;
    const { length_m: length, width_m: width, height_m: height, wall_thickness_m: wall } = instance.parameters;
    const alongX = place.stand !== null && place.stand.axis === 'x';
    const marks = { center: place.stand ? [...place.stand.position] : [length / 2, 0, -width / 2] };
    const [x, , z] = marks.center;
    const ends = [Math.max(RUN_EDGE_M, (alongX ? x : -z) - RUN_REACH_M), Math.min((alongX ? length : width) - RUN_EDGE_M, (alongX ? x : -z) + RUN_REACH_M)];
    [marks.start, marks.stop] = ends.map((end) => (alongX ? [end, 0, z] : [x, 0, -end]));
    for (const zone of Object.values(instance.zones).flat()) marks[zone.id] = [zone.center[0], 0, zone.center[1]];
    const room = height > 0 && instance.components.some((c) => c.type === 'wall');
    return {
        label: place.label, place, template_id: place.view.template_id, size: [length, height || 0, width], level: '',
        components: instance.components, zones: instance.zones, marks, heading_deg: alongX ? 90 : 0,
        ...(room ? { camera_space: { basis: 'walls of the floor plan', min: [wall, 0, wall - width], max: [length - wall, height - wall, -wall] } } : {}),
        // The set draws its own ground, sky and sun (outdoor.js); the look adds nothing to them.
        backdrop: { type: 'none', sky: 'set' },
    };
}

/**
 * @param {object} scene
 * @param {object} studio the studio catalog
 * @param {{environments:Object<string, object>}|null} project the approved environments of the project, by background
 * @return {object|null} what the scene plays in: the environment it names, else its kit; null when there is none by that name, never another set in its place
 */
export function kitOf(scene, studio, project = null) {
    if (!scene.environment) return studio.kits[scene.kit] || null;
    const place = ((project && project.environments) || {})[scene.environment.background];
    const same = place && place.pin.environment_id === scene.environment.environment_id && place.pin.manifest_sha256 === scene.environment.manifest_sha256;
    return same ? projectKit(place) : null;
}

/**
 * Structural problems of a draft against the catalogs, before anything is compiled: ids, kits, light sets, actions,
 * timing, two actions of one person at once. Empty when it may be compiled.
 * @param {object} draft
 * @param {object} studio the studio catalog
 * @param {object} cameraCatalog
 * @param {{environments:Object<string, object>}|null} project the approved environments of the project
 * @return {Array<{scene:string|null, code:string, message:string}>}
 */
export function draftProblems(draft, studio, cameraCatalog, project = null) {
    const out = [];
    const say = (scene, code, message) => out.push({ scene, code, message });
    if (!draft || draft.format !== STUDIO_DRAFT_FORMAT) return [{ scene: null, code: 'draft.format', message: 'Bản dựng không đúng định dạng.' }];
    if (!studio.outputs[draft.output && draft.output.preset]) say(null, 'draft.output', 'Chưa chọn đầu ra hợp lệ.');
    if (!studio.looks[draft.look]) say(null, 'draft.look', 'Chưa chọn kiểu hình hợp lệ.');
    try { studioEffects(studio.looks[draft.look]?.postprocess, draft.postprocess); }
    catch (error) { say(null, 'draft.postprocess', error.message); }
    if (!Array.isArray(draft.scenes) || draft.scenes.length === 0) say(null, 'draft.scenes', 'Bản dựng chưa có cảnh nào.');
    const sceneIds = new Set();
    for (const scene of draft.scenes || []) {
        const id = String(scene.id || '');
        const label = `Cảnh ${scene.label || id}`;
        if (!/^S[0-9]{2,3}$/.test(id) || sceneIds.has(id)) say(id, 'scene.id', `${label}: mã cảnh phải dạng S01 và không trùng.`);
        sceneIds.add(id);
        if (!(scene.duration_ms >= 1000 && scene.duration_ms <= 60000)) say(id, 'scene.duration', `${label}: thời lượng phải từ 1 đến 60 giây.`);
        const kit = kitOf(scene, studio, project);
        if (!kit && scene.environment) { say(id, 'scene.environment', `${label}: mặt bằng ${scene.environment.background || ''} đã chọn không còn là bản đang dùng của dự án — chọn lại bối cảnh.`); continue; }
        if (!kit) { say(id, 'scene.kit', `${label}: không có bối cảnh "${scene.kit}".`); continue; }
        const lightSet = studio.light_sets[scene.light_set || kit.default_lights];
        // In an environment of the project the light is the one of its background.
        if (!kit.place && !lightSet) say(id, 'scene.lights', `${label}: không có bộ ánh sáng "${scene.light_set}".`);
        else if (!kit.place && !lightSet.kits.includes(scene.kit)) say(id, 'scene.lights', `${label}: bộ ánh sáng "${lightSet.label}" không dùng cho bối cảnh "${kit.label}".`);
        const vehicle = scene.vehicle || { present: false };
        if (vehicle.present && !vehicle.position && vehicle.mark && !kit.marks[vehicle.mark]) say(id, 'scene.mark', `${label}: bối cảnh không có vị trí "${vehicle.mark}".`);
        if (vehicle.present && vehicle.motion) {
            if (!(Array.isArray(vehicle.motion.path) && vehicle.motion.path.length >= 2) && (!kit.routes || !kit.marks[vehicle.motion.from || 'start'] || !kit.marks[vehicle.motion.to || 'stop'])) say(id, 'scene.route', `${label}: bối cảnh "${kit.label}" không có đường chạy cho xe.`);
            if (!(vehicle.motion.speed_mps > 0 && vehicle.motion.speed_mps <= 40)) say(id, 'scene.speed', `${label}: tốc độ xe phải từ 0 tới 40 m/s.`);
        }
        const propIds = new Set((kit.components || []).map((c) => c.id));
        for (const prop of scene.props || []) {
            const fine = /^[A-Z]{2}[0-9]{2,3}$/.test(prop.id || '') && !propIds.has(prop.id) && Array.isArray(prop.position) && prop.position.length === 3 && prop.position.every(Number.isFinite)
                && Array.isArray(prop.size) && prop.size.length === 3 && prop.size.every((v) => Number.isFinite(v) && v > 0);
            if (!fine) say(id, 'scene.prop', `${label}: đạo cụ ${prop.id || '?'} cần mã dạng OP01 không trùng vật của bối cảnh, tọa độ và kích thước dương.`);
            propIds.add(prop.id);
        }
        const people = new Map();
        for (const person of scene.characters || []) {
            if (!/^CH[0-9]{2}$/.test(person.id || '') || people.has(person.id)) say(id, 'scene.character', `${label}: mã nhân vật phải dạng CH01 và không trùng.`);
            if (!person.position && !kit.marks[person.mark]) say(id, 'scene.mark', `${label}: bối cảnh không có vị trí "${person.mark}" cho ${person.id}.`);
            people.set(person.id, person);
        }
        const busy = new Map();
        for (const action of [...(scene.actions || [])].sort((a, b) => a.start_ms - b.start_ms)) {
            const definition = studio.actions[action.kind];
            const who = action.actor;
            if (!definition) { say(id, 'action.kind', `${label}: không có hành động "${action.kind}".`); continue; }
            if (!definition.ready) { say(id, 'action.not_ready', `${label}: hành động "${definition.label}" chưa sẵn sàng — ${definition.reason}.`); continue; }
            if (!people.has(who)) say(id, 'action.actor', `${label}: hành động "${definition.label}" không có người thực hiện ${who || ''}.`);
            if (!(action.start_ms >= 0 && action.end_ms > action.start_ms && action.end_ms <= scene.duration_ms)) say(id, 'action.time', `${label}: hành động "${definition.label}" của ${who} nằm ngoài thời lượng cảnh.`);
            if (definition.target === 'mark' && !action.target_position && !kit.marks[action.target]) say(id, 'action.target', `${label}: ${who} đi tới vị trí "${action.target}" mà bối cảnh không có.`);
            if (busy.has(who) && busy.get(who) > action.start_ms) say(id, 'action.overlap', `${label}: ${who} có hai hành động cùng lúc ở giây ${(action.start_ms / 1000).toFixed(1).replace('.', ',')}.`);
            busy.set(who, Math.max(busy.get(who) || 0, action.end_ms));
        }
        const camera = scene.camera || {};
        if (!(cameraCatalog.presets || []).some((p) => p.id === camera.preset) && !camera.custom) say(id, 'camera.preset', `${label}: chưa chọn preset camera.`);
    }
    return out;
}

/**
 * Resolved material of every part for the look "design_materials": an assignment of the draft (part:, kind: or focus:)
 * first, else the default of the catalog for the kind of the part (an assumption the result names), else the material
 * of the model as it is (listed as missing). A part whose model material came from a palette colour keeps that colour.
 * A 1.1.0 model carries the materials of the approved design itself: only an assignment of the draft changes a part of it.
 * @param {object} model
 * @param {object} draft
 * @param {object} studio
 * @param {object} subject subjectFromModel() (for focus: targets)
 * @param {string} profileId
 * @return {{parts:Object<string, object>, defaulted:string[], missing:string[]}}
 */
export function resolveMaterials(model, draft, studio, subject, profileId = "motorcycle", designParts = null) {
    const defaults = ((studio.material_defaults || {})[profileId] || {}).kinds || {};
    const assigned = draft.materials || [];
    const design = new Map(((designParts || [])).map((p) => [p.id, p]));
    const parts = {};
    const defaulted = [];
    const missing = [];
    const own = hasPieceMaterials(model);
    const entry = (part, id, color, basis) => {
        const finish = studio.materials[id];
        const painted = own ? Boolean(part.material && part.material.color_id) : Boolean(part.material && typeof part.material.label === "string" && part.material.label.startsWith("reference preset /"));
        const palette = painted ? part.material.color : null;
        const out = { material_id: id, ...finish, color: color || palette || finish.color, basis };
        delete out.label;
        return out;
    };
    for (const part of model.parts || []) {
        if (part.present === false) continue;
        const match = [...assigned].reverse().find((a) => a.target === `part:${part.part_id}` || a.target === `kind:${part.kind}`
            || (a.target.startsWith("focus:") && ((subject.focus[a.target.slice(6)] || {}).part_ids || []).includes(part.part_id)));
        // Structured material of the design (surfaces[].material_id, an id of this catalog): the first surface for the part,
        // each further surface for the region of the same index when the part has regions; prose is never read.
        const surfaces = own ? [] : ((design.get(part.part_id) || {}).surfaces || []);
        const baseSurface = surfaces[0] && studio.materials[surfaces[0].material_id] ? surfaces[0] : null;
        const surfaceColor = (s) => /^#[0-9a-f]{6}$/i.test(s.resolved_color || s.color_hex || '') ? (s.resolved_color || s.color_hex) : null;
        if (match && studio.materials[match.material_id]) parts[part.part_id] = entry(part, match.material_id, match.color, "assigned");
        else if (baseSurface) parts[part.part_id] = entry(part, baseSurface.material_id, surfaceColor(baseSurface), "design");
        else if (own) continue;
        else if (defaults[part.kind] && studio.materials[defaults[part.kind]]) { parts[part.part_id] = entry(part, defaults[part.kind], null, "default_by_kind"); defaulted.push(part.part_id); }
        else { missing.push(part.part_id); continue; }
        surfaces.slice(1).forEach((s, i) => {
            if (s && studio.materials[s.material_id]) parts[`${part.part_id}#${i + 1}`] = entry(part, s.material_id, surfaceColor(s), "design");
        });
    }
    // Regions the person assigned (part:Pxx#n, the n-th child of the finished shape of the part).
    for (const a of assigned) {
        const region = /^part:(P[0-9]{2,3})#([0-9]+)$/.exec(a.target || "");
        const part = region ? (model.parts || []).find((p) => p.part_id === region[1]) : null;
        if (part && studio.materials[a.material_id]) parts[`${region[1]}#${region[2]}`] = entry(part, a.material_id, a.color, "assigned");
    }
    return { parts, defaulted, missing };
}
/**
 * Compiles every scene of a draft.
 * @param {object} draft
 * @param {{model:object, modelId:string, modelSha256:string, projectId:string, envCatalog:object, envCatalogSha256:string,
 *   cameraCatalog:object, studio:object, studioSha256:string, profileId?:string, project?:{environments:Object<string, object>, catalogs:Object<string, object>}|null}} ctx
 * @return {{ok:boolean, output:object|null, shots:Array<{scene_id:string, label:string, plan:object, studio:object, camera:object}>, problems:object[], notes:object[]}}
 */
export function compileStudio(draft, ctx) {
    const problems = draftProblems(draft, ctx.studio, ctx.cameraCatalog, ctx.project);
    if (problems.length) return { ok: false, output: null, shots: [], problems, notes: [] };
    const output = { id: draft.output.preset, ...ctx.studio.outputs[draft.output.preset] };
    const profile = ctx.cameraCatalog.subject_profiles[ctx.profileId || 'motorcycle'];
    const notes = [];
    const shots = [];
    draft.scenes.forEach((scene, index) => {
        const result = compileScene(draft, scene, index, output, profile, ctx);
        problems.push(...result.problems.map((p) => ({ scene: scene.id, ...p, message: `Cảnh ${scene.label || scene.id}: ${p.message}` })));
        notes.push(...result.notes.map((n) => ({ scene: scene.id, ...n })));
        if (result.plan) shots.push({ scene_id: scene.id, label: scene.label || scene.id, plan: result.plan, studio: result.studio, camera: result.camera });
    });
    return { ok: problems.length === 0, output, shots, problems, notes };
}

/**
 * @return {{plan:object|null, studio:object|null, camera:object|null, problems:object[], notes:object[]}}
 */
/**
 * A kit at a scale of its floor plan (scene.kit_scale, 0.8–2): positions, footprints, walls, marks, routes, zones, the
 * camera space and the backdrop grow on X and Z together; heights and the vehicle keep their size.
 * @return {object}
 */
export function scaledKit(kit, scale = 1) {
    if (!scale || scale === 1) return kit;
    const s = Math.min(2, Math.max(0.8, scale));
    const xz = (p) => [p[0] * s, p[1], p[2] * s];
    const copy = JSON.parse(JSON.stringify(kit));
    copy.size = [kit.size[0] * s, kit.size[1], kit.size[2] * s];
    if (kit.floor_size) copy.floor_size = kit.floor_size.map((v) => v * s);
    copy.components = (kit.components || []).map((c) => ({ ...c, position: xz(c.position), size: c.type === 'wall' ? [c.size[0] * s, c.size[1], c.size[2]] : c.size }));
    copy.marks = Object.fromEntries(Object.entries(kit.marks).map(([k, p]) => [k, xz(p)]));
    if (kit.routes) copy.routes = Object.fromEntries(Object.entries(kit.routes).map(([k, path]) => [k, path.map(xz)]));
    if (kit.camera_space) copy.camera_space = { ...kit.camera_space, min: xz(kit.camera_space.min), max: xz(kit.camera_space.max) };
    for (const list of Object.values(copy.zones)) for (const zone of list) { zone.center = zone.center.map((v) => v * s); zone.size = zone.size.map((v) => v * s); }
    for (const key of ['radius_m', 'ring_radius_m', 'podium_radius_m']) if (typeof kit.backdrop[key] === 'number' && key !== 'podium_radius_m') copy.backdrop[key] = kit.backdrop[key] * s;
    if (copy.backdrop.terrain) for (const key of ['radius_m', 'flat_half_width_m', 'blend_m']) copy.backdrop.terrain[key] *= s;
    if ((copy.backdrop.terrain || copy.backdrop.reflection) && copy.backdrop.road_width_m) copy.backdrop.road_width_m *= s;
    return copy;
}

function compileScene(draft, scene, index, output, profile, ctx) {
    const { studio, model } = ctx;
    const chosen = kitOf(scene, studio, ctx.project);
    const { place = null } = chosen;
    const kit = place ? chosen : scaledKit(chosen, scene.kit_scale || 1);
    const envCatalog = place ? ctx.project.catalogs[place.view.catalog_sha256] : ctx.envCatalog;
    const template = (envCatalog.templates || []).find((t) => t.template_id === kit.template_id);
    const problems = [];
    const notes = [];
    if (!template) return { plan: null, studio: null, camera: null, problems: [{ code: 'scene.template', message: `thư viện bối cảnh không có mẫu ${kit.template_id}.` }], notes };
    const duration = scene.duration_ms;
    const vehicleSpec = scene.vehicle || { present: false };
    const lift = kit.vehicle_lift_m || 0;
    let vehicle = { presentation: 'absent', position: [0, 0, 0], heading_deg: 0 };
    let motion = { path: null, speed_keys: [], lean_keys: [], steer_keys: [] };
    let moving = null;
    if (vehicleSpec.present) {
        if (vehicleSpec.motion) {
            // A route of several points the person drew (motion.path, [x, z] or [x, y, z] on the ground), else from one
            // mark of the kit to another; the vehicle starts on its first point facing its first segment.
            const drawn = Array.isArray(vehicleSpec.motion.path) && vehicleSpec.motion.path.length >= 2 ? vehicleSpec.motion.path.map(pointOf) : null;
            const route = drawn || [kit.marks[vehicleSpec.motion.from || 'start'], kit.marks[vehicleSpec.motion.to || 'stop']];
            const from = route[0];
            const to = route[route.length - 1];
            const heading = headingOf(route[0], route[1]);
            const length = route.reduce((sum, p, i) => (i === 0 ? 0 : sum + distance(route[i - 1], p)), 0);
            const speed = vehicleSpec.motion.speed_mps;
            const ramp = Math.min(1500, Math.round(duration / 3));
            const keys = vehicleSpec.motion.stop
                ? [{ t_ms: 0, mps: vehicleSpec.motion.start_mps ?? speed }, { t_ms: Math.max(ramp, duration - 1800), mps: speed }, { t_ms: duration, mps: 0 }]
                : [{ t_ms: 0, mps: vehicleSpec.motion.start_mps ?? 0 }, { t_ms: ramp, mps: speed }, { t_ms: duration, mps: speed }];
            vehicle = { presentation: 'physical', position: r3(from), heading_deg: heading };
            motion = { path: route.map(r3), speed_keys: keys, lean_keys: [], steer_keys: [] };
            moving = { target: 'vehicle', heading_deg: heading };
            void to;
            const run = keys.reduce((sum, key, i) => (i === 0 ? 0 : sum + ((key.mps + keys[i - 1].mps) / 2) * ((key.t_ms - keys[i - 1].t_ms) / 1000)), 0);
            if (run > length) notes.push({ code: 'vehicle.route_end', message: `xe chạy ${run.toFixed(1)} m nhưng đường chỉ dài ${length.toFixed(1)} m: xe dừng ở cuối đường.` });
        } else {
            const at = pointOf(vehicleSpec.position) || kit.marks[vehicleSpec.mark || 'center'];
            vehicle = { presentation: 'physical', position: r3([at[0], at[1] + lift, at[2]]), heading_deg: r6(vehicleSpec.heading_deg || 0) };
        }
    }
    // Behaviors may supply vehicle position tracks after this base plan is compiled. Keep tracking/follow camera
    // semantics so the common runtime resolves their target from the executed vehicle rather than a static first frame.
    if (vehicleSpec.present && !moving && (scene.interactions || []).some((a) => ['ride_off', 'ride_in_stop'].includes(a.behavior_id))) {
        moving = { target: 'vehicle', heading_deg: vehicle.heading_deg };
    }

    // People: start at their marks, then walk / turn / face what they act on; tracks start at 0 with the first value.
    const people = (scene.characters || []).map((p) => ({ id: p.id, position: [...placeOf(p, kit)], heading: p.heading_deg ?? 0 }));
    const byId = new Map(people.map((p) => [p.id, p]));
    const positionKeys = new Map(people.map((p) => [p.id, [{ t_ms: 0, value: r3(p.position) }]]));
    const headingKeys = new Map(people.map((p) => [p.id, [{ t_ms: 0, value: r6(p.heading) }]]));
    const actions = [];
    const subjectNow = vehicleSpec.present ? subjectFromModel(model, profile, { position: vehicle.position, heading_deg: vehicle.heading_deg }) : null;
    const targetPoint = (target) => {
        if (!subjectNow) return null;
        if (target && target.startsWith('focus:') && subjectNow.focus[target.slice(6)]) return centre(subjectNow.focus[target.slice(6)].box);
        return centre(subjectNow.box);
    };
    const objectOf = (target) => {
        if (target && target.startsWith('focus:') && subjectNow && subjectNow.focus[target.slice(6)]) return `part:${subjectNow.focus[target.slice(6)].part_ids[0]}`;
        if (target && /^part:P[0-9]{2,3}$/.test(target)) return target;
        return vehicleSpec.present ? 'vehicle' : null;
    };
    const turnTo = (person, heading, at, over = 350) => {
        const keys = headingKeys.get(person.id);
        let delta = ((heading - person.heading + 540) % 360) - 180;
        if (Math.abs(delta) < 0.5) return;
        keys.push({ t_ms: Math.round(at), value: r6(person.heading) });
        person.heading = person.heading + delta;
        keys.push({ t_ms: Math.round(at + over), value: r6(person.heading) });
    };
    [...(scene.actions || [])].sort((a, b) => a.start_ms - b.start_ms).forEach((action, n) => {
        const definition = studio.actions[action.kind];
        const person = byId.get(action.actor);
        const step = { id: `STEP${String(n + 1).padStart(2, '0')}`, event_ids: [`EV${String(n + 1).padStart(2, '0')}`], actor: action.actor, kind: definition.plan_kind || action.kind, object: null, start_ms: action.start_ms, end_ms: action.end_ms, contacts: [] };
        if (action.kind === 'walk') {
            const goal = pointOf(action.target_position) || kit.marks[action.target];
            const span = (action.end_ms - action.start_ms) / 1000;
            const speed = distance(person.position, goal) / Math.max(span, 0.001);
            if (speed > 2.2) problems.push({ code: 'action.too_fast', message: `${person.id} phải đi ${speed.toFixed(1)} m/s để tới "${action.target}" kịp giờ (tối đa 2,2 m/s) — kéo dài hành động.` });
            turnTo(person, headingOf(person.position, goal), action.start_ms);
            positionKeys.get(person.id).push({ t_ms: action.start_ms, value: r3(person.position) }, { t_ms: action.end_ms, value: r3(goal) });
            person.position = [...goal];
        } else if (action.kind === 'turn') {
            turnTo(person, action.heading_deg ?? person.heading, action.start_ms, Math.min(600, action.end_ms - action.start_ms));
        } else if (definition.target === 'subject') {
            const point = targetPoint(action.target);
            if (point) turnTo(person, headingOf(person.position, point), action.start_ms);
            step.object = objectOf(action.target);
        }
        actions.push(step);
    });
    const tracks = [];
    for (const person of people) {
        const p = dedupe(positionKeys.get(person.id));
        const h = dedupe(headingKeys.get(person.id));
        if (p.length > 1) tracks.push({ target: `character:${person.id}`, property: 'position', interpolation: 'smooth', keys: p });
        if (h.length > 1) tracks.push({ target: `character:${person.id}`, property: 'heading_deg', interpolation: 'smooth', keys: h });
    }

    // Camera: a preset on the model, its focus, a person or an authored set object.
    const cam = scene.camera || {};
    const initialCharacters = people.map((p) => { const s = (scene.characters || []).find((c) => c.id === p.id); return { id: p.id, position: r3(placeOf(s, kit)), heading_deg: r6(s.heading_deg ?? 0), pose: 'stand' }; });
    let cameraMoving = moving ? { ...moving, position: centre(subjectNow.box) } : null;
    let subject = subjectNow;
    let aim = cam.aim || 'subject';
    if (studio.camera_subject_motion === 'scene-target-v1' && aim === 'all') {
        if (!subjectNow && people.length === 1) aim = `character:${people[0].id}`;
        else if (people.length && !people.every((person) => (scene.interactions || []).some((binding) => binding.actor === person.id
            && ['ride_off', 'ride_in_stop'].includes(binding.behavior_id)))) cameraMoving = null;
    }
    if (aim === 'all') {
        // The vehicle and every person, at their marks and where their actions take them: a presenter is framed with what they present.
        const boxes = subjectNow ? [subjectNow.box] : [];
        for (const person of scene.characters || []) {
            const ends = [placeOf(person, kit), byId.get(person.id).position];
            for (const at of ends) boxes.push({ min: [at[0] - PERSON[0] / 2, at[1], at[2] - PERSON[2] / 2], max: [at[0] + PERSON[0] / 2, at[1] + PERSON[1], at[2] + PERSON[2] / 2] });
        }
        const min = [0, 1, 2].map((a) => Math.min(...boxes.map((b) => b.min[a])));
        const max = [0, 1, 2].map((a) => Math.max(...boxes.map((b) => b.max[a])));
        subject = boxes.length ? subjectFromBox({ min, max }, { front_deg: vehicle.heading_deg, floor_y: 0, focus: subjectNow ? subjectNow.focus : {} }) : null;
        aim = 'subject';
    }
    if (aim.startsWith('character:')) {
        const person = (scene.characters || []).find((p) => `character:${p.id}` === aim);
        const at = person ? placeOf(person, kit) : null;
        subject = at ? subjectFromBox({ min: [at[0] - PERSON[0] / 2, at[1], at[2] - PERSON[2] / 2], max: [at[0] + PERSON[0] / 2, at[1] + PERSON[1], at[2] + PERSON[2] / 2] }, { front_deg: person.heading_deg ?? 0, floor_y: at[1] }) : null;
        if (studio.camera_subject_motion === 'scene-target-v1') {
            cameraMoving = null;
            const driven = person && (tracks.some((track) => track.target === `character:${person.id}`)
                || (scene.interactions || []).some((binding) => binding.actor === person.id));
            if (driven) {
                // The runtime's character camera anchor is the solved chest, not the root or box centre.
                // Use the same evaluator for the opening offset; this disposable plan never becomes the final plan.
                const opening = stateAt(0, model, { output: { duration_ms: duration, fps: output.fps, width: output.width, height: output.height },
                    vehicle, vehicle_motion: motion, initial_state: { characters: initialCharacters }, tracks, actions });
                const pose = opening.characters[person.id];
                cameraMoving = { target: `character:${person.id}`, position: pose.bones.chest.slice(12, 15), heading_deg: pose.heading_deg };
            }
        }
        aim = 'subject';
    }
    if (aim.startsWith('object:')) {
        if (studio.camera_subject_motion === 'scene-target-v1') cameraMoving = null;
        const object = [...(kit.components || []), ...(scene.props || [])].find((item) => `object:${item.id}` === aim);
        if (object) {
            const angle = (object.heading_deg || 0) * Math.PI / 180, c = Math.cos(angle), s = Math.sin(angle);
            const halfX = (Math.abs(c) * object.size[0] + Math.abs(s) * object.size[2]) / 2;
            const halfZ = (Math.abs(s) * object.size[0] + Math.abs(c) * object.size[2]) / 2;
            const [x, y, z] = object.position;
            subject = subjectFromBox({ min: [x - halfX, y, z - halfZ], max: [x + halfX, y + object.size[1], z + halfZ] },
                { front_deg: object.heading_deg || 0, floor_y: y });
        } else subject = null;
        aim = 'subject';
    }
    if (!subject) return { plan: null, studio: null, camera: null, problems: [...problems, { code: 'camera.no_subject', message: 'Camera không tìm thấy chủ thể đã chọn — chọn lại xe, nhân vật hoặc vật thể của cảnh.' }], notes };
    // The space the camera may stand in: the one the kit declares (its walls, its open sides), else inside the cove of a
    // cyclorama (a studio has no ceiling), else unbounded (open ground).
    const space = kit.camera_space ? { min: kit.camera_space.min, max: kit.camera_space.max }
        : (kit.backdrop.type === 'cyclorama' ? square(kit.backdrop.radius_m - kit.backdrop.cove_m - 0.3, 30) : null);
    const shot = compileShot(ctx.cameraCatalog, {
        ...(cam.custom ? { custom: cam.custom } : { preset: cam.preset }),
        subject, aim, size: cam.size, tempo: cam.tempo, side: cam.side, lens_mm: cam.lens_mm, ease: cam.ease, params: cam.params,
        duration_ms: duration, aspect: output.width / output.height, space, moving: cameraMoving,
    });
    problems.push(...shot.problems.map((p) => ({ code: p.code, message: p.message })));
    if (!shot.camera) return { plan: null, studio: null, camera: shot.meta, problems, notes };

    const parts = (model.parts || []).filter((p) => p.present !== false).map((p) => ({ part_id: p.part_id, parent: 'vehicle', variant: null, visible: true }));
    const props = propsOf(scene);
    const plan = {
        format: 'moto-3d-shot-plan-v1',
        schema_version: place ? '1.7.0' : '1.0.0',
        project_id: ctx.projectId,
        shot_id: scene.id,
        revision: 1,
        model_id: ctx.modelId,
        model_sha256: ctx.modelSha256,
        sources: { shot_token: { version: 1 }, scene_token: { version: 1 }, environment_fingerprint: place ? place.pin.manifest_sha256 : ctx.studioSha256, location_id: place ? place.pin.location : 'LOC01' },
        output: { duration_ms: duration, fps: output.fps, width: output.width, height: output.height, seed: index + 1 },
        environment: place ? { ...place.view, instance: { ...place.view.instance, components: [...place.view.instance.components, ...props] } }
            : { template_id: template.template_id, template_version: template.version, catalog_sha256: ctx.envCatalogSha256, instance: instanceOf(kit, props, studio.light_sets[scene.light_set || kit.default_lights]) },
        vehicle,
        initial_state: {
            parts,
            characters: initialCharacters,
            operating: { engine: moving ? 'on' : 'off', lights: [] },
        },
        tracks: [...tracks, ...shot.tracks],
        actions,
        attachments: [],
        vehicle_motion: motion,
        camera: shot.camera,
        composition: { required: requiredOf(cam.aim || 'subject', subjectNow, scene, shot.meta, duration), safe_area: SAFE_AREA },
        final_state: { parts, characters: [] },
        assumptions: [],
        issues: [],
    };
    const end = stateAt(duration, model, plan);
    plan.final_state = {
        parts: parts.map((p) => ({ part_id: p.part_id, parent: end.parts[p.part_id].parent, variant: end.parts[p.part_id].variant, visible: end.parts[p.part_id].visible })),
        characters: people.map((p) => ({ id: p.id, position: r3(end.characters[p.id].position), heading_deg: r6(((end.characters[p.id].heading_deg % 360) + 360) % 360), pose: 'stand' })),
    };
    const openingBox = aimBoxOf(subject, aim);
    const trackedPerson = studio.camera_subject_motion === 'scene-target-v1' && cameraMoving?.target?.startsWith('character:')
        ? initialCharacters.find((person) => `character:${person.id}` === cameraMoving.target) : null;
    const checkedBox = trackedPerson ? (state) => {
        const delta = state.characters[trackedPerson.id].position.map((value, axis) => value - trackedPerson.position[axis]);
        return { min: openingBox.min.map((value, axis) => value + delta[axis]), max: openingBox.max.map((value, axis) => value + delta[axis]) };
    } : openingBox;
    problems.push(...peopleInTheWay(model, plan, checkedBox, people.map((p) => p.id)));
    problems.push(...backdropInTheWay(model, plan, checkedBox, backdropSolids(kit, scene)));
    const backdrop = { ...kit.backdrop, ...(kit.backdrop.road_width_m ? { road_path: motion.path || (kit.routes ? kit.routes.main : null) } : {}) };
    problems.push(...terrainProblems(model, plan, backdrop));
    const checks = [...inputProblems(model, plan, { catalog: envCatalog }), ...planErrors(model, plan, { catalog: envCatalog })];
    // The camera check of the engine on every exported frame, moving shots included: the set, the vehicle parts, the
    // people, occlusion, readable subjects, speed and jerk (camera-check.js, Moto3DTolerances).
    if (!checks.length) {
        for (const p of cameraProblems(model, plan, null, { tolerances: ctx.tolerances || null })) problems.push({ code: p.code, message: `kiểm tra camera của engine: ${p.message}` });
    }
    for (const check of checks) problems.push({ code: 'plan.check', message: `kế hoạch không qua kiểm tra của engine: ${check.message || check.code || JSON.stringify(check)}` });
    notes.push(...shot.adjustments.map((a) => ({ code: `camera.${a.code}`, message: a.message })));
    return {
        plan: checks.length ? null : plan,
        studio: { look: draft.look, kit: place ? null : scene.kit, ...(studio.hand_convention ? { hands: studio.hand_convention } : {}), backdrop, light_set: place ? null : scene.light_set || kit.default_lights, toon: draft.look === 'toon' ? studio.looks.toon : null,
            ...(studio.looks[draft.look].postprocess ? { postprocess: studioEffects(studio.looks[draft.look].postprocess, draft.postprocess) } : {}) },
        camera: shot.meta,
        problems,
        notes,
    };
}

/** @return {object} where a thing put into the set comes from */
const setObject = (id) => ({ kind: 'object', path: `locations/LOC01/set_design/objects/${id}` });

/** @return {Array<object>} the props of the scene as components of its environment */
function propsOf(scene) {
    return (scene.props || []).map((p) => ({ id: p.id, type: p.type, position: p.position, size: p.size, heading_deg: p.heading_deg || 0, params: p.params || {}, source: setObject(p.id) }));
}

/**
 * @return {object} the environment instance of a kit with the props of the scene
 */
function instanceOf(kit, props, lightSet) {
    const room = { kind: 'dimensions', path: 'locations/LOC01/dimensions' };
    const floorSize = kit.floor_size || [kit.size[0], kit.size[2]];
    const floor = { id: 'FLOOR', type: 'floor', position: [0, 0, 0], size: [floorSize[0], 0, floorSize[1]], heading_deg: 0, params: {}, source: room };
    const fixed = (kit.components || []).map((c) => ({ id: c.id, type: c.type, position: c.position, size: c.size, heading_deg: c.heading_deg, params: c.params || {}, source: c.type === 'wall' ? room : setObject(c.id) }));
    return {
        location_id: 'LOC01',
        background_id: null,
        parameters: { length_m: kit.size[0], width_m: kit.size[2], height_m: kit.size[1] > 0 ? kit.size[1] : null, wall_thickness_m: 0.1 },
        components: [floor, ...fixed, ...props],
        zones: kit.zones,
        lights: lightSet.lights,
    };
}

/** @var {number} the largest share of the aim a person may hide (Moto3DTolerances-1.0.0 camera.max_occluded_frac) */
const MAX_OCCLUDED = 0.25;

/** @return {{min:number[], max:number[]}} the box the camera of the scene aims at */
function aimBoxOf(subject, aim) {
    return aim && aim !== 'subject' && subject.focus[aim] ? subject.focus[aim].box : subject.box;
}

function aimSamples(box) {
    const points = [];
    for (let i = 0; i <= 2; i++) for (let j = 0; j <= 2; j++) for (let k = 0; k <= 2; k++) points.push([0, 1, 2].map((a) => box.min[a] + ((box.max[a] - box.min[a]) * [i, j, k][a]) / 2));
    return points;
}

/**
 * The people of a scene against its camera, every 1/12 s, from the engine's own state: the camera may not stand inside a
 * person, and a person may not hide more than MAX_OCCLUDED of the aim (sample points of its box whose ray from the camera
 * meets the box of a person first). A person aimed at is never judged against itself.
 * @return {Array<{code:string, message:string}>} the first problem of each person and kind
 */
function peopleInTheWay(model, plan, aimBox, ids) {
    if (!ids.length) return [];
    const found = new Map();
    const fixedPoints = typeof aimBox === 'function' ? null : aimSamples(aimBox);
    const aimed = (plan.composition.required[0] || {}).target || '';
    for (let t = 0; t <= plan.output.duration_ms; t += 1000 / 12) {
        const state = stateAt(t, model, plan);
        const eye = state.camera.position;
        const points = fixedPoints || aimSamples(aimBox(state));
        for (const id of ids) {
            if (aimed === `character:${id}`) continue;
            const person = state.characters[id];
            if (!person || person.visible === false) continue;
            const p = person.position;
            const box = { min: [p[0] - PERSON[0] / 2, p[1], p[2] - PERSON[0] / 2], max: [p[0] + PERSON[0] / 2, p[1] + PERSON[1], p[2] + PERSON[0] / 2] };
            const at = (t / 1000).toFixed(1).replace('.', ',');
            if (eye.every((v, a) => v > box.min[a] - 0.15 && v < box.max[a] + 0.15) && !found.has(`${id}.inside`)) {
                found.set(`${id}.inside`, { code: 'camera.inside_person', message: `camera lọt vào trong ${id} ở giây ${at}.` });
            }
            const hidden = points.filter((q) => segmentHitsBox(eye, q, box)).length / points.length;
            if (hidden > MAX_OCCLUDED && !found.has(`${id}.occludes`)) {
                found.set(`${id}.occludes`, { code: 'camera.obstructed', message: `${id} che ${Math.round(hidden * 100)}% chủ thể của camera ở giây ${at} (tối đa ${MAX_OCCLUDED * 100}%) — đổi vị trí người hoặc phía camera.` });
            }
        }
    }
    return [...found.values()];
}

/**
 * The solids of the backdrop of a kit, as boxes, with exactly the numbers studio-look.js draws them with: the podium of a
 * showroom, the blocks, sidewalks and lamp posts of a city, the peaks around a mountain road, the dunes. A backdrop is
 * looked at, but nothing of it is exempt from the checks: the camera may not stand in it nor see the subject through it.
 * @return {Array<{label:string, min:number[], max:number[]}>}
 */
export function backdropSolids(kit) {
    const b = kit.backdrop || {};
    const out = [];
    const box = (label, cx, cy, cz, sx, sy, sz) => out.push({ label, min: [cx - sx / 2, cy - sy / 2, cz - sz / 2], max: [cx + sx / 2, cy + sy / 2, cz + sz / 2] });
    if (b.type === 'showroom') box('bục trưng bày', 0, b.podium_height_m / 2, 0, b.podium_radius_m * 2.06, b.podium_height_m, b.podium_radius_m * 2.06);
    if (b.type === 'city' && b.layout_version === 2) {
        const layout = cityLayout(b);
        for (const [label, rows] of [['vỉa hè', layout.sidewalks], ['khối nhà', layout.blocks], ['biển đèn', layout.signs]]) {
            for (const row of rows) box(label, ...row.position, ...row.size);
        }
        for (const row of layout.lamps) {
            box('cột đèn', ...row.position, 0.16, 5, 0.16);
            box('đèn đường', row.position[0] - row.side * 0.3, 5, row.position[2], 0.6, 0.12, 0.3);
        }
    } else if (b.type === 'city') {
        const half = b.road_width_m / 2;
        for (const side of [-1, 1]) {
            box('vỉa hè', side * (half + 2), 0.075, 0, 4, 0.15, 120);
            for (let row = 0; row < b.block_rows; row++) {
                for (let k = -6; k <= 6; k++) {
                    const height = 9 + ((k * 7 + row * 3 + (side > 0 ? 5 : 0)) % 5) * 4;
                    box('khối nhà', side * (half + 4 + 4 + row * 10), height / 2, k * 9.2, 8, height, 8.6);
                }
                for (let k = -5; k <= 5; k++) box('cột đèn', side * (half + 0.6), 2.5, k * 11 + 5, 0.6, 5, 0.6);
            }
        }
    }
    if (b.type === 'mountains') {
        for (let i = 0; i < 18; i++) {
            const a = (i / 18) * Math.PI * 2 + 0.17 * Math.sin(i * 7.3);
            const h = 18 + 14 * (0.5 + 0.5 * Math.sin(i * 2.71));
            const w = 22 + 8 * (0.5 + 0.5 * Math.cos(i * 1.93));
            box('núi', Math.sin(a) * b.ring_radius_m, h / 2 - 1, Math.cos(a) * b.ring_radius_m, w * 2, h, w * 2);
        }
    }
    if (b.type === 'dunes') {
        for (let i = 0; i < 26; i++) {
            const a = (i / 26) * Math.PI * 2;
            const r = b.ring_radius_m + 6 * Math.sin(i * 3.1);
            const sx = 14 + 6 * Math.sin(i * 1.7);
            const sy = 3.5 + 2.5 * (0.5 + 0.5 * Math.cos(i * 2.3));
            const reach = Math.max(sx, 9);
            box('đồi cát', Math.sin(a) * r, sy / 2 - 0.6, Math.cos(a) * r, reach * 2, sy + 0.6, reach * 2);
        }
    }
    return out;
}

/**
 * The backdrop solids against the camera every 1/12 s: the camera may not stand inside one, and none may hide more than
 * MAX_OCCLUDED of the aim. The podium under the vehicle is not judged as hiding the vehicle that stands on it.
 * @return {Array<{code:string, message:string}>}
 */
export function backdropInTheWay(model, plan, aimBox, solids) {
    if (!solids.length) return [];
    const found = new Map();
    const fixedPoints = typeof aimBox === 'function' ? null : aimSamples(aimBox);
    const above = (q, s) => q[1] >= s.max[1] - 1e-6;
    for (let t = 0; t <= plan.output.duration_ms; t += 1000 / 12) {
        const state = stateAt(t, model, plan);
        const eye = state.camera.position;
        const points = fixedPoints || aimSamples(aimBox(state));
        const at = (t / 1000).toFixed(1).replace('.', ',');
        for (const s of solids) {
            if (eye.every((v, a) => v > s.min[a] - 0.1 && v < s.max[a] + 0.1) && !found.has(`${s.label}.inside`)) {
                found.set(`${s.label}.inside`, { code: 'camera.inside_backdrop', message: `camera lọt vào ${s.label} của phông nền ở giây ${at}.` });
            }
            const hidden = points.filter((q) => !above(q, s) && segmentHitsBox(eye, q, s)).length / points.length;
            if (hidden > MAX_OCCLUDED && !found.has(`${s.label}.occludes`)) {
                found.set(`${s.label}.occludes`, { code: 'camera.obstructed', message: `${s.label} của phông nền che ${Math.round(hidden * 100)}% chủ thể ở giây ${at} (tối đa ${MAX_OCCLUDED * 100}%).` });
            }
        }
    }
    return [...found.values()];
}

/** @return {boolean} whether the segment from a to b passes through the box (slab test) */
function segmentHitsBox(a, b, box) {
    let t0 = 0;
    let t1 = 1;
    for (let i = 0; i < 3; i++) {
        const d = b[i] - a[i];
        if (Math.abs(d) < 1e-12) {
            if (a[i] < box.min[i] || a[i] > box.max[i]) return false;
            continue;
        }
        let near = (box.min[i] - a[i]) / d;
        let far = (box.max[i] - a[i]) / d;
        if (near > far) [near, far] = [far, near];
        t0 = Math.max(t0, near);
        t1 = Math.min(t1, far);
        if (t0 > t1) return false;
    }
    return t1 > 0 && t0 < 0.98;
}

/**
 * What the frames of a scene must show (composition.required, held by camera-check.js): what the camera aims at — the
 * vehicle, the primary parts of a focus, a person, or the vehicle and every person — at the share of it the preset frames
 * (framing.min_visible, at most 0.9), over the whole shot, or from the end of the move for a preset that frames its subject
 * only at its end (a reveal, a pull back).
 * @return {Array<{target:string, from_ms:number, to_ms:number, min_visible:number}>}
 */
function requiredOf(aim, subject, scene, meta, duration) {
    const framing = meta.framing || { when: 'always', min_visible: 0.95 };
    const from = framing.when === 'end' && meta.timing ? Math.min(meta.timing.end, duration - 1) : 0;
    const share = Math.min(0.9, framing.min_visible);
    const row = (target, min = share) => ({ target, from_ms: from, to_ms: duration, min_visible: Math.round(min * 100) / 100 });
    if (aim.startsWith('character:') || aim.startsWith('object:')) return [row(aim)];
    if (aim === 'all') return [...(subject ? [row('vehicle', Math.min(share, 0.8))] : []), ...(scene.characters || []).map((p) => row(`character:${p.id}`, Math.min(share, 0.8)))];
    // A focus is a group of parts that overlap one another (a tank on its panels): the frames must show its leading part —
    // the first of its primary kinds present — while the camera frames the whole group.
    if (aim !== 'subject' && subject && subject.focus[aim]) return [row(`part:${subject.focus[aim].part_ids[0]}`)];
    return [row('vehicle')];
}

/** @return {number[]|null} a point the person typed ([x, z] on the ground or [x, y, z]), null when none */
function pointOf(p) {
    if (!Array.isArray(p) || !p.every((v) => typeof v === 'number' && Number.isFinite(v))) return null;
    return p.length === 2 ? [p[0], 0, p[1]] : (p.length === 3 ? [...p] : null);
}

/** @return {number[]} where a person or a prop of a scene stands: its own position, else its mark */
function placeOf(spec, kit) {
    return pointOf(spec.position) || kit.marks[spec.mark];
}

/** @return {number[]} */
function centre(box) {
    return [(box.min[0] + box.max[0]) / 2, (box.min[1] + box.max[1]) / 2, (box.min[2] + box.max[2]) / 2];
}

/** @return {{min:number[], max:number[]}} */
function square(half, height) {
    return { min: [-half, 0, -half], max: [half, height, half] };
}

/**
 * Keys in time order, the last of equal times kept.
 * @param {Array<{t_ms:number, value:*}>} keys
 * @return {Array<{t_ms:number, value:*}>}
 */
function dedupe(keys) {
    const sorted = keys.map((k, i) => ({ k, i })).sort((a, b) => (a.k.t_ms - b.k.t_ms) || (a.i - b.i)).map((e) => e.k);
    return sorted.filter((key, i) => i === sorted.length - 1 || sorted[i + 1].t_ms !== key.t_ms);
}
