<?php

namespace App\Support\Operations;

use Illuminate\Support\Str;

/**
 * The six Operational verification stages of the Job Review page and their checklists (wording as
 * specified by the business; never reword an item). Every item is marked with a tick (Passed) or a
 * cross (Failed); an item not marked yet is empty. Each item has exactly one failure reason
 * (`item_reasons`): crossing the item selects that reason, ticking it removes it. `reasons` is the
 * stage's full reason list: the item reasons plus extra reasons the reviewer may add by hand. Keys are stored in operations_review_stages / operations_review_items /
 * operations_correction_remarks, so never rename an existing key: add a new one instead.
 *
 * Only these six stages exist. Reviews saved under the earlier checklists are removed by the
 * 2026_12_23 migration; any other stored key is shown as a readable label of the key itself.
 */
final class ReviewChecklist
{
    public const STAGES = [
        'content_verification' => [
            'label' => 'Client Details & Content Verification',
            'short' => 'Client Details & Content',
            'goal' => 'Confirm the project number, text, contact details and branding.',
            'items' => [
                'project_number' => 'Project number is correct.',
                'text_spelling' => 'All text and spelling are correct.',
                'contact_details' => 'Contact numbers and other details are correct.',
                'logos_brands' => 'Logos and brand names are correct.',
                'old_details_removed' => 'No old client or dealer details remain in the artwork.',
            ],
            'reasons' => [
                'wrong_project_number' => 'Wrong project number',
                'spelling_error' => 'Spelling or text error',
                'incorrect_contact_details' => 'Incorrect contact details',
                'incorrect_logo_brand' => 'Incorrect logo or brand name',
                'old_details_present' => 'Old client or dealer details present',
                'grammar_issue' => 'Grammar issue',
            ],
            'item_reasons' => [
                'project_number' => 'wrong_project_number',
                'text_spelling' => 'spelling_error',
                'contact_details' => 'incorrect_contact_details',
                'logos_brands' => 'incorrect_logo_brand',
                'old_details_removed' => 'old_details_present',
            ],
        ],
        'size_dimension_check' => [
            'label' => 'Size & Dimension Verification',
            'short' => 'Size & Dimension',
            'goal' => 'Confirm the width, height, units and artwork size.',
            'items' => [
                'width' => 'Width is correct.',
                'height' => 'Height is correct.',
                'measurement_units' => 'Measurement units (feet/inches/mm) are correct.',
                'artwork_size' => 'Artwork size matches the approved requirement.',
            ],
            'reasons' => [
                'incorrect_width' => 'Incorrect width',
                'incorrect_height' => 'Incorrect height',
                'wrong_units' => 'Wrong measurement units',
                'size_mismatch' => 'Artwork size does not match the requirement',
                'incorrect_square_feet' => 'Incorrect square feet',
            ],
            'item_reasons' => [
                'width' => 'incorrect_width',
                'height' => 'incorrect_height',
                'measurement_units' => 'wrong_units',
                'artwork_size' => 'size_mismatch',
            ],
        ],
        'media_material_check' => [
            'label' => 'Media & Material Verification',
            'short' => 'Media & Material',
            'goal' => 'Confirm the media type, finishing and material details.',
            'items' => [
                'media_type' => 'Media type matches the BD requirement.',
                'finishing' => 'Vinyl, lamination and other finishing requirements are specified.',
                'material_communicated' => 'Material and media details are clearly communicated to the printing team.',
            ],
            'reasons' => [
                'wrong_media_type' => 'Wrong media type',
                'finishing_not_specified' => 'Finishing requirements not specified',
                'material_details_unclear' => 'Material details unclear',
                'material_unavailable' => 'Material not available',
            ],
            'item_reasons' => [
                'media_type' => 'wrong_media_type',
                'finishing' => 'finishing_not_specified',
                'material_communicated' => 'material_details_unclear',
            ],
        ],
        'artwork_quality_check' => [
            'label' => 'Design & Artwork Quality Verification',
            'short' => 'Design & Artwork Quality',
            'goal' => 'Confirm the design version, image quality, colours and typography.',
            'items' => [
                'latest_design' => 'Latest approved design is used.',
                'image_quality' => 'Images are clear and high resolution.',
                'colours' => 'Colours are correct.',
                'fonts_typography' => 'Fonts and typography are correct.',
                'text_not_cut' => 'Text is not cut off.',
            ],
            'reasons' => [
                'old_design_used' => 'Old design version used',
                'low_resolution' => 'Low-resolution images',
                'incorrect_colours' => 'Incorrect colours',
                'font_issue' => 'Font or typography issue',
                'text_cut_off' => 'Text cut off',
                'colour_code_mismatch' => 'Colour code mismatch',
            ],
            'item_reasons' => [
                'latest_design' => 'old_design_used',
                'image_quality' => 'low_resolution',
                'colours' => 'incorrect_colours',
                'fonts_typography' => 'font_issue',
                'text_not_cut' => 'text_cut_off',
            ],
        ],
        'reference_matching_check' => [
            'label' => 'Reference & Requirement Matching',
            'short' => 'Reference & Requirement',
            'goal' => 'Confirm the artwork follows the brief, references and client corrections.',
            'items' => [
                'brief_match' => 'Artwork matches the BD-approved brief.',
                'references_followed' => 'Reference images and attachments are followed.',
                'client_corrections' => 'Client corrections have been incorporated.',
            ],
            'reasons' => [
                'brief_mismatch' => 'Does not match the approved brief',
                'references_not_followed' => 'References not followed',
                'corrections_missing' => 'Client corrections missing',
                'required_elements_missing' => 'Required elements missing',
            ],
            'item_reasons' => [
                'brief_match' => 'brief_mismatch',
                'references_followed' => 'references_not_followed',
                'client_corrections' => 'corrections_missing',
            ],
        ],
        'final_file_check' => [
            'label' => 'Final Printing File Verification',
            'short' => 'Final Printing File',
            'goal' => 'Confirm the final file, its format and its name.',
            'items' => [
                'correct_final_file' => 'Correct final file is selected.',
                'print_format' => 'File format is suitable for printing.',
                'file_naming' => 'File is clearly named with the project number and client name.',
            ],
            'reasons' => [
                'wrong_final_file' => 'Wrong final file',
                'unsuitable_format' => 'Unsuitable file format',
                'incorrect_file_name' => 'Incorrect file name',
                'file_corrupted' => 'File corrupted or will not open',
            ],
            'item_reasons' => [
                'correct_final_file' => 'wrong_final_file',
                'print_format' => 'unsuitable_format',
                'file_naming' => 'incorrect_file_name',
            ],
        ],
    ];

