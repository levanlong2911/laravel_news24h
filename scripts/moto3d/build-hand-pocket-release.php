<?php

declare(strict_types=1);

/**
 * Builds the opt-in "palm pocket" releases offline, without rewriting any file a revision pins:
 * - StudioSceneCatalog 1.3.0 = 1.2.0 + hand_convention "palm_pocket";
 * - Moto3DExecution 1.2.0 = the 1.1.0 schema with its version constant raised: an execution of that version is played with
 *   held things in the palm pocket of the rendered hand (character-rig.js `pockets`); the logical hand point (effectors,
 *   hand_frames, contacts, attachments) stays the grip point, so the behavior compiler and every check are unchanged.
 * Usage: php scripts/moto3d/build-hand-pocket-release.php
 */
$root = dirname(__DIR__, 2);
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

$catalog = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.2.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.3.0';
$catalog->description .= ' Version 1.3.0 plays held props and tools in the palm pocket of the rendered hand (execution schema 1.2.0); the grip point the behaviors aim at and every check are unchanged.';
$catalog->hand_convention = 'palm_pocket';
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.3.0.json', json_encode($catalog, $flags)."\n");

$schema = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.1.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.2.0';
$schema->description .= ' Version 1.2.0 keeps the structure of 1.1.0; a hand that holds a prop or a tool is posed with the palm pocket on the grip point (the logical hand point the behaviors aim at, attach to and are checked at), instead of the wrist joint.';
file_put_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.2.0.schema.json', json_encode($schema, $flags)."\n");

echo "Built StudioSceneCatalog 1.3.0 and Moto3DExecution 1.2.0 locally.\n";
