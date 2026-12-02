import * as THREE from '../../vendor/three/three.module.js';
import { MeshBVH, acceleratedRaycast } from '../../vendor/three-mesh-bvh/index.module.js';
const versions = new WeakMap();

/** Per-mesh acceleration: do not replace Three.js globally or apply a static BVH to a skinned/morphed body. */
export function prepareRaycast(root) {
    root.traverse((mesh) => {
        if (!mesh.isMesh || mesh.isSkinnedMesh || !mesh.geometry?.attributes.position || mesh.geometry.morphAttributes.position?.length) return;
        const geometry = mesh.geometry;
        if (!geometry.boundsTree) geometry.boundsTree = new MeshBVH(geometry, { maxLeafSize: 12 });
        else if (versions.get(geometry) !== geometry.attributes.position.version) geometry.boundsTree.refit();
        versions.set(geometry, geometry.attributes.position.version);
        mesh.raycast = acceleratedRaycast;
    });
    return root;
}

export function raycastScene(root, origin, target) {
    prepareRaycast(root);
    root.updateMatrixWorld(true);
    const direction = new THREE.Vector3(...target).sub(new THREE.Vector3(...origin));
    const ray = new THREE.Raycaster(new THREE.Vector3(...origin), direction.clone().normalize(), 0, direction.length());
    return ray.intersectObject(root, true).filter((hit) => {
        for (let node = hit.object; node; node = node.parent) if (!node.visible) return false;
        return true;
    });
}
