/**
 * Compiles a studio draft on the server, with the same code the editor previews with (public/assets/js/moto3d/studio-scenes.js).
 * App\Services\Video\Video3DStudioService runs it when a revision is saved, so the plans a render pins are made here, never
 * taken from the browser.
 *
 * Usage: node scripts/moto3d/studio-compile.mjs <job.json> <result.json>
 * job: {draft, model, model_id, model_sha256, project_id, catalogs: {environment, environment_sha256, camera, studio, studio_sha256, project}}
 * project: {environments, catalogs} — the approved environments of the project the scenes play in and the libraries they pin, by hash.
 * result: compileStudio() plus materials (resolveMaterials() for the look "design_materials") and compiler versions.
 * Exit 0 when the result is written (ok or not), 2 when the job cannot be read.
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { compileStudio, resolveMaterials, STUDIO_COMPILER_VERSION } from '../../public/assets/js/moto3d/studio-scenes.js';
import { subjectFromModel, CAMERA_SHOTS_VERSION } from '../../public/assets/js/moto3d/camera-shots.js';

const [jobFile, resultFile] = process.argv.slice(2);
let job;
try {
    job = JSON.parse(readFileSync(jobFile, 'utf8'));
} catch (error) {
    process.stderr.write(`studio-compile: cannot read the job: ${error.message}\n`);
    process.exit(2);
}
const c = job.catalogs;
const result = compileStudio(job.draft, {
    model: job.model, modelId: job.model_id, modelSha256: job.model_sha256, projectId: job.project_id,
    envCatalog: c.environment, envCatalogSha256: c.environment_sha256, cameraCatalog: c.camera, studio: c.studio, studioSha256: c.studio_sha256, tolerances: c.tolerances || null, project: c.project || null,
});
const subject = subjectFromModel(job.model, c.camera.subject_profiles.motorcycle, {});
const materials = job.draft && job.draft.look === 'design_materials' ? resolveMaterials(job.model, job.draft, c.studio, subject, "motorcycle", job.design_parts || null) : null;
if (materials) {
    for (const shot of result.shots) shot.studio.materials = materials.parts;
    if (materials.defaulted.length) result.notes.push({ scene: null, code: 'materials.default_by_kind', message: `Vật liệu theo bảng mặc định của loại part (giả định): ${materials.defaulted.join(', ')}.` });
    if (materials.missing.length) result.notes.push({ scene: null, code: 'materials.missing', message: `Chưa có dữ liệu vật liệu, giữ màu mô hình: ${materials.missing.join(', ')}.` });
}
writeFileSync(resultFile, JSON.stringify({ ...result, compiler: { studio: STUDIO_COMPILER_VERSION, camera: CAMERA_SHOTS_VERSION } }));
