<?php

declare(strict_types=1);

/** Local opt-in surface-calibrated key pose; retain all previously released files. */
$root = dirname(__DIR__, 2);
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.4.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.5.0';
$catalog->hand_convention = 'neutral_grip_pocket_v2';
$catalog->description .= ' Version 1.5.0 uses the neutral-key-v2 full finger orientation and surface-calibrated key pocket on the pinned neutral skins (execution 1.4.0); other grips retain their previous poses.';
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.5.0.json', json_encode($catalog, $flags)."\n");
$schema = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.3.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.4.0';
$schema->description .= ' Version 1.4.0 uses the neutral-key-v2 key pose with full finger-joint orientation and a surface-calibrated pocket. Logical attachment/contact targets are unchanged.';
file_put_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.4.0.schema.json', json_encode($schema, $flags)."\n");
echo "Built StudioSceneCatalog 1.5.0 and execution schema 1.4.0 locally.\n";
