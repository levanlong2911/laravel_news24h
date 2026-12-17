# 3D animation studio ("Dựng video 3D")

The block "Dựng video 3D" of the screen "Tham chiếu 3D" lets a person build a multi-scene 3D video and export it as MP4. Each scene sets a set (kit), lights, the vehicle (standing or running a route), people and their actions, one of 16 camera presets, and a look.

It runs on the existing moto3d engine. Preview and export use the same `stateAt`, the same capture page (sequence mode), the same export executor and the same FFmpeg encoding as the other 3D renders.

Current local studio release: `StudioSceneCatalog-1.10.0.json` (behavior catalog 1.5.0, execution 1.7.0, holds 1.1.0; see "Refined holds"). 1.8.0 draws the chosen person with the textured 1.2.0 people (see "Textured people"); 1.9.0 (pushed in 7d01e63) takes, carries, sets down and holds every catalog prop at its own fitted hold (behavior catalog 1.4.0, execution 1.6.0; see "Fitted holds") and stays as released. 1.7.0 bound tracking/follow cameras to the selected moving character or vehicle; execution 1.6.0 keeps the bounded hex-key strokes and hand orientations of 1.5.0. Camera catalog 1.2.0 adds an authored overhead image orientation and keeps all 16 preset defaults unchanged from 1.1.0. Direct behavior callers retain the original 1.0.0 default; the standalone studio-behavior helper retains 1.2.0, while new application studio snapshots select the pin in their studio catalog. These are local runtime releases, not publication of an AI prompt/schema revision.

The feature is off by default. Turn it on with `VIDEO_3D_STUDIO_ENABLED=true`. While it is off, every route of the block answers 404 and the motion-reference flows are unchanged.

Current user constraint: do not call real APIs. Continue with fixtures, mocks and internal tests only. Live provider generation/publication and any acceptance requiring a real service remain unverified. Browser results recorded below preceded this constraint and used loopback HTTP into the isolated test fixture kernel; no provider generation was invoked.

## Flow

The person edits a draft and then saves it with "Lưu bản nháp". The draft is stored as `studio-draft` JSON in `video_3d_studios`, and each save checks `draft_version`.

"Lưu phiên bản" compiles the draft on the server and freezes it:
- `scripts/moto3d/studio-compile.mjs` runs `studio-scenes.js`, the same code the preview uses.
- Each scene becomes a `Moto3DShotPlan@1.0.0` that has passed `inputProblems` and `planErrors`, the people / camera check, and the camera checks.
- The draft, the plans, the 3D model and the hashes of the catalogs are stored in `video_3d_studio_revisions`. A revision is never changed afterwards.

"Render MP4" creates a row in `video_3d_studio_renders` and runs it in the background:
- The background process is `php artisan video:3d-studio-render {render}`, started through `Moto3DProcessLauncher`.
- Headless Chrome opens the signed capture page `video-projects.3d-studio-capture` in sequence mode.
- `Moto3DExportRunner::capture()` and then `encode()` produce the MP4 on the `video_artifacts` disk, with its sha256.

## Files

| Part | File |
|---|---|
| 16 camera presets, tempos, shot sizes, subject profile (motorcycle), sequences | `resources/ai/camera/CameraShotCatalog-1.2.0.json` (new snapshots), `1.0.0` / `1.1.0` retained for old snapshots |
| Preset compiler (camera functions / tracks + checks) | `public/assets/js/moto3d/camera-shots.js` |
| Kits (6), light sets (6), looks, materials, outputs, actions | `resources/ai/studio/StudioSceneCatalog-1.0.0.json` |
| Scene compiler (draft → plans, final_state from the engine, people / camera check) | `public/assets/js/moto3d/studio-scenes.js` |
| Backdrops, sky, fog, design materials, toon | `public/assets/js/moto3d/studio-look.js` (hooked in `stage.js`, `capture.js`, `preview-player.js`) |
| Server compile, local render | `scripts/moto3d/studio-compile.mjs`, `scripts/moto3d/studio-render.mjs` |
| Storage | migration `2026_12_03_100000_create_video_3d_studio_tables`, models `Video3DStudio*` |
| Service, controller, command | `Video3DStudioService`, `Video3DStudioController`, `Video3DStudioRender` (artisan) |
| Editor UI | `resources/views/video-projects/partials/moto-3d-studio-panel.blade.php`, `public/assets/js/video-3d-studio.js` |
| Tests | `tests/js/*.test.mjs` (`node --test "tests/js/*.test.mjs"`, 25), `tests/Feature/Video3DStudioTest.php` (8), `tests/Unit/Moto3DProceduralTemplatesTest.php` (17) |

## Acceptance videos (DB `test`, project a326e4aa, 1280×720, 24 fps)

| Video | Content | Render |
|---|---|---|
| A, product showcase | studio, design materials: whole bike → front wheel and brake → engine → body → tail → top down | 684 frames, 41.7 s |
| B, moving vehicle | mountain road, golden hour: start → side tracking → follow → slow to a stop → hero at rest | 552 frames, 30 s |
| C, person interacting | workshop, toon: walks in → observes → points at the engine → crouches at the front wheel | 336 frames, 15.8 s |

The files are under `storage/app/video-artifacts/studio/<studio>/<render>.mp4`. They also show in the block, where they can be played and downloaded.

Two real defects were found by looking at the frames, not by the tests:
- A person standing between the camera and the bike. The compiler now checks this (`camera.obstructed`, at most 25 % hidden, from Moto3DTolerances).
- Bike framing that was too loose. Shot sizes were raised; the vertical arc now uses a fitted distance per elevation.

## Appendix (the six points of the final spec)

1. **3D assets**
   - The motorcycle is the procedural model. A revision pins the model in use, or a procedural preview built from the approved design; the pin says which.
   - New revisions pin the selected neutral male/female GLB records, bindings and file hashes per scene. Preview loads the same pins as export. Recompiling a revision for a different output preserves its saved assets; older revisions without asset pins keep their original mannequin rendering. Missing or changed pinned files fail validation instead of silently falling back.
   - Props are the components of the environment catalog.
   - Studio catalog 1.1.0 adds rolling mountain terrain and planar wet-road reflections. The drivable corridor stays level; vehicle motion does not follow slopes. Geometry remains basic. The sunset kit uses the desert option from the proposal; a seaside alternative is not implemented.
2. **Storage**
   - Four tables.
   - Drafts are saved over their version; a mismatch answers 409.
   - Revisions cannot be changed.
   - Custom camera shots belong to the person who saved them.
   - Rights use the existing project policy (`OwnedProjectController`).
3. **Data contract**
   - Space: three.js world, metres, +Y up, vehicle front +Z, azimuth from the front.
   - Time: milliseconds.
   - Objects are referenced as `vehicle`, `part:Pxx`, `character:CHxx`.
   - Each revision pins the camera catalog, the studio catalog, the environment catalog 1.1.0 and the model by sha256.
4. **Render environment**
   - The executor needs Node 22: on this machine the system Node was upgraded from 18.20.8 to 22.23.5 (`VIDEO_3D_NODE_BIN` left unset). Node 18 failed with "WebSocket is not defined". On Node 22, `node --test` takes files or globs, not a directory.
   - Speed: about 60 ms per 720p frame with Chrome's default ANGLE, and about 460 ms per frame with forced SwiftShader.
   - The server (CentOS: GPU, Chrome, Node) has not been checked.
5. **Job lifecycle**
   - Statuses: queued → running → succeeded / failed / cancelled.
   - Progress is written every 1.5 s.
   - Cancel stops capture or encode within a second and leaves no file.
   - A request with the same revision, output and scope returns the live render; a failed or cancelled one becomes attempt n+1.
   - The work directory is deleted in every case.
6. **Visual acceptance**
   - Videos A, B and C above. They show the current limits: a rough procedural bike and plain mannequins.
   - Toon makes the rough shapes look intentional. A real-looking result needs a real model (glTF), which is outside this build.

## Completion status: incomplete

The earlier claim that the entire final specification was complete was incorrect. These items remain required:

- Interactions on arbitrary body/vehicle proportions. Every catalog prop is now taken, carried, set down (low, table and high supports) and held at its fitted hold by both 1.2.0 people with each hand (and two hands where the prop has a two-hand hold), and the deformed hand mesh is gated on every frame (see "Fitted holds"); the fits are measured at 1.75 m and prop scale 1 (a scaled prop is compiled with a warning). Other heights and mount/ride proportions remain unverified. The textured 1.2.0 people replace the plain ones for new revisions (see "Textured people").
- Complete browser/server acceptance. The offline browser proof below now covers skin loading, seeking and switching scenes, revision opening/saving, render selections/progress, cancellation/retry and conflict messages. Its application transport is mocked under the user's no-real-API constraint; it does not certify production authentication, dispatch or server deployment.
- Extend visual acceptance to other subjects and camera/environment combinations beyond the motorcycle preset matrix and six-kit fixture below, and verify the target server render environment.

Character asset wiring has unit/service coverage (`Video3DStudioAssetsTest`, `Video3DStudioTest`) and local browser/export fixture proofs below. Neutral-asset visual polish and acceptance on arbitrary geometry remain open. This does not certify every interaction below.

Material scope clarified by the user on 2026-12-04: studio materials come from the local material library and code. Publishing an AI material schema/prompt or accepting a provider-generated design is not required for this studio workflow. The editor selects a catalog material and optional colour per part/kind/focus; the compiler applies these assignments or the catalog's kind defaults, retaining model palette colours and unfinished-state materials. Reading already-stored structured surface IDs remains optional compatibility. The earlier AI-material draft is historical preparation, not a remaining prerequisite. The complete prompt and manifest created while following that unnecessary path were removed; no published prompt, schema or release was changed.

Browser proof: `studio-browser-proof.mjs` mounted the production panel/module in headless Chrome and forwarded loopback requests to Laravel's kernel in `studio-browser-bridge.php`. The fixture authenticates a test owner, checks the test DB differs from the application DB, blocks stray Laravel HTTP requests, and rolls back all fixture/API writes on exit. The passed run covered editing an interaction, saving a draft/revision, reloading it, loading GLB preview and seeking to 16 seconds; its report confirms fixture rollback. It found and fixed the production prop catalog map/list mismatch. This proof does not cover login, real-provider calls, render-worker dispatch, or the newly added old-revision opening button. Do not run it against a live API/service under the current user constraint.

