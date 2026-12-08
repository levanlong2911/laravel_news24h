/** Generated offline by build-hold-point-release.php. */
export const EXECUTION_SCHEMA_1_7 = {
    "type": "object",
    "additionalProperties": false,
    "required": [
        "format",
        "schema_version",
        "project_id",
        "shot_id",
        "pins",
        "bindings",
        "resources",
        "interaction_points",
        "deformations",
        "surface_events",
        "hand_actions",
        "mechanisms",
        "constraints",
        "expected_results",
        "assumptions"
    ],
    "properties": {
        "format": {
            "const": "moto-3d-execution-v1"
        },
        "schema_version": {
            "const": "1.7.0"
        },
        "project_id": {
            "$ref": "#/$defs/uuid"
        },
        "shot_id": {
            "type": "string",
            "pattern": "^SC[0-9]+_SH[0-9]+$"
        },
        "pins": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "plan_id",
                "plan_sha256",
                "model_id",
                "model_sha256",
                "source_fingerprint",
                "behaviors",
                "props",
                "tolerances",
                "compiler",
                "checker"
            ],
            "properties": {
                "plan_id": {
                    "type": [
                        "string",
                        "null"
                    ],
                    "pattern": "^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$"
                },
                "plan_sha256": {
                    "type": [
                        "string",
                        "null"
                    ],
                    "pattern": "^sha256:[0-9a-f]{64}$"
                },
                "model_id": {
                    "$ref": "#/$defs/uuid"
                },
                "model_sha256": {
                    "$ref": "#/$defs/fingerprint"
                },
                "source_fingerprint": {
                    "$ref": "#/$defs/text"
                },
                "behaviors": {
                    "$ref": "#/$defs/library_pin"
                },
                "props": {
                    "$ref": "#/$defs/library_pin"
                },
                "tolerances": {
                    "$ref": "#/$defs/library_pin"
                },
                "compiler": {
                    "type": "string",
                    "pattern": "^moto-3d-behavior-compiler-v[0-9]+$"
                },
                "checker": {
                    "type": "string",
                    "pattern": "^moto-3d-execution-check-v[0-9]+$"
                }
            }
        },
        "bindings": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/binding"
            }
        },
        "resources": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/resource"
            }
        },
        "interaction_points": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/point"
            }
        },
        "deformations": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/deformation"
            }
        },
        "surface_events": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/surface"
            }
        },
        "hand_actions": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/hand"
            }
        },
        "mechanisms": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/mechanism"
            }
        },
        "constraints": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/constraint"
            }
        },
        "expected_results": {
            "type": "array",
            "items": {
                "$ref": "#/$defs/result"
            }
        },
        "assumptions": {
            "type": "array",
            "items": {
                "type": "object",
                "additionalProperties": false,
                "required": [
                    "path",
                    "basis"
                ],
                "properties": {
                    "path": {
                        "type": "string",
                        "pattern": "^/",
                        "maxLength": 512
                    },
                    "basis": {
                        "$ref": "#/$defs/text"
                    }
                }
            }
        }
    },
    "$defs": {
        "text": {
            "type": "string",
            "pattern": "\\S",
            "maxLength": 2000
        },
        "uuid": {
            "type": "string",
            "pattern": "^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$"
        },
        "ms": {
            "type": "integer",
            "minimum": 0,
            "maximum": 600000
        },
        "progress": {
            "type": "number",
            "minimum": 0,
            "maximum": 1
        },
        "fingerprint": {
            "type": "string",
            "pattern": "^sha256:[0-9a-f]{64}$"
        },
        "color": {
            "type": "string",
            "pattern": "^#[0-9a-fA-F]{6}$"
        },
        "vec3": {
            "type": "array",
            "minItems": 3,
            "maxItems": 3,
            "items": {
                "type": "number"
            }
        },
        "item_id": {
            "type": "string",
            "pattern": "^[A-Za-z][A-Za-z0-9_.:-]*$",
            "maxLength": 128
        },
        "binding_id": {
            "type": "string",
            "pattern": "^STEP[0-9]{2,3}\\.(CH[0-9]{2}|vehicle)$"
        },
        "event_id": {
            "type": "string",
            "pattern": "^EV[0-9]{2,3}$"
        },
        "tool": {
            "type": "string",
            "pattern": "^tool:[a-z][a-z0-9_]*$"
        },
        "ref": {
            "type": "string",
            "pattern": "^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"
        },
        "effector": {
            "type": "string",
            "pattern": "^CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)$"
        },
        "effector_or_ref": {
            "type": "string",
            "pattern": "^(CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)|vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"
        },
        "frame": {
            "type": "string",
            "pattern": "^(world|vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|hand:CH[0-9]{2}\\.(hand_l|hand_r))$"
        },
        "parent": {
            "type": "string",
            "pattern": "^(vehicle|world|part:P[0-9]{2,3}|hand:CH[0-9]{2}\\.(l|r)|object:[A-Z]{2}[0-9]{2,3})$"
        },
        "property_key": {
            "type": "string",
            "pattern": "^(effector:CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)\\.position|effector:CH[0-9]{2}\\.head\\.look_at|character:CH[0-9]{2}\\.(position|rotation_deg|heading_deg|visible)|part:P[0-9]{2,3}\\.(position|rotation_deg|visible|variant|light|parent)|tool:[a-z][a-z0-9_]*\\.(parent|position|rotation_deg|heading_deg|joint:[a-z][a-z0-9_]*)|object:[A-Z]{2}[0-9]{2,3}\\.(position|rotation_deg|heading_deg|joint:[a-z][a-z0-9_]*)|joint:P[0-9]{2,3}\\.[a-z][a-z0-9_]*\\.value|vehicle\\.(position|rotation_deg|heading_deg|engine)|camera\\.(position|look_at|focal_mm|focus_m|aperture)|hand:CH[0-9]{2}\\.(hand_l|hand_r)\\.grip|deformation:(tool:[a-z][a-z0-9_]*|part:P[0-9]{2,3})|surface:(part:P[0-9]{2,3}|tool:[a-z][a-z0-9_]*|object:[A-Z]{2}[0-9]{2,3})|wear:CH[0-9]{2}\\.(head|hand_l|hand_r))$"
        },
        "library_pin": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "version",
                "sha256"
            ],
            "properties": {
                "version": {
                    "type": "string",
                    "pattern": "^[0-9]+\\.[0-9]+\\.[0-9]+$"
                },
                "sha256": {
                    "$ref": "#/$defs/fingerprint"
                }
            }
        },
        "evidence": {
            "type": "array",
            "minItems": 1,
            "items": {
                "type": "object",
                "additionalProperties": false,
                "required": [
                    "source",
                    "pointer",
                    "value"
                ],
                "properties": {
                    "source": {
                        "enum": [
                            "shot",
                            "scene",
                            "work_item",
                            "design",
                            "location",
                            "environment"
                        ]
                    },
                    "pointer": {
                        "type": "string",
                        "pattern": "\\S",
                        "maxLength": 512
                    },
                    "value": {
                        "type": [
                            "string",
                            "number",
                            "boolean",
                            "null"
                        ]
                    }
                }
            }
        },
        "control_params": {
            "type": "object",
            "propertyNames": {
                "pattern": "^[a-z][a-z0-9_]*$"
            },
            "additionalProperties": {
                "type": [
                    "number",
                    "boolean",
                    "null",
                    "string",
                    "array"
                ],
                "pattern": "^[A-Za-z0-9_.:#-]*$",
                "items": {
                    "type": "number"
                },
                "maxItems": 3
            }
        },
        "binding": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "binding_id",
                "step_id",
                "actor",
                "event_ids",
                "behavior_id",
                "behavior_version",
                "start_ms",
                "end_ms",
                "phase",
                "objects",
                "parameters",
                "segments",
                "writes",
                "evidence",
                "continues"
            ],
            "properties": {
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "step_id": {
                    "type": "string",
                    "pattern": "^STEP[0-9]{2,3}$"
                },
                "actor": {
                    "type": "string",
                    "pattern": "^(CH[0-9]{2}|vehicle)$"
                },
                "event_ids": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/event_id"
                    }
                },
                "behavior_id": {
                    "type": "string",
                    "pattern": "^[a-z][a-z0-9_]*$",
                    "maxLength": 64
                },
                "behavior_version": {
                    "type": "integer",
                    "minimum": 1
                },
                "start_ms": {
                    "$ref": "#/$defs/ms"
                },
                "end_ms": {
                    "$ref": "#/$defs/ms"
                },
                "phase": {
                    "type": "string",
                    "pattern": "^[a-z][a-z0-9_]*$",
                    "maxLength": 64
                },
                "objects": {
                    "type": "object",
                    "propertyNames": {
                        "pattern": "^[a-z][a-z0-9_]*$"
                    },
                    "additionalProperties": {
                        "$ref": "#/$defs/ref"
                    }
                },
                "parameters": {
                    "type": "object"
                },
                "segments": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "additionalProperties": false,
                        "required": [
                            "stage",
                            "start_ms",
                            "end_ms"
                        ],
                        "properties": {
                            "stage": {
                                "enum": [
                                    "approach",
                                    "grasp",
                                    "operate",
                                    "finish",
                                    "release",
                                    "hold",
                                    "travel"
                                ]
                            },
                            "start_ms": {
                                "$ref": "#/$defs/ms"
                            },
                            "end_ms": {
                                "$ref": "#/$defs/ms"
                            }
                        }
                    }
                },
                "writes": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/property_key"
                    }
                },
                "evidence": {
                    "$ref": "#/$defs/evidence"
                },
                "continues": {
                    "type": [
                        "object",
                        "null"
                    ],
                    "additionalProperties": false,
                    "required": [
                        "shot_id",
                        "binding_id",
                        "progress_from"
                    ],
                    "properties": {
                        "shot_id": {
                            "type": "string",
                            "pattern": "^SC[0-9]+_SH[0-9]+$"
                        },
                        "binding_id": {
                            "$ref": "#/$defs/binding_id"
                        },
                        "progress_from": {
                            "$ref": "#/$defs/progress"
                        }
                    }
                }
            }
        },
        "resource": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "prop_id",
                "parent_at_start",
                "position",
                "rotation_deg",
                "scale",
                "evidence",
                "assumption"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/tool"
                },
                "prop_id": {
                    "type": "string",
                    "pattern": "^[a-z][a-z0-9_]*$",
                    "maxLength": 64
                },
                "parent_at_start": {
                    "$ref": "#/$defs/parent"
                },
                "position": {
                    "$ref": "#/$defs/vec3"
                },
                "rotation_deg": {
                    "$ref": "#/$defs/vec3"
                },
                "scale": {
                    "type": "number",
                    "exclusiveMinimum": 0,
                    "maximum": 100
                },
                "evidence": {
                    "$ref": "#/$defs/evidence"
                },
                "assumption": {
                    "type": [
                        "string",
                        "null"
                    ],
                    "pattern": "\\S",
                    "maxLength": 2000
                }
            }
        },
        "point": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "frame",
                "position",
                "normal",
                "kind",
                "evidence"
            ],
            "properties": {
                "id": {
                    "type": "string",
                    "pattern": "^point:[A-Za-z0-9_]+$",
                    "maxLength": 128
                },
                "frame": {
                    "$ref": "#/$defs/frame"
                },
                "position": {
                    "$ref": "#/$defs/vec3"
                },
                "normal": {
                    "type": [
                        "array",
                        "null"
                    ],
                    "minItems": 3,
                    "maxItems": 3,
                    "items": {
                        "type": "number"
                    }
                },
                "kind": {
                    "enum": [
                        "grip",
                        "mount",
                        "support",
                        "pivot",
                        "contact",
                        "socket",
                        "tool_tip",
                        "surface",
                        "seat",
                        "foot_rest"
                    ]
                },
                "evidence": {
                    "$ref": "#/$defs/evidence"
                }
            }
        },
        "deformation": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "binding_id",
                "target",
                "kind",
                "params",
                "keys",
                "writes"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/item_id"
                },
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "target": {
                    "type": "string",
                    "pattern": "^(tool:[a-z][a-z0-9_]*|part:P[0-9]{2,3})$"
                },
                "kind": {
                    "enum": [
                        "tube_bend",
                        "sheet_curve"
                    ]
                },
                "params": {
                    "type": "object"
                },
                "keys": {
                    "type": "array",
                    "minItems": 1,
                    "maxItems": 512,
                    "items": {
                        "type": "object",
                        "additionalProperties": false,
                        "required": [
                            "t_ms",
                            "progress"
                        ],
                        "properties": {
                            "t_ms": {
                                "$ref": "#/$defs/ms"
                            },
                            "progress": {
                                "$ref": "#/$defs/progress"
                            }
                        }
                    }
                },
                "writes": {
                    "type": "string",
                    "pattern": "^deformation:(tool:[a-z][a-z0-9_]*|part:P[0-9]{2,3})$"
                }
            },
            "allOf": [
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "const": "tube_bend"
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false,
                                "required": [
                                    "bend_start_m",
                                    "radius_m",
                                    "angle_deg",
                                    "plane_normal"
                                ],
                                "properties": {
                                    "bend_start_m": {
                                        "type": "number",
                                        "minimum": 0,
                                        "maximum": 20
                                    },
                                    "radius_m": {
                                        "type": "number",
                                        "exclusiveMinimum": 0,
                                        "maximum": 20
                                    },
                                    "angle_deg": {
                                        "type": "number",
                                        "minimum": -360,
                                        "maximum": 360
                                    },
                                    "plane_normal": {
                                        "$ref": "#/$defs/vec3"
                                    }
                                }
                            }
                        }
                    }
                },
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "const": "sheet_curve"
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false,
                                "required": [
                                    "axis",
                                    "radius_m",
                                    "direction"
                                ],
                                "properties": {
                                    "axis": {
                                        "enum": [
                                            "x",
                                            "z"
                                        ]
                                    },
                                    "radius_m": {
                                        "type": "number",
                                        "exclusiveMinimum": 0,
                                        "maximum": 100
                                    },
                                    "direction": {
                                        "enum": [
                                            1,
                                            -1
                                        ]
                                    }
                                }
                            }
                        }
                    }
                }
            ]
        },
        "surface": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "binding_id",
                "target",
                "kind",
                "path",
                "width_m",
                "depth_m",
                "color",
                "start_ms",
                "end_ms",
                "reveal",
                "drawn_by",
                "params"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/item_id"
                },
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "target": {
                    "type": "string",
                    "pattern": "^(part:P[0-9]{2,3}|tool:[a-z][a-z0-9_]*|object:[A-Z]{2}[0-9]{2,3})$"
                },
                "kind": {
                    "enum": [
                        "stroke",
                        "signature",
                        "stitch",
                        "groove",
                        "torque_mark",
                        "wipe_sheen",
                        "measure_mark",
                        "screen_model"
                    ]
                },
                "path": {
                    "type": "array",
                    "maxItems": 2048,
                    "items": {
                        "$ref": "#/$defs/vec3"
                    }
                },
                "width_m": {
                    "type": "number",
                    "exclusiveMinimum": 0,
                    "maximum": 1
                },
                "depth_m": {
                    "type": [
                        "number",
                        "null"
                    ],
                    "minimum": 0,
                    "maximum": 0.1
                },
                "color": {
                    "$ref": "#/$defs/color"
                },
                "start_ms": {
                    "$ref": "#/$defs/ms"
                },
                "end_ms": {
                    "$ref": "#/$defs/ms"
                },
                "reveal": {
                    "enum": [
                        "along_path",
                        "fade",
                        "at_end"
                    ]
                },
                "drawn_by": {
                    "type": [
                        "string",
                        "null"
                    ],
                    "pattern": "^(CH[0-9]{2}\\.(hand_l|hand_r|foot_l|foot_r|head)|tool:[a-z][a-z0-9_]*)$"
                },
                "params": {
                    "type": "object"
                }
            },
            "allOf": [
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "const": "screen_model"
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false,
                                "required": [
                                    "yaw_from_deg",
                                    "yaw_to_deg",
                                    "show_centres",
                                    "measure"
                                ],
                                "properties": {
                                    "yaw_from_deg": {
                                        "type": "number"
                                    },
                                    "yaw_to_deg": {
                                        "type": "number"
                                    },
                                    "show_centres": {
                                        "type": "boolean"
                                    },
                                    "measure": {
                                        "type": [
                                            "object",
                                            "null"
                                        ],
                                        "additionalProperties": false,
                                        "required": [
                                            "from",
                                            "to"
                                        ],
                                        "properties": {
                                            "from": {
                                                "$ref": "#/$defs/vec3"
                                            },
                                            "to": {
                                                "$ref": "#/$defs/vec3"
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    },
                    "else": {
                        "properties": {
                            "path": {
                                "minItems": 2
                            }
                        }
                    }
                },
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "const": "stitch"
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false,
                                "required": [
                                    "spacing_m"
                                ],
                                "properties": {
                                    "spacing_m": {
                                        "type": "number",
                                        "exclusiveMinimum": 0,
                                        "maximum": 1
                                    }
                                }
                            }
                        }
                    }
                },
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "const": "groove"
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false,
                                "required": [
                                    "rings"
                                ],
                                "properties": {
                                    "rings": {
                                        "type": "integer",
                                        "minimum": 1,
                                        "maximum": 64
                                    }
                                }
                            }
                        }
                    }
                },
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "enum": [
                                    "stroke",
                                    "signature",
                                    "torque_mark",
                                    "wipe_sheen",
                                    "measure_mark"
                                ]
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false
                            }
                        }
                    }
                }
            ]
        },
        "hand": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "binding_id",
                "actor",
                "hand",
                "grip",
                "start_ms",
                "end_ms",
                "blend_ms",
                "holds"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/item_id"
                },
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "actor": {
                    "type": "string",
                    "pattern": "^CH[0-9]{2}$"
                },
                "hand": {
                    "enum": [
                        "hand_l",
                        "hand_r"
                    ]
                },
                "grip": {
                    "enum": [
                        "open",
                        "relaxed",
                        "point",
                        "pinch",
                        "pen",
                        "power",
                        "cylinder",
                        "flat",
                        "push",
                        "key",
                        "button",
                        "hook",
                        "glove_pull"
                    ]
                },
                "start_ms": {
                    "$ref": "#/$defs/ms"
                },
                "end_ms": {
                    "$ref": "#/$defs/ms"
                },
                "blend_ms": {
                    "type": "integer",
                    "minimum": 0,
                    "maximum": 10000
                },
                "holds": {
                    "type": [
                        "string",
                        "null"
                    ],
                    "pattern": "^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"
                },
                "rotation_keys": {
                    "type": "array",
                    "minItems": 2,
                    "maxItems": 512,
                    "items": {
                        "type": "object",
                        "additionalProperties": false,
                        "required": [
                            "t_ms",
                            "rotation_deg"
                        ],
                        "properties": {
                            "t_ms": {
                                "$ref": "#/$defs/ms"
                            },
                            "rotation_deg": {
                                "type": "array",
                                "minItems": 3,
                                "maxItems": 3,
                                "items": {
                                    "type": "number"
                                }
                            }
                        }
                    }
                },
                "hold": {
                    "type": "object",
                    "additionalProperties": false,
                    "required": [
                        "resource",
                        "prop_id",
                        "name",
                        "grip",
                        "shape",
                        "symmetric",
                        "position",
                        "axis",
                        "fit"
                    ],
                    "properties": {
                        "resource": {
                            "type": "string",
                            "pattern": "^tool:[a-z][a-z0-9_]*$"
                        },
                        "prop_id": {
                            "type": "string",
                            "pattern": "^[a-z][a-z0-9_]*$"
                        },
                        "name": {
                            "type": "string",
                            "pattern": "^[a-z][a-z0-9_]*$"
                        },
                        "grip": {
                            "enum": [
                                "open",
                                "relaxed",
                                "point",
                                "pinch",
                                "pen",
                                "power",
                                "cylinder",
                                "flat",
                                "push",
                                "key",
                                "button",
                                "hook",
                                "glove_pull"
                            ]
                        },
                        "shape": {
                            "enum": [
                                "cylinder",
                                "slab",
                                "sphere"
                            ]
                        },
                        "part": {
                            "type": [
                                "string",
                                "null"
                            ]
                        },
                        "symmetric": {
                            "type": "boolean"
                        },
                        "position": {
                            "type": "array",
                            "minItems": 3,
                            "maxItems": 3,
                            "items": {
                                "type": "number"
                            }
                        },
                        "axis": {
                            "type": "array",
                            "minItems": 3,
                            "maxItems": 3,
                            "items": {
                                "type": "number"
                            }
                        },
                        "normal": {
                            "type": "array",
                            "minItems": 3,
                            "maxItems": 3,
                            "items": {
                                "type": "number"
                            }
                        },
                        "fit": {
                            "type": "object",
                            "additionalProperties": false,
                            "required": [
                                "rotation",
                                "pocket_per_height",
                                "fingers"
                            ],
                            "properties": {
                                "rotation": {
                                    "type": "array",
                                    "minItems": 4,
                                    "maxItems": 4,
                                    "items": {
                                        "type": "number"
                                    }
                                },
                                "pocket_per_height": {
                                    "type": "array",
                                    "minItems": 3,
                                    "maxItems": 3,
                                    "items": {
                                        "type": "number"
                                    }
                                },
                                "fingers": {
                                    "type": "object",
                                    "additionalProperties": false,
                                    "required": [
                                        "thumb",
                                        "index",
                                        "middle",
                                        "ring",
                                        "little"
                                    ],
                                    "properties": {
                                        "thumb": {
                                            "type": "array",
                                            "minItems": 5,
                                            "maxItems": 5,
                                            "items": {
                                                "type": "number"
                                            }
                                        },
                                        "index": {
                                            "type": "array",
                                            "minItems": 4,
                                            "maxItems": 4,
                                            "items": {
                                                "type": "number"
                                            }
                                        },
                                        "middle": {
                                            "type": "array",
                                            "minItems": 4,
                                            "maxItems": 4,
                                            "items": {
                                                "type": "number"
                                            }
                                        },
                                        "ring": {
                                            "type": "array",
                                            "minItems": 4,
                                            "maxItems": 4,
                                            "items": {
                                                "type": "number"
                                            }
                                        },
                                        "little": {
                                            "type": "array",
                                            "minItems": 4,
                                            "maxItems": 4,
                                            "items": {
                                                "type": "number"
                                            }
                                        }
                                    }
                                }
                            }
                        },
                        "variant": {
                            "enum": [
                                0,
                                1
                            ]
                        }
                    }
                }
            }
        },
        "mechanism": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "binding_id",
                "target",
                "property",
                "interpolation",
                "keys",
                "writes"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/item_id"
                },
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "target": {
                    "type": "string",
                    "pattern": "^(object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*)$"
                },
                "property": {
                    "type": "string",
                    "pattern": "^(joint:[a-z][a-z0-9_]*|position|rotation_deg|heading_deg)$"
                },
                "interpolation": {
                    "enum": [
                        "step",
                        "linear",
                        "smooth"
                    ]
                },
                "keys": {
                    "type": "array",
                    "minItems": 1,
                    "maxItems": 512,
                    "items": {
                        "type": "object",
                        "additionalProperties": false,
                        "required": [
                            "t_ms",
                            "value"
                        ],
                        "properties": {
                            "t_ms": {
                                "$ref": "#/$defs/ms"
                            },
                            "value": {
                                "type": [
                                    "number",
                                    "array"
                                ],
                                "minItems": 3,
                                "maxItems": 3,
                                "items": {
                                    "type": "number"
                                }
                            }
                        }
                    }
                },
                "writes": {
                    "type": "string",
                    "pattern": "^(object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*)\\.(joint:[a-z][a-z0-9_]*|position|rotation_deg|heading_deg)$"
                }
            },
            "allOf": [
                {
                    "if": {
                        "required": [
                            "property"
                        ],
                        "properties": {
                            "property": {
                                "enum": [
                                    "position",
                                    "rotation_deg"
                                ]
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "keys": {
                                "items": {
                                    "properties": {
                                        "value": {
                                            "type": "array"
                                        }
                                    }
                                }
                            }
                        }
                    },
                    "else": {
                        "properties": {
                            "keys": {
                                "items": {
                                    "properties": {
                                        "value": {
                                            "type": "number"
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            ]
        },
        "constraint": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "binding_id",
                "kind",
                "start_ms",
                "end_ms",
                "subject",
                "target",
                "tolerance",
                "params"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/item_id"
                },
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "kind": {
                    "enum": [
                        "contact",
                        "support",
                        "foot_lock",
                        "two_hand_hold",
                        "wear",
                        "handover",
                        "joint_limit",
                        "keep_clear"
                    ]
                },
                "start_ms": {
                    "$ref": "#/$defs/ms"
                },
                "end_ms": {
                    "$ref": "#/$defs/ms"
                },
                "subject": {
                    "$ref": "#/$defs/effector_or_ref"
                },
                "target": {
                    "type": [
                        "string",
                        "null"
                    ],
                    "pattern": "^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$"
                },
                "tolerance": {
                    "type": "string",
                    "pattern": "^[a-z][a-z0-9_]*$",
                    "maxLength": 64
                },
                "params": {
                    "$ref": "#/$defs/control_params"
                }
            },
            "allOf": [
                {
                    "if": {
                        "required": [
                            "kind"
                        ],
                        "properties": {
                            "kind": {
                                "const": "wear"
                            }
                        }
                    },
                    "then": {
                        "properties": {
                            "params": {
                                "type": "object",
                                "additionalProperties": false,
                                "required": [
                                    "slot",
                                    "item"
                                ],
                                "properties": {
                                    "slot": {
                                        "enum": [
                                            "head",
                                            "hand_l",
                                            "hand_r"
                                        ]
                                    },
                                    "item": {
                                        "$ref": "#/$defs/tool"
                                    }
                                }
                            }
                        }
                    }
                }
            ]
        },
        "result": {
            "type": "object",
            "additionalProperties": false,
            "required": [
                "id",
                "binding_id",
                "event_ids",
                "kind",
                "subject",
                "value",
                "visible_from_ms",
                "visible_until_ms",
                "min_frames",
                "check",
                "evidence"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/item_id"
                },
                "binding_id": {
                    "$ref": "#/$defs/binding_id"
                },
                "event_ids": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/event_id"
                    }
                },
                "kind": {
                    "enum": [
                        "part_at",
                        "part_attached",
                        "deformation_reached",
                        "surface_visible",
                        "engine_state",
                        "light_state",
                        "joint_value",
                        "actor_pose",
                        "object_state",
                        "held_by",
                        "worn"
                    ]
                },
                "subject": {
                    "$ref": "#/$defs/effector_or_ref"
                },
                "value": {},
                "visible_from_ms": {
                    "$ref": "#/$defs/ms"
                },
                "visible_until_ms": {
                    "type": [
                        "integer",
                        "null"
                    ],
                    "minimum": 0,
                    "maximum": 600000
                },
                "min_frames": {
                    "type": "integer",
                    "minimum": 1,
                    "maximum": 1440
                },
                "check": {
                    "enum": [
                        "state",
                        "state+render"
                    ]
                },
                "evidence": {
                    "$ref": "#/$defs/evidence"
                }
            }
        }
    }
};
