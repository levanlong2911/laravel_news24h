<?php

declare(strict_types=1);

/** Offline opt-in release; preserve every older catalog/schema byte for frozen revisions. */
$root = dirname(__DIR__, 2);
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.3.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.4.0';
$catalog->hand_convention = 'neutral_grip_pocket_v1';
$catalog->description .= ' Version 1.4.0 uses the neutral-key-v1 thumb opposition and thumb/index grip pocket on the pinned neutral character skins (execution 1.3.0). Other grips retain their palm pocket.';
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.4.0.json', json_encode($catalog, $flags)."\n");
$schema = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.2.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.3.0';
$schema->description .= ' Version 1.3.0 uses the neutral-key-v1 thumb opposition and thumb/index pocket for a held key grip; other grips retain the 1.2.0 palm pocket. Logical attachments and contact points are unchanged.';
file_put_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.3.0.schema.json', json_encode($schema, $flags)."\n");
echo "Built StudioSceneCatalog 1.4.0 and execution schema 1.3.0 locally.\n";
