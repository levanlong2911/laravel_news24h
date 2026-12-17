# 3D animation tool — step 1 inventory (2026-12-03)

Checked on the dev machine against the code of branch `moto-harley-davidson` and DB `test`. "Not verified" means the item exists in data or code but was not rendered here.

## Render environment

| Item | State |
|---|---|
| Export executor | `scripts/moto3d/export.mjs` drives headless Chrome over CDP; `Moto3DExportRunner` runs FFmpeg on the frames |
| Node | the executor needs Node 22 — **fixed 2026-12-03**: system Node upgraded 18.20.8 → 22.23.5 (official MSI, `C:\Program Files\nodejs`); `VIDEO_3D_NODE_BIN` left unset (config default `node`) |
| Chrome | `C:\Program Files\Google\Chrome\Application\chrome.exe` present; flags `--ignore-gpu-blocklist,--enable-unsafe-swiftshader` (software GL fallback allowed) |
| FFmpeg / ffprobe | `C:/tools/ffmpeg/bin/` (`.env`) |
| Output preset | one fixed preset `moto3d-9x16-1080p24-v1`: 1080×1920, 24 fps, libx264 CRF 18. 16:9 and 1:1 need new presets |
| Server | CentOS; GPU, Chrome and Node version **not checked** |
| Render timing baseline | 720p: ~60 ms/frame (Chrome default ANGLE, production flags), ~460 ms/frame forced SwiftShader; 6 model views + GLB in 4.5 s |

## 3D assets

| Asset | State |
|---|---|
| Motorcycle | procedural model from the approved design (`Moto3DProceduralTemplates` v14, model schema 1.1.0): shapes by part kind with the materials of the design and textures drawn by code; resembles the type of bike, not the picture |
| Characters | `characters/neutral_male(.motion).glb`, `neutral_female(.motion).glb` (asset catalog) — rig and clips not verified in a render |
| Props / furniture | Kenney furniture kit (CC0) and local mechanism props (tool cabinet, toolbox, chair, stool); `Moto3DPropCatalog` 26 props |
| Behaviours | `Moto3DBehaviorCatalog` 31 behaviours (walk_to, observe, carry_place, fasten, fit_part, mount_vehicle, ride_off, …) — definitions; runtime/render quality not verified |
| Environments | `Moto3DEnvironmentCatalog` 1.0.0 and 1.1.0, 7 templates (design_studio, workshop, fabrication, yard, road, generic_room, generic_open), 13 component types; sky only for yard/road |
| Environment versions | `Moto3DEnvironmentCatalog::released()` accepts exactly two releases (legacy and `EXTENDED_FILE`); a third needs code there |

## Materials and look

- The renderer reads colour, roughness and metalness of the manifest (`clayMaterial()`), with ACES tone mapping, shadows and a room environment map.
- The procedural builder gives each part one material: the first palette colour of its surfaces, else neutral `#92969B`; every variant is `#888888` "unfinished reference silhouette".
- In the current design **3 of 31 parts** carry a palette colour (`color_id`); the others describe their material only in words. A "design materials" look needs structured material data from the design step (AI schema and prompt revision).

## Camera

- Engine: `camera-rig.js` (15 function kinds, camera tracks, ease linear|smooth), checks `camera-check.js` (zone, occlusion, framing, speed, jerk), tolerances `Moto3DTolerances-1.0.0` camera entry.
- Shot cameras come from the shot plan of Phase 7 (`Moto3DShotDraft::MOVES`), checked and never re-aimed.
- **Done in this step:** the 16 presets — `resources/ai/camera/CameraShotCatalog-1.0.0.json`, compiler `public/assets/js/moto3d/camera-shots.js`, tests `tests/js/camera-shots.test.mjs` (`node --test "tests/js/*.test.mjs"`, 17 tests).

## Blocking before the next steps

1. Node 22 on the dev machine (and the version on the server) — needed for any export, preview baseline and the acceptance videos.
2. Storage decisions of step 2 (draft, scene, revision, custom preset tables; who may edit; concurrent edits).
