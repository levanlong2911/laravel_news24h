import { designMmToThree } from './coordinates.js';

/**
 * Demo Moto3DModel + two Moto3DShotPlans (assembly with a part transfer, riding with a follow camera), built from the
 * extents of the sample design `tests/Fixtures/moto/design.sample.json` (x_anchor_mm 835). The same objects are stored as
 * JSON in `tests/Fixtures/moto3d/` (a Node test keeps them identical). Geometry choices stand in for the AI proposal.
 */

/** @var {number} */
const ANCHOR_MM = 835;

/**
 * @param {number} v
 * @return {number}
 */
function r4(v) {
    const value = Math.round(v * 10000) / 10000;
    return Object.is(value, -0) ? 0 : value;
}

/**
 * @param {number} x
 * @param {number} y
 * @param {number} z
 * @return {number[]}
 */
function P(x, y, z) {
    return designMmToThree(x, y, z, ANCHOR_MM).map(r4);
}

/**
 * @param {Array<number[]>} path
 * @param {number} radius
 * @return {object}
 */
function tube(path, radius) {
    return { type: 'tube', params: { path, radius_m: radius, radial_segments: 10, closed: false } };
}

/**
 * @param {Array<number[]>} profile
 * @param {string} axis
 * @return {object}
 */
function lathe(profile, axis) {
    return { type: 'lathe', params: { profile, axis, segments: 32 } };
}

/**
 * @param {Array<number[]>} shape
 * @param {number} depth
 * @param {Array<Array<number[]>>} holes
 * @return {object}
 */
function extrudeYz(shape, depth, holes = []) {
    return { type: 'extrude', params: { shape, holes, depth_m: depth, plane: 'yz', bevel_m: 0.004 } };
}

/**
 * @param {Array<{at:number, points:Array<number[]>}>} sections
 * @return {object}
 */
function loftZ(sections) {
    return { type: 'loft', params: { axis: 'z', sections, cap_ends: true } };
}

/**
 * @param {object} generator
 * @param {number[]} position
 * @param {number[]} rotation
 * @return {object}
 */
function child(generator, position = [0, 0, 0], rotation = [0, 0, 0]) {
    return { generator, transform: { position, rotation_deg: rotation, scale: [1, 1, 1] } };
}

/**
 * @param {Array<object>} children
 * @return {object}
 */
function assembly(children) {
    return { type: 'assembly', params: { children } };
}

/**
 * Rounded section of a given half width / bottom / top (8 points, counter-clockwise).
 * @param {number} halfWidth
 * @param {number} bottom
 * @param {number} top
 * @return {Array<number[]>}
 */
function section8(halfWidth, bottom, top) {
    const m = (bottom + top) / 2;
    return [[-halfWidth * 0.7, bottom], [halfWidth * 0.7, bottom], [halfWidth, m - (top - bottom) * 0.2], [halfWidth, m + (top - bottom) * 0.2],
        [halfWidth * 0.7, top], [-halfWidth * 0.7, top], [-halfWidth, m + (top - bottom) * 0.2], [-halfWidth, m - (top - bottom) * 0.2]].map((p) => p.map(r4));
}

/**
 * Keel tank section (12 points): narrower below the centre.
 * @param {number} scale
 * @return {Array<number[]>}
 */
function tankSection(scale) {
    const points = [];
    const halfWidth = 0.11 * scale;
    const halfHeight = 0.0675 * (0.6 + 0.4 * scale);
    for (let k = 0; k < 12; k++) {
        const a = (2 * Math.PI * k) / 12;
        const c = Math.cos(a);
        const s = Math.sin(a);
        let u = halfWidth * Math.sign(c) * Math.abs(c) ** 0.7;
        const v = halfHeight * Math.sign(s) * Math.abs(s) ** 0.8;
        if (v < 0) u *= 0.75;
        points.push([r4(u), r4(v)]);
    }
    return points;
}

/**
 * Thin fender strip following a wheel arc, lofted along Z.
 * @param {number} axleZ
 * @param {number} axleY
 * @param {number} radius
 * @param {number[]} offsets dz from the axle
 * @param {number} halfWidth
 * @return {object}
 */
function fender(axleZ, axleY, radius, offsets, halfWidth) {
    return loftZ(offsets.map((dz) => {
        const y = axleY + Math.sqrt(radius * radius - dz * dz);
        return { at: r4(axleZ + dz), points: [[-halfWidth, y], [halfWidth, y], [halfWidth, y + 0.012], [-halfWidth, y + 0.012]].map((p) => p.map(r4)) };
    }));
}

/**
 * @param {string} color
 * @param {string} label
 * @param {number} roughness
 * @param {number} metalness
 * @return {object}
 */
function mat(color, label, roughness = 0.55, metalness = 0.2) {
    return { color, roughness, metalness, label };
}

/**
 * @param {number} x_from
 * @param {number} x_to
 * @param {number} y_min
 * @param {number} y_max
 * @param {number} z_min
 * @param {number} z_max
 * @return {object}
 */