Saved revision contents can be opened into an unsaved draft from the revision selector. The stored revision and current saved draft are unchanged until the user explicitly saves; the UI states that subsequent preview uses current model/catalogs and saving creates a new revision. Service coverage verifies original contents and studio isolation. The offline browser proof verifies this button and checks that editing the opened draft does not mutate cached frozen contents.

Offline vehicle/tool acceptance added after the no-real-API constraint: `Moto3DStudioVehicleTest` compiles a six-second mount with the model's seat, two grips and two pegs and checks four core contacts and the seated end pose. It also checks mount followed by ride-off with a tracking camera, generated vehicle movement, and the full existing runtime checks. `Moto3DStudioToolTest` checks a catalog hex key used at a tabletop contact, with tool-tip constraints, attachment and hand actions. These are numerical/runtime fixture proofs, not rendered visual acceptance, not proof of every tool/vehicle geometry, and not proof of ride-in/stop chaining. Five tests / 35 assertions passed.

The interaction editor now offers authored model anchors as canonical `point:Pnn_name` records. Importing a point copies its actual model coordinates; imported coordinates are shown read-only. The server rejects stale/tampered canonical coordinates instead of silently treating an arbitrary location as the model contact. Camera tracking/follow can now accompany behavior-driven motion, and an optional `look_offset` preserves the opening frame when the subject is a group whose centre differs from the vehicle centre. Existing tracking/follow documents without that offset retain their behavior. Camera regression coverage checks opening position/look and target translation for both presets.

Ride/stop continuation: studio scene vehicle positions denote their start. The legacy ride-in behavior solves backwards from a stop position. The studio adapter uses that behavior compiler's own displacement to derive an omitted stop from the previous executed vehicle position, then compiles/checks the concrete result normally. Each derived stop is stored in the execution and reported in compilation notes. An explicit stop that would cause a position jump is refused; a compatible explicit stop gives the same motion tracks as the derived one. Vehicle tests cover every generated position key for forward continuity.

Mixed actions: simple walk/observe/wait/turn normalize to the existing library when a scene has execution. Walk keeps its authored destination and time interval; observation derives stand parameters from the preceding executed root so it stays at the current position; wait/turn use zero-displacement `walk_to` bindings with kept/explicit heading. Point/tap/crouch now normalize to `present_subject` in the opt-in studio behavior release 1.1.0. Tap requires an explicit `contact_point`; a subject centre is not substituted for contact. The reach solver may choose a crouch to touch a low point, while the binding retains its tap intent and contact constraint. The original manual actions remain in the saved draft, with source pointers preserved in generated bindings. Root tracks are generated once by the behavior compiler. Source times stay fixed and library speed/duration limits still apply. The timeline shows both action lists. Legacy scenes without execution keep their existing path; selecting an explicit tap point opts that scene into execution.

Validation after this integration: 16 unit tests for studio interactions/vehicle/tool/assets/materials and 15 studio service feature tests passed. These ran in-process or against local fixture compilers; no real API was called. New mixed-action UI behavior has not been rerun through browser acceptance under the current constraint.

Local vehicle render: `php scripts/moto3d/proof-studio-characters.php --vehicle` prepares the shared `StudioVehicleFixture::rideAndStop()` without API calls or database writes. The static loopback capture script exported a 16-second / 384-frame / 720p24 MP4. First visual inspection caught a body-turn defect at the 360°/0° heading boundary while mounting. The evaluator now blends heading by the shortest turn, with an offline regression test covering the full transition. The second export is `storage/app/exports/studio-vehicle-proof/render-heading-fixed/video.mp4`; frames 80, 180 and 360 were inspected, and its data/executable/render checks pass. The skin and mounting movement remain basic; this one fixture does not certify arbitrary body/vehicle proportions or all intermediate grip/skin-contact accuracy. No AI or live application API was called for these exports.

Character export proof (2026-12-03): `php scripts/moto3d/proof-studio-characters.php` prepares two scenes without project/database writes. Render with `node scripts/moto3d/studio-render.mjs storage/app/exports/studio-character-proof/input.json storage/app/exports/studio-character-proof/render --angle=d3d11`. The local run exported 192 frames at 1280×720 / 24 fps and encoded `video.mp4`; frames 50 and 150 were inspected and show the male/female GLB skins. This proves sequence asset loading, not interactive editor acceptance or prop interaction. The neutral assets remain basic (plain clothing, no hair); the male shirt has visible surface artifacts, so visual polish remains open. Tests: 9 studio feature tests / 46 assertions and 2 asset tests / 9 assertions passed.

## Interaction implementation and remaining acceptance

The new **Tương tác và đạo cụ cầm được** section edits catalog props, parent frames, positions, support/grip points, actor, time interval, behavior roles and typed parameters. It offers walk-to, observe, receive, carry-place, mount, ride-off, ride-in-stop and fasten through the existing behavior library. Times cannot overlap another action of that actor. Wrong parameters/references and failed runtime checks block revision creation. Studio Snn IDs map to SCnn_SH01 for the execution contract; procedural model snapshots get a deterministic runtime UUID from their model hash. The editor scene ID remains unchanged.

The revision snapshots behavior/prop/tolerance documents along with asset pins. Output recompilation uses those snapshots and refuses a changed execution library rather than silently compiling old actions with different behavior. Preserving execution across future engine/library upgrades still requires versioned compiler support.

Behavior release 1.1.0 adds `present_subject` and preserves all 31 entries from 1.0.0. The current studio default is 1.2.0, which additionally versions fastening motion as described below; ordinary behavior callers still default to 1.0.0. The compiler, PHP execution checks and Node runtime resolve the pinned known release. Output recompilation accepts 1.0.0, 1.1.0 and 1.2.0 and refuses unknown/changed library data. These are local runtime releases, not AI prompt publication. `scripts/moto3d/build-studio-behavior-catalog.php` builds the presentation release; `build-tool-motion-contract.php` builds the tool-motion release offline.

Presentation render proof: `php scripts/moto3d/proof-studio-characters.php --presentation` prepares a database-free 18-second fixture: point → crouch → walk → touch the model's left grip → mount. `studio-render.mjs` exported 432 frames at 720p24 to `storage/app/exports/studio-presentation-proof/render-scoped/video.mp4`. The first export revealed wrist interpolation leaking across intervening actions. Presentation actors now apply effector tracks only in the binding that writes them; crouch uses the rig's own hand pose and point/tap drive only the chosen hand. Actors without presentation retain their previous evaluation. Frames 110, 180 and 255 of the corrected export were inspected, and data/executable/render checks pass. Contacts certify the engine's wrist convention, not individual rendered fingertips. The high camera angle serves this fixture's visibility check; it is not acceptance of presentation aesthetics, arbitrary geometry or the browser UI. No real application or provider API was called.

Latest offline verification: 40 PHP tests / 663 assertions (studio service, interaction, vehicle, tool, presentation, asset and material contracts) and 35 JavaScript tests passed. These include a reachable touch, rejection of a missing/unreachable contact, the mixed five-action timeline, preservation of all legacy behavior entries and motion, old/new pinned output recompilation, and regression coverage for effector leakage through crouch/walk. The subsequent offline browser proof below covers the new gesture/point fields and editor lifecycle. The overall final specification remains incomplete as listed above.

## Offline editor browser proof (no real APIs)

Run `php scripts/moto3d/studio-ui-fixture.php`, then `node scripts/moto3d/studio-ui-offline-proof.mjs`. The PHP preparer reads local catalogs/model/assets, compiles the authored fixture, and renders the actual Blade panel without creating application records. The browser loads the production editor and preview engine. `studio-ui-mock.mjs` intercepts every application fetch into an in-memory store; the loopback server accepts only static GET files. Chrome request interception is enabled before navigation and allows only this local origin. A separate host-resolver restriction blocks external names. This also blocks antivirus-injected scripts without changing antivirus or operating-system settings.

The eight passed flows cover:
- typed gesture/contact fields and explicit draft save;
- old revision scope from that revision's own scene list, an interrupted revision read and retry, and opening/editing frozen contents as an unsaved copy;
- real male/female GLB preview, seeking/playing, switching between 18-second and 4-second scenes with a reset scrubber/play state;
- saving a custom preset without replacing the mounted canvas;
- changing output/scope, then receiving mocked render progress while preserving those selections and the same canvas;
- cancellation, attempts 2/3 after cancellation/failure, and showing the failure reason;
- a 409 save conflict that preserves the unsaved title;
- saving a revision with the explicit draft version and reopening the new revision.

This proof reproduced a real scope bug before the fix: render scope used the current draft instead of the selected immutable revision. The editor now reads/caches that revision under its studio boundary, copies its draft when opening it, and offers retry when the scene list cannot load. Render choices are independent editor state, and polling replaces only the render panel. Other redraws reuse the live preview host; discarded previews are destroyed, and mount generations prevent stale asynchronous GLB mounts. Scene changes reset the duration, time and play state.

Artifacts: `storage/app/exports/studio-ui-offline-proof/report.json`, `editor.png`, `preview-male.png`, `preview-female.png`. The final run recorded 25 mocked application operations and 59 static requests, no application request reaching HTTP, and one external antivirus-script attempt blocked before transport. Both preview screenshots were inspected. This is browser UI/engine evidence with mocked responses; compilation, storage isolation and real render-file output have their separate PHP/local-render proofs. It does not claim production API/server acceptance. The overall final specification remains incomplete.

## Portrait camera composition (catalog 1.1.0)

New studio snapshots use camera catalog 1.1.0. It keeps the 16 preset IDs and the landscape motion of each preset. Portrait defaults change the establishing view, hero view and crane-to-top. The hero retains a three-quarter azimuth (30 degrees) with a higher elevation (35 degrees). The crane starts at a rear three-quarter angle (145 degrees) and turns smoothly toward 180 degrees as it rises, ending with the vehicle's length along the vertical frame. The showcase uses these output defaults instead of forcing its former side-on crane angle. Explicit camera parameters override suggestions. The editor shows the defaults for the selected output and retains typed angles when the output changes.

