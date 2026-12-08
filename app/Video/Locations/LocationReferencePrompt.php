<?php

declare(strict_types=1);

namespace App\Video\Locations;

final class LocationReferencePrompt
{
    public const VERSION = 'phase5-background-prompt-v3';

    public const TASK = 'location_reference';

    public const OPERATION = 'location_reference';

    /**
     * @param  array<string, mixed>  $row  one row of LocationReferencePlanner::plan()
     * @param  array{labels: array<string, string>, style: array<string, string>, suffix: array<string, string>, part_separator?: string, label_separator?: string}  $config  video.superyacht.locations.reference
     * @return string the whole prompt of one background: the style of its kind (open water has its own), every part of the row in order behind its configured label, then the suffix of its kind. The parts are joined by the part separator of the configuration and each label is followed by its label separator; a configuration that states neither joins both with one space
     */
    public static function compose(array $row, array $config): string
    {
        $partSeparator = (string) ($config['part_separator'] ?? ' ');
        $labelSeparator = (string) ($config['label_separator'] ?? ' ');
        $parts = [self::sentence((string) ($config['style'][$row['style'] ?? $row['kind']] ?? $config['style'][$row['kind']]))];

        foreach ((array) $row['prompt_parts'] as $part) {
            $label = $config['labels'][$part['key']] ?? null;
            $parts[] = ($label === null ? '' : $label.$labelSeparator).self::sentence((string) $part['text']);
        }

        $parts[] = self::sentence((string) $config['suffix'][$row['kind']]);

        return implode($partSeparator, $parts);
    }

    private static function sentence(string $text): string
    {
        $text = trim($text);

        return $text === '' || preg_match('/[.!?]$/u', $text) === 1 ? $text : $text.'.';
    }
}