function ext(x_from, x_to, y_min, y_max, z_min, z_max) {
    return { x_from, x_to, y_min, y_max, z_min, z_max };
}

/**
 * @param {object} spec
 * @return {object}
 */
function part(spec) {
    return {
        part_id: spec.id,
        present: true,
        kind: spec.kind,
        name: spec.name,
        design_parent: spec.parent ?? null,
        generator: spec.generator,
        transform: { position: spec.position || [0, 0, 0], rotation_deg: spec.rotation || [0, 0, 0], scale: [1, 1, 1] },
        extent_mm: spec.extent,
        material: spec.material,
        anchors: spec.anchors || [],
        joints: spec.joints || [],
        variants: spec.variants || [],
        provenance: [
            { path: 'extent_mm', kind: 'source', basis: 'design extent' },
            { path: 'generator', kind: 'ai', basis: 'demo silhouette' },
        ],
    };
}

/**
 * @return {object} Moto3DModel
 */
export function buildDemoModel() {
    const sides = [1, -1];
    const steerAxis = [0, 0.848, -0.53];
    const frontAxle = P(0, 0, 348);
    const rearAxle = P(1690, 0, 328);
    const tankCentre = P(725, 0, 857.5);
    const tankSections = [[-0.255, 0.55], [-0.2, 0.85], [-0.1, 1], [0, 1], [0.1, 0.97], [0.2, 0.8], [0.255, 0.5]]
        .map(([at, scale]) => ({ at, points: tankSection(scale) }));
    const spin = (axle) => [{ id: 'spin', kind: 'revolute', pivot: axle, axis: [1, 0, 0], min: null, max: null, unit: 'deg', role: 'wheel_spin' }];
    const parts = [
        part({
            id: 'P01', kind: 'frame', name: 'Spine frame', extent: ext(300, 1720, -160, 160, 120, 990), material: mat('#5b6470', 'frame'),
            generator: assembly([
                child(tube([P(479, 0, 990), P(700, 0, 940), P(1000, 0, 820), P(1300, 0, 700)], 0.022)),
                child(tube([P(479, 0, 990), P(404, 0, 870)], 0.03)),
                ...sides.map((s) => child(tube([P(430, s * 30, 860), P(450, s * 85, 560), P(470, s * 90, 250), P(520, s * 90, 175), P(950, s * 90, 175), P(1010, s * 90, 215), P(1040, s * 90, 330), P(1010, s * 70, 620), P(1000, s * 20, 810)], 0.016))),
                ...sides.map((s) => child(tube([P(1010, s * 70, 620), P(1250, s * 120, 640), P(1500, s * 110, 660), P(1700, s * 60, 680)], 0.012))),
            ]),
            anchors: [{ id: 'tank_mount', kind: 'mount', position: P(725, 0, 800), normal: [0, 1, 0] }],
        }),
        part({
            id: 'P02', kind: 'front_suspension', name: 'Open fork', extent: ext(-60, 480, -110, 110, 300, 1010), material: mat('#8a939e', 'fork', 0.35, 0.6),
            generator: assembly([
                ...sides.map((s) => child(tube([P(240, s * 90, 680), P(460, s * 90, 1010)], 0.02))),
                ...sides.map((s) => child(tube([P(25, s * 90, 348), P(260, s * 90, 700)], 0.028))),
                child({ type: 'box', params: { size: [0.24, 0.03, 0.08] } }, P(460, 0, 1005), [-32, 0, 0]),
                child({ type: 'box', params: { size: [0.24, 0.03, 0.08] } }, P(395, 0, 890), [-32, 0, 0]),
            ]),
            anchors: [{ id: 'top_clamp', kind: 'mount', position: P(460, 0, 1010), normal: null }, { id: 'axle', kind: 'axle', position: frontAxle, normal: null }],
            joints: [
                { id: 'steer', kind: 'revolute', pivot: P(404, 0, 870), axis: steerAxis, min: -35, max: 35, unit: 'deg', role: 'steer' },
                { id: 'travel', kind: 'prismatic', pivot: frontAxle, axis: steerAxis, min: 0, max: 0.13, unit: 'm', role: 'fork_travel' },
            ],
        }),
        part({
            id: 'P03', kind: 'front_wheel', name: 'Front wheel', parent: 'P02', extent: ext(-348, 348, -45, 45, 0, 696), material: mat('#b8bec6', 'front wheel', 0.4, 0.5),
            position: frontAxle,
            generator: { type: 'wheel', params: { rim_radius_m: 0.24, tyre_section_m: 0.105, width_m: 0.09, spokes: 40, hub_radius_m: 0.055, disc: null } },
            anchors: [{ id: 'axle', kind: 'axle', position: frontAxle, normal: [1, 0, 0] }],
            joints: spin(frontAxle),
        }),
        part({
            id: 'P04', kind: 'front_brake', name: 'Front brake', parent: 'P02', extent: ext(-160, 160, -95, -60, 190, 510), material: mat('#9aa3ad', 'front disc', 0.3, 0.7),
            position: [-0.0775, frontAxle[1], frontAxle[2]],
            generator: lathe([[0.06, -0.003], [0.155, -0.003], [0.155, 0.003], [0.06, 0.003], [0.06, -0.003]], 'x'),
        }),
        part({
            id: 'P05', kind: 'front_fender', name: 'Front blade fender', parent: 'P02', extent: ext(-260, 240, -55, 55, 640, 770), material: mat('#c96f3a', 'front fender'),
            generator: fender(frontAxle[2], frontAxle[1], 0.4, [-0.24, -0.16, -0.08, 0, 0.08, 0.16, 0.24, 0.26], 0.055),
        }),
        part({
            id: 'P06', kind: 'headlight', name: 'Round headlight', parent: 'P02', extent: ext(300, 390, -80, 80, 880, 1020), material: mat('#e8e2c8', 'headlight', 0.3, 0.1),
            position: P(390, 0, 950),
            generator: lathe([[0, 0], [0.06, 0.005], [0.078, 0.03], [0.08, 0.08], [0.07, 0.09], [0, 0.09]], 'z'),
        }),
        part({
            id: 'P07', kind: 'instruments', name: 'Clamp speedometer', parent: 'P02', extent: ext(430, 480, -30, 30, 1010, 1045), material: mat('#3c4148', 'speedometer'),
            position: P(455, 0, 1010),
            generator: lathe([[0, 0], [0.03, 0], [0.03, 0.035], [0, 0.035]], 'y'),
        }),
        part({
            id: 'P08', kind: 'handlebar', name: 'Drag bar', parent: 'P02', extent: ext(380, 540, -400, 400, 1000, 1120), material: mat('#707a86', 'handlebar', 0.35, 0.6),
            generator: tube([P(530, -400, 1080), P(500, -250, 1060), P(470, -120, 1040), P(460, 0, 1035), P(470, 120, 1040), P(500, 250, 1060), P(530, 400, 1080)], 0.011),
            anchors: [
                { id: 'grip_l', kind: 'grip', position: P(530, 360, 1078), normal: null },
                { id: 'grip_r', kind: 'grip', position: P(530, -360, 1078), normal: null },
            ],
        }),
        part({
            id: 'P09', kind: 'hand_controls', name: 'Hand controls', parent: 'P08', extent: ext(470, 560, -400, 400, 1030, 1110), material: mat('#333a44', 'levers'),
            generator: assembly(sides.map((s) => child({ type: 'box', params: { size: [0.14, 0.015, 0.025] } }, P(505, s * 300, 1065)))),
        }),
        part({
            id: 'P10', kind: 'mirror', name: 'Bar-end mirror', parent: 'P08', extent: ext(500, 560, 380, 470, 1060, 1130), material: mat('#9aa6ad', 'mirror', 0.2, 0.8),
            generator: assembly([
                child(tube([P(530, 400, 1080), P(540, 430, 1110)], 0.006)),
                child(lathe([[0, 0], [0.04, 0], [0.04, 0.012], [0, 0.012]], 'z'), P(548, 440, 1120)),
            ]),
        }),
        part({
            id: 'P11', kind: 'engine', name: 'V-twin engine', extent: ext(420, 1020, -190, 190, 150, 770), material: mat('#a7adb5', 'engine', 0.45, 0.5),
            generator: assembly([
                child(lathe([[0, -0.15], [0.16, -0.15], [0.17, -0.1], [0.17, 0.1], [0.16, 0.15], [0, 0.15]], 'x'), P(760, 0, 330)),
                child(lathe([[0, 0], [0.06, 0], [0.075, 0.05], [0.06, 0.07], [0.075, 0.12], [0.06, 0.14], [0.075, 0.19], [0.06, 0.21], [0.075, 0.26], [0.07, 0.33], [0, 0.34]], 'y'), P(700, 0, 420), [22.5, 0, 0]),
                child(lathe([[0, 0], [0.06, 0], [0.075, 0.05], [0.06, 0.07], [0.075, 0.12], [0.06, 0.14], [0.075, 0.19], [0.06, 0.21], [0.075, 0.26], [0.07, 0.33], [0, 0.34]], 'y'), P(820, 0, 420), [-22.5, 0, 0]),
            ]),
            anchors: [{ id: 'front_rocker_top', kind: 'contact', position: P(560, 0, 770), normal: [0, 1, 0] }],
        }),
        part({
            id: 'P12', kind: 'transmission', name: 'Transmission', extent: ext(980, 1180, -160, 160, 260, 520), material: mat('#8f969e', 'transmission', 0.5, 0.4),
            generator: extrudeYz([[0.27, -0.15], [0.51, -0.15], [0.52, -0.17], [0.52, -0.33], [0.5, -0.345], [0.28, -0.345], [0.26, -0.33], [0.26, -0.16]], 0.3),
        }),
        part({
            id: 'P13', kind: 'primary_drive', name: 'Primary drive', extent: ext(600, 1180, 150, 230, 180, 520), material: mat('#7c848d', 'primary cover', 0.35, 0.6),
            position: [0.19, 0, 0],
            generator: extrudeYz([[0.2, 0.235], [0.36, 0.235], [0.44, 0.15], [0.5, -0.05], [0.52, -0.25], [0.45, -0.345], [0.25, -0.345], [0.18, -0.25], [0.18, 0.15]], 0.07),
        }),
        part({
            id: 'P14', kind: 'final_drive', name: 'Belt drive', extent: ext(1050, 1720, 120, 165, 230, 470), material: mat('#4a4f57', 'belt'),
            position: [0.1425, 0, 0],
            generator: extrudeYz([[0.26, -0.22], [0.41, -0.22], [0.46, -0.83], [0.41, -0.88], [0.27, -0.88], [0.23, -0.83]], 0.025,
                [[[0.28, -0.26], [0.39, -0.26], [0.43, -0.81], [0.39, -0.85], [0.28, -0.85], [0.25, -0.81]]]),
        }),
        part({
            id: 'P15', kind: 'intake', name: 'Air cleaner', extent: ext(600, 760, -290, -190, 520, 700), material: mat('#b0a58a', 'air cleaner', 0.4, 0.5),
            position: [-0.29, 0.61, 0.155],
            generator: lathe([[0, 0], [0.06, 0], [0.09, 0.02], [0.09, 0.08], [0.08, 0.1], [0, 0.1]], 'x'),
        }),
        part({
            id: 'P16', kind: 'exhaust', name: 'Low two-into-one', extent: ext(560, 1560, -290, -170, 180, 560), material: mat('#6b5e52', 'exhaust', 0.35, 0.7),
            generator: assembly([
                child(tube([P(600, -170, 540), P(595, -220, 420), P(630, -250, 260), P(800, -260, 220), P(1100, -260, 240), P(1400, -260, 280), P(1560, -260, 300)], 0.032)),
                child(tube([P(900, -170, 520), P(950, -230, 380), P(1050, -255, 260)], 0.03)),
            ]),
        }),
        part({
            id: 'P17', kind: 'fuel_tank', name: 'Keel tank', extent: ext(470, 980, -110, 110, 790, 925), material: mat('#c96f3a', 'tank', 0.45, 0.25),
            position: tankCentre,
            generator: loftZ(tankSections),
            anchors: [
                { id: 'grip_front', kind: 'grip', position: [0, 0.89, 0.35], normal: [0, 1, 0] },
                { id: 'grip_rear', kind: 'grip', position: [0, 0.89, -0.13], normal: [0, 1, 0] },
                { id: 'mount', kind: 'mount', position: P(725, 0, 790), normal: [0, -1, 0] },
                { id: 'filler_cap', kind: 'contact', position: P(560, 0, 935), normal: [0, 1, 0] },
            ],
            variants: [
                { state_id: 'blank', generator: { type: 'box', params: { size: [0.3, 0.004, 0.5] } }, material: mat('#a4abb3', 'tank sheet', 0.35, 0.75), visible: true },
                { state_id: 'being_made', generator: loftZ(tankSections.slice(0, 4)), material: mat('#a4abb3', 'tank half shell', 0.35, 0.75), visible: true },
                { state_id: 'finished', generator: null, material: mat('#a4abb3', 'tank raw metal', 0.35, 0.75), visible: true },
            ],
        }),
        part({
            id: 'P18', kind: 'swingarm', name: 'Swingarm', extent: ext(1020, 1760, -150, 150, 220, 620), material: mat('#5b6470', 'swingarm', 0.45, 0.5),
            generator: assembly([
                ...sides.map((s) => child(tube([P(1040, s * 130, 330), P(1400, s * 130, 330), P(1690, s * 130, 328)], 0.022))),
                child(tube([P(1100, -130, 340), P(1100, 130, 340)], 0.018)),
            ]),
            joints: [{ id: 'pivot', kind: 'revolute', pivot: P(1040, 0, 330), axis: [1, 0, 0], min: -8, max: 8, unit: 'deg', role: 'other' }],
        }),
        part({
            id: 'P19', kind: 'rear_suspension', name: 'Mono-shock', extent: ext(1000, 1350, -50, 50, 300, 560), material: mat('#c8a94a', 'shock', 0.4, 0.4),
            position: P(1300, 0, 330), rotation: [50.6, 0, 0],
            generator: lathe([[0, 0], [0.022, 0], [0.022, 0.12], [0.035, 0.12], [0.035, 0.3], [0.02, 0.3], [0.02, 0.362], [0, 0.362]], 'y'),
            joints: [{ id: 'travel', kind: 'prismatic', pivot: P(1300, 0, 330), axis: [0, 0.633, 0.774], min: 0, max: 0.06, unit: 'm', role: 'shock_travel' }],
        }),
        part({
            id: 'P20', kind: 'rear_wheel', name: 'Rear wheel', parent: 'P18', extent: ext(1362, 2018, -95, 95, 0, 656), material: mat('#b8bec6', 'rear wheel', 0.4, 0.5),
            position: rearAxle,
            generator: { type: 'wheel', params: { rim_radius_m: 0.2, tyre_section_m: 0.125, width_m: 0.18, spokes: 9, hub_radius_m: 0.07, disc: null } },
            anchors: [{ id: 'axle', kind: 'axle', position: rearAxle, normal: [1, 0, 0] }],
            joints: spin(rearAxle),
        }),
        part({
            id: 'P21', kind: 'rear_brake', name: 'Rear brake', parent: 'P18', extent: ext(1530, 1850, -115, -90, 170, 490), material: mat('#9aa3ad', 'rear disc', 0.3, 0.7),
            position: [-0.1025, rearAxle[1], rearAxle[2]],
            generator: lathe([[0.07, -0.0025], [0.15, -0.0025], [0.15, 0.0025], [0.07, 0.0025], [0.07, -0.0025]], 'x'),
        }),
        part({
            id: 'P22', kind: 'tail', name: 'Bascule tail', extent: ext(960, 1500, -180, 180, 560, 760), material: mat('#c96f3a', 'tail'),
            generator: loftZ([
                { at: -0.665, points: section8(0.08, 0.66, 0.74) }, { at: -0.5, points: section8(0.15, 0.62, 0.76) },
                { at: -0.3, points: section8(0.18, 0.58, 0.74) }, { at: -0.125, points: section8(0.17, 0.56, 0.7) },
            ]),
        }),
        part({
            id: 'P23', kind: 'seat', name: 'Solo seat', parent: 'P22', extent: ext(990, 1300, -170, 170, 600, 700), material: mat('#4a3b30', 'seat', 0.85, 0),
            generator: loftZ([
                { at: -0.465, points: section8(0.1, 0.65, 0.69) }, { at: -0.38, points: section8(0.16, 0.63, 0.7) },
                { at: -0.25, points: section8(0.17, 0.62, 0.7) }, { at: -0.155, points: section8(0.09, 0.62, 0.67) },
            ]),
            anchors: [{ id: 'seat_point', kind: 'seat', position: [0, 0.7, -0.315], normal: [0, 1, 0] }],
        }),
        part({
            id: 'P24', kind: 'electrics', name: 'Electrics tray', parent: 'P01', extent: ext(1050, 1250, -90, 90, 520, 620), material: mat('#555b62', 'electrics'),
            position: P(1150, 0, 570), generator: { type: 'box', params: { size: [0.16, 0.08, 0.18] } },
        }),
        part({
            id: 'P25', kind: 'rear_fender', name: 'Bobbed fender', parent: 'P18', extent: ext(1450, 2000, -110, 110, 470, 700), material: mat('#c96f3a', 'rear fender'),
            generator: fender(rearAxle[2], rearAxle[1], 0.38, [-0.31, -0.2, -0.1, 0, 0.1, 0.2, 0.24], 0.1),
        }),
        part({
            id: 'P26', kind: 'taillight', name: 'Tail bar', parent: 'P25', extent: ext(1960, 2000, -60, 60, 600, 640), material: mat('#c0392b', 'taillight', 0.3, 0.1),
            position: P(1980, 0, 620), generator: { type: 'box', params: { size: [0.12, 0.04, 0.04] } },
        }),
        part({
            id: 'P27', kind: 'license_plate', name: 'Side plate mount', parent: 'P18', extent: ext(1700, 1900, 160, 200, 330, 470), material: mat('#dddddd', 'plate', 0.6, 0.1),
            position: [0.18, 0, 0],
            generator: { type: 'extrude', params: { shape: [[0.33, -0.865], [0.47, -0.865], [0.47, -1.065], [0.33, -1.065]], holes: [], depth_m: 0.008, plane: 'yz', bevel_m: 0 } },
        }),
        part({
            id: 'P28', kind: 'turn_signal', name: 'Bar-end signals', parent: 'P08', extent: ext(500, 540, -405, 405, 1060, 1100), material: mat('#e0a030', 'bar-end signals', 0.3, 0.2),
            generator: assembly(sides.map((s) => child(lathe([[0, 0], [0.018, 0], [0.018, 0.02], [0, 0.02]], 'x'), [s > 0 ? 0.385 : -0.405, 1.08, 0.315]))),
        }),
        part({
            id: 'P29', kind: 'turn_signal', name: 'Axle signals', parent: 'P18', extent: ext(1670, 1710, -130, 130, 310, 350), material: mat('#e0a030', 'axle signals', 0.3, 0.2),
            generator: assembly(sides.map((s) => child(lathe([[0, 0], [0.02, 0], [0.02, 0.03], [0, 0.03]], 'x'), [s > 0 ? 0.1 : -0.13, 0.33, -0.855]))),
        }),
        part({
            id: 'P30', kind: 'foot_controls', name: 'Mid-forward controls', extent: ext(520, 640, -320, 320, 280, 380), material: mat('#707a86', 'foot controls', 0.4, 0.5),
            generator: assembly(sides.map((s) => child(lathe([[0, 0], [0.015, 0], [0.015, 0.12], [0, 0.12]], 'x'), [s > 0 ? 0.2 : -0.32, 0.33, 0.255]))),
            anchors: [
                { id: 'peg_l', kind: 'peg', position: [0.29, 0.345, 0.255], normal: [0, 1, 0] },
                { id: 'peg_r', kind: 'peg', position: [-0.29, 0.345, 0.255], normal: [0, 1, 0] },
            ],
        }),
        part({
            id: 'P31', kind: 'side_stand', name: 'Side stand', parent: 'P01', extent: ext(700, 980, 140, 200, 140, 230), material: mat('#5b6470', 'side stand', 0.45, 0.5),
            generator: tube([P(700, 170, 210), P(840, 185, 175), P(980, 195, 150)], 0.012),
            joints: [{ id: 'pivot', kind: 'revolute', pivot: P(700, 170, 210), axis: [1, 0, 0], min: -90, max: 0, unit: 'deg', role: 'kickstand' }],
        }),
    ];
    return {
        format: 'moto-3d-model-v1',
        schema_version: '1.0.0',
        project_id: '00000000-0000-4000-8000-000000000001',
        revision: 1,
        sources: [
            { kind: 'design', id: 'demo-design-stage', sha256: 'a'.repeat(64) },
            { kind: 'model_sheet', id: 'demo-model-sheet', sha256: 'b'.repeat(64) },
        ],
        source_fingerprint: `sha256:${'c'.repeat(64)}`,
        coordinate: { units: 'm', up: '+Y', forward: '+Z', left: '+X', source: 'design-mm-v1', x_anchor_mm: ANCHOR_MM },
        vehicle: {
            wheels: [
                { part_id: 'P03', axle: frontAxle, rolling_radius_m: 0.348, spin_joint: 'spin', followers: ['P04'] },
                { part_id: 'P20', axle: rearAxle, rolling_radius_m: 0.328, spin_joint: 'spin', followers: ['P21'] },
            ],
            steering: { part_ids: ['P02', 'P03', 'P04', 'P05', 'P06', 'P07', 'P08', 'P09', 'P10', 'P28'], axis_point: P(404, 0, 870), axis_dir: steerAxis, joint: 'P02.steer' },
            ground_y: 0,
        },
        parts,
        issues: [],
        validation: {},
    };
}