The 1.0.0 file stays intact. Recompiling an old revision uses its frozen camera document, including its former angles. PHP service coverage verifies old/new portrait output recompilation, and JavaScript tests compare the unchanged landscape cameras/tracks, authored angle overrides, framing and speed/acceleration gates. A large subject still needs enough time for a long camera move; a 30-metre building's crane fails at six seconds and passes at 60 seconds without raising speed limits.

`node scripts/moto3d/proof-camera-portrait.mjs` prepares local fixture inputs and projected-box measurements in `storage/app/exports/studio-portrait-proof`. Render `comparison.json` with `studio-render.mjs` for four old/new stills and `input.json` for the full six-shot showcase. The verified final outputs are `comparison-final/` and `render-final/video.mp4`: 1080×1920, 24 fps, 708 frames / 29.5 seconds. Data/executable gates pass. This non-execution showcase has zero subject-mask measurements in the performance report; do not present that empty layer as pixel-level visual acceptance. Opening/top comparison frames and the front-wheel, engine, body and tail frames were visually inspected. The procedural model remains rough.

The projected subject box at the hero opening grows from about 25.4% to 43.5% of frame height; the crane endpoint grows from 19.3% to 81.8%. These are geometry-box measurements, not silhouette pixel coverage. The direct establishing preset grows from about 21.7% to 37.6%. The new `azimuth_to_deg` of an arc is interpreted only when the selected preset's release defines that parameter, so old documents do not acquire new motion from formerly unused fields.

The local renderer now invokes the export executor with `--local-origin-only`. It requires a loopback capture URL, intercepts requests before navigation, allows only that origin plus embedded data/blob resources, and writes `network-policy.json` for blocked external attempts. Host-name resolution is also limited for the local Chrome process. Ordinary application exports keep their prior behavior unless this optional flag is supplied. The accepted comparison/full exports blocked the machine's injected antivirus script and used no real application/provider API.

Current verification after the camera update: 41 JavaScript tests, 41 PHP tests / 670 assertions, and eight offline browser flows passed. The browser flows now also check portrait parameter hints and preservation of a typed angle when changing output. Overall completion remains unproven for the remaining items above.

## All 16 camera presets: motorcycle capture matrix

`node scripts/moto3d/proof-camera-library.mjs` prepares 48 fully compiled scene cases: all 16 preset IDs in landscape, portrait and square. Each output gets its own frozen input/draft under `storage/app/exports/studio-camera-library-proof/`; `index.json` maps preset IDs to exact frame ranges and beginning/middle/end samples. The two tracking presets use a moving motorcycle on an authored outdoor path. Other presets use the studio. Materials resolve through the production adapter.

Each case must pass the actual studio plan checks before capture. Durations extend only for camera speed/acceleration/jerk failures and stay within 60 seconds; no tolerance changes. This fixture exposed a square engine detail slide where the default view let the transmission cover 29% of the required engine (limit 25%). That one scene explicitly uses an 80-degree azimuth and passes the same checks. The override is visible in its draft and index; the catalog and user's saved camera parameters are unchanged. This does not prove the unmodified default works for every model/output.

For example, run `node scripts/moto3d/studio-render.mjs storage/app/exports/studio-camera-library-proof/16x9_720p24.json storage/app/exports/studio-camera-library-proof/landscape --angle=d3d11 --verify-seek=keyframes`. Substitute the corresponding input and directory for other outputs. The verified matrix has:

| Output directory | Size / fps | Frames / duration | Reverse and shuffled samples |
|---|---|---|---|
| `landscape` | 1280×720 / 24 | 2076 / 86.5 s | 54/54 identical in each order |
| `portrait` | 1080×1920 / 24 | 2172 / 90.5 s | 55/55 identical in each order |
| `square` | 1080×1080 / 24 | 2076 / 86.5 s | 54/54 identical in each order |

`php scripts/moto3d/camera-proof-contact-sheets.php landscape` (or `portrait` / `square`) creates four contact sheets per output from actual captured PNGs, three samples per preset. All 12 sheets were inspected (144 sampled images). FFprobe confirms frame counts, sizes, rates and durations for all three MP4s. Data/executable checks pass for all 48 shots. Reveal/scan/slide shots deliberately crop parts of the whole vehicle during their moves according to the preset's composition contract; detail shots require the engine region. Some wide views remain loose and the model is rough. This checks movement/framing on this motorcycle, not art approval or rendered acceptance for arbitrary products, buildings or character bounds. The non-execution reports have zero subject-mask measurements; do not claim pixel-coverage acceptance. Captures use the local-origin network guard without real application/provider API calls.

Local Video C proof: `php scripts/moto3d/proof-studio-characters.php --interaction`, then `node scripts/moto3d/studio-render.mjs storage/app/exports/studio-interaction-proof/input.json storage/app/exports/studio-interaction-proof/render --angle=d3d11`. It uses the committed `tests/Feature/fixtures/studio-interaction.json`, without database writes. The run exported 504 frames / 21 seconds at 1280×720, 24 fps, and encoded MP4. Render checks measured 113 frames with no reported errors. Frames 300, 400 and 490 were visually inspected for reach/hold/place. This is a small tabletop transfer, not proof of long carry paths or vehicle interactions. Character/Toon visual polish and browser editor acceptance remain open.

Validation after integration: 28 JavaScript tests and 10 studio service feature tests (51 assertions) passed. The adapter test independently reconstructs the workshop interaction theme and passes the engine runtime checks, preserving its camera and environment.

Further validation: 29 JavaScript tests pass after fixing per-surface colour and region-index preservation. Two material-contract tests pass (9 assertions). Render requests now use the revision's pinned output catalog, serialize first-attempt creation by locking the studio row, and finish as failed when compilation throws or the background launcher refuses to start. Two targeted feature tests pass (8 assertions), including retry after compilation failure.

Abandoned-worker recovery: `video:3d-studio-recover --older-than=600` checks up to 50 old queued/running/cancelled attempts. It must acquire the same OS lock held throughout output compilation or rendering before changing a row or cleaning its partial files. Live workers are skipped regardless of their frame speed. Abandoned attempts become failed and can be retried as the next attempt; cancelled attempts retain their status and get a cleanup marker. The command is scheduled every minute when the studio feature is enabled. Lock files remain intentionally to avoid inode races. This is for the current single-host renderer or a filesystem with shared OS-lock semantics; it is not a distributed worker lease. Service tests cover held-lock exclusion, release/recovery, cleanup and retry. Server scheduler verification remains open.

Killed-process proof (2026-12-04): `php vendor/bin/phpunit tests/Feature/Video3DStudioProcessRecoveryTest.php` launches a separate PHP process through the actual studio `run()` orchestration. Its capture runner writes local fixture files and waits, without requesting the capture URL. The parent confirms the process is live, artificially ages its row, and verifies recovery skips it. It then force-stops that owned process, confirms partial files remain, recovers the abandoned attempt, verifies work/output deletion, and renders attempt 2 successfully through another process with fixture PNGs and real FFmpeg. The automatic run passed 19 assertions in 4.3 seconds outside the Windows sandbox; the sandbox could not reliably terminate the subprocess. Both processes enforce an isolated test database, outbound Laravel HTTP is blocked, and fixture records are removed in finally. This proves worker-lock release and lifecycle recovery on this machine. It does not certify killing Chrome/FFmpeg descendants mid-export or the server's scheduler/filesystem behavior.

## Environment release 1.1.0: local proof

Studio catalog 1.1.0 introduced the terrain/reflection options; the current 1.2.0 default includes those options plus postprocessing. Earlier documents remain intact, and output recompilation reads each revision's frozen catalog. Service coverage compares old/new mountain and night-street snapshots after a portrait output change: only the newer releases receive terrain and reflections.

The mountain kit draws a deterministic triangle grid with rolling hills around the level road corridor. Height, camera intersection and terrain occlusion checks query those same triangles. Checks also evaluate behavior-generated vehicle and character motion, both in the PHP-to-Node runtime gate and when creating a preview/capture stage. The checker samples at 12 Hz; it is not continuous collision detection or vehicle suspension physics. A regression fixture starts a vehicle on the road and verifies rejection after its ride behavior drives into a hill.

Night street uses an independently clipped mirror camera and a 512-pixel reflection target. Reflection blur, viewing angle and fixed spatial variation soften the wet road; no external textures, temporal accumulation or downloads are involved. Reflection rendering skips subject-mask and override-material passes. Real frame inspection caught a global clipping-state leak that hid the main vehicle; clipping now changes only the mirror projection. Version 2 city layout shares building, sidewalk, sign and lamp dimensions with the obstruction checker; building heights stay positive and lamps are no longer duplicated at the same position. Old catalog layouts retain their former rendering.

Prepare with `node scripts/moto3d/proof-studio-environments.mjs`, then render `storage/app/exports/studio-environment-proof/input.json` using `studio-render.mjs` with `--angle=d3d11 --verify-seek=keyframes`. The accepted export is `storage/app/exports/studio-environment-proof/render/video.mp4`: six kits, 1280×720, 24 fps, 672 frames / 28 seconds. Frames 50, 150, 240, 350, 480 and 620 were visually inspected. Reverse and shuffled seek checks each matched all 35 selected frames. Data/executable checks pass; the performance report contains zero subject-mask measurements, so this is not pixel-coverage acceptance. Mountain scenery and the procedural motorcycle remain visually basic, and the night road remains noticeably glossy.

The local renderer blocked the machine's injected antivirus script before transport. No real application/provider API was called. Verification after this environment update: 48 JavaScript tests and 43 PHP tests / 680 assertions passed. These fixtures do not certify server deployment or every camera/environment combination. The complete final specification remains incomplete.

## Legacy simple-action menu

- The old simple-action menu still refuses `grasp`, `carry`, `place`, `mount`, `ride` and `use_tool`. Use the structured interaction section for these operations; it supplies the required roles/resources/points and compiles execution. Do not turn on these legacy entries without translating their data into the same contract.

Scene transitions currently use cuts; seamless transitions were optional and audio was explicitly excluded. Bloom/vignette are implemented in the opt-in studio release below.

## Bloom/vignette: studio catalog 1.2.0

New studio revisions pin `StudioSceneCatalog-1.2.0.json`. Its `looks.*.postprocess` defaults enable bloom and vignette for Design materials and Toon and disable both for Reference. The editor's **Hậu kỳ: quầng sáng và tối viền** panel supplies typed controls and a **Theo kiểu hình** reset. Changes require Preview to refresh the image and an explicit draft/revision save to persist. Its expanded panel stays open when fields redraw. Authored overrides live in `draft.postprocess`, merge with the frozen look defaults, and travel beside each compiled plan in `shot.studio.postprocess`.

