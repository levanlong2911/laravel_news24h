<?php

declare(strict_types=1);

// Offline release builder. Existing 1.0.0 entries are copied without changing their data.
$root = dirname(__DIR__, 2);
$catalog = json_decode(file_get_contents($root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.0.0.json'), false, 512, JSON_THROW_ON_ERROR);
$catalog->version = '1.1.0';
$observe = array_values(array_filter($catalog->behaviors, static fn (object $b): bool => $b->id === 'observe'))[0];
$entry = json_decode(json_encode($observe), true, 512, JSON_THROW_ON_ERROR);
$entry['id'] = 'present_subject';
$entry['title_vi'] = 'Chỉ tay, chạm hoặc cúi kiểm tra đối tượng';
$entry['objects']['contact'] = ['kinds' => ['point'], 'required' => false];
$entry['parameters']['properties']['gesture'] = ['type' => 'string', 'enum' => ['point', 'tap', 'crouch_inspect'], 'default' => 'point'];
$entry['parameters']['properties']['hand'] = ['type' => 'string', 'enum' => ['hand_l', 'hand_r'], 'default' => 'hand_r'];
$entry['stages'] = [
    ['stage' => 'approach', 'share_min' => 0.3, 'share_max' => 0.5],
    ['stage' => 'operate', 'share_min' => 0.4, 'share_max' => 0.65],
    ['stage' => 'finish', 'share_min' => 0.2, 'share_max' => 0.4],
];
$entry['duration_ms'] = ['min' => 1500, 'max' => 30000];
$entry['writes'] = [...$entry['writes'], 'effector:{actor}.hand_l.position', 'effector:{actor}.hand_r.position', 'hand:{actor}.hand_l.grip', 'hand:{actor}.hand_r.grip'];
$entry['blend'] = new stdClass;
$entry['compiles_to'] = ['core' => ['actions', 'tracks'], 'execution' => ['segments', 'writes', 'hand_actions', 'constraints', 'expected_results'],
    'action' => ['default' => 'point', 'by_parameter' => ['gesture' => ['point' => 'point', 'tap' => 'tap', 'crouch_inspect' => 'crouch_inspect']]]];
$entry['tolerances'] = ['hand_grip', 'result'];
$entry['results'] = [];
$entry['results_when'] = [];
$catalog->behaviors[] = $entry;
$file = $root.'/resources/ai/moto/3d/Moto3DBehaviorCatalog-1.1.0.json';
file_put_contents($file, json_encode($catalog, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Built Moto3DBehaviorCatalog 1.1.0 locally.\n";