/** @var {string} the catalogue the demo plans pin: sha256 of resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.0.0.json with CRLF read as LF (a Node test holds it to the file) */
export const DEMO_CATALOG_SHA256 = 'sha256:f6b122cd70103a0d0ff2c0c6ffb99443aba98c37bbe1c5f58afa047038d92461';

/** @var {string[]} the parts of the demo model, all present */
const PART_IDS = Array.from({ length: 31 }, (_, index) => `P${String(index + 1).padStart(2, '0')}`);

/**
 * One state per part of the model: on the vehicle at its rest pose unless `changes` says otherwise.
 * @param {Object<string, object>} changes by part id
 * @return {Array<object>}
 */
function partStates(changes = {}) {
    return PART_IDS.map((id) => ({ part_id: id, parent: 'vehicle', variant: null, visible: true, ...(changes[id] || {}) }));
}

/**
 * @param {string} id
 * @param {string} type catalogue component type
 * @param {number[]} position centre of the footprint on the floor
 * @param {number[]} size [local X, height, local Z]
 * @param {number} heading
 * @param {object} params
 * @param {{kind:string, path:string}} source
 * @return {object}
 */
function component(id, type, position, size, heading, params, source) {
    return { id, type, position, size, heading_deg: heading, params, source };
}

/**
 * Shared workshop set: an instance of the catalogue template "workshop" (floor 8 x 8 m, north and east walls).
 * @return {object}
 */