| Setting | Default | Accepted range |
|---|---|---|
| Bloom strength | 0.2 | 0–2 |
| Bright-region threshold (linear HDR) | 1.2 | 0–10 |
| Blur radius multiplier | 2 | 0.5–6 |
| Vignette strength | 0.18 | 0–0.8 |

Both effects also have an explicit Boolean enable flag. Nonfinite values, unknown fields, wrong types and out-of-range values block compilation. Catalogs 1.0.0/1.1.0 define no postprocess capability, so their existing revisions get no new effect fields. Output recompilation preserves a new revision's authored values; service tests compare this with a frozen 1.1.0 fixture. Material IDs and the separately prepared AI material contract are unchanged.

`FramePipeline` reads the validated effects from the stage scene in both preview and capture. The composer order is scene → optional existing DOF → bloom/vignette → one OutputPass (tone mapping and colour conversion). Bloom extracts bright HDR pixels and applies separable blur at three spatial resolutions. Vignette uses aspect-aware distance from the image centre. The filter has no clock, previous-frame texture or accumulation; each target is overwritten each draw. Resize and disposal free the owned targets/materials. Subject-mask checks use their existing direct renderer path, without the lens effects. Frames with both effects off and no DOF retain the original direct render path.

Offline verification:

- `node scripts/moto3d/proof-studio-effects.mjs` prepares `storage/app/exports/studio-effects-proof/input.json`: five still variants (off, bloom, vignette, both, both with an explicitly authored existing DOF camera). Render with the local `studio-render.mjs` to `render/`, using `--angle=d3d11 --verify-seek=keyframes`. All five images were inspected, and reverse/shuffled comparisons each matched 5/5. This diagnostic uses stronger values (0.5 bloom, 0.4 vignette) to make the differences visible.
- `php scripts/moto3d/check-studio-effects.php` measures the actual PNGs. Its passed `pixel-check.json` reports 13,889 initially dark pixels around the fixture headlight brightened by more than five 8-bit levels; 96.8% of sampled centre pixels stay within two levels with vignette only; mean corner brightness falls by 15.2 levels. The centre tolerance allows edge differences from the composer resolve. These are fixture-specific image-effect checks, not subject-mask coverage or general art acceptance.
- When the earlier camera-matrix input is present, the preparer also writes `legacy-input.json`. A one-frame render to `legacy-render/` exactly matches the earlier landscape opening PNG (`73c1b58e6c8b3842b93c039b61e67b0cc7f0efb6c5ffe22b4038b65ab3169ce0`). The checker records that equality when both files exist. This is one visual compatibility fixture, not proof for all old scenes.
- `motion.json` uses the actual default strengths: a moving motorcycle/follow camera in night street, then a Toon orbit in the studio. `motion-render/video.mp4` is 1080×1920, 24 fps, 288 frames / 12 seconds, confirmed by FFprobe. Reverse and shuffled seek comparisons each matched 26/26 samples. Frames 70 and 200 were inspected. Capture took 39.5 seconds on this machine with D3D11, including verification; this does not estimate server speed.

After this integration, 51 JavaScript tests and 44 PHP tests / 708 assertions passed. The nine offline editor flows also pass, including effect enable/number fields, explicit save, restoration of look defaults and preservation of the open controls. That browser transport is mocked; shader/capture and server compilation have their separate proofs above. All captures used the local-origin network guard and no real application/provider API. The effects fixtures are non-execution scenes with zero subject-mask measurements. Server/GPU acceptance and the remaining final-spec items listed earlier are still open.

## Turning tools: behavior 1.2.0 and execution 1.1.0

Visual preparation exposed an actual gap: the old `fasten` kept the tool tip at the work point while only the optional fastener joint turned. New studio snapshots now select behavior library 1.2.0. Only `fasten` changes (entry version 2); every other entry is identical to 1.1.0. Ordinary execution callers still default to behavior 1.0.0, and the complete 1.0.0/1.1.0 files remain unchanged. Compiling either older pin retains its original motion and execution schema 1.0.0.

`build-tool-motion-contract.php` builds the additional releases offline. Execution schema 1.1.0 adds a typed `rotation_deg` mechanism for props/set objects, with an absolute parent-local Euler XYZ value. The runtime interpolates adjacent orientations on the shortest quaternion arc. It does not interpret behavior names. PHP and browser validators select the schema by the explicit document version; the original contract rejects the new property. The generated browser schema is checked against its released file. No AI prompt, registry publication or real API call is involved.

Fastening version 2 aligns the catalog tool-tip normal with the authored axis and emits tool rotation plus a compensating parent-local translation. Wrist targets follow the rotating catalog grip, keeping the tool tip at the fastener. It resolves the tip by `kind: tool_tip`, including the torque wrench's point named `socket`. Operate keys are dense enough for the existing contact checks; constant finish-pose keys do not delay the completed fastener state. Existing reach, speed, duration and contact limits still apply. Tests exercise vertical, horizontal and diagonal axes, a driver, a reachable quarter turn of a long torque wrench, and rejection of that wrench when its authored orientation puts the wrist beyond arm reach. This is kinematic animation, without torque/force simulation or anatomical wrist twisting.

The editor can now target a declared environment/scene object with `camera.aim: object:XXnn`. Presets frame its elevated, rotated world bounds; the plan requires that same object in composition and runs the normal obstruction/framing checks. A missing reference is refused. Removing the selected object leaves an explicit invalid-target choice until the user selects another subject. Props also expose their Y coordinate, so a work plate can be placed on a table through the form. Hand-held resources retain their existing interaction editor. A detail preset that requires a named focus still needs such a focus; an object target does not invent one.

Offline proof:

1. Run `php scripts/moto3d/proof-studio-characters.php --tool`. It compiles the shared `StudioToolFixture::visibleBolt()` into two eight-second shots: an actor takes a catalog hex key and works a visible catalog bolt on a plate; the second shot repeats the action in close-up. Model, male GLB, catalogs, props and behavior pins are local fixture data. The preparer passes the studio backdrop into the same post-execution runtime gate used by the service.
2. Render `storage/app/exports/studio-tool-proof/input.json` to `storage/app/exports/studio-tool-proof/render` with `studio-render.mjs --angle=d3d11 --verify-seek=keyframes`. The accepted MP4 is 1280×720 / 24 fps, 384 frames / 16 seconds, confirmed by FFprobe. Data/executable/performance layers pass, with 74 subject-mask frames measured and no reported dips. Reverse and shuffled comparisons each match 26/26 selected frames. Frames 90, 282 and 300 were inspected. The tool and bolt are visibly present, and the key changes orientation. Initial close-up camera placements were refused for occlusion; the fixture uses a 40 cm plate and an explicit 180-degree azimuth / 15-degree elevation without changing thresholds.
3. Run `node scripts/moto3d/check-tool-motion.mjs`. It measures evaluated transforms rather than just inspecting generated keys. Each shot samples all contact/operate export times plus exact boundaries (81 samples): the tool turns 540 degrees, maximum tip gap is below numerical precision, grip-to-wrist gap is about 0.161 mm, and the outward tip axis stays aligned. `motion-check.json` records the result. These measurements use the engine's wrist convention and do not certify individual rendered fingertips.

The service test saves the tool scene, changes output to portrait and verifies that behavior/schema versions, resources and rotation keys survive recompilation. Its camera is explicitly authored along the actor's approach direction; the original side view fails portrait composition and is correctly refused. The tool proof remains basic: the neutral skin has visible hand/body artifacts, the camera shots replay one action, and there is no claim of photorealistic repair or acceptance on arbitrary tool/body geometry.

Current validation: 54 JavaScript tests, 57 PHP tests / 834 assertions (studio cases plus JSON-structure regressions, including recompilation idempotence of the generated tool mechanisms/tracks), and ten offline editor flows pass. Zero-length fastening axes are refused instead of choosing a replacement direction. The additional UI flow creates an elevated prop, selects it as the camera subject, saves, then removes it and checks that the stale target is visible. Application requests remain mocked; the local renderer blocks external requests. The overall final specification remains incomplete as listed above.

## Held tools sit at the wrist, not in the palm (found 2026-12-04, fixed below)

The close-up of the tool proof (`studio-tool-proof/render/frame_000282.png`) shows the hex key passing through the back of the right hand; the hand is a closed `key` grip with its fingers curled, and it is not bent backwards (forearm·finger direction = 1.00, measured with `stateAt`). The cause is the engine convention, not the skin:

- `character-rig.js` sets `hand_frames` at the wrist joint, turned by the body heading; held objects hang on that frame (`timeline-evaluator.js` provisional hand frames).
- `Moto3DBehaviorCompiler` aims wrist targets at grip points ("hand targets are wrist targets"); `heldLocal`/`holdingWrists` place held things relative to the wrist; `hand_grip` contact constraints and the checks measure the wrist.
- The skin (and the mannequin hand of `hand-rig.js`) has its grip pocket at the centre of the palm (`palmFrame`), about one palm length along the fingers from the wrist.

So every grip point coincides with the wrist joint and the tool sat about 6–8 cm behind the rendered palm.

### Fix: studio catalog 1.3.0, execution 1.2.0

- The target of a holding hand stays the **logical hand point** (the grip point). `effectors`, `hand_frames`, attachments, contacts and every check read it, so the behavior compiler and the checks are unchanged.
- `solveCharacter({...}, { pockets })` solves the anatomical wrist with the full palm offset through `placeHand`, so the convention palm surface coincides with the grip point. The initial one-step `pocketDepth()` approximation was replaced after it left a lateral/directional gap.
- The evaluator (`handPockets`) turns this on only for an execution of schema 1.2.0, and only for a hand that has something attached to it at that time.
- `scripts/moto3d/build-hand-pocket-release.php` builds two files:
  - `StudioSceneCatalog-1.3.0.json`: 1.2.0 plus `hand_convention: palm_pocket`. It remains available to frozen revisions; the current studio default is 1.6.0 below.
  - `Moto3DExecution-1.2.0.schema.json`: the same structure as 1.1.0.
