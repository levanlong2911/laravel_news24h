/**
 * Design millimetre space to Three.js vehicle space (format `design-mm-v1`), identical to `App\Video\Moto3D\Moto3DCoordinates`.
 * Design: x = mm rearward from the front axle centre, y = mm from the centreline (+ rider's left), z = mm above the ground.
 * Three.js: metres, +Y up, +Z vehicle front, +X rider's left.
 * X = y / 1000; Y = z / 1000; Z = (x_anchor_mm - x) / 1000 (subtraction first, then one division).
 * The map is a reflection (determinant -1): a polygon converted point by point reverses its winding, see `flipsWinding()`.
 * Azimuth (degrees, counter-clockwise seen from above): 0 front = +Z, 90 rider's left = +X, 180 rear = -Z, 270 rider's right = -X.
 */

/** @var {string} */
export const COORDINATE_SOURCE = 'design-mm-v1';

/** @var {{units: string, up: string, forward: string, left: string, source: string}} */
export const COORDINATE_FRAME = Object.freeze({ units: 'm', up: '+Y', forward: '+Z', left: '+X', source: COORDINATE_SOURCE });

/**
 * Error thrown when a design point lacks a coordinate that the data does not allow to assume.
 */
export class MissingCoordinateError extends Error {
    /**
     * @param {string} axis
     * @param {string|null} label
     */
    constructor(axis, label = null) {
        super(`Design point ${label ?? ''} has no ${axis}`.replace(/\s+/g, ' ').trim());
        this.name = 'MissingCoordinateError';
        this.axis = axis;
        this.label = label;
    }
}

/**
 * @param {*} value
 * @return {boolean}
 */
