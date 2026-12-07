<?php

namespace App\Enums;

use App\Traits\EnumTrait;

enum PlanningStageName: string
{
    use EnumTrait;

    case INSPIRATION = 'inspiration';
    case CONCEPT = 'concept';
    case ANCHOR_PROMPT = 'anchor_prompt';
    case SCREENPLAY = 'screenplay';
    case SCREENPLAY_FOUNDATION = 'screenplay_foundation';
    case SCREENPLAY_CHARACTERS = 'screenplay_characters';
    case SCREENPLAY_LOCATIONS = 'screenplay_locations';
    case SCENE_PLAN = 'scene_plan';
    case FINALIZE = 'finalize';
    case REFERENCE_PROMPT = 'reference_prompt';
    case VESSEL_DESIGN = 'vessel_design';
    case DESIGN_DNA = 'design_dna';
    case YACHT_DESIGN = 'yacht_design';
    case MODEL_SHEET = 'model_sheet';
    case MODEL_SHEET_REVIEW = 'model_sheet_review';
    case MODEL_SHEET_PROMPT = 'model_sheet_prompt';
    case MODEL_SHEET_PROMPT_APPROVAL = 'model_sheet_prompt_ok';
    case SCRIPT = 'script';
    case SCRIPT_IDEAS = 'script_ideas';
    case LOCATIONS = 'locations';
    case SCENES = 'scenes';
    case SHOTS = 'shots';
    case REFERENCE_REVIEW = 'reference_review';
    case CLIP_PLAN = 'clip_plan';
    case FILM_PLAN = 'film_plan';
    case FILM_EDIT_PLAN = 'film_edit_plan';
    case FILM_QC_REPORT = 'film_qc_report';
    case SOCIAL_PACKAGE = 'social_package';
    case SOCIAL_REVIEW = 'social_review';
    case KEYFRAME_PROMPT = 'keyframe_prompt';
    case CLIP_PROMPT = 'clip_prompt';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function next(): ?self
    {
        return match ($this) {
            self::INSPIRATION => self::CONCEPT,
            self::CONCEPT => self::ANCHOR_PROMPT,
            self::ANCHOR_PROMPT => self::SCREENPLAY_FOUNDATION,
            self::SCREENPLAY_FOUNDATION => self::SCREENPLAY,
            self::SCREENPLAY_CHARACTERS => self::SCREENPLAY,
            self::SCREENPLAY_LOCATIONS => self::SCREENPLAY,
            self::SCREENPLAY => self::SCENE_PLAN,
            self::SCENE_PLAN => self::FINALIZE,
            self::FINALIZE => null,
            self::REFERENCE_PROMPT => null,
            self::VESSEL_DESIGN => self::ANCHOR_PROMPT,
            self::DESIGN_DNA => self::YACHT_DESIGN,
            self::YACHT_DESIGN => null,
            self::MODEL_SHEET => self::MODEL_SHEET_REVIEW,
            self::MODEL_SHEET_REVIEW => null,
            self::MODEL_SHEET_PROMPT => self::MODEL_SHEET_PROMPT_APPROVAL,
            self::MODEL_SHEET_PROMPT_APPROVAL => null,
            self::SCRIPT => null,
            self::SCRIPT_IDEAS => self::SCRIPT,
            self::LOCATIONS => null,
            self::SCENES => null,
            self::SHOTS => null,
            self::REFERENCE_REVIEW => null,
            self::CLIP_PLAN => null,
            self::FILM_PLAN => null,
            self::FILM_EDIT_PLAN => null,
            self::FILM_QC_REPORT => null,
            self::SOCIAL_PACKAGE => null,
            self::SOCIAL_REVIEW => null,
            self::KEYFRAME_PROMPT => null,
            self::CLIP_PROMPT => null,
        };
    }
}