- The compiled studio block carries `hands: palm_pocket`. Only then does `Moto3DStudioInteractions` write execution 1.2.0. Fasten version 2 accepts 1.1.0 and 1.2.0.
- Revisions frozen with catalog 1.2.0 or older keep execution 1.1.0/1.0.0 and the wrist convention. The recompile guard refuses any change of execution for a saved revision.

Proof:
- Prepared with `php scripts/moto3d/proof-studio-characters.php --tool`. Rendered with `studio-render.mjs` into `storage/app/exports/studio-tool-proof/render-pocket`, using `--angle=d3d11 --verify-seek=keyframes`: 384 frames at 720p24, about 38 ms per frame.
- Frames 282 and 300 were inspected. The tool moved away from the wrist, but this was insufficient evidence of a proper finger grasp; the stronger measurements below show the remaining thumb/index gap.
- `check-tool-motion.mjs` gives the same results as before, because it measures the logical point: tip gap about 1e-16 m, grip gap 0.161 mm, 540-degree turn.

Tests:
- `tests/js/hand-pocket.test.mjs` checks that the logical point and frames are unchanged, the drawn wrist moves back by the pocket depth, the palm centre comes closer to the grip, and the other hand is untouched.
- The studio feature test asserts execution 1.2.0 and `hands` for a new tool revision.
- 56 JavaScript tests pass. The studio, execution, behavior and structure PHP tests pass except `MotoStructureCheckTest` (`MotoScript`, unchanged since b545e17; unrelated to the studio).

Also still open from the rendered proofs: the neutral male shirt shows surface artifacts; the neutral skins have no hair or clothing detail.

### Anatomical CCD and exact palm placement correction

The actual skin has a second IK step after the procedural pose. It previously used `pose.effectors` before `pose.joints`, pulling the anatomical wrist toward the logical grip point and partially undoing palm-pocket placement. `character-ik.js` now targets the anatomical wrist/ankle joint first, with the old effector fallback for poses that omit joints. `character-rig.js` uses the existing deterministic palm-contact solver for the complete palm offset instead of shifting once along the original forearm. Only the opt-in pocket branch changes; ordinary wrist targets stay on their previous path. Pinned GLB files and previously released catalog/schema documents were not edited for these corrections.

`tests/js/character-skin-ik.test.mjs` loads both real local male/female GLBs through the production reader and applies the production skin pose plus CCD. It checks both anatomical wrists, the convention palm reconstructed from the actual hand bone, and fingertip repeatability after an intervening pose. The strengthened `hand-pocket.test.mjs` requires palm placement within 0.1 micrometre rather than merely closer than before. All 58 JavaScript tests pass. The targeted tool/studio PHP run (`Moto3DStudioToolTest` and `Video3DStudioTest`) also passes: 25 tests / 169 assertions, with stray HTTP requests prohibited by the test base class.

`check-tool-motion.mjs` now additionally reads the frozen GLB and measures the skin after CCD, with HTTP explicitly forbidden. In each shot's 81 contact samples, the drawn wrist differs from the solved anatomical wrist by at most 1.7e-9 m, and the drawn convention palm differs from the tool grip by 0.161 mm. Tool-tip/axis/540-degree-turn measurements remain unchanged. Finger distances are recorded separately: the thumb is still about 81 mm and the index about 49 mm from the grip point. Those values and the close-up mean individual finger grasp/orientation still needs work; a small palm error does not certify an anatomical, collision-free grasp.

The final render for this correction is `storage/app/exports/studio-tool-proof/render-exact-palm/video.mp4`: 384 frames, 1280×720, 24 fps, 16 seconds. Capture took 15.5 seconds and encoding 2.3 seconds. Data/executable/performance checks pass, 74 subject-mask frames have no dips, and all 26 reverse plus 26 shuffled samples match. Frames 282 and 300 were inspected. The intermediate `render-anatomical-ik` demonstrates the CCD correction alone; `render-exact-palm` includes both corrections. Chrome's network guard blocked an injected external Kaspersky script before transport. No real application/provider API was called.

## Neutral key pinch: studio catalog 1.4.0, execution 1.3.0

The palm correction exposed a separate pose problem: the original `key` pose left the thumb mostly straight, about 81 mm from the tool grip. `probe-hand-grips.mjs` compares all 13 original grip names on both real GLBs and both hands. `fit-key-grip.mjs` uses bounded deterministic coordinate search on the actual GLB bone transforms to fit thumb opposition against the index, leaving about 18 mm between their tip centres for the 6 mm hex key and finger pads. It writes a candidate report only; it does not change runtime files or publish assets.

The reviewed pose is a separate `neutral-key-v1` profile in `hand-rig.js`. Its grip anchor is between the thumb/index pads, rather than at the palm centre. The runtime selects it only for execution 1.3.0. `StudioSceneCatalog-1.4.0.json` opts into that execution via `hand_convention: neutral_grip_pocket_v1`; `build-neutral-key-release.php` builds both new JSON releases offline from their predecessors. Frozen studio 1.3.0 / execution 1.2.0 retains the palm convention and original thumb pose. Studio 1.2.0 and earlier retains its wrist convention. No pinned GLB was overwritten. Other grip names still use their existing poses/palm anchors.

Both mannequin and skin application receive the same versioned pose table. The anatomical arm solver places the selected grip anchor on the logical target; attachment frames, tool transforms, constraints and the compiler continue to use that logical target. In the original tool fixture's 81 samples per shot, the actual GLB thumb/index midpoint stays within 0.559 mm of the tool grip, and either tip centre stays within 9.06 mm. The tool still turns 540 degrees with its tip/axis at the authored bolt. `motion-check.json` now gates these midpoint measurements for the new convention; it explicitly distinguishes bone-tip measurements from mesh surface contact.

`render-key-pinch/video.mp4` under `studio-tool-proof` contains 384 frames at 720p24 (16 seconds), with 14.8-second capture and 2.3-second encode. Frames 282 and 300 were inspected: the thumb/index surround the tool grip instead of the tool sitting behind an extended thumb. Subject masks pass and reverse/shuffled checks match all 26 samples each. These frames still show plain low-detail skin and some visible spacing around the handle; this is not proof of anatomically complete grasp, skin/tool collision avoidance or natural wrist regripping through multiple turns.

The two additional real-GLB tests cover both hands on both skins, scaled to 1.45, 1.75 and 2.05 m. They check pinch-centre placement and pad-centre separation after CCD, and verify the legacy pose remains when the profile is absent. These are solver tests, not a height control in the editor. All 60 JavaScript tests pass. The targeted tool/interactions/presentation/studio/structure PHP run passes 44 tests / 292 assertions; an additional older-revision test passes 10 assertions and verifies that portrait output recompilation preserves both prior wrist and palm conventions. The refreshed offline browser fixture passes all 10 editor flows with `real_api_requests: 0`.

The four-case visual input is prepared with `php scripts/moto3d/proof-studio-characters.php --tool-hands`; `node scripts/moto3d/check-tool-motion.mjs storage/app/exports/studio-tool-hand-proof` measures it without HTTP. `studio-tool-hand-proof/render/video.mp4` contains male-left, male-right, female-left and female-right close-ups, 8 seconds each: 768 frames at 1280×720 / 24 fps, 32 seconds total. Capture took 31.2 seconds and encoding 4.6 seconds. Frames 90, 282, 474 and 666 were inspected. All 148 subject-mask samples pass, and all 28 reverse plus 28 shuffled samples are identical. Across the four fixtures the pinch-centre gap is at most 0.571 mm, either tip centre is at most 9.47 mm from the grip, and the 540-degree tool turn still passes. The close-ups also make the low-detail finger shapes and remaining handle spacing easy to see; they remain visual work, not a completed skin-contact proof.

Remaining for hand quality: inspect skin surface contact and finger/tool orientation through the turning motion, handle other grip shapes/sizes, and improve the neutral shirt/skin. The new measurements certify the neutral key pinch on these fixtures; they do not certify arbitrary character or prop geometry. The broader completion status above remains incomplete.

## Key grip surface proximity: studio 1.5.0, execution 1.4.0

The previous pinch-centre proof did not certify skin contact. `check-tool-surface.mjs` now reads every posed vertex through the actual `SkinnedMesh.getVertexPosition`, classifies finger faces from their real skin weights, and measures closest triangle distance to the grip anchor. It also reports triangle strain and unsigned distances to samples along the lever centreline. Its contact gate is deliberately specific: thumb/index surface distance from the grip anchor must match the catalog handle circumradius (3.5 mm) within 1 mm. This is proximity around the grip anchor, not an inside/outside test or a whole-tool collision certificate.

The original `neutral-key-v1` input fails that gate on all 328 index samples, with maximum distance error 3.854 mm. The new `neutral-key-v2` profile preserves the full finger-joint quaternion, including thumb opposition/twist that the previous direction-based retarget omitted. It blends that retarget continuously while entering/leaving the key pose. The key angle table and biased grip anchor were calibrated on the same two neutral GLBs; other grip names keep their previous transforms. `build-neutral-key-surface-release.php` writes studio 1.5.0 / execution 1.4.0 JSON documents; existing release files and GLBs are retained. Studio 1.6.0 extends that profile with the bounded strokes below; recompiling older revisions preserves their wrist, palm or v1 pinch convention.

Preparation and checks (all local):

```text
php scripts/moto3d/proof-studio-characters.php --grip-v2
node scripts/moto3d/check-tool-surface.mjs storage/app/exports/studio-tool-surface-proof --require-contact
node scripts/moto3d/check-tool-motion.mjs storage/app/exports/studio-tool-surface-proof
```

The surface gate checks 82 times per shot (every exported frame in the operate interval plus its exact start/mid/end), on male-left, male-right, female-left and female-right: 656 finger measurements total. All pass; maximum error from the 3.5 mm reference is 0.719 mm. The earlier v1 input remains in `studio-tool-hand-proof`, with its failing `surface-check.json`, for comparison. Candidate mode in the diagnostic is explicitly labelled and rebases the skin for pose comparison; it cannot pass the production gate.

