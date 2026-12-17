<?php

$at = '2026-12-08 12:00:00';
$schema = static function (string $id, string $key, string $name, string $version, string $file, string $note, string $created): array {
    $path = 'resources/ai/moto/schemas/'.$file;
    $content = (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);

    return [
        'id' => $id,
        'namespace' => 'moto',
        'schema_key' => $key,
        'version' => $version,
        'name' => $name,
        'schema_content' => $content,
        'schema_sha256' => hash('sha256', $content),
        'source_file' => $path,
        'json_schema_id' => 'https://superyacht.local/schemas/'.$key,
        'json_schema_dialect' => 'https://json-schema.org/draft/2020-12/schema',
        'dependencies' => '[]',
        'status' => 'published',
        'change_note' => $note,
        'created_by' => 'db:seed AiPhaseSeeder',
        'created_at' => $created,
        'published_at' => $created,
    ];
};
$filmPolicy = <<<'JSON'
{
  "format": "moto-film-policy-v1",
  "schema": "MotoFilmPolicy@1.1.0",
  "output_profile": "moto-portrait-1080p30-v1",
  "timeline": {
    "interval": "half_open",
    "quantization": "exact"
  },
  "picture": {
    "order": "approved_plan",
    "trim": "approved_used_interval",
    "retime": false,
    "crop": false
  },
  "transitions": {
    "allowed": ["cut", "match_cut", "time_jump", "dip", "continuous"],
    "dip": {
      "colour": "black",
      "each_side_ms": 200,
      "overlap": false
    }
  },
  "audio": {
    "policy": "clip_only",
    "silent_clip": "silence",
    "boundary_treatment": "cut",
    "separate_tracks": false
  },
  "cards": {
    "text": "verbatim",
    "style_profile": "moto-card-style-v1",
    "reading_speed": {
      "unit": "words_per_second",
      "warning_above": 3
    }
  }
}
JSON;
$editPolicy = <<<'JSON'
{
  "format": "moto-film-edit-policy-v1",
  "schema": "MotoFilmEditPolicy@1.1.0",
  "edit_plan": "MotoFilmEditPlan@1.1.0",
  "origins": ["default"],
  "sequence": {
    "order": "approved_plan",
    "take": "approved_clip",
    "trim": "approved_used_interval",
    "transition": "approved_plan",
    "omissions": false
  },
  "audio_tracks": ["clip_audio"],
  "colour": ["none"],
  "text_tracks": ["script_cards"],
  "confirmation": "with_render_request"
}
JSON;
$phase = static fn (string $id, string $code, string $name, string $content, string $basedOn, string $note): array => [
    'id' => $id,
    'category' => 'moto',
    'workflow_code' => 'harley_custom_v1',
    'phase_code' => $code,
    'kind' => 'phase',
    'name' => $name,
    'sort_order' => 11,
    'needs' => null,
    'parallel_with' => null,
    'stop' => null,
    'status' => 'published',
    'source_file' => null,
    'source_section_key' => null,
    'created_by' => 'db:seed AiPhaseSeeder',
    'revision' => 2,
    'prompt_content' => $content,
    'content_sha256' => hash('sha256', $content),
    'is_current' => 0,
    'based_on_id' => $basedOn,
    'change_note' => $note,
    'created_at' => $at,
    'published_at' => $at,
];
$link = static fn (string $id, string $phaseId, string $schemaId, string $role, string $slot): array => [
    'id' => $id,
    'phase_id' => $phaseId,
    'schema_id' => $schemaId,
    'role' => $role,
    'slot_key' => $slot,
    'data_pointer' => '',
    'validation_mode' => 'whole',
    'is_required' => 1,
    'created_at' => $at,
];

