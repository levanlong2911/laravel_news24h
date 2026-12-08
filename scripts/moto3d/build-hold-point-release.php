<?php

declare(strict_types=1);

/**
 * The releases after the pushed fitted-hold release (behavior 1.4.0, execution 1.6.0, studio 1.9.0, holds 1.0.0), built
 * offline; released files are never rewritten (release-file.php):
 * - Moto3DBehaviorCatalog 1.5.0 = 1.4.0 with the holds of Moto3DPropHolds-1.1.0.json (canonical hold points: a cylinder
 *   hold sits on the axis of its handle, as the runtime and the fitter use it; the tube held at 0.35/0.85 m), a crouch to
 *   a landing below 0.55 m, and receive_object 3, carry_place 3 and fasten 5 (the compiler's refined holds: carry beside
 *   the holding shoulder, landing on the lowest point, the slab face chosen once, reach checked on the drawn wrist);
 * - Moto3DExecution 1.7.0 = 1.6.0 + hand_actions[].hold.variant (the slab face the compiler chose);
 * - StudioSceneCatalog 1.10.0 = 1.9.0 + hand_convention neutral_fit_v2 (execution 1.7.0) and the behavior 1.5.0 pin.
 * Usage: php scripts/moto3d/build-hold-point-release.php
 */
$root = dirname(__DIR__, 2);
require __DIR__.'/release-file.php';
$flags = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
$holdsFile = $root.'/resources/ai/moto/3d/Moto3DPropHolds-1.1.0.json';
$holds = json_decode((string) file_get_contents($holdsFile), false, 512, JSON_THROW_ON_ERROR);
// The catalogue keeps each fit and a summary of its measures; the per-asset rows stay in the holds file.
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

$behavior = json_decode((string) file_get_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.4.0.json'), false, 512, JSON_THROW_ON_ERROR);
$behavior->version = '1.5.0';
$behavior->description .= ' Version 1.5.0 takes the holds of Moto3DPropHolds 1.1.0 (each hold on its canonical point: on the axis of a handle), crouches to a landing below 0.55 m, and refines receive_object 3, carry_place 3 and fasten 5: a one-hand load is carried and set down in front of the holding shoulder, a two-hand load keeps the offset of its holds, a prop is set down on its lowest point, a slab is pinched from the face the compiler chose, and reach is checked on the drawn wrist (execution 1.7.0).';
$behavior->prop_holds = (object) [
    'format' => $holds->format, 'version' => $holds->version, 'convention' => $holds->convention,
    'sha256' => 'sha256:'.hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($holdsFile))),
    'fitted_on' => $holds->fitted_on, 'gate' => $holds->gate, 'props' => $holds->props,
];
foreach ($behavior->behaviors as $entry) {
    if ($entry->id === 'receive_object' || $entry->id === 'carry_place') {
        $entry->version = 3;
    }
    if ($entry->id === 'carry_place') {
        $entry->compiles_to->action->low = (object) ['below_m' => 0.55, 'kind' => 'crouch_inspect'];
    }
    if ($entry->id === 'fasten') {
        $entry->version = 5;
    }
}
moto3d_write_release($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.5.0.json', json_encode($behavior, $flags)."\n");

$schema = json_decode((string) file_get_contents($root.'/resources/ai/moto/3d/Moto3DExecution-1.6.0.schema.json'), false, 512, JSON_THROW_ON_ERROR);
$schema->properties->schema_version->const = '1.7.0';
$schema->description .= ' Version 1.7.0 adds hand_actions[].hold.variant: the face a slab hold is pinched from, chosen once by the compiler, so the drawn hand never turns the slab over mid-hold.';
$schema->{'$defs'}->hand->properties->hold->properties->variant = (object) [
    'description' => 'Slab holds: the face the compiler chose (0 the fitted hold frame, 1 its half-turn about the outward axis).', 'enum' => [0, 1],
];
moto3d_write_release($root.'/resources/ai/moto/3d/Moto3DExecution-1.7.0.schema.json', json_encode($schema, $flags)."\n");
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
moto3d_write_release($root.'/public/assets/js/moto3d/execution-schema-1.7.js', '/** Generated offline by build-hold-point-release.php. */'."\nexport const EXECUTION_SCHEMA_1_7 = ".json_encode($strip($schema), $flags).";\n");

$studio = json_decode((string) file_get_contents($root.'/resources/ai/studio/StudioSceneCatalog-1.9.0.json'), false, 512, JSON_THROW_ON_ERROR);
$studio->version = '1.10.0';
$studio->hand_convention = 'neutral_fit_v2';
$studio->behaviors = (object) ['version' => '1.5.0', 'sha256' => 'sha256:'.hash_file('sha256', $root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.5.0.json')];
$studio->description .= ' Version 1.10.0 uses the refined holds of behavior 1.5.0 and execution 1.7.0 (canonical hold points, a one-hand load beside its shoulder, landing on the lowest point, the slab face chosen once, reach checked on the drawn wrist); revisions of 1.9.0 keep the holds they pinned.';
moto3d_write_release($root.'/resources/ai/studio/StudioSceneCatalog-1.10.0.json', json_encode($studio, $flags)."\n");
echo "Built behavior 1.5.0, execution 1.7.0 and studio 1.10.0 locally.\n";