`studio-tool-surface-proof/render/video.mp4` contains the four close-ups, 768 frames at 1280×720 / 24 fps, 32 seconds. Capture took 27.3 seconds and encoding 4.7 seconds. Frames 90, 282, 474 and 666 were inspected. Data/executable/performance checks pass, all 148 subject-mask samples have no dips, and all 28 reverse plus 28 shuffled samples match. The exact input is archived beside the video; future `studio-render.mjs` runs save their input there automatically. The images show improved thumb placement while retaining plain low-detail fingers; natural wrist regripping and whole-handle skin collision remain open.

The two new real-GLB tests measure the actual thumb/index mesh surface on both hands, preserve every non-key grip transform, and check continuity at key entry/release. All 62 JavaScript tests pass. Tool/interactions/presentation/vehicle/studio/assets/structure PHP coverage passes 56 tests / 841 assertions, including output recompilation with all three prior hand conventions. The refreshed offline UI passes all 10 flows with `real_api_requests: 0`. Chrome blocks external requests before transport; no real application/provider API was called. This completes the measured anchor-proximity correction, not the broader final specification or arbitrary geometry acceptance.

## Bounded hex-key strokes: studio 1.6.0, behavior 1.3.0, execution 1.5.0

Fasten entry version 3 changes the hex key's motion into working strokes of at most 120 degrees. Between strokes it withdraws 12 mm, returns the key to its initial angle while lifted, and reinserts it. A reset lasts 300 ms: 60 ms lift, 180 ms return and 60 ms insert. The fastener angle increases only during working strokes and stays fixed during resets. Each completed 120-degree reset is compatible with the key/socket's 60-degree symmetry. The last stroke may be shorter. Bolt drivers and torque wrenches retain their existing continuous-turn motion.

Tool-tip contact constraints cover only the seated intervals. Withdrawal is represented in the actual tool/wrist tracks, so the checker does not pretend contact persists during a reset. The compiler samples rotation/position at most 8 degrees or 40 ms apart, rejects insufficient time (120 ms of active motion per stroke plus each reset), and rejects motion exceeding 512 keys. It does not silently reduce the requested turns. Other behavior entries are unchanged from behavior 1.2.0.

Execution 1.5.0 adds optional `hand_actions[].rotation_keys`: ordered `{t_ms, rotation_deg: [x,y,z]}` keys in world space for the convention hand bone, Euler XYZ degrees. The bone's fingers run along -Y and +Z points toward the thumb. Runtime interpolation uses the short quaternion arc between adjacent keys. `blend_ms` fades orientation in from the first key and out after the final key; keys must lie inside the hand action and leave that blend duration at its end. The same hand/grip writer owns these orientations, preserving hand-write conflict checks. Earlier execution schemas refuse the field.

`gripAt` supplies the orientation to the same deterministic arm/pocket solver used by preview, checking and capture. The arm solver chooses a compatible point on the elbow circle to reduce wrist bend while retaining the grip target. Skin retargeting distributes pronation through the forearm and partly through the upper arm, relative to the first authored orientation. That reference avoids a rotation branch change when absolute heading crosses 180 degrees. The anatomical joint positions remain fixed, and each timestamp starts from its own solved pose. Ordinary poses and saved executions without orientation keys keep their previous arm path.

`build-key-stroke-release.php` builds the three JSON releases and the generated browser schema locally. Studio 1.6.0 carries a default `behaviors` version/hash pin. `Video3DStudioService::catalogs()` and `snapshot()` select the same known release from that pin. Frozen revision library snapshots remain authoritative during output recompilation. Service coverage reconstructs and recompiles the four previous studio hand releases, including their original version-2 tool motion, rather than relabelling a version-3 execution as an old one.

Local proof commands:

```text
php scripts/moto3d/proof-studio-characters.php --tool-strokes
node scripts/moto3d/check-tool-motion.mjs storage/app/exports/studio-tool-stroke-proof
node scripts/moto3d/check-tool-surface.mjs storage/app/exports/studio-tool-stroke-proof --require-contact
```

The four male/female, left/right fixtures each request 1.5 turns. Each produces five working strokes and four resets. In 89 transform samples per shot, working tool rotation totals 540 degrees; absolute tool motion is 1020 degrees including the return strokes. The fastener reaches 540 degrees, never moves backwards and does not move while the key is withdrawn. Withdrawal reaches 12 mm. The actual skinned hand follows the lever within 0.00001 degree and spans at most 120 degrees, with wrist bend about 8.77 degrees on the right and 25.80 degrees on the left. The 656 surface-anchor measurements also pass, with maximum error 0.671 mm from the 3.5 mm handle reference.

The accepted video is `studio-tool-stroke-proof/render-arm-twist/video.mp4`: 768 frames at 1280×720 / 24 fps, 32 seconds. Capture took 29.2 seconds and encoding 4.7 seconds. Frames 42, 49, 52, 282, 474 and 666 were inspected. Data/executable/performance checks pass, all 148 mask samples have no dips, and all 28 reverse plus 28 shuffled samples match. The exact input is archived beside the video; regenerating it through the current defaults produces identical bytes. The intermediate `render` and `render-elbow` exports exposed the wrist bend/twist problems and are not the accepted final skin result.

Verification after selecting the new application default: all 67 JavaScript tests pass, including real-GLB arm-twist continuity across 180 degrees, unchanged shared geometry, hand orientation blending and schema compatibility. The PHP studio/tool/interactions/presentation/vehicle/assets/structure run passes 59 tests / 1065 assertions. It covers both hands on three fastening axes, recompilation idempotence, malformed orientation-key ordering, insufficient stroke duration and all four previous hand-release snapshots. The offline browser proof passes all 10 flows with `real_api_requests: 0`.

This completes bounded wrist/tool motion on these hex-key fixtures. It does not establish contact or deformation quality for arbitrary bodies, larger/smaller handles, or every other grip; the neutral shirt/skin and broader completion items above remain open. No real application/provider API was called.

## Camera follows the selected person: studio 1.7.0

Previously `side_tracking` and `follow_behind` received only vehicle motion. A walking person without a vehicle was refused; selecting a person while another vehicle moved could aim the camera at that unrelated vehicle. Studio 1.7.0 opts into `camera_subject_motion: scene-target-v1`. Character targets now use their own runtime chest anchor and heading, with an opening offset evaluated by the same deterministic timeline. Static objects and people without motion cannot borrow another vehicle's route. Vehicle camera values remain unchanged. Earlier catalog snapshots retain their previous camera behavior.

The additional people/backdrop occlusion checks follow the selected person's current position instead of casting rays toward the opening bounding box. A corner-route regression test rejects a genuine obstruction and accepts a person standing across only the obsolete ray. The existing visibility, space, speed and jerk limits remain in force.

With `aim: all`, a lone person can be tracked directly. A vehicle with people explicitly participating in its ride behaviors keeps vehicle tracking. A group of independently placed subjects must select a specific moving person or vehicle for these two presets; the compiler refuses an ambiguous group rather than borrowing a route. Other presets retain group framing.

`build-subject-motion-release.php` generates the new catalog from 1.6.0 without changing execution or behavior releases. The application selects 1.7.0 for new revisions. The service regression test saves a female walking scene, changes the current draft to a male/different route, then recompiles the saved revision for portrait and square: the original character, route and camera target remain frozen.

Local visual proof:

```text
php scripts/moto3d/proof-studio-subject-motion.php
node scripts/moto3d/studio-render.mjs storage/app/exports/studio-subject-motion-proof/16x9_720p24.json storage/app/exports/studio-subject-motion-proof/landscape --angle=d3d11 --verify-seek=keyframes
node scripts/moto3d/studio-render.mjs storage/app/exports/studio-subject-motion-proof/9x16_1080p24.json storage/app/exports/studio-subject-motion-proof/portrait --angle=d3d11 --verify-seek=keyframes
node scripts/moto3d/studio-render.mjs storage/app/exports/studio-subject-motion-proof/1x1_1080p24.json storage/app/exports/studio-subject-motion-proof/square --angle=d3d11 --verify-seek=keyframes
php scripts/moto3d/camera-proof-contact-sheets.php landscape --subject-motion
php scripts/moto3d/camera-proof-contact-sheets.php portrait --subject-motion
php scripts/moto3d/camera-proof-contact-sheets.php square --subject-motion
```

There are 12 cases: male/female, tracking/follow and three aspect ratios. Each video contains four 8-second scenes, 768 frames at 24 fps. Landscape is 1280×720; portrait 1080×1920; square 1080×1080. Capture/encode times were 28.6/4.4, 46.4/6.2 and 31.1/5.2 seconds respectively. All data/executable/performance gates pass, and each output matches 28/28 reverse and 28/28 shuffled samples. These non-execution scenes produce zero subject-mask measurements; that report is not a silhouette-acceptance certificate. All three contact sheets (36 actual frames) were inspected: people remain in frame during the walk, with the same plain neutral skin quality as the preceding fixtures.

The JavaScript suite passes 74 tests. The final PHP studio/tool/interactions/presentation/vehicle/assets/structure run passes 60 tests / 1074 assertions, including the existing mount/ride/stop cases and the new saved-character/output regression. Pint passes all five changed PHP files. The refreshed offline UI proof passes all 10 flows with `real_api_requests: 0`. The proof generator prohibits HTTP and database queries; capture serves only local static assets and blocks external requests before transport. No real application/provider API was called. This verifies the selected-person camera correction; broader final-spec acceptance remains as listed above.

## Other subjects and overhead image orientation: camera 1.2.0

`CameraShotCatalog-1.2.0.json` adds `top_down.motion.screen_up_deg`, default 0. It rotates the image's upward direction relative to the subject's front; the subject remains still. `side: right` mirrors the angle and `screen_up: rear` reverses it. The runtime interprets this field only if the pinned preset release declares it. All 16 default cameras/tracks remain identical to 1.1.0 in landscape, portrait and square. Existing 1.0.0/1.1.0 files remain intact. The application selects 1.2.0 for new snapshots; saved revisions keep their frozen camera catalog during output recompilation.

`build-camera-orientation-release.php` generates the release locally. The existing typed camera editor exposes the angle as **Xoay hướng ảnh từ trên (độ)**. A service regression saves a desk overhead shot at 90 degrees, changes the draft to 0, and confirms that portrait/square recompilation retains the saved angle. A reconstructed 1.1.0 snapshot retains its old orientation instead of acquiring the new parameter. An offline browser flow checks entering the angle, changing output and saving it.