return [
    'schemas' => [
        $schema('f553a76c-1d7f-446e-b743-57b1b55b68d5', 'MotoFilmPolicy', 'Moto Phase 11 — film policy (moto-film-policy-v1)', '1.1.0', 'MotoFilmPolicy-1.1.0.schema.json', 'The cutting policy phase-11 revision 2 stores as its prompt_content, checked by PHP before a film plan is compiled; no model reads it. 1.0.0 with the transition continuous, joined straight: the shot opens on the layout and the state the shot before ends on, checked where the shots are made. 1.0.0 stays as published.', $at),
        $schema('dfc2c1f0-d405-4667-891e-6480c71e3064', 'MotoFilmPlan', 'Moto Phase 11 — film plan (moto-film-plan-v1)', '1.2.0', 'MotoFilmPlan-1.2.0.schema.json', 'The film plan compiled from MotoFilmPolicy 1.1.0, whose copy it keeps; a clip may come in continuous. 1.1.0 stays as published and is the plan of MotoFilmPolicy 1.0.0.', $at),
        $schema('7fff695b-b3a6-41dd-9239-4c773cb7d5da', 'MotoFilmEditPolicy', 'Moto Phase 11 — edit policy (moto-film-edit-policy-v1)', '1.1.0', 'MotoFilmEditPolicy-1.1.0.schema.json', 'The edit policy phase-11-edit revision 2 stores as its prompt_content: 1.0.0 whose edit plans are written in MotoFilmEditPlan 1.1.0. 1.0.0 stays as published.', $at),
        $schema('5aedbb48-96bd-4e4b-83a8-6b2277fb6679', 'MotoFilmEditPlan', 'Moto Phase 11 — edit plan (moto-film-edit-plan-v1)', '1.1.0', 'MotoFilmEditPlan-1.1.0.schema.json', 'The edit plan of 1.0.0 whose segments may come in continuous. 1.0.0 stays as published.', $at),
    ],
    'phases' => [
        $phase('5c0777a0-3a00-4234-b698-5241d0cdf3cf', 'phase-11', 'Phase 11 — Film policy (cut by PHP and FFmpeg, no model)', $filmPolicy, 'c7f0db6c-0304-4eb1-aba4-ba092b2cd5bc',
            'moto-film-policy-v1 under MotoFilmPolicy 1.1.0, read through action spec.film of release moto-cinematic-3s-v25 with executor none: revision 1 with the transition continuous, which the film joins straight — the shot opens on the layout and the state the shot before ends on, and that continuity is checked where the shots are made; plans are written in MotoFilmPlan 1.2.0. Every other value is that of revision 1. Code checks the data, the frames, the text layout, the files and what FFmpeg can do; it judges no wording.'),
        $phase('e400f283-8414-4495-a7d2-67fc3ac96924', 'phase-11-edit', 'Phase 11 — Edit plan policy (default plan made by code, no model)', $editPolicy, 'cfaefec5-5df6-4613-a9d9-9603886507a2',
            'moto-film-edit-policy-v1 under MotoFilmEditPolicy 1.1.0, read through action spec.film_edit of release moto-cinematic-3s-v25 with executor none: revision 1 with its edit plans written in MotoFilmEditPlan 1.1.0, whose segments may come in continuous as the approved shot plan names. Every other decision is that of revision 1. Code checks ids, hashes and intervals; it judges no wording.'),
    ],
    'links' => [
        $link('7adddc47-3032-466d-bdae-d2b225a61035', '5c0777a0-3a00-4234-b698-5241d0cdf3cf', 'f553a76c-1d7f-446e-b743-57b1b55b68d5', 'input', 'film_policy'),
        $link('ceabf7d2-5211-467f-8fe5-163ea08d0067', '5c0777a0-3a00-4234-b698-5241d0cdf3cf', 'dfc2c1f0-d405-4667-891e-6480c71e3064', 'output', 'film_plan'),
        $link('6dfe215a-f2ff-433d-bf04-bd3e4d41879a', 'e400f283-8414-4495-a7d2-67fc3ac96924', '7fff695b-b3a6-41dd-9239-4c773cb7d5da', 'input', 'edit_policy'),
        $link('3593d837-2610-44ec-bd88-08dbf833cd1a', 'e400f283-8414-4495-a7d2-67fc3ac96924', '5aedbb48-96bd-4e4b-83a8-6b2277fb6679', 'output', 'edit_plan'),
    ],
];