function workshop() {
    const room = { kind: 'dimensions', path: 'locations/LOC01/dimensions' };
    const object = (id) => ({ kind: 'object', path: `locations/LOC01/set_design/objects/${id}` });
    return {
        template_id: 'workshop',
        template_version: '1.0.0',
        catalog_sha256: DEMO_CATALOG_SHA256,
        instance: {
            location_id: 'LOC01',
            background_id: 'BG01',
            parameters: { length_m: 8, width_m: 8, height_m: 3.2, wall_thickness_m: 0.1 },
            components: [
                component('FLOOR', 'floor', [0, 0, 0], [8, 0, 8], 0, {}, room),
                component('WALL_N', 'wall', [0, 0, -4], [8, 3.2, 0.1], 180, {}, room),
                component('WALL_E', 'wall', [4, 0, 0], [8, 3.2, 0.1], 90, {}, room),
                component('OB01', 'table', [1.6, 0, 0.2], [1.2, 0.9, 0.6], 90, {}, object('OB01')),
                component('OB02', 'screen', [-1.6, 0, -2.4], [1.4, 1.9, 0.08], 20, { shows: 'vehicle_model' }, object('OB02')),
                component('OB03', 'tool', [1.4, 0.9, -0.2], [0.25, 0.04, 0.05], 0, {}, object('OB03')),
            ],
            zones: { subject: [{ id: 'Z01', kind: 'work', center: [0.4, 0.1], size: [4, 3] }], camera: [], routes: [], obstacles: [] },
            lights: [
                { kind: 'hemisphere', position: null, intensity: 0.9, color: '#ffffff' },
                { kind: 'directional', position: [3, 6, 4], intensity: 1.6, color: '#fff4e6' },
            ],
        },
    };
}