`proof-camera-subjects.mjs` exercises the existing generic `subjectFromBox` API on actual environment objects: a small appliance, a wide desk/monitor and a 12-metre architectural mass with a display. The generic adapter supplies a whole-subject box plus an authored display focus. It uses no motorcycle part kinds and invents no vehicle movement. This is library/adapter acceptance; it does not add an arbitrary profile/focus editor to the UI. Each topic has 14 static presets in three aspect ratios: 126 cases. The two motion presets use the already pinned male/female walking inputs, giving a 16-preset showcase in each aspect ratio.

All 126 cases pass the library's box framing checks and the full plan's input, camera, occlusion, speed/acceleration/jerk and backdrop checks. No tolerance is weakened. Durations extend only for motion-rate errors, within 60 seconds. The initial matrix found real failures: the appliance display covered its body during a scan and a portrait establishing view; a 360-degree orbit of the large architectural mass was too fast in landscape even at 60 seconds. The authored appliance scan uses 90-degree azimuth, its portrait establishing view uses 45 degrees, and the architectural landscape orbit uses an 18 mm lens. The exact choices and extended durations are in `index.json`; catalog defaults stay unchanged.

Visual inspection then found a desk too small in portrait despite passing the geometry gates. The fixture now authors more lengthwise views and an overhead 90-degree image orientation. Projected box height at its hero opening grows from 33.6% to 49.4%; top-down grows from 18.4% to 82.0%; the crane endpoint grows from 18.6% to 81.0%. These are bounding-box projection measurements, not silhouette pixel coverage or a guarantee of aesthetic quality on every subject. The unrotated landscape/square full and sparse inputs are byte-identical to their original captures.

Local outputs are under `storage/app/exports/studio-camera-subjects-proof/`. The root retains the original matrix inputs and captures. `oriented/` contains the reviewed portrait input/capture, all three final showcase inputs, source `pins.json`, `showcase-index.json` and `verification.json`. Every render directory also archives its exact `input.json`.

| Final showcase directory (under `oriented/`) | Resolution / fps | Frames / duration | Capture / encode | Reverse and shuffled |
|---|---|---|---|---|
| `showcase-landscape` | 1280×720 / 24 | 3132 / 130.5 s | 81.0 / 20.4 s | 55/55 each |
| `showcase-portrait` | 1080×1920 / 24 | 3228 / 134.5 s | 128.8 / 31.4 s | 55/55 each |
| `showcase-square` | 1080×1080 / 24 | 3228 / 134.5 s | 98.5 / 20.0 s | 55/55 each |

FFprobe confirms H.264, the stated dimensions, 24 fps and exact frame counts/durations. The three sparse captures contain 378 frames each: three short samples at the beginning/middle/end of every one of 42 static cases. Each sparse capture matches 260/260 reverse and shuffled samples. All six capture reports pass their data/executable/performance gates. These non-execution scenes have zero subject-mask measurements; the empty mask layer is not a pixel-visibility certificate. The actual contact sheets and showcase frames were inspected. Geometry is deliberately simple: a procedural appliance, desk, architectural block and plain neutral people. These are camera-library demonstration/acceptance videos, not finished advertising assets.

Reproduce locally without real APIs:

```text
php scripts/moto3d/build-camera-orientation-release.php
php scripts/moto3d/proof-studio-subject-motion.php
node scripts/moto3d/proof-camera-subjects.mjs --baseline
node scripts/moto3d/proof-camera-subjects.mjs
node scripts/moto3d/studio-render.mjs storage/app/exports/studio-camera-subjects-proof/oriented/16x9_720p24-showcase.json storage/app/exports/studio-camera-subjects-proof/oriented/showcase-landscape --angle=d3d11 --verify-seek=keyframes
node scripts/moto3d/studio-render.mjs storage/app/exports/studio-camera-subjects-proof/oriented/9x16_1080p24-showcase.json storage/app/exports/studio-camera-subjects-proof/oriented/showcase-portrait --angle=d3d11 --verify-seek=keyframes
node scripts/moto3d/studio-render.mjs storage/app/exports/studio-camera-subjects-proof/oriented/1x1_1080p24-showcase.json storage/app/exports/studio-camera-subjects-proof/oriented/showcase-square --angle=d3d11 --verify-seek=keyframes
php scripts/moto3d/camera-proof-contact-sheets.php landscape --subjects --showcase
php scripts/moto3d/camera-proof-contact-sheets.php portrait --subjects --showcase
php scripts/moto3d/camera-proof-contact-sheets.php square --subjects --showcase
node scripts/moto3d/check-camera-subjects.mjs
```

The artifact verifier requires the original sparse captures as well as the showcases. To build sparse captures on another machine, use each generated `*-samples.json` with `studio-render.mjs`; store landscape/square under the root `landscape` / `square` and portrait under `oriented/portrait`. The final landscape/square sparse inputs must match their root counterparts, which the verifier checks byte-for-byte. The existing root captures remain authoritative here. The verifier checks source pins, all case/preset identities, exact archived capture input bytes, reports, seeking and output files. It writes no application record and makes no network request.

Verification after selecting camera 1.2.0: 77 JavaScript tests, 61 PHP tests / 1092 assertions, Pint on all four changed PHP files and 11 offline browser flows pass. The offline browser report records `real_api_requests: 0`. Chrome's capture guard blocks external requests before transport. All final showcases above were rendered on this local Windows machine; a remote server is not needed to view these results. Target-server deployment remains unverified. Materials use the local library/code workflow clarified above and require no provider generation.

## Textured people: studio 1.8.0, character assets 1.2.0

The 1.1.0 neutral people were plain-coloured, bald, and the male overalls' buckles showed as blots without textures. `scripts/moto3d/assets/characters.build-1.2.0.json` rebuilds both people with the same toolchain (Blender 4.5.17 portable, MPFB 2.0.18, makehuman_system_assets_cc0.zip; each download is checked against its sha256): the same macros, skeleton, calibration and sole fit (heights, ankle-to-sole and sole factors are identical to 1.1.0), plus the CC0 skin, eye, clothes and shoe textures (diffuse and normal maps, at most 1024 px, JPEG except alpha images), short hair or a ponytail, eyebrows and eyelashes. The male wears the plain shirt and jeans of `male_casualsuit01`. `build_characters.py` gained a textured mode only; rebuilding the 1.1.0 config still gives byte-identical GLBs (checked twice).

```text
bash scripts/moto3d/assets/build_characters.sh D:/mt D:/mt/out/v120 "$(pwd)/scripts/moto3d/assets/characters.build-1.2.0.json"
php scripts/moto3d/assets/register_textured_characters.php D:/mt/out/v120
node scripts/moto3d/assets/build_motion_clips.mjs --ids=character.neutral_male_v2,character.neutral_female_v2 --version=1.2.0
php scripts/moto3d/build-textured-people-release.php
```

The new records `character.neutral_male_v2` / `character.neutral_female_v2` (3.49 / 4.28 MB motion GLBs) sit beside the 1.1.0 records, which are unchanged (compared field by field), and no set binding changed, so the motion-reference flow keeps drawing the 1.1.0 people. Studio catalog 1.8.0 adds `character_assets`, mapping "Nam"/"Nữ" to the 1.2.0 assets for new revisions; earlier revisions keep their frozen pins. `character-skin.js` draws a textured asset with its own textures (colours from the texture unless the person is given a colour; hair, brows and lashes alpha-tested and double-sided); untextured assets keep the previous path. Proof: `php scripts/moto3d/proof-studio-characters.php --textured` and the render in `storage/app/exports/studio-character-proof-textured/render/` (frames 50 and 150 inspected). The archived 1.1.0 proofs still pin the 1.1.0 people unless `--textured` is given. Known limit: the female T-shirt of the CC0 pack carries its logo.

## Fitted holds: studio 1.9.0, behavior 1.4.0, execution 1.6.0

