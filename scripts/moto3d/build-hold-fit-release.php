<?php

declare(strict_types=1);

/**
 * Builds the fitted-hold releases offline from resources/ai/moto/3d/Moto3DPropHolds-1.0.0.json (fit-prop-grips.mjs):
 * - Moto3DBehaviorCatalog 1.4.0 = 1.3.0 + prop_holds (how each catalog prop is picked up, carried and held: hold point,
 *   grip, primitive and the fit measured on the neutral GLB hands, or the reason it is not carried); receive_object 2,
 *   carry_place 2 and fasten 4 take a prop at those holds instead of the folder edges or a flat hand beside it;
 * - Moto3DExecution 1.6.0 = 1.5.0 + hand_actions[].hold (the hold a hand closes on, with the fit of that hand);
 * - StudioSceneCatalog 1.9.0 = 1.8.0 + hand_convention neutral_fit_v1 and the behavior 1.4.0 pin.
 * Existing release files are not rewritten. Usage: php scripts/moto3d/build-hold-fit-release.php
 */
$root = dirname(__DIR__, 2);
require __DIR__.'/release-file.php';
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
$holdsFile = $root.'/resources/ai/moto/3d/Moto3DPropHolds-1.0.0.json';
$holds = json_decode((string) file_get_contents($holdsFile), false, 512, JSON_THROW_ON_ERROR);

$behavior = json_decode((string) file_get_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.3.0.json'), false, 512, JSON_THROW_ON_ERROR);
$behavior->version = '1.4.0';
$behavior->description .= ' Version 1.4.0 adds prop_holds: receive_object 2 and carry_place 2 pick up a catalog prop at its own hold (point, grip, one or two hands) and refuse props that are not carried by hand; fasten 4 holds its driver, torque wrench and marker at their holds. Each hold carries the fit of the drawn hand measured on the neutral GLB hands (execution 1.6.0).';
// The catalogue keeps each fit and a summary of its measures; the per-asset rows stay in Moto3DPropHolds-1.0.0.json.
foreach ($holds->props as $prop) {
    foreach (['one', 'two'] as $kind) {
        foreach ($prop->{$kind} ?? [] as $hold) {
            foreach (['hand_l', 'hand_r'] as $side) {
                $fit = $hold->fit->{$side};
                $contacts = [];
                $lowest = [];
                foreach ($fit->residual->rows as $row) {
                    $contacts = [...$contacts, ...array_values((array) $row->contacts_mm)];
                    $lowest[] = $row->lowest_mm;
                }
                $fit->residual = (object) ['gate_ok' => $fit->residual->gate_ok, 'farthest_contact_mm' => max($contacts), 'deepest_mm' => min($lowest)];
            }
        }
    }
}
$behavior->prop_holds = (object) [
    'format' => $holds->format, 'version' => $holds->version, 'convention' => $holds->convention,
    'sha256' => 'sha256:'.hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($holdsFile))),
    'fitted_on' => $holds->fitted_on, 'gate' => $holds->gate, 'props' => $holds->props,
];
foreach ($behavior->behaviors as $entry) {
    if ($entry->id === 'receive_object' || $entry->id === 'carry_place') {
        $entry->version = 2;
    }
    if ($entry->id === 'fasten') {
        $entry->version = 4;
    }
}
moto3d_write_release($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.4.0.json', json_encode($behavior, $flags)."\n");

$schema = json_decode((string) file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.5.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.6.0';
$schema->description .= ' Version 1.6.0 adds optional hand_actions[].hold: the catalog hold a hand closes on (prop, point, grip, primitive) with the fit of that hand; the drawn hand turns to the hold frame and closes its fingers to the fitted angles, while the logical hand point, attachments and checks are unchanged.';
$vec = static fn (int $n): object => (object) ['type' => 'array', 'minItems' => $n, 'maxItems' => $n, 'items' => (object) ['type' => 'number']];
$schema->{'$defs'}->hand->properties->hold = (object) [
    'description' => 'The hold the hand closes on (behavior catalog prop_holds), with the fit of this hand.',
    'type' => 'object', 'additionalProperties' => false,
    'required' => ['resource', 'prop_id', 'name', 'grip', 'shape', 'symmetric', 'position', 'axis', 'fit'],
    'properties' => (object) [
        'resource' => (object) ['type' => 'string', 'pattern' => '^tool:[a-z][a-z0-9_]*$'],
        'prop_id' => (object) ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'],
        'name' => (object) ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'],
        'grip' => $schema->{'$defs'}->hand->properties->grip,
        'shape' => (object) ['enum' => ['cylinder', 'slab', 'sphere']],
        'part' => (object) ['type' => ['string', 'null']],
        'symmetric' => (object) ['type' => 'boolean'],
        'position' => $vec(3), 'axis' => $vec(3), 'normal' => $vec(3),
        'fit' => (object) ['type' => 'object', 'additionalProperties' => false, 'required' => ['rotation', 'pocket_per_height', 'fingers'], 'properties' => (object) [
            'rotation' => $vec(4), 'pocket_per_height' => $vec(3),
            'fingers' => (object) ['type' => 'object', 'additionalProperties' => false, 'required' => ['thumb', 'index', 'middle', 'ring', 'little'], 'properties' => (object) [
                'thumb' => $vec(5), 'index' => $vec(4), 'middle' => $vec(4), 'ring' => $vec(4), 'little' => $vec(4)]],
        ]],
    ],
];
moto3d_write_release($root.'/resources/ai/moto/3d/Moto3DExecution-1.6.0.schema.json', json_encode($schema, $flags)."\n");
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
moto3d_write_release($root.'/public/assets/js/moto3d/execution-schema-1.6.js', '/** Generated offline by build-hold-fit-release.php. */'."\nexport const EXECUTION_SCHEMA_1_6 = ".json_encode($strip($schema), $flags).";\n");

$studio = json_decode((string) file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.8.0.json'), false, 512, JSON_THROW_ON_ERROR);
$studio->version = '1.9.0';
$studio->hand_convention = 'neutral_fit_v1';
$studio->behaviors = (object) ['version' => '1.4.0', 'sha256' => 'sha256:'.hash_file('sha256', $root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.4.0.json')];
$studio->description .= ' Version 1.9.0 picks up, carries and holds every catalog prop at its own fitted hold (behavior 1.4.0, execution 1.6.0): the drawn hand turns to the held part and closes its fingers on it as measured on the neutral GLB hands; props that are not carried by hand are refused with the reason.';
moto3d_write_release($root.'/resources/ai/studio/StudioSceneCatalog-1.9.0.json', json_encode($studio, $flags)."\n");
echo "Built behavior 1.4.0, execution 1.6.0 and studio 1.9.0 locally.\n";