/**
 * Assembly shot: CH01 lifts the raw tank from the bench, turns, carries it to the bike and seats it on the frame.
 * @return {object} Moto3DShotPlan
 */
export function buildDemoAssemblyPlan() {
    return {
        format: 'moto-3d-shot-plan-v1',
        schema_version: '1.0.0',
        project_id: '00000000-0000-4000-8000-000000000001',
        shot_id: 'SC01_SH01',
        revision: 1,
        model_id: 'demo-model',
        model_sha256: `sha256:${'d'.repeat(64)}`,
        sources: { shot_token: { version: 1 }, scene_token: { version: 1 }, environment_fingerprint: `sha256:${'e'.repeat(64)}`, location_id: 'LOC01' },
        output: { duration_ms: 3000, fps: 24, width: 1080, height: 1920, seed: 7 },
        environment: workshop(),
        vehicle: { presentation: 'physical', position: [0, 0, 0], heading_deg: 0 },
        initial_state: {
            parts: partStates({ P17: { parent: 'object:OB01', position: [0, 0.9675, 0], rotation_deg: [0, 90, 0], variant: 'finished' } }),
            characters: [{ id: 'CH01', position: [1.12, 0, 0.2], heading_deg: 90, pose: 'stand' }],
            operating: { engine: 'off', lights: [] },
        },
        tracks: [
            { target: 'character:CH01', property: 'position', interpolation: 'smooth', keys: [{ t_ms: 0, value: [1.12, 0, 0.2] }, { t_ms: 1000, value: [1.12, 0, 0.2] }, { t_ms: 2000, value: [0.36, 0, 0.11] }] },
            { target: 'character:CH01', property: 'heading_deg', interpolation: 'smooth', keys: [{ t_ms: 0, value: 90 }, { t_ms: 1050, value: 90 }, { t_ms: 1900, value: 270 }] },
            { target: 'joint:P31.pivot', property: 'value', interpolation: 'smooth', keys: [{ t_ms: 0, value: -50 }] },
        ],
        actions: [
            {
                id: 'STEP01', event_ids: ['EV01'], actor: 'CH01', kind: 'grasp', object: 'part:P17', start_ms: 0, end_ms: 1000,
                contacts: [
                    { effector: 'CH01.hand_l', anchor: 'P17.grip_front', t_ms: 700, release_ms: null },
                    { effector: 'CH01.hand_r', anchor: 'P17.grip_rear', t_ms: 700, release_ms: null },
                ],
            },
            {
                id: 'STEP02', event_ids: ['EV01'], actor: 'CH01', kind: 'carry', object: 'part:P17', start_ms: 1000, end_ms: 2100,
                contacts: [{ effector: 'CH01.hand_r', anchor: 'P17.grip_rear', t_ms: 1000, release_ms: null }],
            },
            {
                id: 'STEP03', event_ids: ['EV02'], actor: 'CH01', kind: 'place', object: 'part:P17', start_ms: 2100, end_ms: 3000,
                contacts: [
                    { effector: 'CH01.hand_l', anchor: 'P17.grip_front', t_ms: 2700, release_ms: 2850 },
                    { effector: 'CH01.hand_r', anchor: 'P17.grip_rear', t_ms: 2100, release_ms: 2850 },
                ],
            },
        ],
        attachments: [
            { t_ms: 800, child: 'part:P17', parent: 'hand:CH01.l', keep_world: true },
            { t_ms: 2700, child: 'part:P17', parent: 'vehicle', keep_world: true },
        ],
        vehicle_motion: { path: null, speed_keys: [], lean_keys: [], steer_keys: [] },
        camera: {
            film_gauge_mm: 36,
            start: { position: [-1.9013, 1.6, 2.1569], look_at: [0.55, 0.85, 0.1], focal_mm: 24, focus_m: 4.06, aperture: 2.8 },
            functions: [
                { kind: 'orbit', start_ms: 0, end_ms: 3000, params: { center: [0.55, 0.85, 0.1], radius_m: 3.2, from_deg: -50, to_deg: -30, height_m: 1.6, ease: 'smooth' }, segment_id: 'SEG01' },
                { kind: 'rack_focus', start_ms: 1800, end_ms: 2700, params: { from_m: 4.06, to_m: 3.04, ease: 'smooth' }, segment_id: 'SEG01' },
                { kind: 'handheld', start_ms: 0, end_ms: 3000, params: { amplitude_m: 0.004, amplitude_deg: 0.25, frequency_hz: 1.1 }, segment_id: 'SEG01' },
            ],
        },
        composition: {
            required: [
                { target: 'vehicle', from_ms: 0, to_ms: 3000, min_visible: 0.6 },
                { target: 'part:P17', from_ms: 0, to_ms: 3000, min_visible: 0.9 },
                { target: 'character:CH01', from_ms: 0, to_ms: 3000, min_visible: 0.8 },
            ],
            safe_area: { x: 0.05, y: 0.08, w: 0.9, h: 0.84 },
        },
        final_state: {
            parts: partStates({ P17: { variant: 'finished' } }),
            characters: [{ id: 'CH01', position: [0.36, 0, 0.11], heading_deg: 270, pose: 'stand' }],
        },
        assumptions: [{ path: 'initial_state.characters.CH01.position', value: [1.12, 0, 0.2], basis: 'in front of OB01 within reach of the tank grips' }],
        issues: [],
    };
}

