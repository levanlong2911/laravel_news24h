<?php

declare(strict_types=1);

namespace App\Video\Locations;

final class LocationReferencePrompt
{
    public const VERSION = 'phase5-background-prompt-v3';

    /** @var string the composer of the story world release (planner moto-locations-plan-v6): the same parts in the same order as VERSION, each part ended once — a trailing comma, semicolon or colon the answer left is dropped before the full stop — and a part with no text never leaves its label behind. Selected by the reference variant of the planner ('composer'); a set composed under VERSION keeps its prompts and hash */
    public const VERSION_V4 = 'phase5-background-prompt-v4';

    /** @var string the composer of an environment release (planner moto-locations-plan-v7): the parts of one camera in the order the plan gives them, each ended once as under VERSION_V4; the same words are sent for the standard plate of a place and for a variant of it */
    public const VERSION_V5 = 'phase5-background-prompt-v5';

    /** @var list<string> the composers compose() knows */
    public const VERSIONS = [self::VERSION, self::VERSION_V4, self::VERSION_V5];

    public const TASK = 'location_reference';

    public const OPERATION = 'location_reference';

    /**
     * @param  array<string, mixed>  $row  one row of MotoLocationPlanner::plan()
     * @param  array{labels: array<string, string>, style: array<string, string>, suffix: array<string, string>, part_separator?: string, label_separator?: string}  $config  video.superyacht.locations.reference
     * @param  string  $version  the composer the reference variant of the plan names (VERSIONS); VERSION when it names none
     * @return string the whole prompt of one background: the style of its kind (open water has its own), every part of the row in order behind its configured label, then the suffix of its kind. The parts are joined by the part separator of the configuration and each label is followed by its label separator; a configuration that states neither joins both with one space
     *
     * @throws \InvalidArgumentException when the version is not a composer this class knows
     */
    public static function compose(array $row, array $config, string $version = self::VERSION): string
    {
        if (! in_array($version, self::VERSIONS, true)) {
            throw new \InvalidArgumentException('Bộ ghép prompt ảnh nền '.$version.' không có trong LocationReferencePrompt::VERSIONS.');
        }

        $clean = $version !== self::VERSION;
        $sentence = $clean ? self::endedOnce(...) : self::sentence(...);
        $partSeparator = (string) ($config['part_separator'] ?? ' ');
        $labelSeparator = (string) ($config['label_separator'] ?? ' ');
        $parts = [$sentence((string) ($config['style'][$row['style'] ?? $row['kind']] ?? $config['style'][$row['kind']]))];

        foreach ((array) $row['prompt_parts'] as $part) {
            $text = $sentence((string) $part['text']);

            if ($clean && $text === '') {
                continue;
            }

            $label = $config['labels'][$part['key']] ?? null;
            $parts[] = ($label === null ? '' : $label.$labelSeparator).$text;
        }

        $parts[] = $sentence((string) $config['suffix'][$row['kind']]);

        return implode($partSeparator, $parts);
    }

    private static function sentence(string $text): string
    {
        $text = trim($text);

        return $text === '' || preg_match('/[.!?]$/u', $text) === 1 ? $text : $text.'.';
    }

    /** @return string the text with the commas, semicolons and colons left at its end dropped, then ended by one full stop unless it already ends a sentence */
    private static function endedOnce(string $text): string
    {
        return self::sentence((string) preg_replace('/[\s,;:]+$/u', '', trim($text)));
    }
}
