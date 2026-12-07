/** One layout for rendered city meshes and compiler collision/occlusion boxes. */
export function cityLayout(spec) {
    const half = spec.road_width_m / 2;
    const sidewalks = [], blocks = [], signs = [], lamps = [];
    const colors = ['#ff3fa4', '#35d6ff', '#ffd23f', '#7cff6b'];
    for (const side of [-1, 1]) {
        sidewalks.push({ position: [side * (half + 2), 0.075, 0], size: [4, 0.15, 120] });
        for (let row = 0; row < spec.block_rows; row++) for (let k = -6; k <= 6; k++) {
            const key = k * 7 + row * 3 + (side > 0 ? 5 : 0);
            const height = 9 + ((key % 5 + 5) % 5) * 4;
            blocks.push({ position: [side * (half + 8 + row * 10), height / 2, k * 9.2], size: [8, height, 8.6] });
            if (row === 0 && k % 2 === 0) signs.push({ position: [side * (half + 3.9), 3.6, k * 9.2], size: [0.15, 0.7, 3], color: colors[(k + 6 + (side > 0 ? 1 : 0)) % colors.length] });
        }
        for (let k = -5; k <= 5; k++) lamps.push({ position: [side * (half + 0.6), 2.5, k * 11 + 5], side });
    }
    return { sidewalks, blocks, signs, lamps };
}
