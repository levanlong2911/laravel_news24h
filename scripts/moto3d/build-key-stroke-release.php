<?php

declare(strict_types=1);

/** Opt-in bounded hex-key strokes and typed hand orientations, built entirely offline. */
$root = dirname(__DIR__, 2);
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
$schema = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.4.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.5.0';
$schema->description .= ' Version 1.5.0 adds optional world-space convention-hand rotation_keys on hand_actions. Quaternion interpolation preserves orientation; blend_ms fades orientation in at the first key and out after the last key. Orientation belongs to the same hand/grip writer.';
$schema->{'$defs'}->hand->properties->rotation_keys = (object) [
    'type' => 'array', 'minItems' => 2, 'maxItems' => 512,
    'items' => (object) ['type' => 'object', 'additionalProperties' => false, 'required' => ['t_ms', 'rotation_deg'],
        'properties' => (object) ['t_ms' => (object) ['$ref' => '#/$defs/ms'], 'rotation_deg' => (object) ['type' => 'array', 'minItems' => 3, 'maxItems' => 3, 'items' => (object) ['type' => 'number']]]],
];
file_put_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.5.0.schema.json', json_encode($schema, $flags)."\n");
$strip = static function ($node) use (&$strip) {
    if ($node instanceof stdClass) {
        foreach (['$schema', '$id', 'title', 'description', '$comment'] as $key) {
            unset($node->$key);
        }
        foreach (get_object_vars($node) as $key => $value) {
            $node->$key = $strip($value);
        }
    } elseif (is_array($node)) {
        $node = array_map($strip, $node);
    }

    return $node;
};
file_put_contents($root.'/public/assets/js/moto3d/execution-schema-1.5.js', '/** Generated offline by build-key-stroke-release.php. */'."\nexport const EXECUTION_SCHEMA_1_5 = ".json_encode($strip($schema), $flags).";\n");
$behavior = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.2.0.json'), false, 512, JSON_THROW_ON_ERROR);
$behavior->version = '1.3.0';
foreach ($behavior->behaviors as $entry) {
    if ($entry->id === 'fasten') {
        $entry->version = 3;
    }
}
file_put_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.3.0.json', json_encode($behavior, $flags)."\n");
$studio = json_decode(file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.5.0.json'), false, 512, JSON_THROW_ON_ERROR);
$studio->version = '1.6.0';
$studio->hand_convention = 'neutral_key_strokes_v1';
$studio->behaviors = (object) ['version' => '1.3.0', 'sha256' => 'sha256:'.hash_file('sha256', $root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.3.0.json')];
$studio->description .= ' Version 1.6.0 enables execution 1.5.0 hand orientations with the neutral-key-v2 finger surface profile and bounded hex-key strokes from behavior 1.3.0.';
file_put_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.6.0.json', json_encode($studio, $flags)."\n");
echo "Built opt-in studio 1.6.0, execution 1.5.0 and behavior 1.3.0 locally.\n";