    public const FIRST_STAGE = 'content_verification';

    /** The last stage: never carried over to a rework cycle, it is always checked again. */
    public const FINAL_STAGE = 'final_file_check';


    /** @return array<int, string> */
    public static function stageKeys(): array
    {
        return array_keys(self::STAGES);
    }

    public static function count(): int
    {
        return count(self::STAGES);
    }

    public static function hasStage(?string $stage): bool
    {
        return is_string($stage) && isset(self::STAGES[$stage]);
    }

    public static function stageLabel(?string $stage): string
    {
        return self::STAGES[$stage]['label'] ?? Str::headline((string) $stage);
    }

    /** 1-based stage number. */
    public static function stageNumber(string $stage): int
    {
        return (int) array_search($stage, self::stageKeys(), true) + 1;
    }

    /** @return array<string, string> */
    public static function items(string $stage): array
    {
        return self::STAGES[$stage]['items'] ?? [];
    }

    public static function itemLabel(string $stage, string $item): string
    {
        return self::STAGES[$stage]['items'][$item] ?? Str::headline($item);
    }

    /** @return array<string, string> reason key => label, only for this stage */
    public static function reasons(string $stage): array
    {
        return self::STAGES[$stage]['reasons'] ?? [];
    }

    public static function reasonLabel(string $stage, ?string $reason): ?string
    {
        return $reason === null ? null : (self::STAGES[$stage]['reasons'][$reason] ?? null);
    }

    /**
     * The reasons of a selection, in the stage's order, without duplicates or unknown keys.
     *
     * @param  array<int, mixed>  $reasons
     * @return array<int, string>
     */
    public static function orderReasons(string $stage, array $reasons): array
    {
        return array_values(array_intersect(array_keys(self::reasons($stage)), array_filter($reasons, 'is_string')));
    }

    /** The failure reason key of one checklist item (null for an unknown item). */
    public static function reasonFor(string $stage, string $item): ?string
    {
        return self::STAGES[$stage]['item_reasons'][$item] ?? null;
    }

    /**
     * The reasons that can be selected in this stage's dropdown: one per checklist item, in item order.
     *
     * @return array<string, array{label: string, item: string}> reason key => label and its item key
     */
    public static function itemReasons(string $stage): array
    {
        $out = [];
        foreach (self::STAGES[$stage]['item_reasons'] ?? [] as $item => $reason) {
            $out[$reason] = ['label' => self::STAGES[$stage]['reasons'][$reason], 'item' => $item];
        }

        return $out;
    }

    /**
     * The reasons that must be selected for these failed items, in checklist order, without duplicates.
     *
     * @param  array<int, string>  $failedItems
     * @return array<int, string>
     */
    public static function reasonsForFailed(string $stage, array $failedItems): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($item) => self::reasonFor($stage, $item),
            array_values(array_intersect(array_keys(self::items($stage)), $failedItems)),
        ))));
    }
}
