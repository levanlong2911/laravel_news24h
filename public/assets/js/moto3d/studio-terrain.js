/** Shared terrain geometry/query data: preview, export and camera checks use the same triangles. No DOM/network. */
const cache = new WeakMap();
const clamp = (x) => Math.max(0, Math.min(1, x));
const smooth = (x) => { const t = clamp(x); return t * t * (3 - 2 * t); };

function roadDistance(x, z, spec) {
    const path = spec.road_path?.length >= 2 ? spec.road_path : [[0, 0, -160], [0, 0, 160]];
    let distance = Infinity;
    for (let i = 1; i < path.length; i++) {
        const a = path[i - 1], b = path[i], dx = b[0] - a[0], dz = b[2] - a[2], size = dx * dx + dz * dz;
        if (size < 1e-12) continue;
        let t = ((x - a[0]) * dx + (z - a[2]) * dz) / size;
        // The road renderer extends the first and last segments beyond the authored route.
        t = Math.max(i === 1 ? -Infinity : 0, Math.min(i === path.length - 1 ? Infinity : 1, t));
        distance = Math.min(distance, Math.hypot(x - a[0] - t * dx, z - a[2] - t * dz));
    }
    return distance;
}

export function terrainData(spec) {
    if (!spec?.terrain) return null;
    if (cache.has(spec)) return cache.get(spec);
    const radius = spec.terrain.radius_m;
    const divisions = spec.terrain.segments;
    const step = radius * 2 / divisions, width = divisions + 1;
    const positions = new Float32Array(width * width * 3);
    const indices = new Uint32Array(divisions * divisions * 6);
    const height = spec.terrain.height_m;
    for (let iz = 0; iz <= divisions; iz++) for (let ix = 0; ix <= divisions; ix++) {
        const x = -radius + ix * step, z = -radius + iz * step;
        const distance = roadDistance(x, z, spec);
        const blend = smooth((distance - spec.terrain.flat_half_width_m) / spec.terrain.blend_m);
        const hills = height * Math.max(0, 0.5 + 0.24 * Math.sin(x * 0.053) + 0.18 * Math.cos(z * 0.071) + 0.13 * Math.sin((x + z) * 0.103));
        positions.set([x, hills * blend - 0.003, z], (iz * width + ix) * 3);
    }
    let at = 0;
    for (let iz = 0; iz < divisions; iz++) for (let ix = 0; ix < divisions; ix++) {
        const a = iz * width + ix, b = a + 1, c = a + width, d = c + 1;
        indices.set([a, c, b, b, c, d], at); at += 6;
    }
    const result = { positions, indices, radius, divisions, width, step };
    cache.set(spec, result);
    return result;
}

/** Exact barycentric height of the rendered cell (not a separate noise approximation). */
export function terrainHeightAt(spec, x, z) {
    const data = terrainData(spec);
    if (!data || Math.abs(x) > data.radius || Math.abs(z) > data.radius) return -0.003;
    const gx = (x + data.radius) / data.step, gz = (z + data.radius) / data.step;
    const ix = Math.min(data.divisions - 1, Math.floor(gx)), iz = Math.min(data.divisions - 1, Math.floor(gz));
    const u = gx - ix, v = gz - iz, a = iz * data.width + ix;
    const h = (index) => data.positions[index * 3 + 1];
    return u + v <= 1 ? h(a) + (h(a + 1) - h(a)) * u + (h(a + data.width) - h(a)) * v
        : h(a + data.width + 1) + (h(a + data.width) - h(a + data.width + 1)) * (1 - u) + (h(a + 1) - h(a + data.width + 1)) * (1 - v);
}

/** Ray height minus terrain height is linear within each triangle: check every grid/diagonal crossing. */
export function terrainBlocksRay(spec, from, to) {
    const data = terrainData(spec);
    if (!data) return false;
    const delta = to.map((v, axis) => v - from[axis]);
    const cuts = [0, 0.999];
    for (const axis of [0, 2]) if (Math.abs(delta[axis]) > 1e-12) {
        for (let i = 0; i <= data.divisions; i++) {
            const t = (-data.radius + i * data.step - from[axis]) / delta[axis];
            if (t > 0 && t < 0.999) cuts.push(t);
        }
    }
    cuts.sort((a, b) => a - b);
    const diagonal = [];
    const slope = (delta[0] + delta[2]) / data.step;
    if (Math.abs(slope) > 1e-12) for (let i = 1; i < cuts.length; i++) {
        const mid = (cuts[i - 1] + cuts[i]) / 2;
        const ix = Math.floor((from[0] + delta[0] * mid + data.radius) / data.step);
        const iz = Math.floor((from[2] + delta[2] * mid + data.radius) / data.step);
        if (ix < 0 || iz < 0 || ix >= data.divisions || iz >= data.divisions) continue;
        const start = (from[0] + from[2] + data.radius * 2) / data.step - ix - iz;
        const t = (1 - start) / slope;
        if (t > cuts[i - 1] && t < cuts[i]) diagonal.push(t);
    }
    return [...cuts, ...diagonal].some((t) => {
        const height = terrainHeightAt(spec, from[0] + delta[0] * t, from[2] + delta[2] * t);
        // The core floor check owns the level driving surface. Do not label contact-level extent points as hill occlusion.
        return height > 0.01 && from[1] + delta[1] * t < height - 0.01;
    });
}