function isFiniteNumber(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * x_anchor_mm = (min(x_from) + max(x_to)) / 2 over the given extents.
 * @param {Array<{x_from:number, x_to:number}|null>} extents
 * @return {number}
 */
export function xAnchorMm(extents) {
    const valid = (extents || []).filter((extent) => extent && isFiniteNumber(extent.x_from) && isFiniteNumber(extent.x_to));
    if (valid.length === 0) {
        throw new Error('x_anchor_mm needs at least one extent with x_from and x_to');
    }
    let min = Infinity;
    let max = -Infinity;
    for (const extent of valid) {
        if (extent.x_from < min) min = extent.x_from;
        if (extent.x_to > max) max = extent.x_to;
    }
    return (min + max) / 2;
}

/**
 * x_anchor_mm over design parts present in the default configuration (present !== false and an extent).
 * @param {Array<{present?:boolean, extent?:object|null}>} parts
 * @return {number}
 */
export function xAnchorFromParts(parts) {
    return xAnchorMm((parts || []).filter((part) => part && part.present !== false && part.extent).map((part) => part.extent));
}

/**
 * @param {number} x design mm
 * @param {number} y design mm
 * @param {number} z design mm
 * @param {number} anchorMm
 * @return {number[]} [X, Y, Z] metres
 */
export function designMmToThree(x, y, z, anchorMm) {
    return [y / 1000, z / 1000, (anchorMm - x) / 1000];
}

/**
 * Converts a design point {x, y, z} (mm). A missing y is never taken as 0 unless `options.missingY` is 'centerline'
 * (the data or a symmetry rule says the point lies on the centreline) or a number (the mirrored value given by the caller).
 * @param {{x:number, y?:number|null, z:number}} point
 * @param {number} anchorMm
 * @param {{missingY?: 'error'|'centerline'|number, label?: string}} options
 * @return {number[]}
 */
export function designToThree(point, anchorMm, options = {}) {
    if (!point || !isFiniteNumber(point.x)) throw new MissingCoordinateError('x', options.label ?? null);
    if (!isFiniteNumber(point.z)) throw new MissingCoordinateError('z', options.label ?? null);
    let y = point.y;
    if (!isFiniteNumber(y)) {
        if (options.missingY === 'centerline') {
            y = 0;
        } else if (isFiniteNumber(options.missingY)) {
            y = options.missingY;
        } else {
            throw new MissingCoordinateError('y', options.label ?? null);
        }
    }
    return designMmToThree(point.x, y, point.z, anchorMm);
}

/**
 * @param {number[]} position [X, Y, Z] metres
 * @param {number} anchorMm
 * @return {{x:number, y:number, z:number}} design mm
 */
export function threeToDesign(position, anchorMm) {
    return { x: anchorMm - position[2] * 1000, y: position[0] * 1000, z: position[1] * 1000 };
}

/**
 * Axis-aligned box in vehicle space from a design extent.
 * @param {{x_from:number, x_to:number, y_min:number, y_max:number, z_min:number, z_max:number}} extent
 * @param {number} anchorMm
 * @return {{min:number[], max:number[], center:number[], size:number[]}}
 */
export function extentToThreeBox(extent, anchorMm) {
    const zA = (anchorMm - extent.x_to) / 1000;
    const zB = (anchorMm - extent.x_from) / 1000;
    const min = [extent.y_min / 1000, extent.z_min / 1000, Math.min(zA, zB)];
    const max = [extent.y_max / 1000, extent.z_max / 1000, Math.max(zA, zB)];
    return {
        min,
        max,
        center: [(min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2],
        size: [max[0] - min[0], max[1] - min[1], max[2] - min[2]],
    };
}

/**
 * @return {boolean} true: the design-to-Three map reverses triangle winding (determinant -1)
 */
export function flipsWinding() {
    return true;
}

/**
 * Reverses the order of a polygon converted point by point so its winding matches the source polygon.
 * @param {Array<number[]>} points
 * @return {Array<number[]>}
 */
export function keepWinding(points) {
    return [...points].reverse();
}

/**
 * Normalises degrees into [0, 360).
 * @param {number} deg
 * @return {number}
 */
export function normalizeDeg(deg) {
    const value = deg % 360;
    return value < 0 ? value + 360 : value + 0;
}

/**
 * Sine and cosine of an angle in degrees, exact on multiples of 90.
 * @param {number} deg
 * @return {{sin:number, cos:number}}
 */
export function sinCosDeg(deg) {
    const n = normalizeDeg(deg);
    if (n === 0) return { sin: 0, cos: 1 };
    if (n === 90) return { sin: 1, cos: 0 };
    if (n === 180) return { sin: 0, cos: -1 };
    if (n === 270) return { sin: -1, cos: 0 };
    const rad = (deg * Math.PI) / 180;
    return { sin: Math.sin(rad), cos: Math.cos(rad) };
}

/**
 * Horizontal unit direction of an azimuth: 0 = +Z, 90 = +X, 180 = -Z, 270 = -X.
 * @param {number} deg
 * @return {number[]}
 */
export function azimuthToDirection(deg) {
    const { sin, cos } = sinCosDeg(deg);
    return [sin, 0, cos];
}

/**
 * @param {number[]} direction
 * @return {number} azimuth in [0, 360)
 */
export function directionToAzimuth(direction) {
    if (Math.abs(direction[0]) < 1e-12 && Math.abs(direction[2]) < 1e-12) return 0;
    return normalizeDeg((Math.atan2(direction[0], direction[2]) * 180) / Math.PI);
}

/**
 * Rotates a vehicle-space vector by a heading (yaw about +Y, same convention as azimuth).
 * @param {number[]} vector
 * @param {number} headingDeg
 * @return {number[]}
 */
export function rotateByHeading(vector, headingDeg) {
    const { sin, cos } = sinCosDeg(headingDeg);
    return [vector[0] * cos + vector[2] * sin, vector[1], -vector[0] * sin + vector[2] * cos];
}

/**
 * Camera position from a target, an azimuth around it (relative to the vehicle heading), an elevation and a distance.
 * Elevation > 0 puts the camera above the target.
 * @param {{target:number[], azimuth_deg:number, elevation_deg:number, distance_m:number, heading_deg?:number}} spec
 * @return {number[]}
 */
export function cameraPositionFromAzimuth(spec) {
    const elevation = sinCosDeg(spec.elevation_deg || 0);
    const direction = azimuthToDirection((spec.azimuth_deg || 0) + (spec.heading_deg || 0));
    const horizontal = spec.distance_m * elevation.cos;
    return [
        spec.target[0] + direction[0] * horizontal,
        spec.target[1] + spec.distance_m * elevation.sin,
        spec.target[2] + direction[2] * horizontal,
    ];
}
