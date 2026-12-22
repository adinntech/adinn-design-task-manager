<?php

namespace App\Support\Designer;

/**
 * The six verification stages a Designer completes before the first "Move to Operations". Separate
 * from the seven-stage Operations review (App\Support\Operations\ReviewChecklist).
 */
final class HandoverChecklist
{
    public const STAGES = [
        'client_content' => [
            'label' => 'Client Details & Content Verification',
            'short' => 'Client & Content',
            'items' => [
                'project_number' => 'Project number is correct.',
                'text_spelling' => 'All text and spelling are correct.',
                'contact_details' => 'Contact numbers and other details are correct.',
                'logos_brands' => 'Logos and brand names are correct.',
                'no_old_details' => 'No old client or dealer details remain in the artwork.',
            ],
        ],
        'size_dimension' => [
            'label' => 'Size & Dimension Verification',
            'short' => 'Size & Dimension',
            'items' => [
                'width' => 'Width is correct.',
                'height' => 'Height is correct.',
                'units' => 'Measurement units (feet/inches/mm) are correct.',
                'size_matches' => 'Artwork size matches the approved requirement.',
            ],
        ],
        'media_material' => [
            'label' => 'Media & Material Verification',
            'short' => 'Media & Material',
            'items' => [
                'media_type' => 'Media type matches the BD requirement.',
                'finishing' => 'Vinyl, lamination and other finishing requirements are specified.',
                'communicated' => 'Material and media details are clearly communicated to the Printing Team.',
            ],
        ],
        'design_quality' => [
            'label' => 'Design & Artwork Quality Verification',
            'short' => 'Design & Quality',
            'items' => [
                'latest_design' => 'Latest approved design is used.',
                'images_clear' => 'Images are clear and high resolution.',
                'colours' => 'Colours are correct.',
                'fonts' => 'Fonts and typography are correct.',
                'text_not_cut' => 'Text is not cut off.',
            ],
        ],
        'reference_matching' => [
            'label' => 'Reference & Requirement Matching',
            'short' => 'Reference Matching',
            'items' => [
                'matches_brief' => 'Artwork matches the BD-approved brief.',
                'references_followed' => 'Reference images and attachments are followed.',
                'corrections_done' => 'Client corrections have been incorporated.',
            ],
        ],
        'final_file' => [
            'label' => 'Final Printing File Verification',
            'short' => 'Final Printing File',
            'items' => [
                'correct_file' => 'Correct final file is selected.',
                'file_format' => 'File format is suitable for printing.',
                'file_named' => 'File is clearly named with the project number and client name.',
            ],
        ],
    ];

    /** @return list<string> */
    public static function stageKeys(): array
    {
        return array_keys(self::STAGES);
    }

    public static function hasStage(string $stage): bool
    {
        return isset(self::STAGES[$stage]);
    }

    /** @return array<string, string> item key => label */
    public static function items(string $stage): array
    {
        return self::STAGES[$stage]['items'] ?? [];
    }
}
