<?php

// Thu muc dung chung cho moi bang chung va bang gia cua provider anh.
$providerEvidenceDir = resource_path('ai/providers');

// The 3D module and its Phase 10 contract share one switch; an explicit false still disables them.
$moto3dEnabled = (bool) env('VIDEO_3D_ENABLED', true);

$designContracts = [
    'vessel_design_v4' => [
        'prompt_dir' => resource_path('ai/screenplay/design'),
        'schema_path' => resource_path('ai/screenplay/schemas/vessel_design_v4.json'),
        'prompt_version' => env('SCREENPLAY_DESIGN_PROMPT_VERSION', 'vessel-design-v4-r2'),
    ],
];
$designContract = (string) env('SCREENPLAY_DESIGN_CONTRACT', 'vessel_design_v4');

return [
    'provider_evidence_dir' => $providerEvidenceDir,

    'render_worker_token' => env('RENDER_WORKER_TOKEN'),

    'runner' => [
        'log_dir' => env('VIDEO_RUNNER_LOG_DIR', storage_path('logs/video-runner')),

        'log_retention_days' => env('VIDEO_RUNNER_LOG_RETENTION_DAYS', 21),
    ],

    'async' => [
        'enabled' => (bool) env('VIDEO_ASYNC_ENABLED', false),
        'execution_margin_seconds' => (int) env('VIDEO_QUEUE_EXECUTION_MARGIN_SECONDS', 120),
        'state_directory' => storage_path('framework/cache/video-queue'),
        'supervisor' => [
            'tick_seconds' => 1,
            'ram_reserve_mb' => (int) env('VIDEO_QUEUE_RAM_RESERVE_MB', 1536),
            'completion_reserve_mb' => (int) env('VIDEO_QUEUE_COMPLETION_RESERVE_MB', 600),
            'spawn_per_tick' => (int) env('VIDEO_QUEUE_SPAWN_PER_TICK', 4),
            'db_connections_per_worker' => 1,
            'process_estimate_mb' => ['api' => 80, 'image' => (int) env('VIDEO_QUEUE_IMAGE_ESTIMATE_MB', 400), 'poll' => 60, 'download' => 120, 'ffmpeg' => 300],
            'startup_seconds' => 10,
            'cpu_reserve' => 1,
            'max_processes' => (int) env('VIDEO_QUEUE_MAX_PROCESSES', 0),
            'db_connection_ceiling' => 0.8,
            'stop_wait_seconds' => 30,
            'recovery_every_seconds' => 60,
            'recovery_batch' => 50,
            'pending_grace_seconds' => 600,
            'heartbeat_stale_seconds' => 30,
        ],
        'rate_limit' => [
            'default_retry_seconds' => 60,
            'max_delay_seconds' => 600,
            'max_wait_seconds' => 1800,
            'cooldown_lock_seconds' => 5,
            'client_retry' => true,
            'client_wait_seconds' => (int) env('VIDEO_IMAGE_CLIENT_WAIT_SECONDS', 10),
        ],
    ],

    'openai_image' => [
        'disk' => env('VIDEO_IMAGE_DISK', 'video_artifacts'),

        'memory_limit' => env('VIDEO_IMAGE_MEMORY_LIMIT', '1024M'),

        'timeout' => (int) env('VIDEO_IMAGE_TIMEOUT', 300),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),

        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),

        'versions' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GEMINI_API_VERSIONS', 'v1beta,v1')),
        ))),

        'timeout' => (int) env('GEMINI_HTTP_TIMEOUT', 60),

        'evidence_dir' => $providerEvidenceDir,

        'disk' => env('VIDEO_IMAGE_DISK', 'video_artifacts'),

        'image_timeout' => (int) env('GEMINI_IMAGE_TIMEOUT', 300),
    ],

    'media_models' => [
        'image' => [
            'environment_plate' => [
                [
                    'id' => 'openai:gpt-image-2.6-flare',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2.6-flare',
                    'label' => 'GPT Image 2.6 Flare — tạo và sửa ảnh nhanh',
                    'default' => true,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1152x2048',
                        'default_quality' => 'low',
                    ],
                ],
                [
                    'id' => 'openai:gpt-image-2.6-sunburst',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2.6-sunburst',
                    'label' => 'GPT Image 2.6 Sunburst — ảnh chi tiết, sửa chính xác',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1152x2048',
                        'default_quality' => 'low',
                    ],
                ],
                [
                    'id' => 'openai:gpt-image-2',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2',
                    'label' => 'GPT Image 2',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1152x2048',
                        'default_quality' => 'low',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-3.1-flash-lite-image',
                    'provider' => 'gemini',
                    'model' => 'gemini-3.1-flash-lite-image',
                    'label' => 'Nano Banana 2 Lite',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4',
                            '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_09_12.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_09_14.json',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-nano-banana-2.1',
                    'provider' => 'gemini',
                    'model' => 'gemini-nano-banana-2.1',
                    'label' => 'Nano Banana 2.1',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4',
                            '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K', '2K', '4K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_11_10.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_11_10.json',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-3-pro-image',
                    'provider' => 'gemini',
                    'model' => 'gemini-3-pro-image',
                    'label' => 'Nano Banana Pro',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K', '2K', '4K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_09_12.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_09_14.json',
                    ],
                ],
            ],

            'location_reference' => [
                [
                    'id' => 'openai:gpt-image-2.6-flare',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2.6-flare',
                    'label' => 'GPT Image 2.6 Flare — tạo và sửa ảnh nhanh',
                    'default' => true,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'capabilities' => ['generate', 'edit_sources'],
                    'max_sources' => 4,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1536x1024',
                        'default_quality' => 'high',
                    ],
                ],
                [
                    'id' => 'openai:gpt-image-2.6-sunburst',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2.6-sunburst',
                    'label' => 'GPT Image 2.6 Sunburst — ảnh chi tiết, sửa chính xác',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'capabilities' => ['generate', 'edit_sources'],
                    'max_sources' => 4,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1152x2048',
                        'default_quality' => 'low',
                    ],
                ],
                [
                    'id' => 'openai:gpt-image-2',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2',
                    'label' => 'GPT Image 2',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'capabilities' => ['generate'],
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1152x2048',
                        'default_quality' => 'low',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-3.1-flash-lite-image',
                    'provider' => 'gemini',
                    'model' => 'gemini-3.1-flash-lite-image',
                    'label' => 'Nano Banana 2 Lite',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'capabilities' => ['generate'],
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4',
                            '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_09_12.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_09_14.json',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-nano-banana-2.1',
                    'provider' => 'gemini',
                    'model' => 'gemini-nano-banana-2.1',
                    'label' => 'Nano Banana 2.1',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'capabilities' => ['generate'],
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4',
                            '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K', '2K', '4K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_11_10.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_11_10.json',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-3-pro-image',
                    'provider' => 'gemini',
                    'model' => 'gemini-3-pro-image',
                    'label' => 'Nano Banana Pro',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'capabilities' => ['generate'],
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K', '2K', '4K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_09_12.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_09_14.json',
                    ],
                ],
            ],

            /*
             * O NEO DANH TINH. Ten task trung `DesignImageStore::ANCHOR_TYPE` de khong
             * sinh ra mot he ten thu hai canh `image_type`.
             *
             * Evidence file dung chung voi `environment_plate`: chung chung minh MODEL
             * co that, nhan `imageConfig`, va gia bao nhieu — khong cai nao noi ve task.
             * Chep lai ten file o day chu khong tro sang task kia: mot ngay nao do hai
             * task co the dung hai ban evidence khac nhau, va luc do khong ai phai go
             * mot tham chieu cheo ra truoc.
             */
            'identity_anchor' => [
                [
                    'id' => 'openai:gpt-image-2',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2',
                    'label' => 'GPT Image 2',
                    // MAC DINH giu nguyen: Nano Banana la lua chon them, khong phai
                    // thay the. KHONG so gia o day — anchor cho chon ca ba muc chat
                    // luong, nen mot con so don le se sai o hai muc con lai.
                    'default' => true,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1152x2048',
                        'default_quality' => 'low',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-3.1-flash-lite-image',
                    'provider' => 'gemini',
                    'model' => 'gemini-3.1-flash-lite-image',
                    'label' => 'Nano Banana 2 Lite',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4',
                            '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_09_12.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_09_14.json',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-nano-banana-2.1',
                    'provider' => 'gemini',
                    'model' => 'gemini-nano-banana-2.1',
                    'label' => 'Nano Banana 2.1',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4',
                            '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K', '2K', '4K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_11_10.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_11_10.json',
                    ],
                ],
                [
                    'id' => 'gemini:gemini-3-pro-image',
                    'provider' => 'gemini',
                    'model' => 'gemini-3-pro-image',
                    'label' => 'Nano Banana Pro',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 1,
                    'api_version' => 'v1',
                    'shape' => 'image_config',
                    'controls' => [
                        'aspect_ratios' => [
                            '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9',
                        ],
                        'default_aspect_ratio' => '9:16',
                        'image_sizes' => ['1K', '2K', '4K'],
                        'default_image_size' => '1K',
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_09_12.json',
                        'image_config' => 'gemini_image_config_2026_09_13.json',
                        'capabilities' => 'gemini_image_capabilities.json',
                        'pricing' => 'gemini_image_pricing_2026_09_14.json',
                    ],
                ],
            ],

            'model_sheet' => [
                [
                    'id' => 'openai:gpt-image-2.6-flare',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2.6-flare',
                    'label' => 'GPT Image 2.6 Flare',
                    'default' => true,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1536x1024',
                        'default_quality' => 'high',
                    ],
                ],
                [
                    'id' => 'openai:gpt-image-2.6-sunburst',
                    'provider' => 'openai',
                    'model' => 'gpt-image-2.6-sunburst',
                    'label' => 'GPT Image 2.6 Sunburst',
                    'default' => false,
                    'pricing' => 'estimated',
                    'max_variations' => 2,
                    'controls' => [
                        'sizes' => [
                            '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152',
                            '3840x2160', '720x1280', '1152x2048', '2160x3840',
                        ],
                        'default_size' => '1536x1024',
                        'default_quality' => 'high',
                    ],
                ],
            ],
        ],

        // Ten model va `predictLongRunning` DA duoc chung minh bang
        // gemini_models_2026_09_15.json (key nay nhin thay, v1beta).
        //
        // `controls` lay tu tai lieu — veo_video_contract_2026_09_15.json — chu chua
        // co canary nao di qua. Rang buoc "1080p/4k doi 8 giay" duoc kiem o
        // SceneClipDispatchService, khong phai o day.
        'video' => [
            'scene_clip' => [
                [
                    'id' => 'gemini:gemini-omni-1.2-flash',
                    'provider' => 'gemini',
                    'model' => 'gemini-omni-1.2-flash',
                    'label' => 'Omni 1.2 Flash',
                    'default' => true,
                    'api_version' => 'v1beta',
                    'mode' => 'sync',
                    'method' => 'interactions',
                    'controls' => [
                        'durations' => [3],
                        'default_duration' => 3,
                        'aspect_ratios' => ['9:16'],
                        'default_aspect_ratio' => '9:16',
                        'resolutions' => ['720p', '1080p'],
                        'default_resolution' => '720p',
                        'task' => 'image_to_video',
                        'max_seconds' => 10,
                        'duration_control' => 'request_field',
                        'max_reference_images' => 6,
                        'last_frame' => false,
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_11_10.json',
                        'contract' => 'omni_video_contract_2026_11_10.json',
                    ],
                ],
                [
                    'id' => 'sand:magi-2',
                    'provider' => 'sand',
                    'model' => 'magi-2',
                    'label' => 'MAGI-2 (Sand.ai) · video tham chiếu',
                    'default' => false,
                    'api_version' => 'v2',
                    'mode' => 'async',
                    'method' => 'sandGenerations',
                    'controls' => [
                        'durations' => range(4, 30),
                        'default_duration' => 4,
                        'aspect_ratios' => ['9:16'],
                        'default_aspect_ratio' => '9:16',
                        'resolutions' => ['1080p'],
                        'default_resolution' => '1080p',
                        'max_reference_images' => 10,
                    ],
                    'evidence' => ['contract' => 'sand_magi2_contract_2026_12_12.json'],
                ],
                [
                    'id' => 'gemini:veo-3.1-lite-generate-preview',
                    'provider' => 'gemini',
                    'model' => 'veo-3.1-lite-generate-preview',
                    'label' => 'Veo 3.1 Lite',
                    'default' => false,
                    'api_version' => 'v1beta',
                    'mode' => 'async',
                    'method' => 'predictLongRunning',
                    'controls' => [
                        'durations' => [4, 6, 8],
                        'default_duration' => 8,
                        'aspect_ratios' => ['9:16', '16:9'],
                        'default_aspect_ratio' => '9:16',
                        'resolutions' => ['720p', '1080p'],
                        'default_resolution' => '720p',
                        // Tai lieu: 1080p va 4k chi chay o 8 giay. De luat nay o DAY chu
                        // khong cam trong code, vi man hinh va server phai doc cung mot
                        // nguon — hai ban sao bang hai ngon ngu thi som muon cung lech.
                        'long_resolutions' => ['1080p'],
                        'long_resolution_duration' => 8,

                        // Canary that ngay 2026-09-15 (render 8d7e3a5b) da chung minh endpoint
                        // nay NHAN `lastFrame` o hinh dang `bytesBase64Encoded`. Tai lieu minh
                        // hoa `inlineData`, nhung hinh dang do CHUA duoc thu — nen day khong
                        // phai bang chung rang tai lieu sai.
                        //
                        // Khung cuoi clip HOI TU ve anh cuoi (PSNR 28.98 dB) chu khong ve anh
                        // dau (16.68 dB). Do la hoi tu DO DUOC, chua phai nhan qua da chung
                        // minh: xem veo_last_frame_canary_2026_09_15.json.
                        'last_frame' => true,
                    ],
                    'evidence' => ['models' => 'gemini_models_2026_09_15.json'],
                ],
                [
                    'id' => 'gemini:veo-3.1-fast-generate-preview',
                    'provider' => 'gemini',
                    'model' => 'veo-3.1-fast-generate-preview',
                    'label' => 'Veo 3.1 Fast',
                    'default' => false,
                    'api_version' => 'v1beta',
                    'mode' => 'async',
                    'method' => 'predictLongRunning',
                    'controls' => [
                        'durations' => [4, 6, 8],
                        'default_duration' => 8,
                        'aspect_ratios' => ['9:16', '16:9'],
                        'default_aspect_ratio' => '9:16',
                        'resolutions' => ['720p', '1080p', '4k'],
                        'default_resolution' => '720p',
                        'long_resolutions' => ['1080p', '4k'],
                        'long_resolution_duration' => 8,

                        // Canary moi chay tren Lite. Cung mot endpoint KHONG phai la da thu —
                        // bat co nay truoc khi co canary rieng cho model nay la doan, khong phai
                        // bang chung. Chay `video:canary-last-frame --model=` voi model nay truoc.
                        'last_frame' => false,
                    ],
                    'evidence' => ['models' => 'gemini_models_2026_09_15.json'],
                ],
                [
                    'id' => 'gemini:veo-3.1-generate-preview',
                    'provider' => 'gemini',
                    'model' => 'veo-3.1-generate-preview',
                    'label' => 'Veo 3.1',
                    'default' => false,
                    'api_version' => 'v1beta',
                    'mode' => 'async',
                    'method' => 'predictLongRunning',
                    'controls' => [
                        'durations' => [4, 6, 8],
                        'default_duration' => 8,
                        'aspect_ratios' => ['9:16', '16:9'],
                        'default_aspect_ratio' => '9:16',
                        'resolutions' => ['720p', '1080p', '4k'],
                        'default_resolution' => '720p',
                        'long_resolutions' => ['1080p', '4k'],
                        'long_resolution_duration' => 8,

                        // Canary moi chay tren Lite. Cung mot endpoint KHONG phai la da thu —
                        // bat co nay truoc khi co canary rieng cho model nay la doan, khong phai
                        // bang chung. Chay `video:canary-last-frame --model=` voi model nay truoc.
                        'last_frame' => false,
                    ],
                    'evidence' => ['models' => 'gemini_models_2026_09_15.json'],
                ],
            ],
            'film_segment' => [
                [
                    'id' => 'gemini:gemini-omni-1.2-flash',
                    'provider' => 'gemini',
                    'model' => 'gemini-omni-1.2-flash',
                    'label' => 'Omni 1.2 Flash',
                    'default' => true,
                    'api_version' => 'v1beta',
                    'mode' => 'sync',
                    'method' => 'interactions',
                    'controls' => [
                        'aspect_ratios' => ['9:16'],
                        'default_aspect_ratio' => '9:16',
                        'resolutions' => ['1080p'],
                        'default_resolution' => '1080p',
                        'task' => 'reference_to_video',
                        'max_seconds' => 10,
                        'duration_control' => 'request_field',
                        'max_reference_images' => 6,
                    ],
                    'evidence' => [
                        'models' => 'gemini_models_2026_11_10.json',
                        'contract' => 'omni_video_contract_2026_11_10.json',
                    ],
                ],
            ],
        ],
    ],

    'omni' => [
        'timeout' => (int) env('VIDEO_OMNI_HTTP_TIMEOUT', 900),
        'poll_timeout' => (int) env('VIDEO_OMNI_POLL_TIMEOUT', 30),
        'max_reference_bytes' => (int) env('VIDEO_OMNI_MAX_REFERENCE_BYTES', 125829120),
        'reference' => [
            'max_long_edge' => (int) env('VIDEO_OMNI_REFERENCE_LONG_EDGE', 0),
            'max_bytes' => (int) env('VIDEO_OMNI_REFERENCE_MAX_BYTES', 20971520),
            'jpeg_quality' => (int) env('VIDEO_OMNI_REFERENCE_JPEG_QUALITY', 92),
            'processor' => 'gd-resize-jpeg-v1',
        ],
        'output_sizes' => [
            '9:16' => ['720p' => [720, 1280], '1080p' => [1080, 1920]],
            '16:9' => ['720p' => [1280, 720], '1080p' => [1920, 1080]],
        ],
        'files' => [
            'active_timeout_seconds' => (int) env('VIDEO_OMNI_FILE_ACTIVE_TIMEOUT', 300),
            'poll_interval_ms' => (int) env('VIDEO_OMNI_FILE_POLL_MS', 2000),
            'expiry_margin_seconds' => (int) env('VIDEO_OMNI_FILE_EXPIRY_MARGIN', 600),
            'inline_video_max_bytes' => (int) env('VIDEO_OMNI_INLINE_VIDEO_MAX_BYTES', 0),
        ],
        'edit' => [
            'max_source_ms' => 15000,
            'source_duration_tolerance_ms' => (int) env('VIDEO_OMNI_EDIT_SOURCE_TOLERANCE_MS', 50),
            'source_sizes' => ['9:16' => [1080, 1920], '16:9' => [1920, 1080]],
            'source_fps' => [24, 30],
            'source_mime' => 'video/mp4',
        ],
        'reference_video' => [
            'max_source_ms' => 3000,
            'source_duration_tolerance_ms' => (int) env('VIDEO_OMNI_EDIT_SOURCE_TOLERANCE_MS', 50),
            'source_mime' => 'video/mp4',
        ],
        'canary_path' => 'omni-canary',
        'evidence_prefix' => 'omni_video_canary_',
        'target' => [
            'duration_ms' => 10000,
            'duration_tolerance_ms' => (int) env('VIDEO_OMNI_DURATION_TOLERANCE_MS', 500),
            'width' => 1080,
            'height' => 1920,
            'video_streams' => 1,
            'audio_streams' => 1,
            'av_drift_tolerance_ms' => (int) env('VIDEO_OMNI_AV_DRIFT_TOLERANCE_MS', 100),
            'extension_min_ms' => 3000,
            'extension_max_ms' => 10000,
        ],
    ],

    'sand' => [
        'api_key' => env('SAND_API_KEY'),
        'base_url' => env('SAND_BASE_URL', 'https://api.sand.ai'),
        'timeout' => (int) env('VIDEO_SAND_HTTP_TIMEOUT', 60),
        'upload_timeout' => (int) env('VIDEO_SAND_UPLOAD_TIMEOUT', 300),
        'max_bytes' => (int) env('VIDEO_SAND_MAX_BYTES', 209715200),
        'download_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('VIDEO_SAND_DOWNLOAD_HOSTS', 'sand.ai'))))),
        'poll_seconds' => (int) env('VIDEO_SAND_POLL_SECONDS', 20),
        'poll_jitter_seconds' => (int) env('VIDEO_SAND_POLL_JITTER_SECONDS', 8),
        'rate_limit' => [
            'window_seconds' => 60,
            'upload' => (int) env('VIDEO_SAND_UPLOADS_PER_MINUTE', 20),
            'create' => (int) env('VIDEO_SAND_CREATES_PER_MINUTE', 20),
            'retrieve' => (int) env('VIDEO_SAND_RETRIEVES_PER_MINUTE', 20),
        ],
        'reference_video' => [
            'processor' => 'ffmpeg-hold-last-frame-v1',
            'source_duration_tolerance_ms' => (int) env('VIDEO_SAND_SOURCE_TOLERANCE_MS', 50),
            'max_source_ms' => 30000,
            'min_sent_ms' => 2000,
            'max_sent_ms' => 30000,
            'max_bytes' => 200000000,
            'mime' => 'video/mp4',
            'prepared_duration_tolerance_ms' => (int) env('VIDEO_SAND_PREPARED_TOLERANCE_MS', 50),
        ],
        'reference_image' => ['max_bytes' => 30000000, 'mimes' => ['image/jpeg', 'image/png', 'image/webp'], 'min_side_px' => 16, 'max_side_px' => 10000, 'max_pixels' => 16000000, 'max_side_ratio' => 100],
        'output' => [
            'fps' => 25,
            'codec' => 'h264',
            'duration_tolerance_ms' => (int) env('VIDEO_SAND_DURATION_TOLERANCE_MS', 80),
            'av_drift_ms' => (int) env('VIDEO_SAND_AV_DRIFT_MS', 100),
            'sizes' => ['9:16' => ['1080p' => [1080, 1920]]],
        ],
    ],

    'veo' => [
        'disk' => env('VIDEO_VIDEO_DISK', 'video_artifacts'),
        'source_disks' => ['video_artifacts'],
        'timeout' => (int) env('VIDEO_VEO_HTTP_TIMEOUT', 120),
        'max_bytes' => (int) env('VIDEO_VEO_MAX_BYTES', 209715200),
        'max_source_bytes' => (int) env('VIDEO_VEO_MAX_SOURCE_BYTES', 33554432),
        'download_hosts' => ['generativelanguage.googleapis.com'],
        'ffprobe_bin' => env('VIDEO_FFPROBE_BIN', 'ffprobe'),

        // De TRONG thi suy ra tu `ffprobe_bin` — hai binary luon ship cung nhau, va
        // hai bien moi truong la hai co hoi lech nhau. Xem FfmpegBinary::resolve().
        'ffmpeg_bin' => env('VIDEO_FFMPEG_BIN'),
        'ffmpeg_timeout' => (int) env('VIDEO_FFMPEG_TIMEOUT', 600),

        // Do that: ghep 2/5/10/20 clip deu troi DUNG 21ms — HANG SO, khong cong don.
        // 21,33ms la mot khung AAC (1024 mau o 48kHz): duoi audio dai hon video mot
        // khung, va chi co MOT cai duoi cho ca chuoi.
        //
        // Nguong nay CHI kiem troi do dai. No KHONG phat hien duoc mat khung hinh:
        // `format.duration` bam theo AUDIO (do that: video 20.000000s / audio
        // 20.021333s / format 20.021333s), nen bo mot khung video khong doi duration.
        // Viec do thuoc ve VideoFrameCounter.
        'concat_duration_tolerance_ms' => (int) env('VIDEO_FFMPEG_CONCAT_TOLERANCE_MS', 250),
        'preview_dir' => storage_path('app/video-compose-previews'),
        'compose_tmp_dir' => storage_path('app/video-compose-tmp'),
        'ffprobe_timeout' => (int) env('VIDEO_FFPROBE_TIMEOUT', 20),

        // Ghep ban final (muc 2): chua noi vao DB, chua noi vao man hinh.
        'compose_final_dir' => storage_path('app/video-compose-final'),
        'compose_input_root' => base_path(),
        // Ngan sach MONG MUON. `AppServiceProvider` con chan no duoi
        // `max_execution_time` cua PHP: dat 900 trong khi PHP giet request o 120
        // khong cho them thoi gian nao, chi khien ta khong biet minh da bi giet.
        'compose_budget_seconds' => (int) env('VIDEO_COMPOSE_BUDGET_SECONDS', 900),
        // So ban final giu FILE lai cho moi session. Hang trong lich su van con,
        // chi file bi xoa — man hinh da biet hien "khong co file".
        'compose_keep_finals' => (int) env('VIDEO_COMPOSE_KEEP_FINALS', 5),
        'compose_max_input_bytes' => (int) env('VIDEO_COMPOSE_MAX_INPUT_BYTES', 2_000_000_000),
        // Dung sai tieng: MAC DINH 0.
        //
        // AAC ma hoa theo khoi 1024 mau, nen ky vong duoc don len boi cua 1024 ngay
        // trong verifier. Sau phep do — 1 clip, cat thang, crossfade chia chan 1024,
        // va ba ca le — deu khop CHINH XAC cong thuc do. Khong co gi de noi ra.
        'compose_audio_tolerance_samples' => (int) env('VIDEO_COMPOSE_AUDIO_TOLERANCE_SAMPLES', 0),
        // Dung sai thoi gian cho moc dau va do dai tung luong cua output.
        // Do that tren sau ban ghep: hinh khop timeline TUYET DOI ca sau lan,
        // tieng lech nhieu nhat 0,333 ms. 5 ms la ~15 lan so do lon nhat, va van
        // chat hon diem mu 21,3 ms cua phep dem mau.
        'compose_timing_tolerance_ms' => (int) env('VIDEO_COMPOSE_TIMING_TOLERANCE_MS', 5),
        'duration_tolerance_ms' => (int) env('VIDEO_VEO_DURATION_TOLERANCE_MS', 1500),
        'output_sizes' => [
            '9:16' => ['720p' => [720, 1280]],
        ],
        'output_size_evidence' => 'veo_last_frame_canary_2026_09_15.json',
    ],

    'creative_profiles' => [
        'categories' => [
            'yacht' => 'luxury_vessel',
        ],

        'profiles' => [
            'luxury_vessel' => [
                'concept_mission' => 'Design a superyacht that has never existed. Its proportions and silhouette must be readable from outside the superyacht.',

                'concept_forbidden_terms' => [
                    'cantilever',
                    'cantilevered',
                    'cantilevering',
                    'wedding cake',
                    'stacked slabs',
                    'apartment block',
                    'cruise ship',
                    'bulbous',
                    'overhanging',
                    'floating slab',
                    'fin',
                    'fins',
                ],

                'concept_antipatterns' => [
                    'the category default: a three-tier stepped superstructure set aft on a long foredeck, a raked stem, a reverse transom with full-beam swim platform, and continuous horizontal glazing bands',
                    'independent horizontal slabs stacked like a wedding cake',
                    'apartment-block or cruise-ship massing',
                    'decorative mast, radar domes, antennas unless required by source evidence',
                    'bulbous bow, anchor pockets, or unexplained hull-side apertures unless required by source evidence',
                ],

                'arc_stages' => ['design', 'construction', 'finishing', 'completion', 'operation'],

                'arc_required_stages' => ['design', 'construction', 'completion', 'operation'],
            ],
        ],
    ],

    /*
    | Spec superyacht v6.3: 8 JSON Schema va 22 rang buoc cheo truong (port tu
    | superyacht-pipeline-starter). Chi dung de kiem tai lieu; pipeline v6.3 chua chay.
    */
    'claude_stream' => [
        'idle_timeout_seconds' => (int) env('CLAUDE_STREAM_IDLE_TIMEOUT_SECONDS', 180),
        'progress_every_seconds' => 5,
        'thinking' => ['type' => 'adaptive', 'display' => 'summarized'],
    ],

    'script' => [
        'workflows' => [
            // Chỉ đọc lịch sử: the retired yacht workflow keeps its adapter so its stored scripts read as before; its inputs() refuse every new run.
            'superyacht_v6_3' => [
                'action' => 'spec.script',
                'adapter' => \App\Video\Superyacht\Script\SuperyachtScript::class,
            ],
            'harley_custom_v1' => [
                'action' => 'spec.script',
                'adapter' => \App\Video\Moto\MotoScript::class,
            ],
        ],
    ],

    'locations' => [
        'workflows' => [
            // Chỉ đọc lịch sử: the retired yacht workflow keeps its adapter so its stored location sets read as before; its inputs() refuse every new run.
            'superyacht_v6_3' => [
                'action' => 'spec.locations',
                'adapter' => \App\Video\Superyacht\Locations\SuperyachtLocations::class,
            ],
            'harley_custom_v1' => [
                'action' => 'spec.locations',
                'adapter' => \App\Video\Moto\MotoLocations::class,
            ],
        ],
    ],

    'scenes' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.scenes',
                'adapter' => \App\Video\Moto\MotoScenes::class,
            ],
        ],
    ],

    'shots' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.shots',
                'adapter' => \App\Video\Moto\MotoShots::class,
            ],
        ],
    ],

    'references' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.reference',
                'adapter' => \App\Video\Moto\MotoReference::class,
            ],
        ],
    ],

    'keyframe_prompts' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.keyframe_prompt',
                'adapter' => \App\Video\Moto\MotoKeyframePrompt::class,
            ],
        ],
    ],

    'clip_prompts' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.clip_prompt',
                'adapter' => \App\Video\Moto\MotoClipPrompt::class,
            ],
        ],
    ],

    'clips' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.clips',
                // The models the first version may send. A shot whose length none of them makes is refused before any cost, with its plan left as it is.
                'models' => ['gemini:gemini-omni-1.2-flash'],
                // How the clip of a shot is made until a person chooses for that shot: from its reference images (references) or from its approved keyframe (keyframe).
                'default_input' => 'references',
                // The most reference images a clip made from references sends: what the Omni guide gives for one request.
                'reference_limit' => 6,
                // How far a keyframe may stand from the frame of the film, as a share of its ratio.
                'aspect_tolerance' => 0.03,
                // The sound policy of every video prompt: one line of its own that starts with the prefix, describes the sounds of the shot from its sources and ends with the closing sentences.
                'audio' => ['policy' => 'sound_design_no_music_no_dialogue', 'prefix' => 'Sound design:', 'closing' => ['No music.', 'No dialogue.']],
            ],
        ],
    ],

    /*
     * Phase 11: the film PHP cuts from the approved clips, as the phase-11 policy in the DB says.
     * The policy names an output profile and a card style by id; each id below is one fixed version.
     * Change a profile or a style only under a new id: a saved film plan keeps the copy it was built with,
     * and a missing key makes the film not ready instead of being filled in.
     */
    'films' => [
        'workflows' => [
            'harley_custom_v1' => [
                'action' => 'spec.film',
                // The action of the edit plan a film is cut from. Only a release that declares it has one; a project of any other release cuts its film as before, with no edit plan.
                'edit_action' => 'spec.film_edit',
                // The action of the QC report a film is approved with. Only a release that declares it has one; a project of any other release approves a film as before.
                'qc_action' => 'spec.film_qc',
            ],
        ],
        // How the screen words each area a reviewer gives a verdict on; an area the QC policy names that is not listed here shows by its id.
        'qc_area_labels' => [
            'story_pacing' => 'Câu chuyện và nhịp',
            'continuity' => 'Continuity',
            'sound_fits_action' => 'Âm thanh phù hợp hành động',
            'text_readability' => 'Chữ đọc được, bố cục ổn',
            'intent_or_fault' => 'Đoạn nghi vấn là chủ ý hay lỗi',
        ],
        // How long a requested film may wait for a worker; a request left longer is closed as failed and never cut later on its own.
        'queue_wait_seconds' => (int) env('VIDEO_FILM_QUEUE_WAIT_SECONDS', 1800),
        'profiles' => [
            'moto-portrait-1080p30-v1' => [
                'width' => 1080,
                'height' => 1920,
                'fps' => 30,
                'video_codec' => 'h264',
                'encoder' => 'libx264',
                'pixel_format' => 'yuv420p',
                'crf' => 20,
                'audio_codec' => 'aac',
                'sample_rate' => 48000,
                'channels' => 2,
                // A source is scaled whole to fit the frame and the rest padded black; nothing is cropped.
                'fit' => 'scale_pad',
                'pad_colour' => 'black',
                // How far a source may stand from 9:16, as a share of the ratio; a source further off is refused.
                'aspect_tolerance' => 0.03,
            ],
        ],
        'card_styles' => [
            'moto-card-style-v1' => [
                'font' => [
                    'path' => 'public/assets/admin/font/Roboto-Bold.ttf',
                    'sha256' => 'ec685a46105296fe46c8744da4a11cf8118ba6c11271941766f7a546df6aa7c7',
                    'family' => 'Roboto Bold',
                    'licence' => 'Apache-2.0',
                ],
                'size_px' => 64,
                'line_height_px' => 80,
                'colour' => 'white',
                'border' => ['colour' => 'black', 'width_px' => 4],
                // The frame a card stays inside: the bottom keeps clear of the controls a phone draws over a portrait video.
                'safe_area' => ['top_px' => 240, 'right_px' => 90, 'bottom_px' => 420, 'left_px' => 90],
                // Lines are centred; the baseline of the last line sits on the bottom of the safe area.
                'align' => 'centre',
                'anchor' => 'last_baseline_on_safe_bottom',
                'max_lines' => 3,
                'wrap' => 'words',
                // How the width of a line is measured before the film is cut: GD with FreeType at the same pixel size.
                'measure' => 'gd-freetype',
                'language' => 'en',
                'word_counter' => 'whitespace_tokens',
            ],
        ],
    ],

    /*
     * Phase 12 — Social Publishing: packages of content for a Fanpage or a YouTube channel, made from the film a person
     * approved in Phase 11. Every part is switched on by its own flag, off until set: with a flag off its screen, its
     * buttons and its routes refuse, and the packages, approvals and postings already stored stay as they are.
     */
    'social' => [
        'enabled' => (bool) env('VIDEO_SOCIAL_ENABLED', false),
        // Writing a package or reviewing it with a model. Off: packages are written and edited by hand.
        'ai_content' => (bool) env('VIDEO_SOCIAL_AI_CONTENT', false),
        // Posting through the API of each platform. Off: a package is exported and posted by hand, and a person reports the posting.
        'publish' => [
            'youtube' => (bool) env('VIDEO_SOCIAL_PUBLISH_YOUTUBE', false),
            'facebook' => (bool) env('VIDEO_SOCIAL_PUBLISH_FACEBOOK', false),
        ],
        // Reading the numbers of a posting from its platform.
        'analytics' => (bool) env('VIDEO_SOCIAL_ANALYTICS', false),

        'workflows' => [
            'harley_custom_v1' => [
                // Reads the approved film and everything it was made from.
                'source' => \App\Video\Social\MotoSocialSource::class,
                'package_action' => 'spec.social_package',
                'review_action' => 'spec.social_review',
                'publish_action' => 'spec.social_publish',
            ],
        ],

        // The formats a package may be made for, each on its platform; what each takes is in the platform policy of the DB.
        'formats' => [
            'facebook_reel' => ['platform' => 'facebook', 'label' => 'Facebook Reel'],
            'youtube_short' => ['platform' => 'youtube', 'label' => 'YouTube Short'],
            'youtube_video' => ['platform' => 'youtube', 'label' => 'YouTube Video'],
        ],
        'platforms' => ['facebook' => 'Facebook', 'youtube' => 'YouTube'],
        'languages' => ['en' => 'English', 'vi' => 'Tiếng Việt'],

        /*
         * Who may do what, by the role of the admin; '*' is everything. Checked on the server for every action.
         *   channels — edit channel profiles      packages — create and edit packages, make artwork
         *   approve  — approve or revoke          export   — download a package, report a posting made by hand
         *   connect  — connect a platform account publish  — post, schedule, cancel, read numbers
         */
        'abilities' => [
            'admin' => ['*'],
            'member' => ['packages', 'export'],
        ],

        // The model that writes a package and the one that reviews it.
        'content' => [
            'execution' => 'social-package-writer-v1',
            'model' => env('VIDEO_SOCIAL_CONTENT_MODEL', 'sonnet55'),
            'effort' => env('VIDEO_SOCIAL_CONTENT_EFFORT', 'medium'),
            'max_tokens' => (int) env('VIDEO_SOCIAL_CONTENT_MAX_TOKENS', 8000),
            'timeout_seconds' => (int) env('VIDEO_SOCIAL_CONTENT_TIMEOUT_SECONDS', 600),
            'schema_heading' => 'Output JSON Schema',
        ],
        'review' => [
            'execution' => 'social-package-reviewer-v1',
            'model' => env('VIDEO_SOCIAL_REVIEW_MODEL', 'sonnet55'),
            'effort' => env('VIDEO_SOCIAL_REVIEW_EFFORT', 'medium'),
            'max_tokens' => (int) env('VIDEO_SOCIAL_REVIEW_MAX_TOKENS', 6000),
            'timeout_seconds' => (int) env('VIDEO_SOCIAL_REVIEW_TIMEOUT_SECONDS', 600),
            'schema_heading' => 'Output JSON Schema',
        ],

        // Artwork: the font a cover is lettered with, pinned by its hash like the font of the film cards, and where the files go.
        'artwork' => [
            'font' => ['path' => 'public/assets/admin/font/Roboto-Bold.ttf', 'sha256' => 'ec685a46105296fe46c8744da4a11cf8118ba6c11271941766f7a546df6aa7c7', 'family' => 'Roboto Bold'],
            'disk' => env('VIDEO_SOCIAL_ARTWORK_DISK', 'video_artifacts'),
            'jpeg_quality' => 92,
        ],

        // How long a request to a platform may take, and how long a worker holds a posting before another may take it over.
        'http_timeout_seconds' => (int) env('VIDEO_SOCIAL_HTTP_TIMEOUT_SECONDS', 120),
        'upload_timeout_seconds' => (int) env('VIDEO_SOCIAL_UPLOAD_TIMEOUT_SECONDS', 900),
        'claim_seconds' => (int) env('VIDEO_SOCIAL_CLAIM_SECONDS', 1800),
        // After a video is sent: how often and how long a worker asks the platform whether it is processed, and after how long a later job asks again.
        // With the queue on, a posting the platform still processes or holds a time for is looked up by one job after another —
        // looked up only, never sent again — until it settles or its window ends; then the posting says a person must look.
        'poll' => [
            'tries' => (int) env('VIDEO_SOCIAL_POLL_TRIES', 6),
            'seconds' => (int) env('VIDEO_SOCIAL_POLL_SECONDS', 10),
            'requeue_seconds' => (int) env('VIDEO_SOCIAL_POLL_REQUEUE_SECONDS', 120),
            // How long a posting is followed: from the upload while the platform processes it, from its time when it is scheduled.
            'follow_hours' => (int) env('VIDEO_SOCIAL_FOLLOW_HOURS', 6),
            // How long after its time a scheduled posting is first looked up.
            'after_schedule_seconds' => (int) env('VIDEO_SOCIAL_FOLLOW_AFTER_SCHEDULE_SECONDS', 300),
            // The longest a job of the chain waits; a posting scheduled further ahead is woken on the way and waits again without asking the platform.
            'max_delay_seconds' => (int) env('VIDEO_SOCIAL_FOLLOW_MAX_DELAY_SECONDS', 21600),
        ],
        'history_per_page' => 20,
    ],

    'moto' => [
        'brief' => [
            'platform' => null,
            'keep' => null,
            'change_scope' => null,
            'rider' => null,
            'purpose' => null,
            'limits' => null,
        ],

        'concept_history_limit' => 10,

        'design' => [
            'effort' => env('MOTO_DESIGN_EFFORT', 'medium'),
        ],

        'script' => [
            'execution' => \App\Video\Moto\MotoContract::SCRIPT_EXECUTION,
            'model' => env('MOTO_SCRIPT_MODEL', 'sonnet55'),
            'effort' => env('MOTO_SCRIPT_EFFORT', 'medium'),
            'max_tokens' => (int) env('MOTO_SCRIPT_MAX_TOKENS', 128000),
            'timeout_seconds' => (int) env('MOTO_SCRIPT_TIMEOUT_SECONDS', 900),
            'schema_heading' => 'Output JSON Schema',
            'base_card' => true,
            'brief' => [
                'video_length' => 30,
                'aspect_ratio' => '9:16',
                'platform' => 'YouTube Shorts, Facebook Reels',
                'tone_notes' => '',
            ],
            'brief_options' => [
                'video_length' => [15, 120],
                'aspect_ratios' => ['9:16', '16:9', '1:1', '4:5'],
                'platform_max' => 120,
                'tone_notes_max' => 500,
            ],
            'eventful_brief_options' => [
                'tone_notes_max' => 3000,
            ],
            'history' => ['enabled' => false],
            'check' => [
                'cover_build_states' => true,
                'length_tolerance_sec' => 0.1,
                'card_seconds_per_card' => 10,
                'warn' => [
                    'beat_min_sec' => 0.8,
                    'hero_min_sec' => 2,
                ],
            ],
        ],

        'locations' => [
            'execution' => \App\Video\Moto\MotoContract::LOCATIONS_EXECUTION,
            'model' => env('MOTO_LOCATIONS_MODEL', 'sonnet55'),
            'effort' => env('MOTO_LOCATIONS_EFFORT', 'medium'),
            'efforts' => ['medium', 'high'],
            'max_tokens' => (int) env('MOTO_LOCATIONS_MAX_TOKENS', 128000),
            'timeout_seconds' => (int) env('MOTO_LOCATIONS_TIMEOUT_SECONDS', 900),
            'schema_heading' => 'Output JSON Schema',
            'semantic_review' => 'manual',
            'shared_reference' => [
                'version' => \App\Video\Moto\MotoLocationImagePlan::MECHANISM,
                'instruction' => [
                    'keep' => 'Edit the image to show the same place from the camera described below. Do not change the place in any way: keep its architecture and its surfaces with their materials, colours and finishes, and keep every object exactly where it stands, with the same shape, material, colour, number and orientation.',
                    'change' => 'Change only :changes.',
                    'no_change' => 'Change nothing of the place.',
                    'keep_light' => 'Match the lighting, shadows and colour temperature of the original image.',
                    'frame' => 'The description below gives the new frame; anything outside that frame keeps its place and is simply not seen. Where the description and the image disagree about anything that may not change, the image is right. Do not add, remove or move anything to compose the frame, and do not change anything else.',
                    'continuity' => 'Continuity stated for these two frames: :requirement',
                ],
                'changes' => [
                    'camera' => 'the camera (position, height, lens, direction and framing)',
                    'light' => 'the light',
                    'time_of_day' => 'the time of day',
                    'weather' => 'the weather',
                    'atmosphere' => 'the atmosphere',
                    'ground' => 'the state of the ground',
                    'objects' => 'the objects the description below states differently',
                ],
                'unstated' => ['camera', 'light', 'time_of_day', 'weather', 'atmosphere', 'ground'],
                'film' => [
                    'separator' => "\n\n",
                    // 'camera' is optional: MotoLocationImagePlan::instruction() sends it first, only when the camera may change between the two plates, with
                    // :target_camera and :target_composition replaced verbatim by the camera and composition parts of the target plate's plan row.
                    'instruction' => [
                        'keep' => "Reference:\nImage 1 shows this physical place. Use it to preserve the identity of the place.\n\nPreserve:\nPreserve the physical layout, terrain, architecture, materials, colours and object states, except for the changes explicitly allowed below.",
                        'change' => "Allowed changes:\n:changes.",
                        'no_change' => "Allowed changes:\nChange nothing of the place.",
                        'camera' => "TARGET CAMERA\n:target_camera\n\nTARGET COMPOSITION\n:target_composition\n\nVIEWPOINT PRIORITY\nConstruct the photograph from the target camera and composition above.\n\nUse Image 1 to identify the physical place. Its original viewpoint, framing and screen positions do not define the target photograph.\n\nConstruct perspective, visible depth and occlusion from the target viewpoint. Preserve the physical place while allowing its appearance in the frame to change with the permitted camera change.\n\nGeneral place descriptions establish the location. Their relative descriptions must be interpreted from the target viewpoint.\n\nDo not relocate objects or reshape the terrain to imitate a camera change.",
                        'keep_light' => "Lighting:\nPreserve the physical light sources, their direction, the time and the colour temperature of the reference scene.\nThe appearance of light and shadows in the image must follow the target viewpoint.",
                        'frame' => "Framing and object states:\nThe target description defines the requested frame, not a requirement to show the entire place.\n\nObjects outside the frame remain in the place and are simply not visible.\n\nApply only the object changes explicitly allowed above.\nObjects listed as absent from the target view must not appear.",
                        'continuity' => "Continuity:\n:requirement",
                        'target' => 'TARGET BACKGROUND:',
                    ],
                ],
                // Trial, off: a variant of a floor plan set sent with two images, the standard one and a still of its camera (MotoLocationGuide). A model is listed in
                // proven_models (id of the registry, provider:model) only after a paid test showed that it takes both images in their order.
                'guide' => [
                    'enabled' => filter_var(env('MOTO_LOCATIONS_GUIDE_ENABLED', false), FILTER_VALIDATE_BOOL),
                    'proven_models' => [],
                    'mime_type' => 'image/png',
                    'max_bytes' => 10 * 1024 * 1024,
                    'long_side' => 1536,
                    'instruction' => "Input images, in order:\nImage 1 is a photograph of this physical place. It decides what the place is: architecture, materials, colours, finishes and objects.\nImage 2 is a plain 3D view of the same place from the target camera. It decides the viewpoint only: camera position, height, direction, horizon, perspective and where each fixed thing sits in the frame.\nTake no material, colour, light or finish from Image 2 and do not imitate its plain rendering.",
                ],
            ],
            'reference' => [
                'task' => 'location_reference',
                'labels' => [
                    'space' => 'Space:',
                    'dimensions' => 'Size:',
                    'surfaces' => 'Surfaces:',
                    'equipment' => 'Fixed equipment:',
                    'palette' => 'Colour palette:',
                    'support' => 'Temporary work support, standing empty:',
                    'ground' => 'Ground surface:',
                    'props' => 'Props:',
                    'composition' => 'Composition:',
                    'light' => 'Light:',
                    'must_show' => 'Must show:',
                    'avoid' => 'Avoid:',
                ],
                'style' => [
                    'location' => 'Photorealistic documentary photograph of a working place where custom motorcycles are designed, built or finished: true perspective, real equipment and materials at full scale, one still frame',
                    'open_ground' => 'Photorealistic location photograph of an open outdoor place: true horizon and natural perspective, real ground, light and terrain at full scale, one still frame',
                ],
                'suffix' => [
                    'location' => 'No motorcycle, no motorcycle parts, no people, no text, no signage, no logos',
                ],
                'variants' => [
                    \App\Video\Moto\MotoLocationPlanner::DOSSIER_VERSION => [
                        'task' => 'location_reference',
                        'labels' => [
                            'space' => 'Space:',
                            'setting' => 'Setting:',
                            'dimensions' => 'Size:',
                            'surfaces' => 'Surfaces:',
                            'equipment' => 'Fixed equipment:',
                            'palette' => 'Colour palette:',
                            'foreground' => 'Foreground:',
                            'midground' => 'Midground:',
                            'background' => 'Background:',
                            'landmarks' => 'Fixed landmarks in frame:',
                            'subject_space' => 'Clear space left empty for the subject:',
                            'support' => 'Temporary work support, standing empty:',
                            'ground' => 'Ground surface:',
                            'props' => 'Props:',
                            'composition' => 'Composition:',
                            'time' => 'Time of day:',
                            'light' => 'Light:',
                            'light_direction' => 'Light direction:',
                            'light_quality' => 'Light quality:',
                            'weather' => 'Weather:',
                            'atmosphere' => 'Atmosphere:',
                            'must_show' => 'Must show:',
                            'avoid' => 'Avoid:',
                        ],
                        'style' => [
                            'location' => 'Photorealistic documentary photograph of a working place where custom motorcycles are designed, built or finished: true perspective, real equipment and materials at full scale, one still frame',
                            'open_ground' => 'Photorealistic location photograph of an open outdoor place: true horizon and natural perspective, real ground, light and terrain at full scale, one still frame',
                        ],
                        'suffix' => [
                            'location' => 'No motorcycle, no motorcycle parts, no people, no text, no signage, no logos',
                        ],
                    ],
                    \App\Video\Moto\MotoLocationPlanner::SET_DESIGN_VERSION => [
                        'task' => 'location_reference',
                        'labels' => [
                            'space' => 'Space:',
                            'setting' => 'Setting:',
                            'dimensions' => 'Size:',
                            'surfaces' => 'Architecture and surfaces:',
                            'equipment' => 'Objects of the set, each where it stands:',
                            'identity' => 'What marks this place in every view:',
                            'in_frame' => 'In this frame:',
                            'subject_space' => 'Clear space left empty for the subject:',
                            'support' => 'What holds the subject, standing empty:',
                            'set_state' => 'For this frame, changed from the place as designed:',
                            'ground' => 'Ground surface:',
                            'composition' => 'Purpose and depth of the frame:',
                            'camera' => 'Camera:',
                            'framing' => 'Framing:',
                            'time' => 'Time of day:',
                            'light' => 'Light:',
                            'light_hidden' => 'These lights stand outside the frame and no fixture of theirs is visible:',
                            'bright' => 'Bright areas:',
                            'dark' => 'Dark areas kept dark:',
                            'exposure' => 'The clear space for the subject is',
                            'weather' => 'Weather:',
                            'atmosphere' => 'Atmosphere:',
                            'avoid' => 'Avoid:',
                        ],
                        'style' => [
                            'location' => 'Photorealistic documentary photograph of a working place where custom motorcycles are designed, built or finished: true perspective, real equipment and materials at full scale, one still frame',
                            'open_ground' => 'Photorealistic location photograph of an open outdoor place: true horizon and natural perspective, real ground, light and terrain at full scale, one still frame',
                        ],
                        'suffix' => [
                            'location' => 'No motorcycle, no motorcycle parts, no people, no text, no signage, no logos',
                        ],
                    ],
                    \App\Video\Moto\MotoLocationPlanner::FILM_VERSION => $motoFilmLocationReference = [
                        'task' => 'location_reference',
                        'part_separator' => "\n\n",
                        'label_separator' => "\n",
                        'labels' => [
                            'composition' => 'Composition and the space left empty:',
                            'camera' => 'Viewpoint and framing:',
                            'equipment' => 'Equipment and props visible in this frame, each as it stands:',
                            'light' => 'Lighting of this frame:',
                            'time' => 'Time of day:',
                            'weather' => 'Weather:',
                            'atmosphere' => 'Atmosphere:',
                            'ground' => 'Ground:',
                            'space' => 'Place context, not a requirement to show the entire space:',
                            'architecture' => 'Architecture and surfaces of the place; show only what falls within the requested frame:',
                            'identity' => 'Recognisable features of the place; preserve them where visible:',
                            'absent' => 'Objects that must not appear in this view:',
                            'avoid' => 'Avoid:',
                        ],
                        'style' => [
                            'interior' => 'Photorealistic location photograph of an interior space: true perspective, real architecture, equipment and materials at full scale, one still frame',
                            'exterior' => 'Photorealistic location photograph of an outdoor place: true horizon and natural perspective, real ground, light and terrain at full scale, one still frame',
                            'mixed' => 'Photorealistic location photograph of a place that joins interior and outdoor space: true perspective, real architecture, ground and materials at full scale, one still frame',
                        ],
                        'suffix' => [
                            'location' => 'Empty environment: no people, no motorcycle, no motorcycle parts or components, no physical studies or models, no design shown on drawings or screens, no readable text, signage, logos or watermarks',
                        ],
                    ],
                    \App\Video\Moto\MotoLocationPlanner::COMPACT_VERSION => $motoFilmLocationReference,
                    // Story world release: the same look and labels, composed by phase5-background-prompt-v4 (each part ended once, no empty label). The empty-environment requirement is stated once, in the suffix; the composition label names only the composition.
                    \App\Video\Moto\MotoLocationPlanner::STORY_WORLD_VERSION => $motoStoryWorldLocationReference = array_replace($motoFilmLocationReference, [
                        'composer' => \App\Video\Locations\LocationReferencePrompt::VERSION_V4,
                        'labels' => array_replace($motoFilmLocationReference['labels'], [
                            'composition' => 'Composition:',
                        ]),
                    ]),
                    // Environment release: the words of one camera in the floor plan (MotoLocationPlanner::layoutParts()), composed by
                    // phase5-background-prompt-v5. Surfaces, openings and objects are the ones this camera meets, so no label asks the model to hold the rest back.
                    \App\Video\Moto\MotoLocationPlanner::LAYOUT_VERSION => array_replace($motoFilmLocationReference, [
                        'composer' => \App\Video\Locations\LocationReferencePrompt::VERSION_V5,
                        'labels' => [
                            'composition' => 'Frame:',
                            'camera' => 'Viewpoint:',
                            'empty' => 'Space left empty for the action:',
                            'surfaces' => 'Surfaces in the frame:',
                            'architecture' => 'Openings and structure in the frame:',
                            'equipment' => 'Objects in the frame, each where it stands:',
                            'light' => 'Light:',
                            'time' => 'Time of day:',
                            'weather' => 'Weather:',
                            'atmosphere' => 'Atmosphere:',
                            'ground' => 'Ground:',
                            'identity' => 'The place, recognisable where it shows:',
                            'absent' => 'Not in this view:',
                            'avoid' => 'Avoid:',
                        ],
                    ]),
                    // Environment release without measured cameras (moto-locations-v8): the viewpoint is words again, so the parts of the film plan
                    // (MotoLocationPlanner::filmParts()) and the labels of the story world release serve it as they are.
                    \App\Video\Moto\MotoLocationPlanner::SOURCE_VERSION => $motoStoryWorldLocationReference,
                ],
            ],
        ],

        'scenes' => [
            'execution' => \App\Video\Moto\MotoContract::SCENES_EXECUTION,
            'model' => env('MOTO_SCENES_MODEL', 'sonnet55'),
            'effort' => env('MOTO_SCENES_EFFORT', 'high'),
            'max_tokens' => (int) env('MOTO_SCENES_MAX_TOKENS', 64000),
            'timeout_seconds' => (int) env('MOTO_SCENES_TIMEOUT_SECONDS', 900),
            'schema_heading' => 'Output JSON Schema',
        ],

        'shots' => [
            'execution' => \App\Video\Moto\MotoContract::SHOTS_EXECUTION,
            'model' => env('MOTO_SHOTS_MODEL', 'sonnet55'),
            'effort' => env('MOTO_SHOTS_EFFORT', 'high'),
            'max_tokens' => (int) env('MOTO_SHOTS_MAX_TOKENS', 128000),
            'timeout_seconds' => (int) env('MOTO_SHOTS_TIMEOUT_SECONDS', 1200),
            'schema_heading' => 'Output JSON Schema',
            'clip_task' => 'scene_clip',
            'keyframe_reference_limit' => 4,
            'check' => [
                'cover_design_refs' => true,
            ],
            // The words the reference planner and its check use for how a part is shown and for the work on it. Code composes no keyframe or clip prompt from a shot.
            'prompt' => [
                'presentations' => [
                    'installed' => 'installed',
                    'being_made' => 'being made',
                    'awaiting_install' => 'finished, waiting to be fitted',
                    'removed' => 'removed from the motorcycle',
                    'drawing' => 'as a drawing',
                    'model' => 'as a model',
                    'digital_model' => 'as a digital model',
                ],
                'work' => [
                    'operations' => [
                        'make' => 'making',
                        'finish' => 'finishing',
                        'test_fit' => 'test-fitting',
                        'assemble' => 'assembling',
                        'paint' => 'painting',
                        'remove' => 'removing',
                        'install' => 'installing',
                        'reinstall' => 'refitting',
                        'align_check' => 'holding up for alignment without fitting',
                    ],
                    'locations' => [
                        'on_motorcycle' => 'on the motorcycle',
                        'off_motorcycle' => 'off the motorcycle',
                    ],
                ],
            ],
        ],

        'keyframe_prompt' => [
            'execution' => \App\Video\Moto\MotoContract::KEYFRAME_PROMPT_EXECUTION,
            'model' => env('MOTO_KEYFRAME_PROMPT_MODEL', 'sonnet55'),
            'effort' => env('MOTO_KEYFRAME_PROMPT_EFFORT', 'high'),
            'max_tokens' => (int) env('MOTO_KEYFRAME_PROMPT_MAX_TOKENS', 16000),
            'timeout_seconds' => (int) env('MOTO_KEYFRAME_PROMPT_TIMEOUT_SECONDS', 900),
            'schema_heading' => 'Output JSON Schema',
            'image_max_edge' => 1568,
            'image_max_bytes' => 3_750_000,
            'image_jpeg_quality' => 90,
            'estimate_output_tokens' => 3000,
            'max_prompt_chars' => 32000,
            'composition_policy' => [
                'mode' => 'reference_guided',
                'crop_sources' => false,
                'stretch_sources' => false,
                'recompose_for_shot' => true,
            ],
        ],

        'clip_prompt' => [
            'execution' => \App\Video\Moto\MotoContract::CLIP_PROMPT_EXECUTION,
            'model' => env('MOTO_CLIP_PROMPT_MODEL', 'sonnet55'),
            'effort' => env('MOTO_CLIP_PROMPT_EFFORT', 'high'),
            'max_tokens' => (int) env('MOTO_CLIP_PROMPT_MAX_TOKENS', 16000),
            'timeout_seconds' => (int) env('MOTO_CLIP_PROMPT_TIMEOUT_SECONDS', 900),
            'schema_heading' => 'Output JSON Schema',
            'image_max_edge' => 1568,
            'image_max_bytes' => 3_750_000,
            'image_jpeg_quality' => 90,
            'estimate_output_tokens' => 2000,
            'max_prompt_chars' => 12000,
        ],

        'reference' => [
            'execution' => \App\Video\Moto\MotoContract::REFERENCE_EXECUTION,
            'model' => env('MOTO_REFERENCE_MODEL', 'sonnet55'),
            'effort' => env('MOTO_REFERENCE_EFFORT', 'medium'),
            'max_tokens' => (int) env('MOTO_REFERENCE_MAX_TOKENS', 32000),
            'timeout_seconds' => (int) env('MOTO_REFERENCE_TIMEOUT_SECONDS', 600),
            'schema_heading' => 'Output JSON Schema',
            'estimate_output_tokens_per_cell' => 1500,
            'share_angle_deg' => 15,
            'layouts' => [
                ['cells' => 1, 'size' => '2048x1152', 'rows' => 1, 'columns' => 1, 'cell' => ['width' => 2048, 'height' => 1152]],
                ['cells' => 4, 'size' => '2048x1152', 'rows' => 2, 'columns' => 2, 'cell' => ['width' => 1024, 'height' => 576]],
                ['cells' => 6, 'size' => '3840x2160', 'rows' => 2, 'columns' => 3, 'cell' => ['width' => 1280, 'height' => 1080]],
                ['cells' => 8, 'size' => '3840x2160', 'rows' => 2, 'columns' => 4, 'cell' => ['width' => 960, 'height' => 1080]],
                ['cells' => 10, 'size' => '3840x2160', 'rows' => 2, 'columns' => 5, 'cell' => ['width' => 768, 'height' => 1080]],
            ],
            'part_sheet' => [
                'grid' => ['min' => 2, 'max' => 10],
                'default' => ['rows' => 3, 'columns' => 6, 'size' => '3840x2160', 'quality' => 'high'],
                'canvas' => 'One image of :width x :height pixels divided into a grid of :rows rows and :columns columns, :cells cells of :cell_width x :cell_height pixels each; every cell is one separate picture, and nothing crosses a cell edge.',
                'source' => 'The attached image is the approved model sheet of the finished motorcycle, :rows rows by :columns columns of panels. Use it to recognise each part, its proportions and how it is built. The text of each cell decides shape, count and surface.',
                'lines' => 'Separate the cells with thin, straight, continuous white lines that stand out clearly from the grey background: one line across the whole image between every two rows, and one line down each whole row between every two columns. Every row holds all its columns, and a cell left empty keeps its place.',
                'rules' => [
                    'Each cell shows one part, finished as the design states, with every element its text lists, alone: never the whole motorcycle and never another part.',
                    'A "Do not draw" line names parts that only meet this part where it is mounted: none of them appears in the cell, whatever else the text of the cell mentions.',
                    'A smaller part with its own entry in the design stays out of the cell unless the text of the cell lists it; do not strip the part down, and do not invent an inside or a hidden face the text does not describe.',
                    'The part sits wholly inside its cell with plain background on every side, and never touches or crosses a line; no part appears in two cells.',
                    'Where the attached sheet and the text of a cell differ on shape, count or surface, the text wins.',
                    'Neutral light-grey studio background and the same soft even studio light in every cell; a light a cell names belongs to that part and is not the studio light.',
                    'No people, no hands, no tools, no text, labels, numbers or logos.',
                ],
                'labels' => [
                    'shape' => 'Shape:',
                    'elements' => 'Elements:',
                    'faces' => 'Faces:',
                    'size' => 'Size in the design pose:',
                    'surfaces' => 'Surfaces:',
                    'configuration' => 'Configuration:',
                    'lights' => 'Its own light fitting:',
                    'feature' => 'Feature:',
                    'must_keep' => 'Must keep:',
                    'must_not' => 'Must not:',
                    'not_draw' => 'Do not draw:',
                    'panels' => 'On the attached sheet it shows in:',
                    'no_panel' => 'No panel of the attached sheet shows this part clearly: take its shape from this text; the sheet gives only its context.',
                    'view' => 'View:',
                    'top_view' => 'from straight above (elevation :elevation°), the end that faces the front of the motorcycle toward the top of the cell',
                ],
            ],
            'character' => [
                'rows' => 3,
                'default' => ['size' => '3840x2160', 'quality' => 'high'],
                'default_single' => ['size' => '1152x2048', 'quality' => 'high'],
                'style' => 'Photorealistic studio reference photograph of a person, true proportions and real materials',
                'canvas' => 'One image of :width x :height pixels divided into a grid of :rows rows and :columns columns, :cells cells of :cell_width x :cell_height pixels each; every cell is one separate picture, and nothing crosses a cell edge.',
                'canvas_single' => 'One image of :width x :height pixels holding one picture, with no grid and no lines.',
                'lines' => 'Separate the cells with thin, straight, continuous white lines that stand out clearly from the grey background: one line across the whole image between every two rows, and one line down each whole row between every two columns. Every row holds all its columns, a cell left empty keeps its place, and no subject touches or crosses a line.',
                'same_person' => 'Every cell that shows the person shows the same person: the same build, the same hands and the same clothes underneath. Only the protective equipment listed for a cell changes from cell to cell.',
                'rules' => [
                    'The protective equipment listed for a picture overrides the description of the person: equipment the description mentions appears only where the list names it, and a picture whose list is empty shows none of it.',
                    'The subject sits wholly inside its picture with plain background on every side.',
                    'Neutral light-grey studio background and the same soft even studio light everywhere.',
                    'No motorcycle, no place, no tools or props the picture does not name, no text, labels, numbers or logos.',
                    'Never a close-up of a face, no facial feature the description does not give, and no mask or headwear a picture does not list.',
                ],
                'angle_convention' => 'The angles go round the person: 0° looks at the front of the person, 90° at the left side, 180° at the back and 270° at the right side; left and right are the person\'s own.',
                'angle_show' => 'the whole person from head to feet, standing in the same neutral pose, seen at eye level from this angle and at the same scale in every angle cell, wearing what the description states and no other protective equipment; the face is not the subject of the picture and is never shown in close-up',
                'item_show' => 'only this item, alone and not worn, with no person',
                'angles' => [
                    ['code' => 'C01', 'azimuth_deg' => 0, 'label' => 'front, 0°', 'label_vi' => 'Chính diện 0°'],
                    ['code' => 'C02', 'azimuth_deg' => 45, 'label' => 'front left, 45°', 'label_vi' => 'Trước trái 45°'],
                    ['code' => 'C03', 'azimuth_deg' => 90, 'label' => 'left side, 90°', 'label_vi' => 'Nghiêng trái 90°'],
                    ['code' => 'C04', 'azimuth_deg' => 135, 'label' => 'back left, 135°', 'label_vi' => 'Sau trái 135°'],
                    ['code' => 'C05', 'azimuth_deg' => 180, 'label' => 'back, 180°', 'label_vi' => 'Chính diện sau 180°'],
                    ['code' => 'C06', 'azimuth_deg' => 225, 'label' => 'back right, 225°', 'label_vi' => 'Sau phải 225°'],
                    ['code' => 'C07', 'azimuth_deg' => 270, 'label' => 'right side, 270°', 'label_vi' => 'Nghiêng phải 270°'],
                    ['code' => 'C08', 'azimuth_deg' => 315, 'label' => 'front right, 315°', 'label_vi' => 'Trước phải 315°'],
                ],
                'empty' => 'Leave these cells as plain background',
                'labels' => [
                    'cell' => 'Cell',
                    'row' => 'row',
                    'column' => 'column',
                    'person' => 'Person:',
                    'worn' => 'Protective equipment:',
                    'worn_none' => 'none',
                    'show' => 'Show:',
                    'angle' => 'Angle:',
                    'item' => 'Item:',
                ],
                'views' => [
                    'hands' => 'only the hands and the shirt cuffs, close, filling the picture',
                    'face_hidden' => 'everything the person wears, framed so the face stays out of view without adding anything the picture does not list, not a dark silhouette',
                ],
                'view_other' => 'the person seen only as :view',
            ],
            'character_with_face' => [
                'same_person' => 'Every cell that shows the person shows the same person: the same face, the same hair, the same build, the same hands and the same clothes underneath. Only the protective equipment listed for a cell changes from cell to cell.',
                'rules' => [
                    'The protective equipment listed for a picture overrides the description of the person: equipment the description mentions appears only where the list names it, and a picture whose list is empty shows none of it.',
                    'The subject sits wholly inside its picture with plain background on every side.',
                    'Neutral light-grey studio background and the same soft even studio light everywhere.',
                    'No motorcycle, no place, no tools or props the picture does not name, no text, labels, numbers, logos or brand names, on the clothing either.',
                    'The face is the face the description gives: an original adult, no real or famous person, no facial feature the description does not give, and no mask or headwear a picture does not list.',
                ],
                'angle_show' => 'the whole person from head to feet, standing in the same neutral pose, seen at eye level from this angle and at the same scale in every angle cell, wearing what the description states and no other protective equipment; where the angle sees the face, it is plainly visible',
                'portrait' => [
                    'code' => 'FACE01',
                    'label' => 'portrait',
                    'label_vi' => 'Chân dung',
                    'show' => 'the head and shoulders of the person, facing the camera, eyes open, neutral expression, evenly lit, the face sharp and filling most of the picture, wearing what the description states and no protective equipment',
                ],
                'views' => [
                    'hands' => 'only the hands and the shirt cuffs, close, filling the picture',
                    'face_hidden' => 'everything the person wears, with the face covered by the protective equipment listed or turned away from the camera, not a dark silhouette',
                    'face_visible' => 'the person from the waist up, turned three quarters to the camera, the face plainly visible, wearing the protective equipment listed',
                ],
            ],
            'surface_groups' => [
                'frame' => 'frame',
                'swingarm' => 'frame',
                'fuel_tank' => 'bodywork',
                'front_fender' => 'bodywork',
                'rear_fender' => 'bodywork',
                'side_panel' => 'bodywork',
                'fairing' => 'bodywork',
                'engine' => 'engine',
                'front_wheel' => 'wheels',
                'rear_wheel' => 'wheels',
            ],
            'finish_labels' => [
                'raw_metal' => 'raw metal, not yet finished',
                'being_made' => 'unfinished, still being made',
                'primer' => 'in primer',
                'digital' => 'digital model surface, not a physical material',
                'physical_model' => 'surface of the physical model not established',
                'unknown' => 'finish at this point not established',
            ],
            'prompt' => [
                'styles' => [
                    'physical' => 'Technical reference sheet for one custom motorcycle build: photorealistic studio photographs of real parts, true perspective, at full scale',
                    'digital' => 'Technical reference sheet for one digital model of a custom motorcycle: clean renders of the 3D model itself with plain model shading and no photographic materials, true perspective; show the model directly, never a screen or monitor showing it',
                ],
                'canvas' => 'One image of :width x :height pixels divided into a grid of :rows rows and :columns columns, :cells cells of :cell_width x :cell_height pixels each; every cell is one separate picture that fills its own cell, and nothing crosses a cell edge.',
                'canvas_single' => 'One image of :width x :height pixels: a single picture that fills the whole image, with no grid and no panels. Below, the cell means this picture.',
                'sources' => [
                    'grey' => 'The attached image is the approved model sheet of the finished motorcycle (panels MS1–MS8), converted to greyscale. Use it only for shape, proportion, construction, handedness and where each part sits. Its tones are never evidence of colour or finish: take every surface from the text of each cell.',
                    'colour' => 'The attached image is the approved model sheet of the finished motorcycle (panels MS1–MS8). Use it for shape, proportion, construction, handedness and where each part sits, and for colour and finish only where the text of a cell names that finish.',
                ],
                'rules' => [
                    'Show in each cell only the parts that cell lists; a context part appears only as far as it places the subject.',
                    'Keep every part\'s shape, handedness and asymmetry as on the model sheet; never mirror a part.',
                    'The model sheet shows the finished motorcycle: where a cell says a part is unfinished, off the motorcycle or not present, the cell wins over the model sheet.',
                    'Add no detail, fastener, internal part, marking or wear that the cell does not name.',
                    'Neutral light-grey studio background, soft even light; no people, no hands, no tools, no text, labels, numbers or logos.',
                ],
                'empty' => 'Cells left empty show only the plain neutral background.',
                'view' => [
                    'sides' => [
                        0 => 'from the front',
                        45 => 'from the front, toward the rider\'s left',
                        90 => 'from the rider\'s left side',
                        135 => 'from the rear, toward the rider\'s left',
                        180 => 'from the rear',
                        225 => 'from the rear, toward the rider\'s right',
                        270 => 'from the rider\'s right side',
                        315 => 'from the front, toward the rider\'s right',
                    ],
                    'no_side' => 'the part is off the motorcycle, so no side of the motorcycle applies',
                    'own_angle' => 'the angle is described in the framing line below',
                    'level' => 'camera level with the subject',
                    'slightly_above' => 'camera slightly above, looking a little down',
                    'above' => 'camera above, looking down',
                    'overhead' => 'camera almost straight overhead',
                    'below' => 'camera below, looking up',
                    'scales' => [
                        'macro' => 'macro: one small detail fills the cell',
                        'close' => 'close: the listed parts fill the cell from edge to edge and nothing else of the motorcycle fits in it',
                        'medium' => 'medium: the listed parts with a little room around them',
                        'wide' => 'wide: the whole subject with space around it',
                    ],
                ],
                'labels' => [
                    'cell' => 'Cell',
                    'position' => 'row :row, column :column',
                    'parts' => 'Parts:',
                    'stage' => 'Build stage:',
                    'done' => 'Work already done:',
                    'pending' => 'Work not yet done, so nothing of it shows:',
                    'first_frame' => 'At the first frame of the shot:',
                    'pose' => 'In the shot the camera is:',
                    'decided' => 'Decided:',
                    'subject' => 'Subject:',
                    'context' => 'Context, only to place the subject:',
                    'faces' => 'Faces in view:',
                    'size' => 'Size:',
                    'elements' => 'Elements:',
                    'surfaces' => 'Surfaces at this point:',
                    'relation' => 'Relation:',
                    'mount' => 'Mounting:',
                    'view' => 'View:',
                    'must_show' => 'Must show:',
                    'absent' => 'Not present at this point:',
                ],
            ],
        ],

        'model_sheet' => [
            'suffix' => 'neutral light-grey studio background, soft even light, no text',
            'views' => [
                ['id' => 'MS1', 'view' => '3/4 front view from the rider\'s left, eye level'],
                ['id' => 'MS2', 'view' => 'left side profile, exact side view'],
                ['id' => 'MS3', 'view' => 'right side profile, exact side view'],
                ['id' => 'MS4', 'view' => 'front head-on'],
                ['id' => 'MS5', 'view' => 'rear head-on'],
                ['id' => 'MS6', 'view' => 'top-down plan view'],
                ['id' => 'MS7', 'view' => '3/4 rear view from the rider\'s right, eye level'],
                ['id' => 'MS8', 'view' => 'close-up chosen from the design'],
            ],
            'cameras' => [
                'MS1' => ['azimuth_deg' => 45, 'elevation_deg' => 8, 'projection' => 'perspective', 'lens_mm' => 85],
                'MS2' => ['azimuth_deg' => 90, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS3' => ['azimuth_deg' => 270, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS4' => ['azimuth_deg' => 0, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS5' => ['azimuth_deg' => 180, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS6' => ['azimuth_deg' => null, 'elevation_deg' => 90, 'projection' => 'orthographic', 'front' => 'toward the top of the panel'],
                'MS7' => ['azimuth_deg' => 225, 'elevation_deg' => 8, 'projection' => 'perspective', 'lens_mm' => 85],
                'MS8' => ['azimuth_deg' => null, 'elevation_deg' => null, 'projection' => 'perspective', 'lens_mm' => 85, 'target' => 'a close-up chosen from the design: a signature feature or the detail that best shows how the build is made'],
            ],
            'camera_convention' => 'Azimuth is measured around the motorcycle from its front: 0 = front, 90 = the rider\'s left side, 180 = rear, 270 = the rider\'s right side; left and right are the rider\'s, seated facing forward. Elevation 0 = eye level, 90 = straight down.',
            'occlusion' => 'Keep every part at its stated shape, size and position. Where this camera cannot see a part, leave it hidden; do not move, duplicate, enlarge or make anything transparent to reveal it.',
            'master' => [
                'execution' => 'moto-model-sheet-v1',
                'size' => '3840x2160',
                'variations' => 1,
                'columns' => 4,
                'rows' => 2,
                'cell' => ['width' => 960, 'height' => 1080],
                'order' => ['MS1', 'MS2', 'MS3', 'MS4', 'MS5', 'MS6', 'MS7', 'MS8'],
                'detail_views' => ['MS8'],
                'layout_guide' => false,
                'prompt' => [
                    'layout' => 'ONE image of {width}x{height} pixels: a model sheet of this one motorcycle in {rows} rows by {columns} columns of equal panels, each panel {cell_width}x{cell_height} pixels, covering the whole image edge to edge with no title strip and no caption area.',
                    'panel' => 'Row {row}, column {column} ({x}-{x_end} px across, {y}-{y_end} px down)',
                    'framing' => 'In every whole-motorcycle panel the complete motorcycle required by that camera, from the front tyre to the rear tyre and from the ground to the highest point, is inside the panel with a margin of plain studio background on every side; it never touches or crosses into another panel.',
                    'detail_framing' => 'The close-up panel is a detail view and may crop close on its subject.',
                    'rules' => [
                        'All eight panels show the same motorcycle with the same design, proportions, colours, materials and finish, in the same displayed configuration, under the same studio background and the same lighting.',
                        'Keep the rider\'s left and right exactly as each camera states; do not mirror a panel.',
                        'Do not add, remove, move or reshape any part between panels.',
                        'No rider, no people, no text, letters, numbers, labels, titles, logos, badges, panel borders or dividing lines anywhere in the image.',
                        'A scale described on a part is kept as plain graduation marks, with no lettering or numbers.',
                    ],
                    'presentation' => 'Studio presentation: the complete finished motorcycle stands upright on a level studio floor, both tyres on the ground. When the side stand is up, a plain low studio stand under the frame holds it upright; the stand is not part of the motorcycle. Nothing is cut open or made transparent.',
                    // max_chars below: the limit of the route this sheet renders on — POST /v1/images/generations, prompt "maximum length is 32000 characters", stated for every model of the endpoint (gpt-image-2, gpt-image-2.6-flare, gpt-image-2.6-sunburst); developers.openai.com/api/reference/resources/images/methods/generate, read 2026-11-14. It is the limit OpenAiImageClient::MAX_PROMPT_CHARS applies when it sends, counted the same way (characters).
                    'guide_caption' => 'The attached image is only a layout guide showing the position of the eight panels; it contains no motorcycle. Place each view inside its panel and do not draw the guide lines.',
                    'max_chars' => 32000,
                ],
            ],
        ],

        'model_sheet_themed' => [
            'suffix' => 'neutral light-grey studio background, soft even light, no captions',
            'rules' => [
                'All eight panels show the same motorcycle with the same design, proportions, colours, materials, finish and ornament, in the same displayed configuration, under the same studio background and the same lighting.',
                'Keep the rider\'s left and right exactly as each camera states; do not mirror a panel.',
                'Do not add, remove, move or reshape any part between panels.',
                'The ornament described on a part — engraving, inlay, pattern, painted imagery, original lettering or figures — is part of the motorcycle: draw it on that part exactly as described, the same in every panel that sees it, and add no other ornament.',
                'No rider, no people, no captions, labels, titles, watermarks, panel borders or dividing lines anywhere in the image, and no logo, brand name, model name or company badge on the motorcycle or anywhere else.',
                'A scale described on a part is kept as plain graduation marks, with no lettering or numbers.',
            ],
        ],
    ],

    'superyacht' => [
        'variables' => [
            'languages' => ['en'],
        ],

        'dna' => [
            'model' => env('SUPERYACHT_DNA_MODEL', 'sonnet55'),
            'effort' => env('SUPERYACHT_DNA_EFFORT', 'high'),
            'max_tokens' => (int) env('SUPERYACHT_DNA_MAX_TOKENS', 32000),
            'timeout_seconds' => (int) env('SUPERYACHT_DNA_TIMEOUT_SECONDS', 1200),
            'stream' => true,
            'retry_times' => 0,
        ],

        'design' => [
            'schema_heading' => 'Output JSON Schema',
            'model' => env('SUPERYACHT_DESIGN_MODEL', 'sonnet55'),
            'effort' => env('SUPERYACHT_DESIGN_EFFORT', 'high'),
            'max_tokens' => (int) env('SUPERYACHT_DESIGN_MAX_TOKENS', 128000),
            'timeout_seconds' => (int) env('SUPERYACHT_DESIGN_TIMEOUT_SECONDS', 3600),
            'stream' => true,
            'retry_times' => 0,
            'adapters' => [
                'harley_custom_v1' => \App\Video\Moto\MotoDesign::class,
            ],
        ],

        'design_check' => [
            'profile_margin_m' => 0.2,
            'near_x' => 0.005,
            'near_z_m' => 0.3,
        ],

        'script' => [
            'execution' => 'db-phase-4-script-v3',
            'model' => env('SUPERYACHT_SCRIPT_MODEL', 'sonnet55'),
            'effort' => env('SUPERYACHT_SCRIPT_EFFORT', 'high'),
            'max_tokens' => (int) env('SUPERYACHT_SCRIPT_MAX_TOKENS', 64000),
            'timeout_seconds' => (int) env('SUPERYACHT_SCRIPT_TIMEOUT_SECONDS', 900),
            'brief' => [
                'video_length' => 30,
                'aspect_ratio' => '9:16',
                'platform' => 'YouTube Shorts, Facebook Reels',
                'tone_notes' => '',
            ],
            'brief_options' => [
                'video_length' => [30, 30],
                'aspect_ratios' => ['9:16', '16:9', '1:1', '4:5'],
                'platform_max' => 120,
                'tone_notes_max' => 500,
            ],
            'history' => ['enabled' => false],
            'check' => [
                'final_cut_sec' => 30,
                'length_tolerance_sec' => 0.05,
                'tour' => ['min_sec' => 8, 'max_sec' => 10, 'location_max_sec' => 1.5],
                'loop_min_distance' => 0.2,
                'progress_max_share' => 0.15,
                'card_seconds_per_card' => 10,
                'card_max_words' => 6,
                'name_card_from' => 'B5',
                'warn' => [
                    'beat_min_sec' => 0.8,
                    'hero_min_sec' => 2,
                    'hero_card_share' => 0.5,
                    'construction_run' => 2,
                    'money_shots_outside' => 2,
                ],
            ],
        ],

        'locations' => [
            'execution' => 'db-phase-5-locations-v4',
            'schema_heading' => 'Output JSON Schema',
            'model' => env('SUPERYACHT_LOCATIONS_MODEL', 'sonnet55'),
            'effort' => env('SUPERYACHT_LOCATIONS_EFFORT', 'high'),
            'efforts' => ['high', 'medium'],
            'max_tokens' => (int) env('SUPERYACHT_LOCATIONS_MAX_TOKENS', 64000),
            'timeout_seconds' => (int) env('SUPERYACHT_LOCATIONS_TIMEOUT_SECONDS', 900),
            'semantic_review' => 'manual',
            'check' => [
                'clearance_m' => [
                    'full_yacht' => ['length' => 20, 'width' => 10, 'height' => 8],
                    'component' => ['length' => 0, 'width' => 0, 'height' => 0],
                    'scale_model' => ['length' => 0, 'width' => 0, 'height' => 0],
                ],
                'enclosed_kinds' => ['studio', 'visualization_room', 'test_tank', 'construction_hall', 'paint_hall'],
                'open_water_kinds' => ['sea', 'anchorage'],
                'short_beat_sec' => 2,
                'short_beat_max_must_show' => 1,
                'details_only_reveals' => ['H1'],
                'unsourced_luxury' => ['marble', 'gold', 'gilded', 'brass', 'crystal', 'chandelier', 'onyx', 'velvet', 'chrome', 'mirror-polished', 'lacquer'],
                'night_words' => ['night', 'dusk', 'blue hour', 'twilight', 'dawn', 'pre-dawn', 'evening', 'after dark', 'sunset'],
                'anchor_ignore_words' => ['combines', 'crowns', 'enters', 'follows', 'occupy', 'receives', 'supplies', 'contains', 'meets', 'punctures', 'sits'],
                'token_min_length' => 5,
                'generic_words' => [
                    'floor', 'floors', 'walls', 'ceiling', 'ceilings', 'panel', 'panels', 'upholstery', 'joinery', 'hardware', 'fittings', 'screens',
                    'table', 'chairs', 'rails', 'seats', 'seating', 'lining', 'linings', 'treads', 'inserts', 'benches', 'cushions', 'frames', 'consoles',
                    'controls', 'drains', 'pads', 'water', 'light', 'above', 'below', 'beside', 'between', 'through', 'under', 'along', 'beyond', 'their',
                    'there', 'which', 'while', 'without', 'within', 'where', 'across', 'around', 'separate', 'single', 'small', 'large', 'narrow',
                ],
            ],
            'reference' => [
                'task' => 'location_reference',
                'labels' => [
                    'space' => 'Space:',
                    'dimensions' => 'Size:',
                    'clear_height' => 'Clear height under the lowest overhead structure:',
                    'deck' => 'Deck:',
                    'state' => 'State:',
                    'surface' => 'Surface:',
                    'materials' => 'Materials on their surfaces:',
                    'window' => 'Windows and openings:',
                    'signature' => 'Signature detail:',
                    'feature' => 'Design feature:',
                    'elements' => 'Visible elements:',
                    'effect' => 'Design effect:',
                    'keep' => 'Must keep:',
                    'built_ins' => 'Built-in pieces:',
                    'furniture' => 'Furniture:',
                    'room_layout' => 'Room layout:',
                    'lighting' => 'Fixed lights:',
                    'lighting_signature' => 'Designed lighting:',
                    'detail' => 'State detail:',
                    'layout' => 'Arranged in the space:',
                    'condition' => 'Condition:',
                    'surfaces' => 'Surfaces:',
                    'equipment' => 'Fixed equipment:',
                    'props' => 'Props:',
                    'palette' => 'Colour palette:',
                    'composition' => 'Composition:',
                    'light' => 'Light:',
                    'environment' => 'Seen beyond the space:',
                    'must_show' => 'Must show:',
                    'avoid' => 'Avoid:',
                ],
                'style' => [
                    'location' => 'Photorealistic documentary photograph of a working place where superyachts are designed, built or tested: true perspective, real equipment and materials at full scale, one still frame',
                    'open_water' => 'Photorealistic marine landscape photograph: true horizon and natural perspective, real water, light and terrain at full scale, one still frame',
                    'interior' => 'Photorealistic interior photograph of a superyacht: true architectural perspective with straight verticals, every material rendered with its real texture, grain and finish, precise joints, reveals and shadow lines, one still frame',
                    'exterior' => 'Photorealistic exterior photograph of this area of a superyacht: the exact form and proportions of the design, every surface rendered with its real texture and finish, one still frame',
                ],
                'suffix' => [
                    'location' => 'No yacht, no people, no text, no signage, no logos',
                    'interior' => 'No people, no text, no signage, no logos',
                    'exterior' => 'No people, no text, no signage, no logos',
                ],
            ],
        ],

        'model_sheet' => [
            'suffix' => 'neutral light-grey studio background, soft even light, no text',
            'views' => [
                ['id' => 'MS1', 'view' => 'port side profile, exact side view'],
                ['id' => 'MS2', 'view' => '3/4 bow from port, eye level'],
                ['id' => 'MS3', 'view' => '3/4 stern from starboard, eye level'],
                ['id' => 'MS4', 'view' => 'bow head-on'],
                ['id' => 'MS5', 'view' => 'stern head-on'],
                ['id' => 'MS6', 'view' => 'top-down plan view'],
                ['id' => 'MS7', 'view' => 'aerial 3/4 from high port bow'],
                ['id' => 'MS8', 'view' => 'close-up chosen from the design'],
            ],
            // Thong so camera gui Sonnet; Sonnet viet cau camera vao final_prompt va khong doi MS1-MS7.
            'cameras' => [
                'MS1' => ['azimuth_deg' => 90, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS2' => ['azimuth_deg' => 45, 'elevation_deg' => 3, 'projection' => 'perspective', 'lens_mm' => 85],
                'MS3' => ['azimuth_deg' => 225, 'elevation_deg' => 3, 'projection' => 'perspective', 'lens_mm' => 85],
                'MS4' => ['azimuth_deg' => 0, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS5' => ['azimuth_deg' => 180, 'elevation_deg' => 0, 'projection' => 'orthographic'],
                'MS6' => ['azimuth_deg' => null, 'elevation_deg' => 90, 'projection' => 'orthographic', 'bow' => 'toward the top of the panel'],
                'MS7' => ['azimuth_deg' => 45, 'elevation_deg' => 35, 'projection' => 'perspective', 'lens_mm' => 85],
                'MS8' => ['azimuth_deg' => null, 'elevation_deg' => null, 'projection' => 'perspective', 'lens_mm' => 85, 'target' => 'a close-up chosen from the design: its own MS8 guidance first, including notes; never a default innovation'],
            ],
            'camera_convention' => 'Azimuth is measured around the yacht from the bow: 0 = bow, 90 = port, 180 = stern, 270 = starboard. Elevation 0 = eye level, 90 = straight down.',
            /*
             * Model sheet master: MOT request AI tao MOT anh 3840x2160, luoi 2 hang x 4 cot,
             * roi may chu cat tam o 960x1080 theo toa do co dinh. Luot render dung prompt QA da dat. Nhan va duong phan cach do giao dien
             * ve de len; anh nguon giu sach chu.
             *
             * Lech spec v6.3 Phase 3 Step 10 (spec render MS1 truoc roi MS2-MS8 theo MS1): o day
             * tam goc sinh cung mot luot.
             */
            'master' => [
                // v3: Sonnet viet toan bo prompt (final_prompt); he thong luu, hien va gui nguyen van.
                'execution' => 'model-sheet-master-v3',
                // Bo da duyet o cac execution nay van la model sheet hop le.
                'supported_executions' => ['model-sheet-master-v1', 'model-sheet-master-v2', 'model-sheet-master-v3'],
                'size' => '3840x2160',
                'variations' => 1,
                'columns' => 4,
                'rows' => 2,
                'cell' => ['width' => 960, 'height' => 1080],
                // Thu tu o theo hang, trai sang phai: hang tren MS1-MS4, hang duoi MS5-MS8.
                'order' => ['MS1', 'MS2', 'MS3', 'MS4', 'MS5', 'MS6', 'MS7', 'MS8'],
                // Goc chi tiet: duoc phep cat can canh, khong doi chua tron tau.
                'detail_views' => ['MS8'],
                // Tuy chon thu nghiem: gui kem anh mau luoi trong (khong co hinh hoc tau) de
                // huong dan vi tri tam o. Chua co bang chung tot hon prompt thuan chu.
                'layout_guide' => (bool) env('MODEL_SHEET_LAYOUT_GUIDE', false),
                'guide_background' => '#D9D9D9',
                'guide_line' => '#BDBDBD',
                // Quy tac co dinh (fixed_rules) gui Sonnet; Sonnet dua vao final_prompt dung mot lan, code khong chen lai.
                'prompt' => [
                    'layout' => 'ONE image of {width}x{height} pixels: a model sheet of this one yacht in {rows} rows by {columns} columns of equal panels, each panel {cell_width}x{cell_height} pixels, covering the whole image edge to edge with no title strip and no caption area.',
                    'panel' => 'Row {row}, column {column} ({x}-{x_end} px across, {y}-{y_end} px down): {id}, {view}.',
                    'framing' => 'In every whole-yacht panel the complete yacht required by that camera is inside the panel with a margin of plain studio background on every side; it never touches or crosses into another panel.',
                    'detail_framing' => 'Panel {id} is a detail view and may crop close on its subject.',
                    'rules' => [
                        'All eight panels show the same yacht with the same design, proportions, number of decks, colors, materials and finish state, under the same studio background and the same lighting.',
                        'Keep port and starboard exactly as each camera states; do not mirror a panel.',
                        'Do not add, remove, move or reshape any part between panels.',
                        // Khong cam "frames": khung guong, khung cua la mot phan cua thiet ke.
                        'No text, letters, numbers, labels, titles, logos, panel borders or dividing lines anywhere in the image.',
                    ],
                    'presentation' => 'Studio presentation: the complete finished yacht stands clear of the water, so its whole outer hull down to the keel is visible; nothing is cut open or made transparent.',
                    'guide_caption' => 'The attached image is only a layout guide showing the position of the eight panels; it contains no yacht. Place each view inside its panel and do not draw the guide lines.',
                    // Do dai toi da Sonnet phai giu cho final_prompt.
                    'max_chars' => 20000,
                ],
            ],

            /*
             * Prompt model sheet: Sonnet 5.5 doc ban thiet ke day du mot lan, ban nhap, chi muc,
             * camera va quy tac co dinh, viet toan bo final_prompt va tu kiem (schema trong
             * ModelSheetQaSchema). Code chi kiem ky thuat va luu nguyen van. Prompt QA doc tu DB:
             * phase `phase_code` cua workflow theo category.
             */
            'qa' => [
                'execution' => 'model-sheet-qa-v2',
                'phase_code' => 'phase-3-model-sheet',
                'model' => env('MODEL_SHEET_QA_MODEL', 'claude-sonnet-5-5'),
                'effort' => env('MODEL_SHEET_QA_EFFORT', 'high'),
                // Tinh ca thinking: luot that dau tien dung ~24k thinking + ~12k JSON, vuot tran 32k.
                'max_tokens' => (int) env('MODEL_SHEET_QA_MAX_TOKENS', 64000),
                // Uoc tinh hien tren nut QA, theo luot do that (50k vao, ~36k ra gom thinking).
                'estimate_tokens' => ['input' => 50000, 'output' => 36000],
                'timeout_seconds' => (int) env('MODEL_SHEET_QA_TIMEOUT_SECONDS', 900),
                'stream' => true,
                // false: schema dau ra nam trong prompt, may chu kiem cau truc (ModelSheetQaSchema).
                'enforce_schema' => (bool) env('MODEL_SHEET_QA_ENFORCE_SCHEMA', false),
                // Gia theo ClaudeWriterService::MODEL_CATALOG['sonnet55'].
                'pricing' => ['input_usd_per_mtok' => 2.00, 'output_usd_per_mtok' => 10.00, 'version' => 'anthropic-sonnet55-2026-10'],
            ],

            'occlusion' => 'Keep every part at its stated shape, size and position. Where this camera cannot see a part, leave it hidden; do not move, duplicate, enlarge or make anything transparent to reveal it.',
        ],

        'build_state_text' => [
            'parts' => [
                'keel_blocks' => 'keel blocks',
                'hull_shell' => 'hull shell',
                'main_deck' => 'main deck',
                'superstructure' => 'superstructure',
                'glazing' => 'glazing',
                'hull_doors' => 'hull doors',
                'observation_blister' => 'observation blister',
                'helideck' => 'helideck',
                'mast' => 'mast',
                'stern_platform' => 'stern platform',
                'terraces' => 'terraces',
                'scaffolding_on_hull' => 'scaffolding on the hull',
            ],
            'surfaces' => [
                'scale_model_white' => 'white scale-model finish',
                'bare_steel' => 'bare steel',
                'steel_primer' => 'red-oxide primer',
                'raw_aluminium' => 'raw unpainted aluminium',
                'protective_film' => 'white protective film',
                'filler_primer' => 'grey filler and primer',
                'final_paint' => 'final paint',
                'final_glass' => 'final glass',
                'teak' => 'teak',
                'other_final' => 'final finish',
            ],
        ],

        'spec_version' => '6.3.0',
        'workflow_code' => 'superyacht_v6_3',
        'schema_namespace' => 'superyacht',
        'spec_path' => resource_path('ai/superyacht/spec_v6_3_en.md'),
        'contract_fixture_dir' => resource_path('ai/superyacht/contracts/fixtures'),

        'contracts' => [
            'categories' => [
                'yacht' => 'superyacht_v6_3',
                'moto' => 'harley_custom_v1',
            ],
            'workflows' => [
                'harley_custom_v1' => [
                    'release_key' => \App\Video\Moto\MotoPipelineRelease::KEY,
                    'legacy_release' => \App\Video\Moto\MotoPipelineRelease::LEGACY,
                    'default_release' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB,
                    // The release a project that already existed and pinned none keeps while it has no Phase 2 run: the default_release of the policy before
                    // CURRENT_DB (MotoPipelineRelease::chosen()). Only a project being created takes default_release (MotoPipelineRelease::pin()).
                    'unpinned_release' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V17,
                    // The release new projects took before the default above: what `video:moto-release` pins a project to that was opened before and has no Phase 2 run and no pin yet, so the default never moves it.
                    'previous_default_release' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V4,
                    'releases' => [
                        \App\Video\Moto\MotoPipelineRelease::LEGACY => [
                            'phases' => [
                                'phase-1' => ['from' => 1, 'to' => 2],
                                'phase-2' => ['from' => 1, 'to' => 2],
                                'phase-3' => ['from' => 1, 'to' => 8],
                                'phase-4' => ['from' => 1, 'to' => 11],
                                'phase-5' => ['from' => 1, 'to' => 3],
                                'phase-6' => ['from' => 1, 'to' => 6],
                                'phase-7' => ['from' => 1, 'to' => 5],
                                'phase-10' => ['from' => 1, 'to' => 11],
                            ],
                            'actions' => [],
                        ],
                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC => [
                            'phases' => [
                                // The catalogue of the release: each phase names the revisions written against it by id and content hash, and the input format their text must declare. The output schema of each is the one its action below declares. A later revision joins only by being listed here.
                                'phase-1' => ['input_format' => \App\Video\Moto\MotoContract::ARTICLE_INPUT, 'revisions' => [['id' => 'a31f316f-fcdd-4ae1-afe2-d181998df529', 'sha256' => '2b816a865ab6f81d6855b53d7fd9031b49896879714044f95b711a939a92e2e5']]],
                                'phase-2' => ['input_format' => 'moto-dna-input-v2', 'revisions' => [['id' => 'fd392948-7dcd-4483-822e-b44652c0ac34', 'sha256' => '1c25401cac57ecb285e33a94f1e47d35c616c76771a1a2fa2e243b04082a6d2f']]],
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => 'df5f083e-c708-4098-9266-16e50bf2a06d', 'sha256' => 'c35d978b542b6f824856de8def8626c6c506649ef50a0b2c607517962434e9f8']]],
                                'phase-4' => ['input_format' => 'moto-script-input-v4', 'revisions' => [['id' => '2a5f8398-29ce-4894-b150-7e22d59e163f', 'sha256' => 'dbe273a2dc3b6a3eefd373578ecf3c418c9ca5eb2628cce3bec8b9730dc32d6b']]],
                                'phase-5' => ['input_format' => 'moto-locations-input-v2', 'revisions' => [['id' => '490f0ef2-97ab-471d-ab17-7fb1d17155aa', 'sha256' => '0b06042b666e81ca67f93eb3fe42751b2b805179928ff53a8b7e94a06207699e']]],
                                'phase-6' => ['input_format' => 'moto-scenes-input-v3', 'revisions' => [['id' => '0a6b2edc-2fdc-4bb9-9e69-4f2091a67bc2', 'sha256' => '5aabd7b7e9c89dc58f65af29dbee63ce131c15ed227f3180cffbb0ffc30e46b1'], ['id' => 'c498a1fb-bfdf-499e-b77a-d1ac69e07ec9', 'sha256' => '596f024d22b16e36a16b9fcf8d36d0558e31c20b1276f8b4fc0060b841c80737']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v6', 'revisions' => [['id' => 'add1ce3c-5d2a-4cbd-a10d-f65942994590', 'sha256' => '160de8281473b664909df94d83f952f5fa211c77a024463bfacfb40740e8a547'], ['id' => 'd668341b-6d0a-4fe8-b98a-bb24caddafdc', 'sha256' => '8c099e1ee09aad8cd6a8b9d84e96d5de87fbd11cd43186b0bd9463cf16e03a45'], ['id' => '7d229e23-fb8b-414f-a8cf-02cef591fe74', 'sha256' => 'cd6ab7abf22deef603e2db6849a979ec75d2b06b00d1e0374884e8a906f0cc31'], ['id' => '33d2d1df-532a-44c9-8c51-8543396ab4ca', 'sha256' => '51f08babee7871a4f91cbaa68f9f78ccee6dad67718c4ba4ed9fbd34dc405051']]],
                                'phase-10' => ['input_format' => 'moto-clip-prompt-input-v5', 'revisions' => [['id' => 'e533d2e1-23e9-4759-9f5c-a946edd25b2c', 'sha256' => 'c9ef0859bf85ccbeb0cd989f7f060d9f88931434cb1f9ba9db81aad834458816'], ['id' => 'c09a9dbe-7acf-4182-893e-4eef2dec58ab', 'sha256' => 'a5e1f1e8e91e73888ddc1b67368d3c789d132d73a2420d1e37f7267f0f8d5b67'], ['id' => '8ed4651f-afaf-4bd2-9e68-820b28f0e31d', 'sha256' => 'ef3a9e39c13d4c5bfc31164f9e216a6b806df351e8166150552a69231492cd5b'], ['id' => '44595a74-580b-4a64-83bb-31c5f214c562', 'sha256' => 'aa3ca62b15bde778ea6597ba58ab82f3946e0773fb70a9b61d8eede305ab69f0']]],
                            ],
                            'actions' => [
                                'spec.dna' => [
                                    'phase' => 'phase-2',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'outputs' => [
                                        'dna' => ['namespace' => 'moto', 'schema' => 'MotoDna', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 2 Output (format moto-dna-v2): the resolved brief, theme, emotion, visual identity, departures, kept base features, 1-3 signature features, silhouette, must-avoid list and hero moment of a themed custom; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.design' => [
                                    'phase' => 'phase-3',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['design'],
                                    ],
                                    'outputs' => [
                                        'design' => ['namespace' => 'moto', 'schema' => 'MotoDesign', 'version' => '2.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 3 Output (format moto-design-v2): one object-based themed Harley-Davidson custom design record — motorcycle with its ornament, parts, systems, rider interface, connections, features, operational limits, participant roles, twelve told build states, identity rules, source issues and the model sheet with its displayed configuration and eight views; the model-sheet image prompt is composed from it by code; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v2): the story, the characters by role, the beats as ordered events with the operating state before and after each, the shot directives the brief fixed, the text cards and the music brief; no screen time; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.locations' => [
                                    'phase' => 'phase-5',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['locations'],
                                    ],
                                    'outputs' => [
                                        'locations' => ['namespace' => 'moto', 'schema' => 'MotoLocations', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 5 Output (format moto-locations-v2): the places of the approved script, each with its spatial layers, subject zone, entry routes, camera access and fixed landmarks, and the background plates with the beats they serve; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.scenes' => [
                                    'phase' => 'phase-6',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['scenes'],
                                    ],
                                    'outputs' => [
                                        'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 Output (format moto-scenes-v2): the approved beats grouped into scenes with their blocking, continuity, incoming transition and work on parts; people by character id; no screen time; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.shots' => [
                                    'phase' => 'phase-7',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['shots'],
                                    ],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '2.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 Output (format moto-shots-v2): the shots chosen from every approved scene within the shot budget and the events and work left between them, each shot one continuous take of 3000 ms made from reference images, with its first frame, operating states, action timeline, camera path, people by character id, end frame and cards; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.clips' => [
                                    'phase' => 'phase-10',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['clip_plan'],
                                    ],
                                    'outputs' => [
                                        'clip_plan' => ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v2): for every approved shot the clip made from its reference images as one take of 3000 ms, all of it kept, compiled by PHP; release moto-cinematic-3s-v1'],
                                        'clip_prompt' => ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot with its action timeline and camera path; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                                'spec.clip_prompt' => [
                                    'phase' => 'phase-10',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['clip_prompt'],
                                    ],
                                    'outputs' => [
                                        'clip_plan' => ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v2): for every approved shot the clip made from its reference images as one take of 3000 ms, all of it kept, compiled by PHP; release moto-cinematic-3s-v1'],
                                        'clip_prompt' => ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot with its action timeline and camera path; release moto-cinematic-3s-v1'],
                                    ],
                                ],
                            ],
                            'policy' => [
                                // What a shot run of the release pins and is checked under: how a take may run through beats, that the plan is a selection whose omissions are listed, and the shot budget of the film sent as film.shot_budget.
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::EDITING, 'shot_budget' => ['max' => 20, 'target' => 20]],
                            ],
                        ],
                        // The release new projects take. It is the release above with the script revision that keeps a standing motorcycle held and the scene revision that states the continuity rule; every phase and action it does not name here is the one of the release it extends, by the same id and hash. `policy` is what its runs pin in their check context: a run of another release never carries it, so it is checked as it was made.
                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V2 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC,
                            'phases' => [
                                'phase-4' => ['input_format' => 'moto-script-input-v4', 'revisions' => [['id' => 'c2b7266f-76ed-468b-b119-dd92b4407916', 'sha256' => '6fd06ba48f95398c9257f8a163d0aec718f12da0f9f542318b8778c309e9b409']]],
                                'phase-6' => ['input_format' => 'moto-scenes-input-v3', 'revisions' => [['id' => 'c498a1fb-bfdf-499e-b77a-d1ac69e07ec9', 'sha256' => '596f024d22b16e36a16b9fcf8d36d0558e31c20b1276f8b4fc0060b841c80737']]],
                            ],
                            'actions' => [
                                // The script of this release answers MotoScript 2.0.2: the structure of 2.0.0 with the description of support_refs that agrees with its prompt and no hook act — the film opens on the idea, and the opening seconds are cut from the finished film.
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '2.0.2', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v2): the story, the characters by role, the beats as ordered events with the operating state before and after each, the shot directives the brief fixed, the text cards and the music brief; no screen time; a motorcycle standing still names what holds it; release moto-cinematic-3s-v2'],
                                    ],
                                ],
                            ],
                            'policy' => [
                                'script' => ['stationary_requires_support' => true],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::EDITING, 'shot_budget' => ['max' => 20, 'target' => 20]],
                            ],
                        ],
                        // The release new projects take from now on. It is the release above with the scene revision whose work is followed under MotoWork::LAW_V2 — the answer lists no detached parts, work is evidenced by event id and a part goes with another only through a recorded connection — and the shot revision that reads such a scene plan. `policy` is not inherited: every rule its runs pin is listed here.
                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V3 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V2,
                            'phases' => [
                                'phase-6' => ['input_format' => 'moto-scenes-input-v4', 'revisions' => [['id' => '85207e55-550d-4eef-8120-4bf34f583f90', 'sha256' => '002a0fb390137c646e74105f3e0efb7ecd97e4a0d9016309ea52b8ab6d2f4fde'], ['id' => '74a6013c-14b4-4670-bc84-950be47f2e21', 'sha256' => '171760f2ac2d60c239b5d2c4da55e3152ee3151f1e86307ba8f417b759fc1808'], ['id' => 'fdb14b6f-b144-4498-a45d-1902fcaf8992', 'sha256' => 'da80081dddab3af1c85729128cd3d3d2001a3d1b62cbcfac3eed0fefca44069f']]],
                                'phase-10' => ['input_format' => 'moto-clip-prompt-input-v8', 'revisions' => [['id' => 'cc853d95-4399-4d5f-9b80-99e1082eaa96', 'sha256' => '62299b6da6a557c7162764e476c89861403cf9c04097a7c6a291007658f3cb5e']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v8', 'revisions' => [['id' => 'f8bf95c6-e615-43b9-a354-6be876d86ea0', 'sha256' => 'd63526336894927e6ba8385e5471dc7836acd9c671ca3612ece34e26288fc6c0']]],
                            ],
                            'actions' => [
                                'spec.scenes' => [
                                    'phase' => 'phase-6',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['scenes'],
                                    ],
                                    'outputs' => [
                                        'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 Output (format moto-scenes-v3): the approved beats grouped into scenes with their blocking, continuity, incoming transition and the work on parts with its connection changes, evidenced by event id; the detached parts are derived by code; release moto-cinematic-3s-v3'],
                                    ],
                                ],
                            ],
                            'policy' => [
                                'script' => ['stationary_requires_support' => true],
                                'scenes' => ['work_tracking_version' => \App\Video\Moto\MotoWork::LAW_V2],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::EDITING, 'shot_budget' => ['max' => 20, 'target' => 20]],
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V8],
                            ],
                        ],
                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V4 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V3,
                            'phases' => [
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => 'd65a602b-d903-4e8e-9997-5c2d9cb4232e', 'sha256' => '399bd8d54dab135bbd8894e58bb784f960b80a9d29ebb63f2c5b1fdb720c174a']]],
                                'phase-4' => ['input_format' => 'moto-script-input-v4', 'revisions' => [['id' => '74a35d38-c0be-44ab-ad8c-6fc3f749630a', 'sha256' => '5f98464d2be7e671c0e2595046294c27d2e44d5c25070ae9fae5765d2dabc120']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v9', 'revisions' => [['id' => '684bce34-5e39-4878-ad79-2ee7bfb5b2f0', 'sha256' => 'd52cde287d683872d56a4182be5c913ad72a52b97f9c02c422dfb1daf2225c50']]],
                                'phase-10' => ['input_format' => 'moto-clip-prompt-input-v8', 'revisions' => [['id' => 'cc853d95-4399-4d5f-9b80-99e1082eaa96', 'sha256' => '62299b6da6a557c7162764e476c89861403cf9c04097a7c6a291007658f3cb5e']]],
                            ],
                            'actions' => [
                                'spec.shots' => [
                                    'phase' => 'phase-7',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['shots'],
                                    ],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '2.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 Output (format moto-shots-v2, policy full-coverage-budget-v1): how every approved scene is filmed within the shot budget, playing every event of the source with no omission — each shot with its camera and camera path, composition, action timeline, event progress, first frame, end frame, operating states, parts, people by character id, background and cards; the length and the mode of a take are set by code'],
                                    ],
                                ],
                                'spec.design' => [
                                    'phase' => 'phase-3',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['design'],
                                    ],
                                    'outputs' => [
                                        'design' => ['namespace' => 'moto', 'schema' => 'MotoDesign', 'version' => '2.2.2', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 3 Output (format moto-design-v2): one object-based themed Harley-Davidson custom design record — motorcycle with its ornament, parts, systems, rider interface, connections, features, operational limits, the five fixed participant roles, twelve told build states whose refs name only parts, systems, lines, connections, features, configurations, lights and identity rules, identity rules, source issues and the model sheet with its displayed configuration and eight views; the model-sheet image prompt is composed from it by code; release moto-cinematic-3s-v4'],
                                    ],
                                ],
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '2.0.3', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v2): the story, five characters each playing one fixed role of the design in its order, the beats as ordered events with the operating state before and after each, the shot directives the brief fixed, the text cards and the music brief; no screen time; a motorcycle standing still names what holds it; release moto-cinematic-3s-v4'],
                                    ],
                                ],
                            ],
                            'policy' => [
                                'script' => ['stationary_requires_support' => true],
                                'scenes' => ['work_tracking_version' => \App\Video\Moto\MotoWork::LAW_V2],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::COVERAGE, 'shot_budget' => ['max' => 20, 'target' => 20]],
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V8],
                            ],
                        ],
                        // The release new projects take from now on. It is the release above with the design revision whose prompt agrees with the refs policy of MotoDesignRefs: the refs of a build state name only ids the answer defines, never a departure or a model-sheet view, an identity rule only by its own id, and no text holds an id. The design schema (MotoDesign 2.2.2) and every other revision stay as above. A policy is read from the pinned release alone, never from the release it extends, so the policy above is written again.
                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V5 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V4,
                            'phases' => [
                                'phase-2' => ['input_format' => 'moto-dna-input-v2', 'revisions' => [['id' => '43bec9e0-22aa-4b7b-ab75-b095c6bffef8', 'sha256' => 'fadacecc2b00090eec34ec11899b348fc4c9ee30c05d7dcfecf6525bdb6142eb']]],
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => '05108488-93bd-4ff9-9077-ed6856570130', 'sha256' => '7d020c3c72da95bc56455415146ed23f5fc17c2e95f7f97b0ec142ea4886c786']]],
                            ],
                            'policy' => [
                                'script' => ['stationary_requires_support' => true],
                                'scenes' => ['work_tracking_version' => \App\Video\Moto\MotoWork::LAW_V2],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::COVERAGE, 'shot_budget' => ['max' => 20, 'target' => 20]],
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V8],
                            ],
                        ],
                        // The release whose design tells seven stages, each physical one with the checkpoints the motorcycle passes through (MotoDesign 3.0.0, moto-design-v3), and whose later phases read and carry those checkpoints through MotoDesignStates: the script names the checkpoints of every beat (MotoScript 3.0.0), the locations and scenes read them by beat, every shot pins the checkpoints of its first and last frame (MotoShots 3.0.0) and the video prompt is told both. design_format is read from the pinned release alone, like the policy; a project of another release keeps its twelve stages.
                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V7 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V5,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V3,
                            'phases' => [
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => '8fb60aad-bb7a-4940-91dd-6e98fc9222fd', 'sha256' => '959cdb845ef73593b657f7dd866641a0cc81fa9db72be6f9be28c277fc90daea'], ['id' => 'a34305c2-c8c0-4af8-8494-6a16e7345651', 'sha256' => 'b73e45cf1f08a9f3c6f4760dae7042d2897aedc6a56f02ab8d04f095cb0bdc09']]],
                                'phase-4' => ['input_format' => 'moto-script-input-v6', 'revisions' => [['id' => 'bc9cd138-32a6-4df1-be68-2db1324c5cbc', 'sha256' => '171e67ddb4f3d52b24494454e0b4278e5f7fd779ee45d16ec2edbba133392206']]],
                                'phase-5' => ['input_format' => 'moto-locations-input-v4', 'revisions' => [['id' => '1e1c0b05-5000-4e70-b12f-0481bea68f8a', 'sha256' => '1999d3ed09c217d9d6d01e6cf4eb59abb7ad677046961d58e590c60aba0f6577']]],
                                'phase-6' => ['input_format' => 'moto-scenes-input-v6', 'revisions' => [['id' => '163220d9-f275-4cd8-954e-38d2fb9b5a39', 'sha256' => 'b7ebec1c8d268f22b0d421437f36323e118cf099aa9574ca8556d97571f233b9']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v12', 'revisions' => [['id' => '307c1f0e-ad9b-4565-9318-1601d40bb368', 'sha256' => '763f88b75a93234d928766c308dfecf108966e8776e3fa598a33c3e1db68a12c']]],
                                'phase-10' => ['input_format' => 'moto-clip-prompt-input-v10', 'revisions' => [['id' => '5e45158a-f9dc-4cd7-abdf-97f84f4d1d49', 'sha256' => '5d99b04d2af3073d64218e7c63414b2bff05eabdc3a3763c180c4ac9127b9043']]],
                                // What an edit plan of a film may decide (moto-film-edit-policy-v1): a JSON policy PHP reads, like the film policy of phase-11, so it names no input format. A later revision joins only by being listed here.
                                'phase-11-edit' => ['revisions' => [['id' => 'cfaefec5-5df6-4613-a9d9-9603886507a2', 'sha256' => '9e9984cc7cd0f8b5c22922d3903e1fb60f91ee342e6a1fc77ac2679ab681926d']]],
                                // How a cut film is checked before it may be approved (moto-film-qc-policy-v1): a JSON policy PHP reads, with no input format to name.
                                'phase-11-qc' => ['revisions' => [['id' => '1ea30f37-a0ad-4f12-937d-2f5b053bea5b', 'sha256' => 'f6a66d85eaa262896ca2ea3f476fb4a6a3bb2a4b0bceda9a302628c6419970e2']]],
                            ],
                            'actions' => [
                                'spec.design' => [
                                    'phase' => 'phase-3',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['design'],
                                    ],
                                    'outputs' => [
                                        'design' => ['namespace' => 'moto', 'schema' => 'MotoDesign', 'version' => '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 3 Output (format moto-design-v3): one object-based themed Harley-Davidson custom design record — motorcycle with its ornament, parts, systems, rider interface, connections, features, operational limits, the five fixed participant roles, seven told build states BS01–BS07 whose physical stages list the checkpoints the motorcycle passes through, identity rules, source issues and the model sheet with its displayed configuration and eight views; every moment that names a state names a checkpoint; release moto-cinematic-3s-v7'],
                                    ],
                                ],
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '3.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v3): the story with its theme, message, audience, emotional goal, the line of the client and the line of the motorcycle, five characters each playing one fixed role of the design in its order, the beats as ordered events with the operating state before and after each, every beat on a physical stage with the checkpoint it opens on and the one it ends on, the shot directives the brief fixed, the text cards and the music brief; written within the film limits of the release, no screen time; release moto-cinematic-3s-v7'],
                                    ],
                                ],
                                'spec.locations' => [
                                    'phase' => 'phase-5',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['locations'],
                                    ],
                                    'outputs' => [
                                        'locations' => ['namespace' => 'moto', 'schema' => 'MotoLocations', 'version' => '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 5 Output (format moto-locations-v3): the location dossier of the approved script — every place with its function, setting, provenance, layout, zones, access routes and coordinate system, the connections between places, and the background plates with the beats they serve and the conditions of their use; release moto-cinematic-3s-v7'],
                                    ],
                                ],
                                'spec.scenes' => [
                                    'phase' => 'phase-6',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['scenes'],
                                    ],
                                    'outputs' => [
                                        'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '3.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 Output (format moto-scenes-v3): the approved beats grouped into scenes with their blocking, continuity, incoming transition and the work on parts with its connection changes, evidenced by event id; each beat keeps its own checkpoints; the detached parts are derived by code; release moto-cinematic-3s-v7'],
                                    ],
                                ],
                                'spec.shots' => [
                                    'phase' => 'phase-7',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['shots'],
                                    ],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 Output (format moto-shots-v3, policy full-coverage-budget-v1): how every approved scene is filmed within the shot budget, playing every event of the source with no omission — each shot with the checkpoints its first and end frame show, its camera and camera path, composition, action timeline, event progress, first frame, end frame, operating states, parts, people by character id, background and cards; the length and the mode of a take are set by code; release moto-cinematic-3s-v7'],
                                    ],
                                ],
                                // The edit plan of a film: the decisions it is cut from, written by code as the default plan and confirmed by a person in the request that cuts it. A release that declares this action cuts its films from a stored edit plan; a release without it cuts as before. Still Phase 11 on the screen.
                                'spec.film_edit' => [
                                    'phase' => 'phase-11-edit',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['edit_plan'],
                                    ],
                                    'outputs' => [
                                        'edit_plan' => ['namespace' => 'moto', 'schema' => 'MotoFilmEditPlan', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 11 edit plan (format moto-film-edit-plan-v1): what a film is cut for, its segments in order with the take, the interval and the transition of each, the shots it lacks with why, and its sound, colour and text tracks, under the edit policy of phase-11-edit (input slot edit_policy, MotoFilmEditPolicy 1.0.0). Code writes the default plan from the approved shot plan, the approved Phase 10 clips and the cards of the pinned script; who wrote and who confirmed it are recorded by the server. No model writes it under this revision.'],
                                    ],
                                ],
                                // The QC of a cut film: what code measures on the file, what a person reviews, and the findings with what became of them. A release that declares this action approves a film only with a report of that very file; a release without it approves as before. Still Phase 11 on the screen.
                                'spec.film_qc' => [
                                    'phase' => 'phase-11-qc',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['qc_report'],
                                    ],
                                    'outputs' => [
                                        'qc_report' => ['namespace' => 'moto', 'schema' => 'MotoFilmQCReport', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 11 QC report (format moto-film-qc-report-v1): for one cut film, by the hash of its file and of its plans, the technical result code measured on the file, the content review of a person, what was not checked and every finding with what became of it, under the QC policy of phase-11-qc (input slot qc_policy, MotoFilmQCPolicy 1.0.0). Code puts it together; who reviewed and who settled a finding are recorded by the server. No model writes it under this revision.'],
                                    ],
                                ],
                            ],
                            'policy' => [
                                'film' => ['body_duration_ms' => 45000, 'script_events_max' => 45, 'shot_events_max' => 4, 'shot_people_max' => 2],
                                'script' => ['stationary_requires_support' => true, 'main_states_required' => true, 'client_role' => 'ROLE05'],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V3],
                                'scenes' => ['work_tracking_version' => \App\Video\Moto\MotoWork::LAW_V2],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::COVERAGE, 'shot_budget' => ['max' => 15, 'target' => 15]],
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V10],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V8 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V7,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V3,
                            'phases' => [
                                'phase-5' => ['input_format' => 'moto-locations-input-v5', 'revisions' => [['id' => '089ad916-c207-4b5d-bd7e-e22a3e5a501d', 'sha256' => '7533d516cccb240e161e861df4203199c2553699adde76c11a4dd4b4656ec058']]],
                                'phase-6' => ['input_format' => 'moto-scenes-input-v7', 'revisions' => [['id' => '964ad837-596e-400c-8ea5-553b6db77c31', 'sha256' => '1b429cce52c8d012ca7a7545a9d14d55dc1883a5d263f433d7a01e50ad8d1e15']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v13', 'revisions' => [['id' => '35a000dd-521c-45b2-99d7-95bcd5bcaacf', 'sha256' => '55b27f394f114f8246cf6d71f66f7c9ce9e109bf02972b08b6d949db1d442c85']]],
                                'phase-10' => ['input_format' => 'moto-clip-prompt-input-v11', 'revisions' => [['id' => 'b9aa90cf-eac2-428d-8181-a248b03b3d7d', 'sha256' => '09e195c2c2052afbb5528fce726531477396aa93aaf3ec9dbb59f9cd38a9db3b']]],
                            ],
                            'actions' => [
                                'spec.locations' => [
                                    'phase' => 'phase-5',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['locations'],
                                    ],
                                    'outputs' => [
                                        'locations' => ['namespace' => 'moto', 'schema' => 'MotoLocations', 'version' => '4.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 5 Output (format moto-locations-v4): the set design dossier of the approved script — every place with the one design of its set (architecture with its materials, surfaces and landmarks, objects with where they stand and their base state), its zones, access routes and coordinate system, the connections between places, and the background plates, each one use of a place with its camera, lighting plan, the state of its set and the conditions of that use, with the continuity that says what plates of one place keep and what may differ; release moto-cinematic-3s-v8'],
                                    ],
                                ],
                            ],
                            'policy' => [
                                'film' => ['body_duration_ms' => 45000, 'script_events_max' => 45, 'shot_events_max' => 4, 'shot_people_max' => 2],
                                'script' => ['stationary_requires_support' => true, 'main_states_required' => true, 'client_role' => 'ROLE05'],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V4],
                                'scenes' => ['work_tracking_version' => \App\Video\Moto\MotoWork::LAW_V2],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::COVERAGE, 'shot_budget' => ['max' => 15, 'target' => 15]],
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V11],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V9 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V8,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V3,
                            'phases' => [
                                'phase-6' => ['input_format' => 'moto-scenes-input-v8', 'revisions' => [['id' => '64b44bf3-55d3-4e5e-b981-bb871d7c4133', 'sha256' => '9923d9208cb0cd35df2e5af2f3467b58884de1a18aab49721ca4dad44e90b421']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v14', 'revisions' => [['id' => '1ba3290f-6b0a-4ccd-b42c-e9d0313c0097', 'sha256' => '700fb7b136a21cdc78c80e03a6729c647da9b2b0af322da7cededf8f18418651']]],
                                'phase-9' => ['input_format' => \App\Video\Moto\MotoContract::KEYFRAME_PROMPT_INPUT_V6, 'revisions' => [['id' => '45bce594-6272-45b5-a029-e3a8ca9b3f6a', 'sha256' => '0c86abd7be9b5e0e729a38c13f450f05ea06f3cc0da8fc42fc78c88b992d255f']]],
                                'phase-10' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V12, 'revisions' => [['id' => '11c1281c-da19-41ca-be10-76a0d35c5a9f', 'sha256' => '2f97d5e96ec0d886bca12b685b82a716c9e08c0a377cd3090f650f6771bcf2cd'], ['id' => '9d094a52-251f-471b-8197-b971ac8e81c9', 'sha256' => '748327aa01fc3080023651a3ee43216630a6b9e24a02b931593178ad564f3faf'], ...($moto3dEnabled ? [['id' => '614b92f3-f57a-47f9-bcad-97987da85a3f', 'sha256' => '573bdbabd4e4ef37eeb84241538398afcdecd6ed995fd8747efef70b769e09f9']] : [])]],
                            ],
                            'actions' => [
                                'spec.clips' => [
                                    'phase' => 'phase-10',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['clip_plan'],
                                    ],
                                    'outputs' => [
                                        'clip_plan' => ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => $moto3dEnabled ? '3.1.0' : '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v3, policy moto-clip-execution-v1, schema 3.1.0 from phase-10 revision 25 once VIDEO_3D_ENABLED is on, 3.0.0 before): for every approved shot how its clip is moved (AI video or dynamic crop), what it opens from (its approved keyframe set, reference images, or the approved 3D motion reference video edited with identity images — input video_3d, its source_video pinned), the model or processor, the length of the file and the part the film keeps, the images as sent with their role, the crop path, the audio and media policies (with the checks of the source video) and why it cannot be sent; compiled by PHP; release moto-cinematic-3s-v9'],
                                        'clip_prompt' => ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot, its scene, events and timeline, and the images the clip is sent — its approved keyframe as first frame or the reference images a person chose — with the source ids it relies on and what the sources do not give or where they disagree; release moto-cinematic-3s-v9'],
                                    ],
                                ],
                                'spec.clip_prompt' => [
                                    'phase' => 'phase-10',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['clip_prompt'],
                                    ],
                                    'outputs' => [
                                        'clip_plan' => ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => $moto3dEnabled ? '3.1.0' : '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v3, policy moto-clip-execution-v1, schema 3.1.0 from phase-10 revision 25 once VIDEO_3D_ENABLED is on, 3.0.0 before): for every approved shot how its clip is moved (AI video or dynamic crop), what it opens from (its approved keyframe set, reference images, or the approved 3D motion reference video edited with identity images — input video_3d, its source_video pinned), the model or processor, the length of the file and the part the film keeps, the images as sent with their role, the crop path, the audio and media policies (with the checks of the source video) and why it cannot be sent; compiled by PHP; release moto-cinematic-3s-v9'],
                                        'clip_prompt' => ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot, its scene, events and timeline, and the images the clip is sent — its approved keyframe as first frame or the reference images a person chose — with the source ids it relies on and what the sources do not give or where they disagree; release moto-cinematic-3s-v9'],
                                    ],
                                ],
                                'spec.scenes' => [
                                    'phase' => 'phase-6',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['scenes'],
                                    ],
                                    'outputs' => [
                                        'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '3.1.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 Output (format moto-scenes-v3): the approved beats grouped into scenes, each with its purpose, its pace, the emotion it opens and ends on, its blocking with every event marked once by its id in script order, continuity, incoming transition and the work on parts with its connection changes, evidenced by event id; each beat keeps its own checkpoints; the detached parts are derived by code; release moto-cinematic-3s-v9'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV9Policy = [
                                'film' => ['body_duration_ms' => 45000, 'script_events_max' => 45, 'shot_events_max' => 4, 'shot_people_max' => 2],
                                'script' => ['stationary_requires_support' => true, 'main_states_required' => true, 'client_role' => 'ROLE05'],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V4],
                                'scenes' => ['work_tracking_version' => \App\Video\Moto\MotoWork::LAW_V2, 'staging_version' => \App\Video\Moto\MotoScenes::STAGING_V2],
                                'keyframe_prompt' => ['input_format' => \App\Video\Moto\MotoContract::KEYFRAME_PROMPT_INPUT_V6],
                                'keyframe' => [
                                    'spec_version' => \App\Services\Video\MotoKeyframeSourceService::SPEC_V2,
                                    'framing' => [
                                        'version' => \App\Services\Video\MotoKeyframeFramingService::VERSION,
                                        'master_aspect_ratio' => '16:9',
                                        'delivery_aspect_ratio' => '9:16',
                                        'delivery_size' => '1080x1920',
                                        'master_sizes' => ['openai' => ['3840x2160'], 'gemini' => ['4K']],
                                    ],
                                ],
                                'shots' => ['shot_grouping_policy' => \App\Video\Moto\MotoShotsCheck::GROUPING, 'shot_editing_policy' => \App\Video\Moto\MotoShotsCheck::COVERAGE, 'shot_budget' => ['max' => 15, 'target' => 15]],
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V12],
                                'clip_execution' => [
                                    'version' => \App\Video\Moto\MotoContract::CLIP_EXECUTION,
                                    'content_duration_ms' => \App\Video\Moto\MotoContract::SHOT_MS,
                                    'default_motion_method' => \App\Video\Moto\MotoContract::MOTION_AI_VIDEO,
                                    'default_input_mode' => 'keyframe',
                                    'audio_policy' => [
                                        \App\Video\Moto\MotoContract::MOTION_AI_VIDEO => \App\Video\Moto\MotoContract::AUDIO_ALLOW_SILENT,
                                        \App\Video\Moto\MotoContract::MOTION_DYNAMIC_CROP => \App\Video\Moto\MotoContract::AUDIO_ALLOW_SILENT,
                                    ],
                                    'offers' => [
                                        \App\Video\Moto\MotoContract::MOTION_AI_VIDEO => [
                                            'keyframe' => [
                                                ['model' => 'gemini:gemini-omni-1.2-flash', 'send' => 'first_frame', 'task' => 'image_to_video', 'resolutions' => ['720p', '1080p'], 'max_images' => 1, 'evidence' => ['omni_video_contract_2026_11_10.json']],
                                                ['model' => 'gemini:veo-3.1-lite-generate-preview', 'send' => 'first_frame', 'task' => null, 'resolutions' => ['720p'], 'unavailable_resolutions' => [['resolution' => '1080p', 'reason' => 'Veo 3.1 Lite ở 1080p buộc file 8 giây và repo chưa có lượt đo nào ở 1080p.']], 'max_images' => 1, 'evidence' => ['veo_last_frame_canary_2026_09_15.json', 'veo_video_contract_2026_09_15.json']],
                                                ['model' => 'gemini:veo-3.1-fast-generate-preview', 'unavailable' => 'Chưa có canary nào chạy trên Veo 3.1 Fast; canary ảnh của Veo chỉ chạy trên bản Lite.'],
                                                ['model' => 'gemini:veo-3.1-generate-preview', 'unavailable' => 'Chưa có canary nào chạy trên Veo 3.1; canary ảnh của Veo chỉ chạy trên bản Lite.'],
                                            ],
                                            'references' => [
                                                ['model' => 'gemini:gemini-omni-1.2-flash', 'send' => 'references', 'task' => \App\Video\Moto\MotoContract::REFERENCE_TO_VIDEO, 'resolutions' => ['720p', '1080p'], 'max_images' => 6, 'evidence' => ['omni_video_canary_2026_11_10_100134_v5l9vt.json', 'omni_video_contract_2026_11_10.json']],
                                                ['model' => 'gemini:veo-3.1-lite-generate-preview', 'unavailable' => 'Veo không nhận bộ ảnh tham chiếu như Omni; đường gửi ảnh tham chiếu chỉ đi qua interactions.'],
                                            ],
                                            ...($moto3dEnabled ? [\App\Video\Moto\MotoContract::INPUT_VIDEO_3D => [
                                                ['model' => 'gemini:gemini-omni-1.2-flash', 'send' => 'source_video', 'task' => null, 'resolutions' => ['720p', '1080p'], 'max_images' => 6, 'evidence' => ['omni_video_edit_contract_2026_11_28.json', 'omni_video_contract_2026_11_10.json']],
                                                ['model' => 'gemini:veo-3.1-lite-generate-preview', 'unavailable' => 'Veo không sửa video đã tải lên; Video tham chiếu chuyển động chỉ gửi qua interactions (Omni).'],
                                            ]] : []),
                                        ],
                                        \App\Video\Moto\MotoContract::MOTION_DYNAMIC_CROP => [
                                            'keyframe' => [
                                                ['model' => null, 'send' => 'crop_source', 'processor' => \App\Video\Moto\MotoContract::DYNAMIC_CROP_PROCESSOR, 'resolutions' => ['1080p'], 'max_images' => 1, 'evidence' => []],
                                            ],
                                        ],
                                    ],
                                    'dynamic_crop' => ['processor' => \App\Video\Moto\MotoContract::DYNAMIC_CROP_PROCESSOR, 'width' => 1080, 'height' => 1920, 'fps' => 30, 'frames' => 90, 'sar' => '1:1', 'codec' => 'h264', 'pixel_format' => 'yuv420p', 'duration_tolerance_ms' => 34],
                                ],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V10 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V9,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V3,
                            'phases' => [
                                'phase-2' => ['input_format' => \App\Video\Moto\MotoContract::DNA_INPUT_V3, 'revisions' => [['id' => '480ac737-1368-453c-9048-d4afe36d3e17', 'sha256' => '3aa8398e6fe557a3f4dad13aedf45b4dd0c28e2f6b9b1ffedfce4470137d6f3a']]],
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => '681ba77e-362f-485d-8bdd-a0e184ea3d01', 'sha256' => '4109c68ba7b93052060fd824de16d6d5fec0495f4eb0b1443163bf84f5d8d816']]],
                                'phase-4' => ['input_format' => 'moto-script-input-v6', 'revisions' => [['id' => '666c0b9c-234b-4394-b2de-af7c5ef8f36d', 'sha256' => '6fee1d0ea41681bf0c58d38f10b656a3398bd1cb3685da5074f42a27b66a83cb']]],
                                'phase-7' => ['input_format' => 'moto-shots-input-v14', 'revisions' => [['id' => '0d3de56f-e045-4083-a9c8-1a0317154212', 'sha256' => '2d46f08fb81829c65c2bd22b3efb33f88542e636035912760e8a90931211fceb']]],
                                'phase-9' => ['input_format' => \App\Video\Moto\MotoContract::KEYFRAME_PROMPT_INPUT_V6, 'revisions' => [['id' => 'ec5bbd46-3abf-42ad-bf01-63ae8504e7e7', 'sha256' => 'b902321fee3b6cfc93a65d7ed9711f1256c629d233dca95ef7ff1c69749f96a6']]],
                            ],
                            'actions' => [],
                            'policy' => $motoCinematicV9Policy,
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V11 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V10,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V3,
                            'phases' => [
                                'phase-1' => ['input_format' => \App\Video\Moto\MotoContract::ARTICLE_INPUT, 'revisions' => [['id' => 'f19f5237-dac8-46aa-b0ea-70df8c1b93b7', 'sha256' => '3e2d14bb82729f089a978310dd67a7ceb55dd973e93ec19cdbded9abe9db37b2']]],
                                'phase-2' => ['input_format' => \App\Video\Moto\MotoContract::DNA_INPUT_V3, 'revisions' => [['id' => '85674279-bf65-4102-8f79-31c40ec949a7', 'sha256' => '6ee08f4c527bdcdbe010394b3d7bea1beb87e0893f89271af393ed0da07f3d7a']]],
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => '1e2c6adc-5198-4459-9484-52fb31c31041', 'sha256' => '69f7faad083d5554cc546c6f117efb11965754774588e53f308cfa56e1244d9b']]],
                            ],
                            'actions' => [],
                            'policy' => $motoCinematicV9Policy + [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design']],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V12 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V11,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-3' => ['input_format' => 'moto-design-input-v2', 'revisions' => [['id' => '93e8b8e1-6d76-48c0-bdb2-11fa9df3370f', 'sha256' => '833a426c433bb4befb77131171bc0badb2d1fa4b9287246d10b392cc2dc97a5c']]],
                            ],
                            'actions' => [
                                'spec.design' => [
                                    'phase' => 'phase-3',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['design'],
                                    ],
                                    'outputs' => [
                                        'design' => ['namespace' => 'moto', 'schema' => 'MotoDesign', 'version' => '4.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 3 Output (format moto-design-v4): the finished themed Harley-Davidson custom motorcycle, the motorcycle and each operational limit as objects with named fields and every other value as rows by kind — motorcycle with its ornament, parts with their surfaces, systems, rider interface, connections, features, operational limits, the three fixed participant roles ROLE01–ROLE03, identity rules, source issues and the model sheet with its displayed configuration and eight views; no build state, stage or checkpoint; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v12'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV9Policy + [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design']],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V13 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V12,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-4' => ['input_format' => \App\Video\Moto\MotoContract::SCRIPT_INPUT_V7, 'revisions' => [['id' => 'e8679930-e6c1-423f-a6b9-c7b563cac35b', 'sha256' => 'b5b089a075818a7eaad9a70720bc85d7db898e6d33b2f62738cb8543bb89f909']]],
                            ],
                            'actions' => [
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '4.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v4): one cinematic story of a 20-second custom motorcycle film from the film subject PHP selects of the approved moto-design-v4 — the story with its hero beat and final payoff, exactly three characters by role ROLE01–ROLE03, beats in the acts design, assembly, reveal and ride with their milliseconds (design plus assembly 10000, reveal plus ride 10000), purpose, visual intent, action, result, references, transition, sound and overlay text, and the music brief; mechanical assembly belongs to Three.js; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v13'],
                                    ],
                                ],
                            ],
                            'policy' => array_diff_key($motoCinematicV9Policy, ['film' => true, 'script' => true]) + [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script']],
                                'script' => [
                                    'format' => \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V4,
                                    'film' => ['total_duration_ms' => 20000, 'design_assembly_duration_ms' => 10000, 'reveal_ride_duration_ms' => 10000],
                                    'style_reference' => ['version' => 'moto-style-reference-v1', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v13/style-reference-v1.json', 'sha256' => '44f989887a9979c859b3a5362e094bfc47b04d9463adb236db3829d6717d3ac1'],
                                ],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V14 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V13,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-4-ideas' => ['input_format' => \App\Video\Moto\MotoContract::SCRIPT_IDEAS_INPUT_V1, 'revisions' => [['id' => 'd5fa82c4-706f-4b17-b243-db5cf8b87cbe', 'sha256' => 'fb281d7df95b9329865d54f4da4f2489b81b3e447be54aa2a427ac1ef5312fb2']]],
                                'phase-4' => ['input_format' => \App\Video\Moto\MotoContract::SCRIPT_INPUT_V8, 'revisions' => [['id' => 'f5b83169-c01d-4cfd-b95e-61a3bbb57512', 'sha256' => '4caf480d63de4e9e038ccc33590467d28767590f5fad9418ac61bba649dd6a3d']]],
                            ],
                            'actions' => [
                                'spec.script_ideas' => [
                                    'phase' => 'phase-4-ideas',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['ideas'],
                                    ],
                                    'outputs' => [
                                        'ideas' => ['namespace' => 'moto', 'schema' => 'MotoScriptIdeas', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 ideas Output (format moto-script-ideas-v1): exactly three storytelling directions IDEA01–IDEA03 for the 20-second film of the approved moto-design-v4, each with its title, core idea, the feature and part ids it rests on, opening, design and assembly, reveal, ride, ending, sound direction, difference from the story history and risks; no script, shot list or assembly plan; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v14'],
                                    ],
                                ],
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '4.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v4, MotoScript 4.1.0): one cinematic story of a 20-second custom motorcycle film written from the one idea it chose among the three of the script_ideas run it pins, named in data.story.selected_idea_id — the story with its hero beat and final payoff, exactly three characters by role ROLE01–ROLE03, beats in the acts design, assembly, reveal and ride with their milliseconds (design plus assembly 10000, reveal plus ride 10000), purpose, visual intent, action, result, references, transition, sound and overlay text, and the music brief; mechanical assembly belongs to Three.js; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v14'],
                                    ],
                                ],
                            ],
                            'policy' => array_diff_key($motoCinematicV9Policy, ['film' => true, 'script' => true]) + [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script']],
                                'script' => [
                                    'format' => \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V4,
                                    'film' => ['total_duration_ms' => 20000, 'design_assembly_duration_ms' => 10000, 'reveal_ride_duration_ms' => 10000],
                                    'style_reference' => ['version' => 'moto-style-reference-v1', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v13/style-reference-v1.json', 'sha256' => '44f989887a9979c859b3a5362e094bfc47b04d9463adb236db3829d6717d3ac1'],
                                    'ideas' => ['model' => 'haiku5', 'effort' => null, 'max_tokens' => 128000, 'timeout_seconds' => 300, 'estimate_output_tokens' => 2000],
                                    'writer' => ['model' => 'sonnet55', 'effort' => 'medium', 'max_tokens' => 8192, 'timeout_seconds' => 600, 'estimate_output_tokens' => 5000],
                                    'execution_constraints' => [
                                        'version' => 'moto-execution-constraints-v1',
                                        'assembly' => 'Three.js performs the mechanical assembly of the motorcycle from the approved design. The story states which parts or features the viewer should see come together and the visual result, never the installation steps.',
                                        'limited' => [
                                            'An action outside supported_actions is not a confirmed capability of the production. Do not make it a decisive action of the film, and do not assume that any model can produce it.',
                                            'The motorcycle moves under its own power only with its rider on it.',
                                        ],
                                        'camera' => 'Phase 4 states camera intention in words only: what the view reveals and why. Lens, path, speed and framing values are set by later steps.',
                                        'frame' => 'The film is framed 9:16. The whole motorcycle and every identity detail the story relies on must read clearly in a tall, narrow frame.',
                                    ],
                                    'history' => ['version' => 'moto-story-history-v1', 'scope' => \App\Video\Moto\MotoPipelineRelease::HISTORY_SCOPE_OWNER_WORKFLOW, 'limit' => 5, 'text_max_chars' => 400],
                                ],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V15 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V14,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-4-ideas' => ['input_format' => \App\Video\Moto\MotoContract::SCRIPT_IDEAS_INPUT_V2, 'revisions' => [['id' => '8d4e601e-9eb7-4b2e-a3f5-a21503c013fe', 'sha256' => '6b668dcfeefd7ac6489a8b710a2e8c7679eda42b4af0213416f1b6686f32fa0e']]],
                                'phase-4' => ['input_format' => \App\Video\Moto\MotoContract::SCRIPT_INPUT_V9, 'revisions' => [['id' => 'bd3dfec0-70cc-4778-8665-871337f60a6b', 'sha256' => 'e99722597ad0a8767fdbe0c86c3b44f94cbeffbf82b6d5aab0c0775d58783f8b']]],
                            ],
                            'actions' => [
                                'spec.script_ideas' => [
                                    'phase' => 'phase-4-ideas',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['ideas'],
                                    ],
                                    'outputs' => [
                                        'ideas' => ['namespace' => 'moto', 'schema' => 'MotoScriptIdeas', 'version' => '1.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 ideas Output (format moto-script-ideas-v1): exactly three storytelling directions IDEA01–IDEA03 for a film of no more than 20 seconds from the approved moto-design-v4, each with its title, core idea, the feature and part ids it rests on, opening, design and assembly, reveal, ride, ending, sound direction, difference from the story history and risks; no script, shot list or assembly plan; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v15'],
                                    ],
                                ],
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '4.2.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v4, MotoScript 4.2.0): one cinematic story of a custom motorcycle film of no more than 20000 ms written from the one idea it chose among the three of the script_ideas run it pins, named in data.story.selected_idea_id — the story with its hero beat and final payoff, exactly three characters by role ROLE01–ROLE03, beats in the acts design, assembly, reveal and ride with their milliseconds (design plus assembly half of the actual length, reveal plus ride the other half), purpose, visual intent, action, result, references, transition, sound and overlay text, and the music brief; mechanical assembly belongs to Three.js; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v15'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV15Policy = array_diff_key($motoCinematicV9Policy, ['film' => true, 'script' => true]) + [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script']],
                                'script' => [
                                    'format' => \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V4,
                                    'film' => ['duration_mode' => \App\Video\Moto\MotoPipelineRelease::DURATION_MODE_MAXIMUM, 'max_total_duration_ms' => 20000, 'design_assembly_share_percent' => 50, 'reveal_ride_share_percent' => 50],
                                    'style_reference' => ['version' => 'moto-style-reference-v1', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v13/style-reference-v1.json', 'sha256' => '44f989887a9979c859b3a5362e094bfc47b04d9463adb236db3829d6717d3ac1'],
                                    'ideas' => ['model' => 'haiku5', 'effort' => null, 'max_tokens' => 16000, 'timeout_seconds' => 300, 'estimate_output_tokens' => 6500, 'word_budget' => ['min' => 120, 'max' => 180]],
                                    'writer' => ['model' => 'sonnet55', 'effort' => 'high', 'max_tokens' => 128000, 'timeout_seconds' => 600, 'estimate_output_tokens' => 9000],
                                    'execution_constraints' => [
                                        'version' => 'moto-execution-constraints-v1',
                                        'assembly' => 'Three.js performs the mechanical assembly of the motorcycle from the approved design. The story states which parts or features the viewer should see come together and the visual result, never the installation steps.',
                                        'limited' => [
                                            'An action outside supported_actions is not a confirmed capability of the production. Do not make it a decisive action of the film, and do not assume that any model can produce it.',
                                            'The motorcycle moves under its own power only with its rider on it.',
                                        ],
                                        'camera' => 'Phase 4 states camera intention in words only: what the view reveals and why. Lens, path, speed and framing values are set by later steps.',
                                        'frame' => 'The film is framed 9:16. The whole motorcycle and every identity detail the story relies on must read clearly in a tall, narrow frame.',
                                    ],
                                    'history' => ['version' => 'moto-story-history-v1', 'scope' => \App\Video\Moto\MotoPipelineRelease::HISTORY_SCOPE_OWNER_WORKFLOW, 'limit' => 5, 'text_max_chars' => 400],
                                ],
                            ],
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V19 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V18,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-6' => ['input_format' => \App\Video\Moto\MotoContract::SCENES_INPUT_V10, 'revisions' => [['id' => '9404b108-7d86-49e6-963f-63d11de68d18', 'sha256' => 'f02d7bbb740cddfe854925f152f569fc54b1805b1da95576115427ce17e5a209']]],
                            ],
                            'actions' => [
                                'spec.scenes' => [
                                    'phase' => 'phase-6', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['scenes']],
                                    'outputs' => [
                                        'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '4.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 staging (moto-scenes-v4, MotoScenes 4.0.0) of an approved moto-script-v4 made from the whole design the script pinned (moto-scenes-input-v10): resources, scenes of consecutive beats with their staging, actions with operation and roles of the pinned operation catalog, placements, states, connection changes, incoming transition and assumptions, and conflicts; repeated records are compact string rows with fixed columns; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v19'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV19Policy = array_replace($motoCinematicV15Policy, [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script', 'spec.locations', 'spec.scenes']],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V6],
                                'scenes' => [
                                    'format' => \App\Video\Moto\MotoContract::SCENES_FORMAT_V4,
                                    'operations' => ['version' => '1.0.0', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v18/MotoSceneOperations-1.0.0.json', 'sha256' => '1476f93aa8e3e8380b8c6cb895b8fa872c1729c3dbcbca3aed9d2f43e8b1a596'],
                                    'input_format' => \App\Video\Moto\MotoContract::SCENES_INPUT_V10,
                                ],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V20 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V19,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-7' => ['input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V15, 'revisions' => [['id' => '7ff7b260-ce61-42aa-b6c2-3d8af6c2f9cd', 'sha256' => '5b0475bbc6a295a1d49093cf0eb636687dfe3069f8a362a9c387e291048cc65b']]],
                            ],
                            'actions' => [
                                'spec.shots' => [
                                    'phase' => 'phase-7', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['shots']],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '4.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 shot plan (moto-shots-v4, MotoShots 4.0.0) of an approved film staging handoff (moto-shots-input-v15): shots SCxx_SHyy covering every scene from its start, each with the use spans and action spans it plays, what is in frame, out of frame and must be read, its camera and camera path, composition, first and end frame, the results it shows and its incoming transition, and conflicts; times, frames, action progress, states and dependencies are derived by code; repeated records are compact string rows with fixed columns; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v20'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV20Policy = array_replace($motoCinematicV19Policy, [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script', 'spec.locations', 'spec.scenes', 'spec.shots']],
                                'shots' => [
                                    'format' => \App\Video\Moto\MotoContract::SHOTS_FORMAT_V4,
                                    'input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V15,
                                    'shots_max' => 15,
                                ],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V21 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V20,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-7' => ['input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V16, 'revisions' => [['id' => '310fdff9-93e1-4629-a899-e379ae5e13ad', 'sha256' => '5408cd2ef0515fc2b269223bd2527e354ae662daf50bd41238cae261259c7a21']]],
                            ],
                            'actions' => [
                                'spec.shots' => [
                                    'phase' => 'phase-7', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['shots']],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '5.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 shot plan as the model answers it (moto-shots-v5, MotoShots 5.0.0) of an approved film staging handoff (moto-shots-input-v16): every use and every action scheduled once on the film timeline, and shots SCxx_SHyy each with its end, what is in frame, out of frame and must be read, its opening camera and camera path, composition, first and end frame, the results it shows, its cut and the evidence it cites, and conflicts; every time is absolute film milliseconds; PHP decodes the rows strictly, checks the schedule and converts the answer to the shot structure of moto-shots-v4 for its check and handoff; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v21'],
                                    ],
                                ],
                            ],
                            'policy' => array_replace($motoCinematicV20Policy, [
                                'shots' => [
                                    'format' => \App\Video\Moto\MotoContract::SHOTS_FORMAT_V5,
                                    'input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V16,
                                    'shots_max' => 15,
                                ],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V22 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V21,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-7' => ['input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V17, 'revisions' => [['id' => 'c0bee867-b46e-4593-9aaa-e813f9dfc58b', 'sha256' => '2d269386d139ca59e59d59e3f4ca5cc6c1b7de9b846623a0af25e3927fc3d6b0']]],
                            ],
                            'actions' => [
                                'spec.shots' => [
                                    'phase' => 'phase-7', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['shots']],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '6.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 shot plan as the model answers it (moto-shots-v6, MotoShots 6.0.0) of an approved film staging handoff (moto-shots-input-v17): the schedule of moto-shots-v5 — every use and every action once on the film timeline — and shots SCxx_SHyy each with a typed camera: an opening camera in a stated frame of reference or on a rig, path segments and effects with a technique of the pinned camera catalog (moto-camera-catalog-v1), a direction, a path shape, a look mode, an easing, a join, numeric parameters and references; PHP decodes the answer strictly (moto-shots-compact-codec-v2), checks the schedule and the camera, converts it to moto-shots-canonical-v1 and hands on moto-shots-handoff-v2; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v22'],
                                    ],
                                ],
                            ],
                            'policy' => array_replace($motoCinematicV20Policy, [
                                'shots' => [
                                    'format' => \App\Video\Moto\MotoContract::SHOTS_FORMAT_V6,
                                    'input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V17,
                                    'shots_max' => 15,
                                    'camera_catalog' => ['version' => '1.0.0', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v22/MotoCameraCatalog-1.0.0.json', 'sha256' => '8a71bc43efa9603657e804649bf4c3a55ab9c863543b3e94d908e694a2167f1b'],
                                ],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V24 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V22,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-7' => ['input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V17, 'revisions' => [['id' => '319203b0-7adb-46f4-b282-869657b55269', 'sha256' => '9799afe34659c007a005fc19c89b16e3bf71811ba5d76b23b365682eb378bbd0'], ['id' => '7c67f081-7756-4a2d-9608-5e8160954b68', 'sha256' => '152ab486966623457fe85be8c11725ddd28ea782a4f79c83db21c8f2c5e53b71']]],
                            ],
                            'actions' => [
                                'spec.shots' => [
                                    'phase' => 'phase-7', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['shots']],
                                    'outputs' => [
                                        'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '8.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 shot plan as the model answers it (moto-shots-v8, MotoShots 8.0.0) of an approved film staging handoff (moto-shots-input-v17): the schedule of moto-shots-v5 — every use and every action once on the film timeline — and shots SCxx_SHyy each with a typed camera whose choices are enums of the pinned camera catalog (moto-camera-catalog-v1) and whose other values are string cells in a fixed order: nine for the opening camera; for a path segment its end, framing_ref, look_at_ref, description, one value per param key and the references its technique requires; for an effect its start, end, description, parameters and references. PHP checks the answer by the whole schema, reads the cells back to the typed camera of moto-shots-v6 (moto-shots-compact-codec-v4), checks the schedule and the camera, converts it to moto-shots-canonical-v1 and hands on moto-shots-handoff-v2; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v24'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV24Policy = array_replace($motoCinematicV20Policy, [
                                'shots' => [
                                    'format' => \App\Video\Moto\MotoContract::SHOTS_FORMAT_V8,
                                    'input_format' => \App\Video\Moto\MotoContract::SHOTS_INPUT_V17,
                                    'shots_max' => 15,
                                    'camera_catalog' => ['version' => '1.0.0', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v22/MotoCameraCatalog-1.0.0.json', 'sha256' => '8a71bc43efa9603657e804649bf4c3a55ab9c863543b3e94d908e694a2167f1b'],
                                ],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V25 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V24,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => $motoFilmContinuousPhases = [
                                'phase-11' => ['revisions' => [['id' => '5c0777a0-3a00-4234-b698-5241d0cdf3cf', 'sha256' => 'b2d7c272a0fe474f2f0b7e910b69526de826e8febc09107c26a188b278b9b262']]],
                                'phase-11-edit' => ['revisions' => [['id' => 'e400f283-8414-4495-a7d2-67fc3ac96924', 'sha256' => '8495b0d66164eb20ce79cd6123d8110f6c0bfff418c2fa1e63edf11348c9b413']]],
                            ],
                            'actions' => $motoFilmContinuousActions = [
                                'spec.film' => [
                                    'phase' => 'phase-11', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['film_plan']],
                                    'outputs' => [
                                        'film_plan' => ['namespace' => 'moto', 'schema' => 'MotoFilmPlan', 'version' => '1.2.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 11 plan (format moto-film-plan-v1, MotoFilmPlan 1.2.0): the film PHP compiles from the phase-11 policy of revision 2 (input slot film_policy, MotoFilmPolicy 1.1.0), the approved clips and the cards of the script the shot plan pins, on one frame timeline FFmpeg cuts exactly; a clip may come in continuous, joined straight. No model writes it; release moto-cinematic-3s-v25'],
                                    ],
                                ],
                                'spec.film_edit' => [
                                    'phase' => 'phase-11-edit', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['edit_plan']],
                                    'outputs' => [
                                        'edit_plan' => ['namespace' => 'moto', 'schema' => 'MotoFilmEditPlan', 'version' => '1.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 11 edit plan (format moto-film-edit-plan-v1, MotoFilmEditPlan 1.1.0): what a film is cut for, its segments in order with the take, the interval and the transition of each — continuous among them — the shots it lacks with why, and its sound, colour and text tracks, under the edit policy of phase-11-edit revision 2 (input slot edit_policy, MotoFilmEditPolicy 1.1.0). Code writes the default plan from the approved sources; who wrote and who confirmed it are recorded by the server. No model writes it; release moto-cinematic-3s-v25'],
                                    ],
                                ],
                            ],
                            'policy' => $motoCinematicV24Policy,
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V26 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V25,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-10' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V13, 'revisions' => [['id' => '11c1281c-da19-41ca-be10-76a0d35c5a9f', 'sha256' => '2f97d5e96ec0d886bca12b685b82a716c9e08c0a377cd3090f650f6771bcf2cd'], ['id' => '9d094a52-251f-471b-8197-b971ac8e81c9', 'sha256' => '748327aa01fc3080023651a3ee43216630a6b9e24a02b931593178ad564f3faf'], ...($moto3dEnabled ? [['id' => '614b92f3-f57a-47f9-bcad-97987da85a3f', 'sha256' => '573bdbabd4e4ef37eeb84241538398afcdecd6ed995fd8747efef70b769e09f9'], ['id' => 'd05e9e16-fcf6-451b-8bbd-505561200faf', 'sha256' => 'b9faeebd6a60b843dda31946fe586570e3e6ffdf580684cfc078c5e211b9b393']] : [])]],
                            ],
                            'actions' => [
                                'spec.clips' => [
                                    'phase' => 'phase-10', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['clip_plan']],
                                    'outputs' => [
                                        'clip_plan' => $motoClipPlanV32Output = ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => $moto3dEnabled ? '3.2.0' : '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v3, policy moto-clip-execution-v1, schema 3.2.0 from phase-10 revision 26 once VIDEO_3D_ENABLED is on, 3.0.0 before): the plan of schema 3.1.0, and for the 3D motion reference input sent to MAGI-2 (sand:magi-2, render mode reference_to_video, transport sandGenerations) the reference video it sends — the approved 3D source pinned by render id and hash, motion 0 to the content length, the last frame held to the whole seconds sent and the part the film keeps — with the checks of that video and of the MAGI-2 output; compiled by PHP; release moto-cinematic-3s-v26'],
                                        'clip_prompt' => $motoClipPromptV13Output = ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1, input moto-clip-prompt-input-v13): for one shot, the one English video prompt the model wrote from the approved shot, its scene, events and timeline, and what the clip is sent — its approved keyframe as first frame, the reference images a person chose, or the approved 3D motion reference video with identity images, edited by Omni or sent to MAGI-2 as reference video — with the source ids it relies on and what the sources do not give or where they disagree; release moto-cinematic-3s-v26'],
                                    ],
                                ],
                                'spec.clip_prompt' => [
                                    'phase' => 'phase-10', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['clip_prompt']],
                                    'outputs' => [
                                        'clip_plan' => $motoClipPlanV32Output,
                                        'clip_prompt' => $motoClipPromptV13Output,
                                    ],
                                ],
                            ],
                            'policy' => array_replace($motoCinematicV24Policy, [
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V13],
                                'clip_execution' => array_replace_recursive($motoCinematicV24Policy['clip_execution'], $moto3dEnabled ? ['offers' => [\App\Video\Moto\MotoContract::MOTION_AI_VIDEO => [\App\Video\Moto\MotoContract::INPUT_VIDEO_3D => [
                                    ...$motoCinematicV24Policy['clip_execution']['offers'][\App\Video\Moto\MotoContract::MOTION_AI_VIDEO][\App\Video\Moto\MotoContract::INPUT_VIDEO_3D],
                                    ['model' => 'sand:magi-2', 'send' => 'reference_video', 'task' => \App\Video\Moto\MotoContract::REFERENCE_TO_VIDEO, 'resolutions' => ['1080p'], 'max_images' => 10, 'evidence' => ['sand_magi2_contract_2026_12_12.json']],
                                ]]]] : []),
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V27 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V26,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => $motoReferenceVideoPhases = [
                                'phase-10' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V13, 'revisions' => [['id' => '11c1281c-da19-41ca-be10-76a0d35c5a9f', 'sha256' => '2f97d5e96ec0d886bca12b685b82a716c9e08c0a377cd3090f650f6771bcf2cd'], ['id' => '9d094a52-251f-471b-8197-b971ac8e81c9', 'sha256' => '748327aa01fc3080023651a3ee43216630a6b9e24a02b931593178ad564f3faf'], ...($moto3dEnabled ? [['id' => '614b92f3-f57a-47f9-bcad-97987da85a3f', 'sha256' => '573bdbabd4e4ef37eeb84241538398afcdecd6ed995fd8747efef70b769e09f9'], ['id' => 'd05e9e16-fcf6-451b-8bbd-505561200faf', 'sha256' => 'b9faeebd6a60b843dda31946fe586570e3e6ffdf580684cfc078c5e211b9b393'], ['id' => '3d875757-bb20-4fd9-8e51-5ea2fd4c11f8', 'sha256' => 'f4da0a8fc77ca161345ada79c0fd4550c2b32fe8ccfe85e80d011f3acec674c1']] : [])]],
                            ],
                            'actions' => $motoReferenceVideoActions = [
                                'spec.clips' => [
                                    'phase' => 'phase-10', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['clip_plan']],
                                    'outputs' => [
                                        'clip_plan' => $motoClipPlanV33Output = ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => $moto3dEnabled ? '3.3.0' : '3.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v3, policy moto-clip-execution-v1, schema 3.3.0 from phase-10 revision 27 once VIDEO_3D_ENABLED is on, 3.0.0 before): the plan of schema 3.2.0, and for the 3D motion reference input sent to Omni as a reference video (render mode reference_to_video, transport interactions, adapter omni-reference-video-v1) the approved 3D source itself — pinned by render id and hash, as long as the content, never padded or held — with the checks of that video and the file asked for at the length of the registry; each pair of input and model keeps one way to send; compiled by PHP; release moto-cinematic-3s-v27'],
                                        'clip_prompt' => $motoClipPromptV13ReferenceOutput = ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1, input moto-clip-prompt-input-v13): for one shot, the one English video prompt the model wrote from the approved shot, its scene, events and timeline, and what the clip is sent — its approved keyframe as first frame, the reference images a person chose, or the approved 3D motion reference video with identity images, read as a reference video by Omni as it is or by MAGI-2 prepared to the length generated — with the source ids it relies on and what the sources do not give or where they disagree; release moto-cinematic-3s-v27'],
                                    ],
                                ],
                                'spec.clip_prompt' => [
                                    'phase' => 'phase-10', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['clip_prompt']],
                                    'outputs' => [
                                        'clip_plan' => $motoClipPlanV33Output,
                                        'clip_prompt' => $motoClipPromptV13ReferenceOutput,
                                    ],
                                ],
                            ],
                            'policy' => $motoReferenceVideoPolicy = array_replace($motoCinematicV24Policy, [
                                'clip_prompt' => ['input_format' => \App\Video\Moto\MotoContract::CLIP_PROMPT_INPUT_V13],
                                'clip_execution' => ! $moto3dEnabled ? $motoCinematicV24Policy['clip_execution'] : array_replace($motoCinematicV24Policy['clip_execution'], ['plan_schema' => \App\Video\Moto\MotoContract::CLIP_PLAN_SCHEMA_V33, 'offers' => array_replace($motoCinematicV24Policy['clip_execution']['offers'], [\App\Video\Moto\MotoContract::MOTION_AI_VIDEO => array_replace($motoCinematicV24Policy['clip_execution']['offers'][\App\Video\Moto\MotoContract::MOTION_AI_VIDEO], [\App\Video\Moto\MotoContract::INPUT_VIDEO_3D => [
                                    ['model' => 'gemini:gemini-omni-1.2-flash', 'send' => 'reference_video', 'task' => \App\Video\Moto\MotoContract::REFERENCE_TO_VIDEO, 'resolutions' => ['720p'], 'unavailable_resolutions' => [['resolution' => '1080p', 'reason' => 'Đợt đầu Omni đọc video tham chiếu chỉ mở 720p; 1080p chưa có bằng chứng nên chưa mở.']], 'max_images' => 6, 'evidence' => ['omni_video_contract_2026_11_10.json', 'omni_video_edit_contract_2026_11_28.json']],
                                    ['model' => 'gemini:veo-3.1-lite-generate-preview', 'unavailable' => 'Veo không nhận video đã tải lên; Video tham chiếu chuyển động chỉ gửi qua interactions (Omni) hoặc MAGI-2.'],
                                    ['model' => 'sand:magi-2', 'send' => 'reference_video', 'task' => \App\Video\Moto\MotoContract::REFERENCE_TO_VIDEO, 'resolutions' => ['1080p'], 'max_images' => 10, 'evidence' => ['sand_magi2_contract_2026_12_12.json']],
                                ]])])]),
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V18 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V17,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-6' => ['input_format' => \App\Video\Moto\MotoContract::SCENES_INPUT_V9, 'revisions' => [['id' => '704e3f11-99e4-419a-aed4-21f66ce4cfc2', 'sha256' => '9d9c3e19bc50799a1fabcfd61f0dd781f465cc26d1cc337aa74b7690fe69294f']]],
                            ],
                            'actions' => [
                                'spec.scenes' => [
                                    'phase' => 'phase-6', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['scenes']],
                                    'outputs' => [
                                        'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '4.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 staging (moto-scenes-v4, MotoScenes 4.0.0) of an approved moto-script-v4: resources, scenes of consecutive beats with their staging, actions with operation and roles of the pinned operation catalog, placements, states, connection changes, incoming transition and assumptions, and conflicts; repeated records are compact string rows with fixed columns; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v18'],
                                    ],
                                ],
                            ],
                            'policy' => array_replace($motoCinematicV15Policy, [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script', 'spec.locations', 'spec.scenes']],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V6],
                                'scenes' => [
                                    'format' => \App\Video\Moto\MotoContract::SCENES_FORMAT_V4,
                                    'operations' => ['version' => '1.0.0', 'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v18/MotoSceneOperations-1.0.0.json', 'sha256' => '1476f93aa8e3e8380b8c6cb895b8fa872c1729c3dbcbca3aed9d2f43e8b1a596'],
                                ],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V17 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V16,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-5' => ['input_format' => \App\Video\Moto\MotoContract::LOCATIONS_INPUT_V6, 'revisions' => [['id' => '8631ed0c-eb84-4866-9a7f-b5a9b7fbe091', 'sha256' => '0ad33e8e9a6d3f9c03177e01806354dc7315ea94e0faff7bd535b40cc7892956']]],
                            ],
                            'actions' => [
                                'spec.locations' => [
                                    'phase' => 'phase-5', 'instructions' => [], 'executor' => 'none', 'model_profile' => null, 'contract_version' => '1',
                                    'stages' => ['draft' => ['locations']],
                                    'outputs' => [
                                        'locations' => ['namespace' => 'moto', 'schema' => 'MotoLocations', 'version' => '6.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 5 compact records (moto-locations-v6): all fields of the locations, zones, objects, background views, uses, continuity and unplated portions of 5.0.0; repeated records use fixed string cells with columns documented in the one API and stored schema. No design input, no information omitted, no automatic repair. Release moto-cinematic-3s-v17.'],
                                    ],
                                ],
                            ],
                            'policy' => array_replace($motoCinematicV15Policy, [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script', 'spec.locations']],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V6],
                            ]),
                        ],

                        \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V16 => [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CINEMATIC_V15,
                            'design_format' => \App\Video\Moto\MotoContract::DESIGN_FORMAT_V4,
                            'phases' => [
                                'phase-5' => ['input_format' => \App\Video\Moto\MotoContract::LOCATIONS_INPUT_V6, 'revisions' => [['id' => '700769ea-c72f-4df0-9b3b-323441c0bf12', 'sha256' => '0dc0a2388f27ea27454e69e1411b5ea3657c2cd9f72ca13964d38a7379b0b6b2']]],
                            ],
                            'actions' => [
                                'spec.locations' => [
                                    'phase' => 'phase-5',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => null,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['locations'],
                                    ],
                                    'outputs' => [
                                        'locations' => ['namespace' => 'moto', 'schema' => 'MotoLocations', 'version' => '5.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 5 Output (format moto-locations-v5, MotoLocations 5.0.0): the physical locations LOCxx of an approved moto-script-v4, each with its zones Zxx and the one design of its set — architecture, objects in their base state and identity rules — and the empty background views BGxx, each one static view of a location mapping the beat portions it serves (beat, part, sequence, zone), with its composition, camera in words, time of day, lighting, weather, atmosphere, ground, visible objects, the changes of its objects from their base state and what to avoid; the continuity of connected views with what may change, and the beat portions no view serves; no dimension, quote or assembly state of the motorcycle; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v16'],
                                    ],
                                ],
                            ],
                            'policy' => array_replace($motoCinematicV15Policy, [
                                'structured_output' => ['actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script', 'spec.locations']],
                                'locations' => ['format' => \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V5],
                            ]),
                        ],

                        // Release of new projects since 2026-12-09: the published DB set, pinned by id and content hash for all 17 phases; actions and policy written out in full, no `extends`.
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB => $motoCurrentDbRelease = [
                            'design_format' => 'moto-design-v4',
                            'phases' => [
                                'phase-1' => [
                                    'input_format' => 'phase1-article-v1',
                                    'revisions' => [
                                        [
                                            'id' => 'f19f5237-dac8-46aa-b0ea-70df8c1b93b7',
                                            'sha256' => '3e2d14bb82729f089a978310dd67a7ceb55dd973e93ec19cdbded9abe9db37b2',
                                        ],
                                    ],
                                ],
                                'phase-2' => [
                                    'input_format' => 'moto-dna-input-v3',
                                    'revisions' => [
                                        [
                                            'id' => '85674279-bf65-4102-8f79-31c40ec949a7',
                                            'sha256' => '6ee08f4c527bdcdbe010394b3d7bea1beb87e0893f89271af393ed0da07f3d7a',
                                        ],
                                    ],
                                ],
                                'phase-3' => [
                                    'input_format' => 'moto-design-input-v2',
                                    'revisions' => [
                                        [
                                            'id' => '93e8b8e1-6d76-48c0-bdb2-11fa9df3370f',
                                            'sha256' => '833a426c433bb4befb77131171bc0badb2d1fa4b9287246d10b392cc2dc97a5c',
                                        ],
                                    ],
                                ],
                                'phase-4-ideas' => [
                                    'input_format' => 'moto-script-ideas-input-v2',
                                    'revisions' => [
                                        [
                                            'id' => '8d4e601e-9eb7-4b2e-a3f5-a21503c013fe',
                                            'sha256' => '6b668dcfeefd7ac6489a8b710a2e8c7679eda42b4af0213416f1b6686f32fa0e',
                                        ],
                                    ],
                                ],
                                'phase-4' => [
                                    'input_format' => 'moto-script-input-v9',
                                    'revisions' => [
                                        [
                                            'id' => 'bd3dfec0-70cc-4778-8665-871337f60a6b',
                                            'sha256' => 'e99722597ad0a8767fdbe0c86c3b44f94cbeffbf82b6d5aab0c0775d58783f8b',
                                        ],
                                    ],
                                ],
                                'phase-5' => [
                                    'input_format' => 'moto-locations-input-v6',
                                    'revisions' => [
                                        [
                                            'id' => '8631ed0c-eb84-4866-9a7f-b5a9b7fbe091',
                                            'sha256' => '0ad33e8e9a6d3f9c03177e01806354dc7315ea94e0faff7bd535b40cc7892956',
                                        ],
                                    ],
                                ],
                                'phase-6' => [
                                    'input_format' => 'moto-scenes-input-v10',
                                    'revisions' => [
                                        [
                                            'id' => '9404b108-7d86-49e6-963f-63d11de68d18',
                                            'sha256' => 'f02d7bbb740cddfe854925f152f569fc54b1805b1da95576115427ce17e5a209',
                                        ],
                                    ],
                                ],
                                'phase-7' => [
                                    'input_format' => 'moto-shots-input-v17',
                                    'revisions' => [
                                        [
                                            'id' => '7c67f081-7756-4a2d-9608-5e8160954b68',
                                            'sha256' => '152ab486966623457fe85be8c11725ddd28ea782a4f79c83db21c8f2c5e53b71',
                                        ],
                                    ],
                                ],
                                'phase-8' => [
                                    'revisions' => [
                                        [
                                            'id' => 'fd5cc579-5bc1-41c1-ba6a-0c8b506f632d',
                                            'sha256' => 'a0f99a01960852cd5061f707b632a024d8ae5f513c91440caf48ea94c7a4cc3b',
                                        ],
                                    ],
                                ],
                                'phase-9' => [
                                    'input_format' => 'moto-keyframe-prompt-input-v6',
                                    'revisions' => [
                                        [
                                            'id' => 'ec5bbd46-3abf-42ad-bf01-63ae8504e7e7',
                                            'sha256' => 'b902321fee3b6cfc93a65d7ed9711f1256c629d233dca95ef7ff1c69749f96a6',
                                        ],
                                    ],
                                ],
                                'phase-10' => [
                                    'input_format' => 'moto-clip-prompt-input-v12',
                                    'revisions' => [
                                        [
                                            'id' => '614b92f3-f57a-47f9-bcad-97987da85a3f',
                                            'sha256' => '573bdbabd4e4ef37eeb84241538398afcdecd6ed995fd8747efef70b769e09f9',
                                        ],
                                    ],
                                ],
                                'phase-11' => [
                                    'revisions' => [
                                        [
                                            'id' => 'c7f0db6c-0304-4eb1-aba4-ba092b2cd5bc',
                                            'sha256' => '4750a1200e2c3ffc3535d0c5aeb042988c020a9d2cec955a032a57b7ad58d24a',
                                        ],
                                    ],
                                ],
                                'phase-11-edit' => [
                                    'revisions' => [
                                        [
                                            'id' => 'cfaefec5-5df6-4613-a9d9-9603886507a2',
                                            'sha256' => '9e9984cc7cd0f8b5c22922d3903e1fb60f91ee342e6a1fc77ac2679ab681926d',
                                        ],
                                    ],
                                ],
                                'phase-11-qc' => [
                                    'revisions' => [
                                        [
                                            'id' => '1ea30f37-a0ad-4f12-937d-2f5b053bea5b',
                                            'sha256' => 'f6a66d85eaa262896ca2ea3f476fb4a6a3bb2a4b0bceda9a302628c6419970e2',
                                        ],
                                    ],
                                ],
                                'phase-12' => [
                                    'revisions' => [
                                        [
                                            'id' => '0ce7becd-de4d-4c71-afd5-9f44f0459c26',
                                            'sha256' => 'c370d2a2774fc3e3e60da0de00df67fa57ce333774998e046bc9aff089f23776',
                                        ],
                                    ],
                                ],
                                'phase-12-review' => [
                                    'revisions' => [
                                        [
                                            'id' => '37f7900b-7a97-4770-b97a-47d9b4f58d06',
                                            'sha256' => '4686b3da5fc533545f82ff25f1cb2b3336ea2ff1da68592636d0de71ddd8afa5',
                                        ],
                                    ],
                                ],
                                'phase-12-platforms' => [
                                    'revisions' => [
                                        [
                                            'id' => '304b261f-85cd-48bd-a1c4-1c19daeecb0f',
                                            'sha256' => 'de1bb0a976d96c7a9a19d20f49871f16041cec56178d4275a963c3819a641938',
                                        ],
                                    ],
                                ],
                            ],
                            'actions' => [
                                'spec.dna' => [
                                    'phase' => 'phase-2',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'outputs' => [
                                        'dna' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoDna',
                                            'version' => '2.0.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 2 Output (format moto-dna-v2): the resolved brief, theme, emotion, visual identity, departures, kept base features, 1-3 signature features, silhouette, must-avoid list and hero moment of a themed custom; release moto-cinematic-3s-v1',
                                        ],
                                    ],
                                ],
                                'spec.design' => [
                                    'phase' => 'phase-3',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['design'],
                                    ],
                                    'outputs' => [
                                        'design' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoDesign',
                                            'version' => '4.1.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 3 Output (format moto-design-v4): the finished themed Harley-Davidson custom motorcycle, the motorcycle and each operational limit as objects with named fields and every other value as rows by kind — motorcycle with its ornament, parts with their surfaces, systems, rider interface, connections, features, operational limits, the three fixed participant roles ROLE01–ROLE03, identity rules, source issues and the model sheet with its displayed configuration and eight views; no build state, stage or checkpoint; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v12',
                                        ],
                                    ],
                                ],
                                'spec.script' => [
                                    'phase' => 'phase-4',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['script'],
                                    ],
                                    'outputs' => [
                                        'script' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoScript',
                                            'version' => '4.2.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 4 Output (format moto-script-v4, MotoScript 4.2.0): one cinematic story of a custom motorcycle film of no more than 20000 ms written from the one idea it chose among the three of the script_ideas run it pins, named in data.story.selected_idea_id — the story with its hero beat and final payoff, exactly three characters by role ROLE01–ROLE03, beats in the acts design, assembly, reveal and ride with their milliseconds (design plus assembly half of the actual length, reveal plus ride the other half), purpose, visual intent, action, result, references, transition, sound and overlay text, and the music brief; mechanical assembly belongs to Three.js; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v15',
                                        ],
                                    ],
                                ],
                                'spec.locations' => [
                                    'phase' => 'phase-5',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['locations'],
                                    ],
                                    'outputs' => [
                                        'locations' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoLocations',
                                            'version' => '6.0.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 5 compact records (moto-locations-v6): all fields of the locations, zones, objects, background views, uses, continuity and unplated portions of 5.0.0; repeated records use fixed string cells with columns documented in the one API and stored schema. No design input, no information omitted, no automatic repair. Release moto-cinematic-3s-v17.',
                                        ],
                                    ],
                                ],
                                'spec.scenes' => [
                                    'phase' => 'phase-6',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['scenes'],
                                    ],
                                    'outputs' => [
                                        'scenes' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoScenes',
                                            'version' => '4.0.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 6 staging (moto-scenes-v4, MotoScenes 4.0.0) of an approved moto-script-v4 made from the whole design the script pinned (moto-scenes-input-v10): resources, scenes of consecutive beats with their staging, actions with operation and roles of the pinned operation catalog, placements, states, connection changes, incoming transition and assumptions, and conflicts; repeated records are compact string rows with fixed columns; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v19',
                                        ],
                                    ],
                                ],
                                'spec.shots' => [
                                    'phase' => 'phase-7',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['shots'],
                                    ],
                                    'outputs' => [
                                        'shots' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoShots',
                                            'version' => '8.0.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 7 shot plan as the model answers it (moto-shots-v8, MotoShots 8.0.0) of an approved film staging handoff (moto-shots-input-v17): the schedule of moto-shots-v5 — every use and every action once on the film timeline — and shots SCxx_SHyy each with a typed camera whose choices are enums of the pinned camera catalog (moto-camera-catalog-v1) and whose other values are string cells in a fixed order: nine for the opening camera; for a path segment its end, framing_ref, look_at_ref, description, one value per param key and the references its technique requires; for an effect its start, end, description, parameters and references. PHP checks the answer by the whole schema, reads the cells back to the typed camera of moto-shots-v6 (moto-shots-compact-codec-v4), checks the schedule and the camera, converts it to moto-shots-canonical-v1 and hands on moto-shots-handoff-v2; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v24',
                                        ],
                                    ],
                                ],
                                'spec.clips' => [
                                    'phase' => 'phase-10',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['clip_plan'],
                                    ],
                                    'outputs' => [
                                        'clip_plan' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoClipPlan',
                                            'version' => '3.1.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 10 plan (format moto-clip-plan-v3, policy moto-clip-execution-v1, schema 3.1.0 from phase-10 revision 25 once VIDEO_3D_ENABLED is on, 3.0.0 before): for every approved shot how its clip is moved (AI video or dynamic crop), what it opens from (its approved keyframe set, reference images, or the approved 3D motion reference video edited with identity images — input video_3d, its source_video pinned), the model or processor, the length of the file and the part the film keeps, the images as sent with their role, the crop path, the audio and media policies (with the checks of the source video) and why it cannot be sent; compiled by PHP; release moto-cinematic-3s-v9',
                                        ],
                                        'clip_prompt' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoClipPrompt',
                                            'version' => '1.0.1',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot, its scene, events and timeline, and the images the clip is sent — its approved keyframe as first frame or the reference images a person chose — with the source ids it relies on and what the sources do not give or where they disagree; release moto-cinematic-3s-v9',
                                        ],
                                    ],
                                ],
                                'spec.clip_prompt' => [
                                    'phase' => 'phase-10',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['clip_prompt'],
                                    ],
                                    'outputs' => [
                                        'clip_plan' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoClipPlan',
                                            'version' => '3.1.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 10 plan (format moto-clip-plan-v3, policy moto-clip-execution-v1, schema 3.1.0 from phase-10 revision 25 once VIDEO_3D_ENABLED is on, 3.0.0 before): for every approved shot how its clip is moved (AI video or dynamic crop), what it opens from (its approved keyframe set, reference images, or the approved 3D motion reference video edited with identity images — input video_3d, its source_video pinned), the model or processor, the length of the file and the part the film keeps, the images as sent with their role, the crop path, the audio and media policies (with the checks of the source video) and why it cannot be sent; compiled by PHP; release moto-cinematic-3s-v9',
                                        ],
                                        'clip_prompt' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoClipPrompt',
                                            'version' => '1.0.1',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot, its scene, events and timeline, and the images the clip is sent — its approved keyframe as first frame or the reference images a person chose — with the source ids it relies on and what the sources do not give or where they disagree; release moto-cinematic-3s-v9',
                                        ],
                                    ],
                                ],
                                'spec.film_edit' => [
                                    'phase' => 'phase-11-edit',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['edit_plan'],
                                    ],
                                    'outputs' => [
                                        'edit_plan' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoFilmEditPlan',
                                            'version' => '1.0.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 11 edit plan (format moto-film-edit-plan-v1): what a film is cut for, its segments in order with the take, the interval and the transition of each, the shots it lacks with why, and its sound, colour and text tracks, under the edit policy of phase-11-edit (input slot edit_policy, MotoFilmEditPolicy 1.0.0). Code writes the default plan from the approved shot plan, the approved Phase 10 clips and the cards of the pinned script; who wrote and who confirmed it are recorded by the server. No model writes it under this revision.',
                                        ],
                                    ],
                                ],
                                'spec.film_qc' => [
                                    'phase' => 'phase-11-qc',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['qc_report'],
                                    ],
                                    'outputs' => [
                                        'qc_report' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoFilmQCReport',
                                            'version' => '1.0.0',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 11 QC report (format moto-film-qc-report-v1): for one cut film, by the hash of its file and of its plans, the technical result code measured on the file, the content review of a person, what was not checked and every finding with what became of it, under the QC policy of phase-11-qc (input slot qc_policy, MotoFilmQCPolicy 1.0.0). Code puts it together; who reviewed and who settled a finding are recorded by the server. No model writes it under this revision.',
                                        ],
                                    ],
                                ],
                                'spec.script_ideas' => [
                                    'phase' => 'phase-4-ideas',
                                    'instructions' => [],
                                    'executor' => 'none',
                                    'model_profile' => NULL,
                                    'contract_version' => '1',
                                    'stages' => [
                                        'draft' => ['ideas'],
                                    ],
                                    'outputs' => [
                                        'ideas' => [
                                            'namespace' => 'moto',
                                            'schema' => 'MotoScriptIdeas',
                                            'version' => '1.0.1',
                                            'pointer' => '',
                                            'mode' => 'whole',
                                            'required' => true,
                                            'source' => 'Moto Phase 4 ideas Output (format moto-script-ideas-v1): exactly three storytelling directions IDEA01–IDEA03 for a film of no more than 20 seconds from the approved moto-design-v4, each with its title, core idea, the feature and part ids it rests on, opening, design and assembly, reveal, ride, ending, sound direction, difference from the story history and risks; no script, shot list or assembly plan; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-cinematic-3s-v15',
                                        ],
                                    ],
                                ],
                            ],
                            'policy' => [
                                'locations' => [
                                    'format' => 'moto-locations-v6',
                                ],
                                'scenes' => [
                                    'format' => 'moto-scenes-v4',
                                    'operations' => [
                                        'version' => '1.0.0',
                                        'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v18/MotoSceneOperations-1.0.0.json',
                                        'sha256' => '1476f93aa8e3e8380b8c6cb895b8fa872c1729c3dbcbca3aed9d2f43e8b1a596',
                                    ],
                                    'input_format' => 'moto-scenes-input-v10',
                                ],
                                'keyframe_prompt' => [
                                    'input_format' => 'moto-keyframe-prompt-input-v6',
                                ],
                                'keyframe' => [
                                    'spec_version' => 'moto-keyframe-v2',
                                    'framing' => [
                                        'version' => 'moto-keyframe-framing-v1',
                                        'master_aspect_ratio' => '16:9',
                                        'delivery_aspect_ratio' => '9:16',
                                        'delivery_size' => '1080x1920',
                                        'master_sizes' => [
                                            'openai' => ['3840x2160'],
                                            'gemini' => ['4K'],
                                        ],
                                    ],
                                ],
                                'shots' => [
                                    'format' => 'moto-shots-v8',
                                    'input_format' => 'moto-shots-input-v17',
                                    'shots_max' => 15,
                                    'camera_catalog' => [
                                        'version' => '1.0.0',
                                        'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v22/MotoCameraCatalog-1.0.0.json',
                                        'sha256' => '8a71bc43efa9603657e804649bf4c3a55ab9c863543b3e94d908e694a2167f1b',
                                    ],
                                ],
                                'clip_prompt' => [
                                    'input_format' => 'moto-clip-prompt-input-v12',
                                ],
                                'clip_execution' => [
                                    'version' => 'moto-clip-execution-v1',
                                    'content_duration_ms' => 3000,
                                    'default_motion_method' => 'ai_video',
                                    'default_input_mode' => 'keyframe',
                                    'audio_policy' => [
                                        'ai_video' => 'allow_silent',
                                        'dynamic_crop' => 'allow_silent',
                                    ],
                                    'offers' => [
                                        'ai_video' => [
                                            'keyframe' => [
                                                [
                                                    'model' => 'gemini:gemini-omni-1.2-flash',
                                                    'send' => 'first_frame',
                                                    'task' => 'image_to_video',
                                                    'resolutions' => ['720p', '1080p'],
                                                    'max_images' => 1,
                                                    'evidence' => ['omni_video_contract_2026_11_10.json'],
                                                ],
                                                [
                                                    'model' => 'gemini:veo-3.1-lite-generate-preview',
                                                    'send' => 'first_frame',
                                                    'task' => NULL,
                                                    'resolutions' => ['720p'],
                                                    'unavailable_resolutions' => [
                                                        [
                                                            'resolution' => '1080p',
                                                            'reason' => 'Veo 3.1 Lite ở 1080p buộc file 8 giây và repo chưa có lượt đo nào ở 1080p.',
                                                        ],
                                                    ],
                                                    'max_images' => 1,
                                                    'evidence' => ['veo_last_frame_canary_2026_09_15.json', 'veo_video_contract_2026_09_15.json'],
                                                ],
                                                [
                                                    'model' => 'gemini:veo-3.1-fast-generate-preview',
                                                    'unavailable' => 'Chưa có canary nào chạy trên Veo 3.1 Fast; canary ảnh của Veo chỉ chạy trên bản Lite.',
                                                ],
                                                [
                                                    'model' => 'gemini:veo-3.1-generate-preview',
                                                    'unavailable' => 'Chưa có canary nào chạy trên Veo 3.1; canary ảnh của Veo chỉ chạy trên bản Lite.',
                                                ],
                                            ],
                                            'references' => [
                                                [
                                                    'model' => 'gemini:gemini-omni-1.2-flash',
                                                    'send' => 'references',
                                                    'task' => 'reference_to_video',
                                                    'resolutions' => ['720p', '1080p'],
                                                    'max_images' => 6,
                                                    'evidence' => ['omni_video_canary_2026_11_10_100134_v5l9vt.json', 'omni_video_contract_2026_11_10.json'],
                                                ],
                                                [
                                                    'model' => 'gemini:veo-3.1-lite-generate-preview',
                                                    'unavailable' => 'Veo không nhận bộ ảnh tham chiếu như Omni; đường gửi ảnh tham chiếu chỉ đi qua interactions.',
                                                ],
                                            ],
                                            'video_3d' => [
                                                [
                                                    'model' => 'gemini:gemini-omni-1.2-flash',
                                                    'send' => 'source_video',
                                                    'task' => NULL,
                                                    'resolutions' => ['720p', '1080p'],
                                                    'max_images' => 6,
                                                    'evidence' => ['omni_video_edit_contract_2026_11_28.json', 'omni_video_contract_2026_11_10.json'],
                                                ],
                                                [
                                                    'model' => 'gemini:veo-3.1-lite-generate-preview',
                                                    'unavailable' => 'Veo không sửa video đã tải lên; Video tham chiếu chuyển động chỉ gửi qua interactions (Omni).',
                                                ],
                                            ],
                                        ],
                                        'dynamic_crop' => [
                                            'keyframe' => [
                                                [
                                                    'model' => NULL,
                                                    'send' => 'crop_source',
                                                    'processor' => 'moto-dynamic-crop-v1',
                                                    'resolutions' => ['1080p'],
                                                    'max_images' => 1,
                                                    'evidence' => [],
                                                ],
                                            ],
                                        ],
                                    ],
                                    'dynamic_crop' => [
                                        'processor' => 'moto-dynamic-crop-v1',
                                        'width' => 1080,
                                        'height' => 1920,
                                        'fps' => 30,
                                        'frames' => 90,
                                        'sar' => '1:1',
                                        'codec' => 'h264',
                                        'pixel_format' => 'yuv420p',
                                        'duration_tolerance_ms' => 34,
                                    ],
                                ],
                                'structured_output' => [
                                    'actions' => ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script', 'spec.locations', 'spec.scenes', 'spec.shots'],
                                ],
                                'script' => [
                                    'format' => 'moto-script-v4',
                                    'film' => [
                                        'duration_mode' => 'maximum',
                                        'max_total_duration_ms' => 20000,
                                        'design_assembly_share_percent' => 50,
                                        'reveal_ride_share_percent' => 50,
                                    ],
                                    'style_reference' => [
                                        'version' => 'moto-style-reference-v1',
                                        'file' => 'resources/ai/moto/releases/moto-cinematic-3s-v13/style-reference-v1.json',
                                        'sha256' => '44f989887a9979c859b3a5362e094bfc47b04d9463adb236db3829d6717d3ac1',
                                    ],
                                    'ideas' => [
                                        'model' => 'haiku5',
                                        'effort' => NULL,
                                        'max_tokens' => 16000,
                                        'timeout_seconds' => 300,
                                        'estimate_output_tokens' => 6500,
                                        'word_budget' => [
                                            'min' => 120,
                                            'max' => 180,
                                        ],
                                    ],
                                    'writer' => [
                                        'model' => 'sonnet55',
                                        'effort' => 'high',
                                        'max_tokens' => 128000,
                                        'timeout_seconds' => 600,
                                        'estimate_output_tokens' => 9000,
                                    ],
                                    'execution_constraints' => [
                                        'version' => 'moto-execution-constraints-v1',
                                        'assembly' => 'Three.js performs the mechanical assembly of the motorcycle from the approved design. The story states which parts or features the viewer should see come together and the visual result, never the installation steps.',
                                        'limited' => ['An action outside supported_actions is not a confirmed capability of the production. Do not make it a decisive action of the film, and do not assume that any model can produce it.', 'The motorcycle moves under its own power only with its rider on it.'],
                                        'camera' => 'Phase 4 states camera intention in words only: what the view reveals and why. Lens, path, speed and framing values are set by later steps.',
                                        'frame' => 'The film is framed 9:16. The whole motorcycle and every identity detail the story relies on must read clearly in a tall, narrow frame.',
                                    ],
                                    'history' => [
                                        'version' => 'moto-story-history-v1',
                                        'scope' => 'owner_workflow',
                                        'limit' => 5,
                                        'text_max_chars' => 400,
                                    ],
                                ],
                            ],
                        ],

                        // Release of the muscular cruiser direction (2026-12-10): the baseline CURRENT_DB above reused as it is — design_format, every
                        // action and the whole policy — with only phase-2 (revision 8) and phase-3 (revision 23) pinned anew by id and content hash;
                        // extends names the release a project moves from (video:moto-release --restart-dna). No prompt of an unchanged phase is copied.
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_CRUISER => $motoCruiserRelease = array_replace($motoCurrentDbRelease, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB,
                            'phases' => array_replace($motoCurrentDbRelease['phases'], [
                                'phase-2' => [
                                    'input_format' => 'moto-dna-input-v3',
                                    'revisions' => [
                                        [
                                            'id' => 'b4817178-5006-49cd-8366-9eaaf59ed919',
                                            'sha256' => 'b348f362461bde087d4c8240ee8a6388e10c248e36ece9687887ffda2fadaec0',
                                        ],
                                    ],
                                ],
                                'phase-3' => [
                                    'input_format' => 'moto-design-input-v2',
                                    'revisions' => [
                                        [
                                            'id' => 'bdfd3227-dc6a-49f6-ab2a-db43dc909ee8',
                                            'sha256' => '7ce5251e33a09ebc3a0d4c02c9563c0990c2d5e6e42a1435ea0401b8f27c8054',
                                        ],
                                    ],
                                ],
                            ]),
                        ]),

                        // Release of the story world (2026-12-10): the cruiser release above reused as it is, with phase-4-ideas (revision 3,
                        // MotoScriptIdeas 1.1.0), phase-4 (revision 24, MotoScript 4.3.0) and phase-5 (revision 11, MotoLocations 6.0.1) pinned anew,
                        // the three actions naming those schemas, and the policy of script and locations extended: the story context copied from the
                        // pinned design and its DNA, the location history (owner and workflow), a word budget counting the world of an idea, and the
                        // Phase 5 input and planner that read story.world and compose the prompts in the new composer. Phases 1–3 and 6–12, their
                        // actions and every other policy stay those of the cruiser release; a project moves to it through video:moto-release --restart-story.
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD => $motoStoryWorldRelease = array_replace($motoCruiserRelease, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_CRUISER,
                            'phases' => array_replace($motoCruiserRelease['phases'], [
                                'phase-4-ideas' => [
                                    'input_format' => 'moto-script-ideas-input-v3',
                                    'revisions' => [
                                        [
                                            'id' => '11515349-a828-48a5-add9-e976b3dfe9b3',
                                            'sha256' => 'ca06b2a43b5c8cc86e42ff87cf7e1a546aed780a7120c7928e37a39566ea3be0',
                                        ],
                                    ],
                                ],
                                'phase-4' => [
                                    'input_format' => 'moto-script-input-v10',
                                    'revisions' => [
                                        [
                                            'id' => '8879c71f-089b-4ae9-877c-e3a32d9d111c',
                                            'sha256' => '7503ae6f036dd029ee706a48d8fe5689bb3a8ab45aa8c091d10e7305295e7ba2',
                                        ],
                                    ],
                                ],
                                'phase-5' => [
                                    'input_format' => 'moto-locations-input-v7',
                                    'revisions' => [
                                        [
                                            'id' => '2132e4b9-3ad5-41f2-b5db-bcfeed773f20',
                                            'sha256' => '485f64d873a2ac4ca0530438ab73d5440e2ee40eed06f290d45cd8e220e8d265',
                                        ],
                                    ],
                                ],
                            ]),
                            'actions' => array_replace($motoCruiserRelease['actions'], [
                                'spec.script_ideas' => array_replace_recursive($motoCruiserRelease['actions']['spec.script_ideas'], [
                                    'outputs' => [
                                        'ideas' => [
                                            'version' => '1.1.0',
                                            'source' => 'Moto Phase 4 ideas Output (format moto-script-ideas-v1, MotoScriptIdeas 1.1.0): exactly three storytelling directions IDEA01–IDEA03 for a film of no more than 20 seconds from the approved moto-design-v4 and the story context of its design and DNA, each with its title, core idea, the feature and part ids it rests on, opening, design and assembly, reveal, ride, ending, the world it proposes (design, assembly, reveal and ride places and how they support the theme), sound direction, difference from the story history and risks; no script, shot list or assembly plan; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-current-db-20261210-story-world-v1',
                                        ],
                                    ],
                                ]),
                                'spec.script' => array_replace_recursive($motoCruiserRelease['actions']['spec.script'], [
                                    'outputs' => [
                                        'script' => [
                                            'version' => '4.3.0',
                                            'source' => 'Moto Phase 4 Output (format moto-script-v4, MotoScript 4.3.0): one cinematic story of a custom motorcycle film of no more than 20000 ms written from the one idea it chose among the three of the script_ideas run it pins, named in data.story.selected_idea_id — the story with its hero beat, final payoff and final environment (data.story.world, the five fields of the world of an idea, which Phase 5 reads), exactly three characters by role ROLE01–ROLE03, beats in the acts design, assembly, reveal and ride with their milliseconds (design plus assembly half of the actual length, reveal plus ride the other half), purpose, visual intent, action, result, references, transition, sound and overlay text, and the music brief; mechanical assembly belongs to Three.js; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-current-db-20261210-story-world-v1',
                                        ],
                                    ],
                                ]),
                                'spec.locations' => array_replace_recursive($motoCruiserRelease['actions']['spec.locations'], [
                                    'outputs' => [
                                        'locations' => [
                                            'version' => '6.0.1',
                                            'source' => 'Moto Phase 5 compact records (moto-locations-v6, MotoLocations 6.0.1): the structure of 6.0.0 key by key and column by column, with descriptions that give every field one kind of information; made from the story, its world and the beats of the approved script and the location history the script pinned (moto-locations-input-v7). No design input, no information omitted, no automatic repair. Release moto-current-db-20261210-story-world-v1.',
                                        ],
                                    ],
                                ]),
                            ]),
                            'policy' => array_replace($motoCruiserRelease['policy'], [
                                'locations' => [
                                    'format' => 'moto-locations-v6',
                                    'input_format' => 'moto-locations-input-v7',
                                    'planner' => 'moto-locations-plan-v6',
                                ],
                                'script' => array_replace_recursive($motoCruiserRelease['policy']['script'], [
                                    'ideas' => [
                                        'word_budget' => [
                                            'min' => 180,
                                            'max' => 260,
                                        ],
                                    ],
                                    'story_context' => [
                                        'version' => 'moto-story-context-v1',
                                    ],
                                    'location_history' => [
                                        'version' => 'moto-location-history-v1',
                                        'scope' => 'owner_workflow',
                                        'limit' => 6,
                                        'project_max_chars' => 1200,
                                    ],
                                ]),
                            ]),
                        ]),

                        // Release of the story world, second edition (2026-12-10): story-world-v1 above reused as it is, with phase-4-ideas
                        // (revision 4, MotoScriptIdeas 1.1.1) and phase-4 (revision 25, MotoScript 4.3.1) pinned anew and the two actions naming
                        // those schemas. Both schemas change descriptions only; the input formats, the answer formats, Phase 5 revision 11, every
                        // policy and every other phase stay those of story-world-v1. A project on story-world-v1 moves to it by the ordinary
                        // video:moto-release --to (v2 extends v1 directly and changes only Phase 4 revisions).
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD_V2 => $motoStoryWorldV2Release = array_replace($motoStoryWorldRelease, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD,
                            'phases' => array_replace($motoStoryWorldRelease['phases'], [
                                'phase-4-ideas' => [
                                    'input_format' => 'moto-script-ideas-input-v3',
                                    'revisions' => [
                                        [
                                            'id' => '5e1a0ef0-ce96-495f-9378-d6c28d87bf98',
                                            'sha256' => 'ddc09f175f18b656b4296e6554591e0f4b1a361f50fa010fa4a8ba99e12f8ab5',
                                        ],
                                    ],
                                ],
                                'phase-4' => [
                                    'input_format' => 'moto-script-input-v10',
                                    'revisions' => [
                                        [
                                            'id' => '0cae681a-804c-4c00-9732-1d7084b4f157',
                                            'sha256' => '16b114b8a221ecd5cf3cc885b86094d2cd011ddcab9415f1033181a575bc3fee',
                                        ],
                                    ],
                                ],
                            ]),
                            'actions' => array_replace($motoStoryWorldRelease['actions'], [
                                'spec.script_ideas' => array_replace_recursive($motoStoryWorldRelease['actions']['spec.script_ideas'], [
                                    'outputs' => [
                                        'ideas' => [
                                            'version' => '1.1.1',
                                            'source' => 'Moto Phase 4 ideas Output (format moto-script-ideas-v1, MotoScriptIdeas 1.1.1): the structure of 1.1.0 key by key, with descriptions that give every field of a direction one kind of information — three storytelling directions IDEA01–IDEA03 for a film of no more than 20 seconds, each small enough for its duration, with the world it proposes supporting the approved theme without establishing another origin of the design; no script, shot list or assembly plan; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-current-db-20261210-story-world-v2',
                                        ],
                                    ],
                                ]),
                                'spec.script' => array_replace_recursive($motoStoryWorldRelease['actions']['spec.script'], [
                                    'outputs' => [
                                        'script' => [
                                            'version' => '4.3.1',
                                            'source' => 'Moto Phase 4 Output (format moto-script-v4, MotoScript 4.3.1): the structure of 4.3.0 key by key, with descriptions that give each beat one principal action or one deliberate held image, one visual focus readable in its time, a result that adds no action, and sound and transition telling the same development — one cinematic story of no more than 20000 ms from the idea it chose, with its final environment in data.story.world; the one schema sent to the API, checked by PHP and stored as the answer is; release moto-current-db-20261210-story-world-v2',
                                        ],
                                    ],
                                ]),
                            ]),
                        ]),

                        // Release of the story world, third edition (2026-12-10): story-world-v2 above reused as it is — schemas MotoScriptIdeas
                        // 1.1.1 and MotoScript 4.3.1, actions, policy and Phase 5 included — with phase-4-ideas revision 5 and phase-4 revision 26
                        // pinned anew. Each revision replaces the one sentence that stated the creative freedom too narrowly ("an origin, event or
                        // design property") by the sentence of the review; nothing else of the prompts changes in meaning. A project on
                        // story-world-v2 moves to it by the ordinary video:moto-release --to.
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD_V3 => $motoStoryWorldV3Release = array_replace($motoStoryWorldV2Release, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD_V2,
                            'phases' => array_replace($motoStoryWorldV2Release['phases'], [
                                'phase-4-ideas' => [
                                    'input_format' => 'moto-script-ideas-input-v3',
                                    'revisions' => [
                                        [
                                            'id' => '9cbbd543-204e-46cf-ad05-88f6d5f981c1',
                                            'sha256' => 'c8f11e92a75d1507d04af248011db8a12f82e8995d278a3c5c3e2b3d650a8dd5',
                                        ],
                                    ],
                                ],
                                'phase-4' => [
                                    'input_format' => 'moto-script-input-v10',
                                    'revisions' => [
                                        [
                                            'id' => 'bec35482-2849-4b30-ad0e-569dfbcd0702',
                                            'sha256' => 'a1bb3880e233ccc1128a409bb3b52316110e324a2b9dd1fbc7813f97c4527353',
                                        ],
                                    ],
                                ],
                            ]),
                        ]),

                        // Release of places with floor plans (2026-12-16): story-world-v3 above reused as it is, with phase-5 (revision 15,
                        // MotoLocations 7.2.0: the source of every place, no measured camera) pinned anew, the action naming that schema, and
                        // the locations policy of the new answer, its input and its planner. The sets of revision 14 (moto-locations-v7) are read
                        // and used as before. The set is built in 3D by code and approved together with its text before an image is rendered. Every
                        // other phase, action and policy stays that of story-world-v3; a project that has chosen no location set yet moves to it
                        // by the ordinary video:moto-release --to.
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_ENVIRONMENT => array_replace($motoStoryWorldV3Release, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD_V3,
                            'phases' => array_replace($motoStoryWorldV3Release['phases'], [
                                'phase-5' => [
                                    'input_format' => 'moto-locations-input-v8',
                                    'revisions' => [
                                        [
                                            'id' => '0722ac8d-e60e-46e8-b83d-64c4cad93b0f',
                                            'sha256' => 'cf5a58528f6ccee616ef62df37e3103653d3217f3dd0e9f4a8fa5eac74e21cd6',
                                        ],
                                    ],
                                ],
                            ]),
                            'actions' => array_replace($motoStoryWorldV3Release['actions'], [
                                'spec.locations' => array_replace_recursive($motoStoryWorldV3Release['actions']['spec.locations'], [
                                    'outputs' => [
                                        'locations' => [
                                            'version' => '7.2.0',
                                            'source' => 'Moto Phase 5 floor plans (moto-locations-v8, MotoLocations 7.2.0): the source of every place in metres — size, zones, materials, openings, terrain, objects and lighting states, each stated once — and every background as a state of its place with the space its action needs, a composition, one sentence for its viewpoint and the few objects it must show, no measured camera; made from the story, its world and the beats of the approved script, the location history the script pinned, the frame of a background and the size of the finished motorcycle (moto-locations-input-v8). One schema for the API and PHP, the answer stored as it is. PHP reads it once into the prompts of the images and the 3D environment of each place, which are approved together',
                                        ],
                                    ],
                                ]),
                            ]),
                            'policy' => array_replace($motoStoryWorldV3Release['policy'], [
                                'locations' => [
                                    'format' => 'moto-locations-v8',
                                    'input_format' => 'moto-locations-input-v8',
                                    'planner' => 'moto-locations-plan-v8',
                                ],
                            ]),
                        ]),

                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_FILM_CONTINUOUS => $motoFilmContinuousRelease = array_replace($motoStoryWorldV3Release, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_STORY_WORLD_V3,
                            'phases' => array_replace($motoStoryWorldV3Release['phases'], $motoFilmContinuousPhases),
                            'actions' => array_replace($motoStoryWorldV3Release['actions'], $motoFilmContinuousActions),
                        ]),

                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_REFERENCE_VIDEO => $motoReferenceVideoRelease = array_replace($motoFilmContinuousRelease, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_FILM_CONTINUOUS,
                            'phases' => array_replace($motoFilmContinuousRelease['phases'], $motoReferenceVideoPhases),
                            'actions' => array_replace($motoFilmContinuousRelease['actions'], $motoReferenceVideoActions),
                            'policy' => array_replace($motoFilmContinuousRelease['policy'], array_intersect_key($motoReferenceVideoPolicy, array_flip(['clip_prompt', 'clip_execution']))),
                        ]),

                        // Trial release of the directed camera (2026-12-13): reference-video-v1 above reused as it is — schemas, actions, policy and
                        // every other phase included — with phase-7 revision 31 listed after revision 30. Both declare moto-shots-input-v17 and
                        // answer in moto-shots-v8 under MotoShots 8.0.0, so the catalogue chooses revision 31 only here; taking its entry out
                        // of this list gives revision 30 back. No project is pinned to it and default_release does not name it.
                        \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_CAMERA_CHOREOGRAPHY => array_replace($motoReferenceVideoRelease, [
                            'extends' => \App\Video\Moto\MotoPipelineRelease::CURRENT_DB_REFERENCE_VIDEO,
                            'phases' => array_replace($motoReferenceVideoRelease['phases'], [
                                'phase-7' => [
                                    'input_format' => 'moto-shots-input-v17',
                                    'revisions' => [
                                        ...$motoReferenceVideoRelease['phases']['phase-7']['revisions'],
                                        [
                                            'id' => '872beeaa-8334-4185-bde9-b0791b71965e',
                                            'sha256' => 'eed9023893dfdb3dabfa4d6ad59465ece339e017526405fd3af752129ce57a05',
                                        ],
                                    ],
                                ],
                            ]),
                        ]),
                    ],
                    'actions' => [
                        'spec.inspiration' => [
                            'phase' => 'phase-1',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'outputs' => [
                                'evidence' => ['namespace' => 'moto', 'schema' => 'MotoEvidence', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 1 Output (format moto-evidence-v1): the source motorcycle with its platform, the base apart from the build, styling, chassis, powertrain, technology, specs, intent, visuals, claims, issues and the eight self-checks; release database/releases/moto-phase-1-inspiration-v1'],
                            ],
                        ],
                        'spec.dna' => [
                            'phase' => 'phase-2',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'outputs' => [
                                'dna' => ['namespace' => 'moto', 'schema' => 'MotoDna', 'version' => '1.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 2 Output (format moto-dna-v1): the resolved brief, theme, emotion, departures, kept base features, 1-3 signature features, silhouette, must-avoid list and hero moment of a muscle-bobber concept; release database/releases/moto-phase-2-dna-v2'],
                            ],
                        ],
                        'spec.design' => [
                            'phase' => 'phase-3',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['design'],
                            ],
                            'outputs' => [
                                'design' => ['namespace' => 'moto', 'schema' => 'MotoDesign', 'version' => '1.0.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 3 Output (format moto-design-v1): one object-based Harley-Davidson custom design record — motorcycle, parts, systems, rider interface, connections, features, operational limits, build states, identity rules, source issues and the model sheet with its eight views and final prompt; release database/releases/moto-phase-3-design-v8'],
                            ],
                        ],
                        'spec.script' => [
                            'phase' => 'phase-4',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['script'],
                            ],
                            'outputs' => [
                                'script' => ['namespace' => 'moto', 'schema' => 'MotoScript', 'version' => '1.0.2', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 4 Output (format moto-script-v1): the story, the builder and rider, the flexible beats B1…Bn with build state, time jump, design ids, configurations and situation, the text cards with their sources (the DISCLAIMER card carries the fixed text of the schema) and the music brief; release database/releases/moto-phase-4-script-v8'],
                            ],
                        ],
                        'spec.locations' => [
                            'phase' => 'phase-5',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['locations'],
                            ],
                            'outputs' => [
                                'locations' => ['namespace' => 'moto', 'schema' => 'MotoLocations', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 5 Output (format moto-locations-v1): the places LOCxx the approved script uses and the background plates BGxx rendered once and shared by its beats, with their support, ground, light, composition and shot changes; unplated beats, conflicts with their evidence and blocking, and continuity; the motorcycle, its parts, mockups, drawings and people are added at the shot step; release database/releases/moto-phase-5-locations-v1'],
                            ],
                        ],
                        'spec.scenes' => [
                            'phase' => 'phase-6',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['scenes'],
                            ],
                            'outputs' => [
                                'scenes' => ['namespace' => 'moto', 'schema' => 'MotoScenes', 'version' => '1.1.2','pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 6 Output (format moto-scenes-v1): the approved beats grouped into scenes SCxx of consecutive beats in one place, continuous story time and one established build state, each with its purpose, set brief, starting and ending continuity (placement, detached parts, lights on, surface condition, protection per character, weather), continuity link, incoming transition with its evidence and the work its beats show on parts (operation, parts worked with it, place on or off the motorcycle at the start and end, evidence from the beat); conflicts with their evidence and blocking; timing, environment assignments, characters, configurations and states stay with the beats and are derived by code; release database/releases/moto-phase-6-scenes-v3'],
                            ],
                        ],
                        'spec.shots' => [
                            'phase' => 'phase-7',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['shots'],
                            ],
                            'outputs' => [
                                'shots' => ['namespace' => 'moto', 'schema' => 'MotoShots', 'version' => '1.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 7 Output (format moto-shots-v1): the shots SCxx_SHyy of every approved scene as data — beat coverage with screen time and result time, purpose, parts and their presentation from the scene plan\'s work or the build state, parts a beat keeps out of frame with their effect, the work items it shows by id, people as hands, back, silhouette or with the face hidden, a numeric camera, first frame, action, result, end frame for first_last, continuity, environment (background, unplated or a requested background), reference needs, render length, mode and kept interval, links and conflicts; code derives timing, sources, reference candidates, readiness, absent parts, limits, cards and the image and video prompts; release database/releases/moto-phase-7-shots-v5'],
                            ],
                        ],
                        'spec.clips' => [
                            'phase' => 'phase-10',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['clip_plan'],
                            ],
                            'outputs' => [
                                'clip_plan' => ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => '1.6.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v1): for every approved shot how its clip is made (from its approved keyframe or from reference images), the video prompt a person approved in Phase 10, its render settings, the part the film keeps, its approved keyframe or its reference images and why it cannot be sent, under the sound policy every prompt follows. No model writes it.'],
                                'clip_prompt' => ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot, its approved keyframe (Image 1) or the reference images its clip sends, the design facts, timing and continuity the shot names, with the source ids it relies on and what the sources do not give or where they disagree; code checks the ids, the shape of the Sound design line and the shape of the answer, a person approves the prompt and the render sends it word for word; seeder data database/seeders/data/ai_phases_moto_phase_10_v5.php'],
                            ],
                        ],
                        'spec.clip_prompt' => [
                            'phase' => 'phase-10',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['clip_prompt'],
                            ],
                            'outputs' => [
                                'clip_plan' => ['namespace' => 'moto', 'schema' => 'MotoClipPlan', 'version' => '1.6.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 plan (format moto-clip-plan-v1): for every approved shot how its clip is made (from its approved keyframe or from reference images), the video prompt a person approved in Phase 10, its render settings, the part the film keeps, its approved keyframe or its reference images and why it cannot be sent, under the sound policy every prompt follows. No model writes it.'],
                                'clip_prompt' => ['namespace' => 'moto', 'schema' => 'MotoClipPrompt', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 10 Output (format moto-clip-prompt-v1): for one shot, the one English video prompt the model wrote from the approved shot, its approved keyframe (Image 1) or the reference images its clip sends, the design facts, timing and continuity the shot names, with the source ids it relies on and what the sources do not give or where they disagree; code checks the ids, the shape of the Sound design line and the shape of the answer, a person approves the prompt and the render sends it word for word; seeder data database/seeders/data/ai_phases_moto_phase_10_v5.php'],
                            ],
                        ],
                        'spec.film' => [
                            'phase' => 'phase-11',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['film_plan'],
                            ],
                            'outputs' => [
                                'film_plan' => ['namespace' => 'moto', 'schema' => 'MotoFilmPlan', 'version' => '1.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 11 plan (format moto-film-plan-v1): the film PHP compiles from the phase-11 policy (input slot film_policy, MotoFilmPolicy 1.0.0), the approved Phase 10 clips and the cards of the script the shot plan pins, on one frame timeline FFmpeg cuts exactly. No model writes it.'],
                            ],
                        ],
                        // Phase 12 — Social Publishing. Declared for the workflow, not for a release: a project of any release with an approved film resolves them, and no phase of an earlier step is touched.
                        'spec.social_package' => [
                            'phase' => 'phase-12',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['social_plan'],
                            ],
                            'outputs' => [
                                'social_plan' => ['namespace' => 'social', 'schema' => 'SocialPublishingPlan', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 12 Output (format social-publishing-plan-v1): for one package — one channel, one format, one language — the strategy, the hooks, the copy, the claims with the source each relies on, the artwork proposals by the id of an asset or a frame of the input, and what the sources do not give. A model writes it from the sources of the approved film and the profile of the channel; code checks the shape and the ids, a person edits and approves.'],
                            ],
                        ],
                        'spec.social_review' => [
                            'phase' => 'phase-12-review',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['social_review'],
                            ],
                            'outputs' => [
                                'social_review' => ['namespace' => 'social', 'schema' => 'SocialPublishingReview', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 12 review (format social-publishing-review-v1): the findings of a model that read one package against the sources of its film and the profile of its channel — where, how severe, against which source, and what to change. It changes nothing and approves nothing; it runs only when a person asks.'],
                            ],
                        ],
                        'spec.social_publish' => [
                            'phase' => 'phase-12-platforms',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['social_package'],
                            ],
                            'outputs' => [
                                'social_package' => ['namespace' => 'social', 'schema' => 'SocialPackage', 'version' => '1.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 12 package (format social-package-v1): what is approved, exported and posted for one channel, one format and one language — the film it is about by its hash, the final text as it will read, the artwork, the target and the disclosure choices, under the platform policy of phase-12-platforms (input slot platform_policy, SocialPlatformPolicy 1.0.0). Code assembles it from what a person edited; no model writes it.'],
                            ],
                        ],
                        'spec.reference' => [
                            'phase' => 'phase-8',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['reference'],
                            ],
                            'outputs' => [
                                'reference' => ['namespace' => 'moto', 'schema' => 'MotoReferencePrompt', 'version' => '1.2.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 8 Output (format moto-reference-prompt-v3): for each reference cell code planned, whether its draft lines stay as code wrote them or are revised, the revised lines with the section of the cell they belong to, the draft lines they replace and the facts that support them, what was left out of the facts that do not hold at this moment and why, and the facts the cell needs but the sources do not give; code keeps the cell ids, layout, parts, state, checkpoint and angles, checks every line against the facts and assembles the master prompt section by section; seeder data database/seeders/data/ai_phases_moto_phase_8_v4.php'],
                            ],
                        ],
                        'spec.keyframe_prompt' => [
                            'phase' => 'phase-9',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['keyframe_prompt'],
                            ],
                            'outputs' => [
                                'keyframe_prompt' => ['namespace' => 'moto', 'schema' => 'MotoKeyframePrompt', 'version' => '1.0.2', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Moto Phase 9 Output (format moto-keyframe-prompt-v1): for one shot, the English prompt of its first frame the model wrote from the approved shot, script, design and the reference images sent with the render, the part ids, work ids and image positions it relies on, and what the sources do not give or where they disagree; code checks the ids, positions and length, a person approves the prompt and the render sends it word for word; seeder data database/seeders/data/ai_phases_moto_phase_9_v7.php'],
                            ],
                        ],
                    ],
                ],
                'superyacht_v6_3' => [
                    'actions' => [
                        'spec.inspiration' => [
                            'phase' => 'phase-1',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'outputs' => [
                                'evidence' => ['namespace' => 'superyacht', 'schema' => 'Phase1Evidence', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 1 Output (format phase1-evidence-v2): the subject of the article, its identity, exterior, interior, technology, scale, intent, captions and claims, each value with verbatim evidence and its source tag, the open source issues and the eight self-checks; release database/releases/phase-1-inspiration-v3'],
                            ],
                        ],
                        'spec.dna' => [
                            'phase' => 'phase-2',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'outputs' => [
                                'dna' => ['namespace' => 'superyacht', 'schema' => 'Phase2Dna', 'version' => '2.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 2 Output (format phase2-dna-v2): the design DNA — theme, departures from Phase 1 ids, exactly three innovations, silhouette, must-avoid list, hero moment and emotion — and the ten self-checks the writer ran and repaired before answering; release database/releases/phase-2-design-dna-v4'],
                            ],
                        ],
                        'spec.design' => [
                            'phase' => 'phase-3',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '11',
                            'stages' => [
                                'draft' => ['design'],
                            ],
                            'outputs' => [
                                'design' => ['namespace' => 'superyacht', 'schema' => 'Phase3Design', 'version' => '3.2.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 3 Output (format phase3-design-v3): the whole answer in one schema — the envelope with its status and flags, and one object-based design record: vessel, parts with their configurations and lights, decks, spaces, connections, routes, innovations with their modes, operational limits, build states from studio to launch (BS01–BS05 design development, BS06–BS12 construction and completion), identity rules, source issues and the model sheet with its eight views and final prompt; design prose sized to its object, without word limits; release database/releases/phase-3-design-v9'],
                            ],
                            'records' => [
                                'lock/design' => ['namespace' => 'superyacht', 'schema' => 'LockRecord', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'match' => ['/lock_type' => ['design']], 'source' => 'Pipeline map: DESIGN LOCK (lock record); Phase 3 Step 11 design lock; LockRecord.lock_type design'],
                                'review/decision' => ['namespace' => 'superyacht', 'schema' => 'ReviewDecision', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => false, 'match' => ['/item_type' => ['canonical', 'model_sheet']], 'source' => 'ReviewDecision.item_type canonical, model_sheet; reason DESIGN_LOCK'],
                            ],
                        ],
                        'spec.script' => [
                            'phase' => 'phase-4',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '2',
                            'stages' => [
                                'draft' => ['script'],
                            ],
                            'outputs' => [
                                'script' => ['namespace' => 'superyacht', 'schema' => 'Phase4Script', 'version' => '2.1.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 4 Output (format phase4-script-v2): the whole envelope with data.story (spine), data.anchors.character within the x-word-limits of the schema and data.script (17 beats, tour); release database/releases/phase-4-script-v3'],
                            ],
                        ],
                        'spec.locations' => [
                            'phase' => 'phase-5',
                            'instructions' => [],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'stages' => [
                                'draft' => ['locations'],
                            ],
                            'outputs' => [
                                'locations' => ['namespace' => 'superyacht', 'schema' => 'Phase5Locations', 'version' => '4.0.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 5 Output (format phase5-locations-v4): in one answer the places outside the yacht with their fixed description and fit, and the shared background plates the approved script needs, each from a design id, a design id mapped with evidence, or a location of the same answer, with the design features (by the relation the design gives the space) and night lighting they show; unplated beats, unresolved mappings, conflicts and continuity; release database/releases/phase-5-locations-v12'],
                            ],
                        ],
                        'spec.shot_list' => [
                            'phase' => 'phase-6',
                            'instructions' => ['system-prompt', 'common-standards'],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '1',
                            'outputs' => [
                                'shots' => ['namespace' => 'superyacht', 'schema' => 'ShotSpec', 'version' => '6.3.0', 'pointer' => '/data/shots', 'mode' => 'each_item', 'required' => true, 'source' => 'Phase 0 Step 6 data contract: shots[] (Phase 6); schema 4 ShotSpec is one row of the Phase 6 shot list'],
                            ],
                        ],
                        'spec.prompt_compile' => [
                            'phase' => 'phase-6c',
                            'instructions' => ['system-prompt', 'common-standards'],
                            'executor' => 'none',
                            'model_profile' => null,
                            'contract_version' => '2',
                            'outputs' => [
                                'compiled_shots' => ['namespace' => 'superyacht', 'schema' => 'CompiledShot', 'version' => '6.3.1', 'pointer' => '/data/compiled_shots', 'mode' => 'each_item', 'required' => true, 'items' => ['count' => 1, 'key' => 'shot_id'], 'source' => 'Phase 0 Step 6 data contract: compiled_shots[] (Phase 6C); Phase 6C Output is one item (schema 5); one shot per task'],
                            ],
                            'records' => [
                                'lock/spec' => ['namespace' => 'superyacht', 'schema' => 'LockRecord', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'match' => ['/lock_type' => ['spec']], 'source' => 'Phase 6C Step 7: the compiled spec is written with a lock record; Pipeline map: SPEC FREEZE'],
                                'review/decision' => ['namespace' => 'superyacht', 'schema' => 'ReviewDecision', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => false, 'match' => ['/item_type' => ['compiled_shot']], 'source' => 'ReviewDecision.item_type compiled_shot; SPEC FREEZE: UNCERTAIN goes to a human'],
                            ],
                        ],
                    ],
                    'links' => [
                        ['phase' => 'phase-4m', 'role' => 'lock', 'slot' => 'timing', 'namespace' => 'superyacht', 'schema' => 'LockRecord', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Pipeline map: TIMING LOCK; LockRecord.lock_type timing'],
                        ['phase' => 'phase-7a', 'role' => 'lock', 'slot' => 'pacing', 'namespace' => 'superyacht', 'schema' => 'LockRecord', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Pipeline map: PACING LOCK; LockRecord.lock_type pacing'],
                        ['phase' => 'phase-9q', 'role' => 'lock', 'slot' => 'publish', 'namespace' => 'superyacht', 'schema' => 'LockRecord', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Pipeline map: BEFORE PUBLISH; LockRecord.lock_type publish'],
                        ['phase' => 'phase-7', 'role' => 'review', 'slot' => 'decision', 'namespace' => 'superyacht', 'schema' => 'ReviewDecision', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => false, 'source' => 'ReviewDecision.item_type frame; Phase 7 UNCERTAIN frames go to the human queue'],
                        ['phase' => 'phase-7a', 'role' => 'review', 'slot' => 'decision', 'namespace' => 'superyacht', 'schema' => 'ReviewDecision', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => false, 'source' => 'ReviewDecision.item_type animatic; reason ANIMATIC_LOW'],
                        ['phase' => 'phase-8', 'role' => 'review', 'slot' => 'decision', 'namespace' => 'superyacht', 'schema' => 'ReviewDecision', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => false, 'source' => 'ReviewDecision.item_type clip; Phase 8 UNCERTAIN clips go to the human queue'],
                        ['phase' => 'phase-9q', 'role' => 'review', 'slot' => 'decision', 'namespace' => 'superyacht', 'schema' => 'ReviewDecision', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => false, 'source' => 'ReviewDecision.item_type export; reason PUBLISH'],
                        ['phase' => 'phase-7', 'role' => 'input', 'slot' => 'compiled_shot', 'namespace' => 'superyacht', 'schema' => 'CompiledShot', 'version' => '6.3.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 7 Input (v6.3): frozen CompiledShots (Phase 6C)'],
                        ['phase' => 'phase-7', 'role' => 'input', 'slot' => 'render_request', 'namespace' => 'superyacht', 'schema' => 'RenderRequest', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 7 Input (v6.3): a frozen RenderRequest built from them for each call'],
                        ['phase' => 'phase-8', 'role' => 'input', 'slot' => 'compiled_shot', 'namespace' => 'superyacht', 'schema' => 'CompiledShot', 'version' => '6.3.1', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Phase 8 v6: motion prompts, references and tool parameters come from the frozen compiled spec (Phase 6C)'],
                        ['phase' => 'phase-8', 'role' => 'input', 'slot' => 'render_request', 'namespace' => 'superyacht', 'schema' => 'RenderRequest', 'version' => '6.3.0', 'pointer' => '', 'mode' => 'whole', 'required' => true, 'source' => 'Schema 8 RenderRequest: frozen right before each provider call, kind video / video_extend / video_edit'],
                    ],
                ],
            ],
        ],

        // Thu muc 8 file JSON Schema va base URI dung trong $id cua chung.
        'schema_dir' => resource_path('ai/superyacht/schemas'),
        'schema_base_uri' => 'https://superyacht.local/schemas/',
        'schema_versions' => ['CompiledShot' => '6.3.1'],
        'schemas' => [
            'CanonicalDesign', 'BuildState', 'Constraint', 'ShotSpec',
            'CompiledShot', 'LockRecord', 'ReviewDecision', 'RenderRequest',
        ],

        // FULL_AUTO | REVIEW_KEY | REVIEW_ALL
        'default_run_mode' => 'REVIEW_KEY',

        // Thu tu build state cho moi phep so sanh (BS01-BS04 la trang thai thiet ke).
        'states' => ['BS01', 'BS02', 'BS03', 'BS04', 'BS05', 'BS06', 'BS07', 'BS08', 'BS09', 'BS10', 'BS11', 'BS12'],
        'hero_beat' => 'B16',

        // Phan duoc phep bien mat giua hai build state lien tiep (INV-BS-03).
        'removable_parts' => ['scaffolding_on_hull', 'keel_blocks'],

        // 'phrase' cho bo bien dich STATE GEOMETRY (INV-BS-04); 'keywords' de do nhac toi duong tinh (INV-CS-03).
        'parts' => [
            'keel_blocks' => ['phrase' => 'welded keel and bottom blocks', 'keywords' => ['keel block', 'bottom block']],
            'hull_shell' => ['phrase' => 'a complete hull shell', 'keywords' => ['hull shell', 'complete hull']],
            'main_deck' => ['phrase' => 'an open main deck', 'keywords' => ['main deck']],
            'superstructure' => ['phrase' => 'the superstructure', 'keywords' => ['superstructure']],
            'glazing' => ['phrase' => 'fitted glazing', 'keywords' => ['glazing', 'glass panel', 'window glass']],
            'hull_doors' => ['phrase' => 'twin hull door openings at midships', 'keywords' => ['hull door']],
            'observation_blister' => ['phrase' => 'an observation blister below the bow waterline', 'keywords' => ['blister']],
            'helideck' => ['phrase' => 'a flush helideck on the foredeck', 'keywords' => ['helideck']],
            'mast' => ['phrase' => 'a mast', 'keywords' => ['mast']],
            'stern_platform' => ['phrase' => 'a full-width stern water platform', 'keywords' => ['stern platform', 'water platform']],
            'terraces' => ['phrase' => 'stepped terraces', 'keywords' => ['terrace']],
            'scaffolding_on_hull' => ['phrase' => 'scaffolding along both sides', 'keywords' => ['scaffolding']],
        ],

        // Tu vung be mat cho nua SURFACE STATE cua compiled_text.
        'surfaces' => [
            'scale_model_white' => 'white scale-model finish',
            'bare_steel' => 'bare welded steel',
            'steel_primer' => 'red-oxide primer',
            'raw_aluminium' => 'raw unpainted aluminium',
            'protective_film' => 'white protective film',
            'filler_primer' => 'grey filler and primer',
            'final_paint' => 'final paint',
            'final_glass' => 'final tinted glass',
            'teak' => 'teak',
            'other_final' => 'final finish',
        ],

        // operational_limits[].feature -> phan phai co tren tau hoan thien (INV-CD-03).
        'features' => [
            'hull_doors_open' => 'hull_doors',
            'helideck_landing' => 'helideck',
            'blister_viewing' => 'observation_blister',
            'terraces_deployed' => 'terraces',
            'stern_platform_down' => 'stern_platform',
        ],

        // Quyet dinh duyet hop le theo loai muc (INV-RD-01).
        'review_decisions' => [
            'canonical' => ['approve', 'reject', 'revise_design'],
            'model_sheet' => ['approve', 'reject', 'rerender', 'revise_design'],
            'compiled_shot' => ['approve', 'reject', 'swap_coverage'],
            'frame' => ['approve', 'reject', 'rerender', 'swap_variant', 'swap_coverage'],
            'clip' => ['approve', 'reject', 'rerender', 'swap_variant', 'swap_coverage'],
            'animatic' => ['approve', 'reject'],
            'export' => ['approve', 'reject'],
        ],
        'human_only_review_reasons' => ['DESIGN_LOCK', 'PUBLISH'],

        // Model cua nguoi duyet DESIGN_LOCK / PUBLISH ("user:<id>"). Du an dung Admin.
        'user_model' => 'App\\Models\\Admin',

        // Sai so khi kiem moc thoi gian nam tren cut grid (giay).
        'cut_grid_tolerance' => 0.001,
    ],

    'moto3d' => [
        'enabled' => $moto3dEnabled,
        // Khối "Dựng video 3D" (Video3DStudioService): tắt mặc định; bật bằng VIDEO_3D_STUDIO_ENABLED=true. Luồng tham chiếu 3D không đổi khi tắt.
        'studio_enabled' => $moto3dEnabled && filter_var(env('VIDEO_3D_STUDIO_ENABLED', false), FILTER_VALIDATE_BOOL),
        'chrome_bin' => env('VIDEO_3D_CHROME_BIN', 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe'),
        'chrome_flags' => array_values(array_filter(array_map('trim', explode(',', (string) env('VIDEO_3D_CHROME_FLAGS', '--ignore-gpu-blocklist,--enable-unsafe-swiftshader'))))),
        'node_bin' => env('VIDEO_3D_NODE_BIN', 'node'),
        'php_bin' => env('VIDEO_3D_PHP_BIN'),
        'capture_base_url' => env('VIDEO_3D_CAPTURE_BASE_URL', env('APP_URL', 'http://127.0.0.1')),
        'verify_seek' => env('VIDEO_3D_VERIFY_SEEK', 'keyframes'),
        'disk' => 'video_artifacts',
        'work_dir' => 'projects',
        'preset' => [
            'id' => 'moto3d-9x16-1080p24-v1',
            'width' => 1080,
            'height' => 1920,
            'fps' => 24,
            'codec' => 'h264',
            'encoder' => 'libx264',
            'encoder_preset' => 'medium',
            'profile' => 'high',
            'pix_fmt' => 'yuv420p',
            'crf' => 18,
            'colorspace' => 'bt709',
            'range' => 'tv',
            'sar' => '1:1',
            'duration_tolerance_ms' => 21,
        ],
        'presets' => [
            30 => ['id' => 'moto3d-9x16-1080p30-v1', 'fps' => 30, 'duration_tolerance_ms' => 17],
        ],
        'timeouts' => [
            'load_seconds' => (int) env('VIDEO_3D_LOAD_TIMEOUT', 120),
            'frame_seconds' => (int) env('VIDEO_3D_FRAME_TIMEOUT', 60),
            'total_seconds' => (int) env('VIDEO_3D_TOTAL_TIMEOUT', 2400),
            'encode_seconds' => (int) env('VIDEO_3D_ENCODE_TIMEOUT', 600),
            'model_seconds' => (int) env('VIDEO_3D_MODEL_TIMEOUT', 300),
            'start_seconds' => (int) env('VIDEO_3D_START_TIMEOUT', 90),
            'queue_wait_seconds' => (int) env('VIDEO_3D_QUEUE_WAIT', 3600),
        ],
        'heartbeat_seconds' => 5,
        'lease_seconds' => 120,
        'stale_after_seconds' => 60,
        'progress_every_ms' => 1000,
        'max_concurrent_per_project' => (int) env('VIDEO_3D_MAX_CONCURRENT', 2),
        'max_duration_ms' => 30000,
        'standard_views' => ['front' => 'front', 'side_left' => 'left', 'side_right' => 'right', 'rear' => 'rear', 'top' => 'top', 'three_quarter' => 'three_quarter'],
        'character_default_body' => 'character.neutral_male',
        'batch' => [
            'retries' => (int) env('VIDEO_3D_BATCH_RETRIES', 2),
            'lease_seconds' => (int) env('VIDEO_3D_BATCH_LEASE', 120),
            'poll_seconds' => (int) env('VIDEO_3D_BATCH_POLL', 5),
            'plan_seconds' => (int) env('VIDEO_3D_BATCH_PLAN_SECONDS', 1020),
        ],
        'planner' => [
            'budget' => [
                'max_candidates' => (int) env('VIDEO_3D_PLANNER_MAX_CANDIDATES', 20000),
                'max_compiles' => (int) env('VIDEO_3D_PLANNER_MAX_COMPILES', 16),
                'runtime_checks' => (int) env('VIDEO_3D_PLANNER_RUNTIME_CHECKS', 3),
                'keep' => (int) env('VIDEO_3D_PLANNER_KEEP', 6),
            ],
        ],
    ],
];