/**
 * Riding shot: the rider rolls along an S path, wheels roll with the distance, the camera follows with a slow zoom.
 * @return {object} Moto3DShotPlan
 */
export function buildDemoRidePlan() {
    return {
        format: 'moto-3d-shot-plan-v1',
        schema_version: '1.0.0',
        project_id: '00000000-0000-4000-8000-000000000001',
        shot_id: 'SC02_SH01',
        revision: 1,
        model_id: 'demo-model',
        model_sha256: `sha256:${'d'.repeat(64)}`,
        sources: { shot_token: { version: 1 }, scene_token: { version: 1 }, environment_fingerprint: `sha256:${'f'.repeat(64)}`, location_id: 'LOC02' },
        output: { duration_ms: 3000, fps: 24, width: 1080, height: 1920, seed: 11 },
        environment: {
            template_id: 'road',
            template_version: '1.0.0',
            catalog_sha256: DEMO_CATALOG_SHA256,
            instance: {
                location_id: 'LOC02',
                background_id: null,
                parameters: { length_m: 40, width_m: 40, height_m: null, wall_thickness_m: 0.1 },
                components: [
                    component('FLOOR', 'floor', [0, 0, 0], [40, 0, 40], 0, {}, { kind: 'dimensions', path: 'locations/LOC02/dimensions' }),
                    component('OB01', 'obstacle', [1.6, 0, 6], [0.3, 0.5, 0.3], 0, {}, { kind: 'object', path: 'locations/LOC02/set_design/objects/OB01' }),
                    component('OB02', 'obstacle', [-1.6, 0, 10], [0.3, 0.5, 0.3], 0, {}, { kind: 'object', path: 'locations/LOC02/set_design/objects/OB02' }),
                ],
                zones: { subject: [], camera: [], routes: [{ id: 'Z01', kind: 'route', center: [0, 6], size: [3, 14] }], obstacles: [] },
                lights: [
                    { kind: 'hemisphere', position: null, intensity: 1.0, color: '#ffffff' },
                    { kind: 'directional', position: [-4, 8, 2], intensity: 1.8, color: '#ffffff' },
                ],
            },
        },
        vehicle: { presentation: 'physical', position: [0, 0, 0], heading_deg: 0 },
        initial_state: {
            parts: partStates(),
            characters: [{ id: 'CH01', position: [0, 0, -0.3], heading_deg: 0, pose: 'sit_vehicle' }],
            operating: { engine: 'on', lights: [{ part_id: 'P06', on: true }] },
        },
        tracks: [],
        actions: [{ id: 'STEP01', event_ids: ['EV10'], actor: 'CH01', kind: 'ride', object: null, start_ms: 0, end_ms: 3000, contacts: [] }],
        attachments: [],
        vehicle_motion: {
            path: [[0, 0, 0], [0.6, 0, 4], [-0.6, 0, 8], [0, 0, 12]],
            speed_keys: [{ t_ms: 0, mps: 3 }, { t_ms: 3000, mps: 5 }],
            lean_keys: [{ t_ms: 0, deg: 0 }, { t_ms: 1000, deg: -8 }, { t_ms: 2000, deg: 8 }, { t_ms: 3000, deg: 0 }],
            steer_keys: [{ t_ms: 0, deg: 0 }, { t_ms: 1000, deg: 4 }, { t_ms: 2000, deg: -4 }, { t_ms: 3000, deg: 0 }],
        },
        camera: {
            film_gauge_mm: 36,
            start: { position: [2.7617, 0.965, 2.0124], look_at: [0.0321, 0.565, -0.0048], focal_mm: 32, focus_m: null, aperture: null },
            functions: [
                { kind: 'follow', start_ms: 0, end_ms: 3000, params: { target: 'vehicle', offset: [2.4, 0.4, 2.4] }, segment_id: 'SEG01' },
                { kind: 'zoom', start_ms: 0, end_ms: 3000, params: { from_mm: 32, to_mm: 40, ease: 'linear' }, segment_id: 'SEG01' },
            ],
        },
        composition: { required: [{ target: 'vehicle', from_ms: 0, to_ms: 3000, min_visible: 0.9 }], safe_area: { x: 0.05, y: 0.08, w: 0.9, h: 0.84 } },
        final_state: {
            parts: partStates(),
            characters: [{ id: 'CH01', position: [-0.1063, -0.2135, 11.3845], heading_deg: 10.19, pose: 'sit_vehicle' }],
        },
        assumptions: [],
        issues: [],
    };
}
