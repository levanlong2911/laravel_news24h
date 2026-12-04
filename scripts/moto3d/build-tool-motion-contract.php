<?php

declare(strict_types=1);

/** Offline compatible releases: preserve the original execution schema and all existing behavior entries. */
$root = dirname(__DIR__, 2);
$schema = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.0.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.1.0';
$schema->description .= ' Version 1.1.0 adds parent-local XYZ rotation_deg mechanisms, interpolated by quaternion, for rigid props and set objects.';
$defs = $schema->{'$defs'};
$defs->property_key->pattern = str_replace('position|heading_deg', 'position|rotation_deg|heading_deg', $defs->property_key->pattern);
foreach (['property', 'writes'] as $field) {
    $defs->mechanism->properties->$field->pattern = str_replace('position|heading_deg', 'position|rotation_deg|heading_deg', $defs->mechanism->properties->$field->pattern);
}
$defs->mechanism->allOf[0]->if->properties->property = (object) ['enum' => ['position', 'rotation_deg']];
$defs->mechanism->properties->property->description .= ' rotation_deg is an absolute parent-local Euler XYZ orientation in degrees; interpolate orientations on the shortest quaternion arc between adjacent keys.';
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
file_put_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.1.0.schema.json', json_encode($schema, $flags)."\n");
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
file_put_contents($root.'/public/assets/js/moto3d/execution-schema-1.1.js', '/** Generated offline by build-tool-motion-contract.php. */'."\nexport const EXECUTION_SCHEMA_1_1 = ".json_encode($strip($schema), $flags).";\n");
echo "Built execution rotation contract 1.1.0 locally.\n";
$catalog = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.1.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.2.0';
foreach ($catalog->behaviors as $behavior) {
    if ($behavior->id === 'fasten') {
        $behavior->version = 2;
        $behavior->writes[] = '{objects.tool}.position';
        $behavior->writes[] = '{objects.tool}.rotation_deg';
    }
}
file_put_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.2.0.json', json_encode($catalog, $flags)."\n");
echo "Built tool motion behavior library 1.2.0 locally.\n";