Before this release only the folder had been verified, and the compiler had real defects for every other prop: `receive_object` always grasped the `edge_left`/`edge_right` points with a pinch (15 cm beside the origin of a prop without them, in the air), `carry_place` grasped a prop 12 cm beside its origin with a flat hand, its travel keys ran a straight line from the grasp to the landing ahead of the walking body (out of arm's reach: the held prop floated ahead of the drawn hand), a two-hand carry placed the second hand by mirroring the first about the prop origin (1.3 m off for a tube held off its origin), and props were landed by their origin (a helmet half sunk into its support). These are fixed in the version-2 entries; earlier releases keep their behaviour.

- `scripts/moto3d/prop-holds.source.json` says how each of the 26 catalog props is taken: hold point, grip, primitive (a cylinder part, the box parts as one slab, or a sphere) and its axis, for one hand and/or two, or why it is not carried (machine heads, the tool cabinet).
- `scripts/moto3d/fit-prop-grips.mjs` fits every hold for each hand on both 1.2.0 GLBs through the runtime path (solveCharacter hold placement, skinPose fingers, the skin CCD), measuring the deformed hand mesh against the primitive (`grip-fit.js` signedDistance). Output `resources/ai/moto/3d/Moto3DPropHolds-1.0.0.json`: 66 fits, all within the gate (each required digit's closest vertex between 1.5 mm inside and 2 mm outside the surface; no hand vertex deeper than 1.5 mm); rerunning gives identical bytes.
- `scripts/moto3d/build-hold-fit-release.php` builds behavior catalog 1.4.0 (`prop_holds`; receive_object 2, carry_place 2 with a low-landing crouch below 0.55 m, fasten 4), execution schema 1.6.0 (`hand_actions[].hold` with the fit of that hand) and studio catalog 1.9.0 (`hand_convention: neutral_fit_v1`).
- Compiler (version 2 only): the hand goes to the prop's own hold and the fingers close as it arrives; the person approaches the centre of the holds, carries the load in front of the holding hand's shoulder (one hand) or keeps the offset between the two holds (two hands), stands before the load is brought over its landing during the operate stage, and sets the prop down on its lowest point with its footprint over the mount; a one-hand landing is placed in front of that hand's shoulder.
- Runtime: the drawn hand turns to the hold frame (`grip-fit.js` heldHandRotation; the free roll about a handle or a sphere normal is the one closest to the canonical held hand that the arm reaches, bisected so it moves continuously; a slab's side and a symmetric handle's end follow the canonical hand only, so they never flip from frame to frame), carries the hold point at its fitted pocket and closes its fingers to the fitted angles; the logical hand point, attachments and every check are unchanged. Bends (crouch, lean) account for the pocket. A fitted hold has priority over the two-hand placement.

Acceptance matrix (`php scripts/moto3d/proof-studio-holds.php`, then `node scripts/moto3d/check-grip-contact.mjs storage/app/exports/studio-hold-proof`): 101 scenes: every carried prop by each person with each hand (and two hands where it has a two-hand hold), set down on a 0.35 m, 0.75 m or 1.25 m support in turn, plus fasten with the screwdriver and the torque wrench (lever toward the pulling hand, a quarter turn), and the 5 props that are not carried (all refused with their reason). All 101 behave as expected. The contact gate of that time measured 208 held hand actions on every frame their hold was fully on: 16 348 samples, 0 failures — but it skipped 696 frames where the hand was off its hold point and 8 toolbox actions had no sample at all (see "Refined holds", which replaces this result); the required digits lie between −0.65 and +1.52 mm of the primitive surface and the deepest hand vertex is 1.16 mm inside (gate: −1.5 to +2.0 mm, 1.5 mm). 24 scenes carry `camera_notes` (the wide fixture camera cannot read a small prop, or the body hides it); their executions are valid and measured, and they are not counted as hold failures. While building the matrix the gate found and drove the fixes listed above (fingers closing while still reaching, the floating carried load, the mirrored second hand, origin landings, a flat hand turned onto the far face because the hold normal was not passed to the rig, a two-hand placement overriding the fitted hold, left-hand holds out of reach, handle rolls jumping in 15° steps, slab faces flipping mid-hold, and a compile-time reach check that did not include the pocket of the drawn wrist).

Reach of the drawn hand (execution 1.6.0): the compile-time reach check now measures the wrists the runtime can draw for a hand on a fitted hold (the slab face it chose, every 15° of a handle's roll, both ends only for a symmetric handle) with a 4 mm margin; the runtime bends (lean/crouch) for the pocket, takes the first roll whose wrist it reaches (bisected to the edge of reach), then the other end of a symmetric handle, and only then the reversed end of an oriented tool. A one-hand load is carried 0.15 × height in front at 0.62 × height, in front of the holding shoulder.

Visual check: `php scripts/moto3d/proof-studio-holds.php --close` aims a three-quarter camera at the person; the capture re-checks readability on its own frames, so each camera-clean scene is rendered on its own (`storage/app/exports/studio-hold-proof-close/one/<scene>/video.mp4`): 16 of 31 export (screwdriver and torque wrench carried with either hand, the switch panel with both hands, the toolbox at every support, and all eight fasten scenes); the others are refused by the capture because the small prop is under 24 px in that wide frame. The contact sheets `sheet-close.png` and `sheet-hands.png` beside them were inspected: postures (bend at the low support, carry at the shoulder, two-hand side hold) and the fingers closed around the screwdriver and torque wrench handles and the toolbox handle look as measured. The neutral textured skin is still a game-resolution mesh; this is not a photorealistic hand.

Tests: `tests/js/grip-fit.test.mjs` (primitives, signed distance, roll/half-turn invariance, hold placement with the logical hand unchanged, hold weight across hand actions, release fits within the gate) and `tests/Unit/Moto3DStudioHoldTest.php` (screwdriver power grip at its handle, two-hand tube sides, helmet landing on a low support, refusals). Fixture camera framing problems are reported per scene in `matrix.json` (`camera_notes`) and are not counted as hold failures; such scenes are measured but not rendered, because the capture re-checks the camera on its frames.

## Refined holds: studio 1.10.0, behavior 1.5.0, execution 1.7.0, holds 1.1.0

A review of the fitted-hold work found three defects; all are fixed here.

1. **The contact gate passed actions it never measured.** `check-grip-contact.mjs` skipped every frame where the logical hand was more than 2 mm off the hold point, and its verdict only counted the measured samples: the toolbox scenes had 0 samples and still passed. Now the spans in which the prop hangs on a hand of the person (`grip-fit.js` `heldSpans`, from the plan's attachments) are required: a frame there with the hand off its hold point (`separated`) or with the hold not fully on (`hold_not_on`) is a failure, and every held hand action needs at least 6 measured samples (`unmeasured` otherwise). Outside those spans a reaching hand is not measured. Rerun on the old matrix input, the toolbox scenes now fail (134 separated frames, 2 unmeasured actions), as they should.
2. **The toolbox hold point differed by 8 mm between PHP and JavaScript.** The compiler aimed the hand at the declared point while the runtime and the gate projected it onto the handle axis. Since holds 1.1.0 every hold is stored at its canonical point (`fit-prop-grips.mjs` writes `holdPrimitive().point`): the toolbox lid handle is at z 0.142, on its axis. `tests/js/grip-fit.test.mjs` checks that every hold of holds 1.1.0 and of behavior 1.5.0 sits on its canonical point; `Moto3DStudioHoldTest` checks that the compiled hand key lands on it in the world.
3. **A released library was rewritten under the same version.** Behavior 1.4.0, studio 1.9.0, execution schema 1.6.0 and holds 1.0.0 were pushed in 7d01e63 and then rebuilt in the working tree, so the pushed hash of 1.4.0 no longer read back. They are restored byte for byte (rebuilding them now gives the pushed bytes), and every later change is released under new versions. `scripts/moto3d/release-file.php` makes the build scripts refuse to rewrite a release with other content (`fit-prop-grips.mjs` does the same for holds files). Output recompilation of a revision whose library file is gone or rewritten now reads the library the revision froze under the hash it pinned (`Moto3DBehaviorCatalog::remember`), and a released file of that hash always wins. A release file that is missing, unreadable or not valid JSON does not stop that lookup: it is skipped, the other releases and then the frozen library are tried, and only a pin with neither is refused, with "Unknown pinned 3D behavior library: <hash>" followed by the release files that could not be read (`Moto3DReleaseFilesTest` "a missing or unreadable release file does not hide a frozen library" runs on a copy of the release folder with 1.4.0 corrupt and 1.5.0 removed — the real files are never touched; without the per-file handling it fails with `JsonException`). Tests: `Moto3DReleaseFilesTest` (every studio pin reads back its library, 1.9.0 → the pushed 1.4.0 and 1.10.0 → 1.5.0, frozen libraries never replace a release, the build guard) and `Video3DStudioTest` "a revision recompiles with the library it froze" (a negative control without the frozen library fails with "Unknown pinned 3D behavior library").

What changed after 1.9.0 is gated on execution 1.7.0, so 1.9.0 revisions recompile and render as released: the compiler's refined carry (one-hand load beside its shoulder, two-hand pair offset, footprint landing on the lowest point, crouch below 0.55 m, the slab face chosen once, reach checked on the drawn wrist with a 4 mm margin), the runtime's reach-aware hand choice (`heldHandRotation`; 1.6.0 keeps `heldHandRotationV1`, the released function), the fitted hold before a two-hand placement, the face normal and slab face passed to the rig, and bends that account for the pocket.

```text
node scripts/moto3d/fit-prop-grips.mjs            # holds 1.1.0 (refuses to rewrite a released holds file)
php scripts/moto3d/build-hold-point-release.php  # behavior 1.5.0, execution 1.7.0, studio 1.10.0
php scripts/moto3d/proof-studio-holds.php        # every person, hand and hold on all three supports
node scripts/moto3d/check-grip-contact.mjs storage/app/exports/studio-hold-proof --require
```

Acceptance matrix: 277 scenes: each of the 88 combinations of prop, hold (one or two hands), hand and person sets the prop down on all three supports (0.35, 0.75 and 1.25 m), plus fasten with the screwdriver and the torque wrench on both hands and both people, and the 5 props that are not carried (all refused with their reason). All 277 behave as expected. The strict gate (`--require`, exit 0) measures 608 held hand actions: 41 638 frames in which a prop hangs on a hand, 48 568 measured samples, 0 failures, 0 frames with the hand off its hold point, 0 unmeasured actions (the fewest samples of an action is 58); the required digits lie between −0.59 and +1.42 mm of the primitive surface and the deepest hand vertex is 1.16 mm inside (gate −1.5 to +2.0 mm and 1.5 mm). The first strict run found one more real defect the old gate had hidden: while fasten brought the screwdriver to the bolt, its rotation and origin offset were interpolated as two separate linear tracks, so the handle drifted up to 36 mm off the hand between the two keys; execution 1.7.0 keys that turn every 8° / 40 ms with the offset of its own rotation.

Video acceptance of the matrix (2026-12-07). The fixture camera of every scene is first the wide room camera, then three other sides of it, then a close three-quarter camera on the person (`hero_three_quarter`, sizes close and medium) from 16 sides, most of them in front of the person; a camera the compiler refuses only for camera reasons moves on to the next side, and each scene keeps the cameras it tried with their reasons (`cameras_tried` in `matrix.json`). No threshold changed. Result: 184 of the 272 carried scenes have a camera the compiler accepts (was 137); 88 still carry `camera_notes` — on their best side 46 have a prop under 24 px (8–23 px: hex bolt, hex nut, hex key, pen with the whole person framed), 40 have the prop hidden by the body, 12 the person hidden by the support, 2 by the table, 2 the person outside the safe area. Each of the 184 was then rendered on its own (`node scripts/moto3d/render-each-shot.mjs "<project root>" storage/app/exports/studio-hold-proof` → `storage/app/exports/studio-hold-proof/one/<scene>/video.mp4`, 1280×720, 24 fps, 240 frames; `one/summary.json`): **69 export**, 115 are refused by the capture, which re-measures readability on the rendered pixels, where the closed fingers cover a small prop more than the compiler's box estimate (77 `camera.obstructed`, 38 `camera.detail_unreadable`). Video exists for 12 props (pencil, paint pen, paper sheet, document folder, tube stock, torque wrench, harness connector, helmet, both riding gloves, toolbox, screwdriver) and for none of 9 (pen, sheet metal blank, hex key, hex bolt, hex nut, buffing cloth, needle and thread, test lead, switch panel). The contact sheet `sheet-video.png` (frame 100 of one video per prop) was inspected: the person holds, carries or sets down the prop with the hand the gate measured. So: hand contact is measured for all 272 carried scenes; video acceptance covers 69 of them; the other 203 are not accepted by video.
