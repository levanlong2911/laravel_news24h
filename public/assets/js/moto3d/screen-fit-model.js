import { buildMannequin, applyCharacterPose, rootMatrix, solveCharacter } from './character-rig.js';

/** A technical figure inside a vehicle-fit display; it adds no actor to the physical scene. */
export function buildScreenFitRider(manifest, height = 1.75) {
    const anchors = (manifest.parts || []).flatMap(part => part.anchors || []);
    const seat = anchors.find(anchor => anchor.kind === 'seat');
    const grips = anchors.filter(anchor => anchor.kind === 'grip');
    const left = grips.find(anchor => anchor.position?.[0] > 0);
    const right = grips.find(anchor => anchor.position?.[0] < 0);
    if (!seat || !left || !right) throw new Error('A vehicle-fit display needs the model seat and both grip anchors.');
    const rig = buildMannequin({ id: 'screen_fit_figure', height_m: height, hands: true });
    const ground = manifest.vehicle?.ground_y || 0;
    const footY = ground + rig.dims.ankle_height;
    const feet = { foot_l: [seat.position[0]+0.24,footY,seat.position[2]+0.24], foot_r: [seat.position[0]-0.24,footY,seat.position[2]+0.24] };
    const pose = solveCharacter({ dims: rig.dims, root: rootMatrix([seat.position[0],ground,seat.position[2]],0),
        targets: { pelvis: [seat.position[0],seat.position[1]+0.03,seat.position[2]], pitch_deg: 10,
            hand_l: [...left.position], hand_r: [...right.position], ...feet },
        options: { keepPelvis: true, feet: { foot_l: { locked: feet.foot_l, heading_deg: 0 }, foot_r: { locked: feet.foot_r, heading_deg: 0 } },
            palms: { hand_l: { position: left.position, point: 'palm' }, hand_r: { position: right.position, point: 'palm' } },
            grips: { hand_l: { grip: 'power', weight: 1 }, hand_r: { grip: 'power', weight: 1 } } } });
    applyCharacterPose(rig,pose);
    rig.root.userData = { technical_screen_figure: true };
    rig.root.updateMatrixWorld(true);
    return { root: rig.root, pose, feet, height,
        dispose() {
            const geometries = new Set(), materials = new Set();
            rig.root.traverse(node => {
                if (node.geometry) geometries.add(node.geometry);
                for (const material of Array.isArray(node.material) ? node.material : [node.material]) if (material) materials.add(material);
            });
            geometries.forEach(geometry => geometry.dispose());
            materials.forEach(material => material.dispose());
        } };
}
