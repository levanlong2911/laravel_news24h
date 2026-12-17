<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

/**
 * The materials of one part, read from the surfaces the design lists for it: the words of `material` name a family, the
 * words of `finish` how it is worked, and a palette colour replaces the colour of the family. A surface with no known word
 * takes the default of the kind of part and is reported. A recipe asks for a family or a place in the list, never for the
 * name of an element; of a name only the words for an edge are read, and only to draw that zone narrower (cuts()).
 */
final class Surfaces
{
    /** @var array<string, list<string>> the words that name a family, in the order they are tried */
    private const FAMILIES = [
        'composite' => ['fibreglass', 'fiberglass', 'glass fibre', 'glass fiber', 'carbon', 'composite', 'kevlar'],
        'rubber' => ['rubber', 'elastomer', 'silicone'],
        'leather' => ['leather', 'suede', 'hide', 'alcantara', 'vinyl'],
        'cloth' => ['fabric', 'canvas', 'cloth', 'textile', 'cotton', 'foam', 'felt'],
        'paper' => ['paper', 'gauze'],
        'glass' => ['glass', 'polycarbonate', 'acrylic', 'perspex', 'plexiglas'],
        'copper' => ['copper'],
        'brass' => ['brass', 'gold'],
        'bronze' => ['bronze'],
        'chrome' => ['chrome', 'chromium', 'nickel'],
        'stainless' => ['stainless steel', 'stainless', 'inox'],
        'titanium' => ['titanium'],
        'aluminium' => ['aluminium', 'aluminum', 'alloy', 'magnesium', 'billet'],
        'steel' => ['steel', 'chromoly'],
        'iron' => ['iron'],
        'wood' => ['wood', 'oak', 'walnut', 'timber'],
        'plastic' => ['plastic', 'nylon', 'polymer', 'resin', 'abs', 'tpu'],
    ];

    /** @var array<string, array{color: string, roughness: float, metalness: float, finish: string}> */
    private const LOOKS = [
        'composite' => ['color' => '#26272A', 'roughness' => 0.42, 'metalness' => 0.1, 'finish' => 'plain'],
        'rubber' => ['color' => '#1B1B1C', 'roughness' => 0.88, 'metalness' => 0.0, 'finish' => 'rubber'],
        'leather' => ['color' => '#2A211D', 'roughness' => 0.6, 'metalness' => 0.0, 'finish' => 'leather'],
        'cloth' => ['color' => '#34343A', 'roughness' => 0.92, 'metalness' => 0.0, 'finish' => 'leather'],
        'paper' => ['color' => '#B9A77E', 'roughness' => 0.95, 'metalness' => 0.0, 'finish' => 'plain'],
        'glass' => ['color' => '#DDE6EA', 'roughness' => 0.05, 'metalness' => 0.0, 'finish' => 'glass'],
        'copper' => ['color' => '#B87245', 'roughness' => 0.3, 'metalness' => 1.0, 'finish' => 'plain'],
        'brass' => ['color' => '#C9A24A', 'roughness' => 0.28, 'metalness' => 1.0, 'finish' => 'plain'],
        'bronze' => ['color' => '#9A6B3A', 'roughness' => 0.38, 'metalness' => 1.0, 'finish' => 'plain'],
        'chrome' => ['color' => '#D6D9DC', 'roughness' => 0.08, 'metalness' => 1.0, 'finish' => 'plain'],
        'stainless' => ['color' => '#BFC2C5', 'roughness' => 0.3, 'metalness' => 1.0, 'finish' => 'plain'],
        'titanium' => ['color' => '#9C9690', 'roughness' => 0.36, 'metalness' => 1.0, 'finish' => 'plain'],
        'aluminium' => ['color' => '#B4B7BB', 'roughness' => 0.38, 'metalness' => 1.0, 'finish' => 'plain'],
        'steel' => ['color' => '#85888C', 'roughness' => 0.42, 'metalness' => 1.0, 'finish' => 'plain'],
        'iron' => ['color' => '#595B5E', 'roughness' => 0.6, 'metalness' => 0.9, 'finish' => 'cast'],
        'wood' => ['color' => '#6B4423', 'roughness' => 0.55, 'metalness' => 0.0, 'finish' => 'gloss'],
        'plastic' => ['color' => '#232427', 'roughness' => 0.55, 'metalness' => 0.0, 'finish' => 'plain'],
    ];

    /** @var list<string> the families that are metal and take paint, anodising or patina */
    private const METALS = ['copper', 'brass', 'bronze', 'chrome', 'stainless', 'titanium', 'aluminium', 'steel', 'iron'];

    /** @var list<string> the metals shown for their own colour: a lacquer over them stays clear */
    private const SHOWN = ['copper', 'brass', 'bronze'];

    /** @var array<string, string> colour words of a finish, used when the surface names no palette colour */
    private const COLOURS = ['graphite' => '#3C3E42', 'gunmetal' => '#4A4D52', 'charcoal' => '#2E2F33', 'black' => '#1A1A1B', 'red' => '#8C1216', 'amber' => '#D07A1C', 'orange' => '#C9601C', 'white' => '#E6E6E3', 'smoked' => '#34302E'];

    /** @var array<string, string> colour words of a hide, read as whole words */
    private const HIDES = ['cognac' => '#7A4226', 'tan' => '#8E5E3A', 'chestnut' => '#6A3A22', 'oxblood' => '#5A1A1E', 'burgundy' => '#5B1B26', 'brown' => '#5A3824', 'cream' => '#D8C8A8'];

    /** @var array<string, string> the family a part kind is made of when its design names none */
    private const DEFAULTS = [
        'seat' => 'leather', 'fuel_tank' => 'aluminium', 'exhaust' => 'stainless', 'frame' => 'steel', 'swingarm' => 'steel', 'side_stand' => 'steel',
        'rear_suspension' => 'steel', 'final_drive' => 'rubber', 'headlight' => 'aluminium', 'taillight' => 'glass', 'turn_signal' => 'glass', 'electrics' => 'plastic',
    ];

    /** @var list<array{families: list<string>, text: string, color_id: ?string, finish: string, label: string, narrow: bool, material: array<string, mixed>}> */
    private array $surfaces = [];

    /** @var list<string> */
    private array $assumptions = [];

    /** @param  array<string, mixed>  $source  the part of the design */
    public function __construct(array $source, array $design, private readonly string $kind)
    {
        $palette = array_column((array) ($design['motorcycle']['palette'] ?? []), null, 'id');
        foreach ((array) ($source['surfaces'] ?? []) as $surface) {
            if (! is_array($surface)) {
                continue;
            }
            $text = trim((string) ($surface['material'] ?? ''));
            $finish = trim((string) ($surface['finish'] ?? ''));
            $families = self::families($text);
            if ($families === []) {
                $families = [self::DEFAULTS[$kind] ?? 'aluminium'];
                $this->assumptions[] = 'Material "'.($text === '' ? '(none given)' : $text)."\" names no known family: drawn as {$families[0]}, the default of the kind {$kind}.";
            }
            $hex = $palette[$surface['color_id'] ?? '']['hex'] ?? null;
            $hex = is_string($hex) && preg_match('/^#[0-9a-f]{6}$/i', $hex) === 1 ? $hex : null;
            $label = trim($text.($finish === '' ? '' : ' / '.$finish));
            $material = self::look($families[0], $text, $finish, $hex, $hex === null ? null : (string) $surface['color_id'], $label === '' ? $kind : $label);
            if ($families[0] === 'leather' && $hex === null && ($hide = self::hide($design, $kind, $text.' '.$finish)) !== null) {
                $material['color'] = self::HIDES[$hide];
                $this->assumptions[] = "The colour of the leather is the word \"{$hide}\" of the design, which gives no palette colour for it.";
            }
            $this->surfaces[] = [
                'families' => $families, 'text' => mb_strtolower($text), 'color_id' => $hex === null ? null : (string) $surface['color_id'], 'finish' => $finish, 'label' => $label === '' ? $kind : $label,
                'narrow' => preg_match('/\b(edge|bead|lip|foot|hem|rim)\b/i', (string) ($surface['element'] ?? '')) === 1,
                'material' => $material,
            ];
        }
        if ($this->surfaces === []) {
            $family = self::DEFAULTS[$kind] ?? 'aluminium';
            $this->surfaces[] = ['families' => [$family], 'text' => '', 'color_id' => null, 'finish' => '', 'label' => "default {$family}", 'narrow' => false, 'material' => self::look($family, '', '', null, null, "default {$family}")];
            $this->assumptions[] = "The design gives the part no surface: drawn as {$family}, the default of the kind {$kind}.";
        }
    }

    /** @return list<string> what was not read from the design */
    public function assumptions(): array
    {
        return $this->assumptions;
    }

    /** @return array<string, mixed> the material of the first surface */
    public function first(): array
    {
        return $this->surfaces[0]['material'];
    }

    /** @return array<string, mixed>|null the material of the first surface made of one of the families, drawn as that family; null when there is none */
    public function of(string ...$families): ?array
    {
        foreach ($this->surfaces as $surface) {
            foreach ($surface['families'] as $i => $family) {
                if (in_array($family, $families, true)) {
                    return $i === 0 ? $surface['material'] : self::look($family, $surface['text'], $surface['finish'], null, null, $surface['label']);
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null the material of the n-th surface (from 0) made of none of the families */
    public function notOf(int $n, string ...$families): ?array
    {
        $rest = array_values(array_filter($this->surfaces, static fn (array $s): bool => ! in_array($s['families'][0], $families, true)));

        return $rest[$n]['material'] ?? null;
    }

    /** @return int how many surfaces the design lists */
    public function count(): int
    {
        return count($this->surfaces);
    }

    /**
     * Surfaces side by side in the list that are the same material in different palette colours: the zones of one body, from its top to its underside.
     *
     * @return list<array<string, mixed>> the materials of the zones, at least two, or none
     */
    public function zones(): array
    {
        [$from, $to] = $this->zoneRange();

        return array_map(static fn (array $s): array => $s['material'], array_slice($this->surfaces, $from, $to - $from));
    }

    /** @return list<float> the shares of the way from the top to the underside at which each zone gives way to the next: even ones, a zone the design calls an edge, a bead or a foot a third as wide */
    public function cuts(): array
    {
        [$from, $to] = $this->zoneRange();
        $wide = array_map(static fn (array $s): float => $s['narrow'] ? 0.34 : 1.0, array_slice($this->surfaces, $from, $to - $from));
        $cuts = [];
        for ($i = 1; $i < count($wide); $i++) {
            $cuts[] = array_sum(array_slice($wide, 0, $i)) / array_sum($wide);
        }

        return $cuts;
    }

    /** @return array<string, mixed>|null the material of the first metal surface that is no zone and, without zones, is not the first surface */
    public function trim(): ?array
    {
        [$from, $to] = $this->zoneRange();
        foreach ($this->surfaces as $i => $surface) {
            if (($i >= $from && $i < $to) || ($to === $from && $i === 0) || ! in_array($surface['families'][0], self::METALS, true)) {
                continue;
            }

            return $surface['material'];
        }

        return null;
    }

    /** @return array<string, mixed>|null the bare, cut metal of the part when a finish of it speaks of machined or cut metal */
    public function cut(): ?array
    {
        foreach ($this->surfaces as $surface) {
            if (preg_match('/machined|cut back|turned|diamond/i', $surface['finish']) === 1 && in_array($surface['families'][0], self::METALS, true)) {
                return ['color' => '#C6C9CC', 'roughness' => 0.24, 'metalness' => 1.0, 'label' => $surface['label'], 'finish' => 'machined'];
            }
        }

        return null;
    }

    /** @return array<string, mixed> a material the design does not describe, named for what it is */
    public static function plain(string $family, string $label, array $over = []): array
    {
        return $over + ['label' => $label] + self::LOOKS[$family];
    }

    /** @return array<string, mixed> bright turned metal: bolts, caps, hardware the design does not name */
    public static function bare(): array
    {
        return ['color' => '#BEC1C4', 'roughness' => 0.26, 'metalness' => 1.0, 'label' => 'hardware: machined steel', 'finish' => 'machined'];
    }

    /** @return array<string, mixed> dark hardware the design does not name */
    public static function dark(): array
    {
        return ['color' => '#242528', 'roughness' => 0.52, 'metalness' => 0.55, 'label' => 'hardware: black steel', 'finish' => 'powder'];
    }

    /** @return array<string, mixed> the same rubber with the tread of a tyre */
    public static function tread(array $rubber): array
    {
        return ['finish' => 'tread', 'metalness' => 0.0, 'roughness' => max(0.78, $rubber['roughness'])] + $rubber;
    }

    /**
     * The lit face of a lamp: solid enough to be seen as a lamp when it is off.
     *
     * @param  array<string, mixed>|null  $glass  the glass of the design
     * @param  string  $color  of a lamp whose glass names no colour
     * @return array<string, mixed>
     */
    public static function lens(?array $glass, string $color): array
    {
        $own = $glass !== null && $glass['color'] !== self::LOOKS['glass']['color'] ? $glass['color'] : $color;

        return ['color' => $own, 'roughness' => 0.12, 'metalness' => 0.0, 'label' => $glass['label'] ?? 'lamp lens', 'finish' => 'lens'] + (isset($glass['color_id']) ? ['color_id' => $glass['color_id']] : []);
    }

    /** @return array{0: int, 1: int} the first and the one after the last index of the zones */
    private function zoneRange(): array
    {
        $count = count($this->surfaces);
        for ($from = 0; $from < $count; $from++) {
            $to = $from + 1;
            while ($to < $count && $this->surfaces[$from]['color_id'] !== null && $this->surfaces[$to]['color_id'] !== null && $this->surfaces[$to]['text'] === $this->surfaces[$from]['text'] && $this->surfaces[$to]['text'] !== '') {
                $to++;
            }
            if ($to - $from > 1) {
                return [$from, min($to, $from + 3)];
            }
        }

        return [0, 0];
    }

    /** @return string|null the colour word of a hide: of the surface itself, else of the row for this kind of part in the material list of the motorcycle */
    private static function hide(array $design, string $kind, string $own): ?string
    {
        $texts = [$own];
        foreach ((array) ($design['motorcycle']['materials'] ?? []) as $row) {
            if (is_array($row) && preg_match('/\b'.preg_quote(str_replace('_', ' ', $kind), '/').'\b/i', (string) ($row['element'] ?? '')) === 1 && (self::families((string) ($row['material'] ?? ''))[0] ?? null) === 'leather') {
                $texts[] = ($row['material'] ?? '').' '.($row['finish'] ?? '');
            }
        }
        foreach ($texts as $text) {
            foreach (array_keys(self::HIDES) as $word) {
                if (preg_match('/\b'.$word.'\b/i', $text) === 1) {
                    return $word;
                }
            }
        }

        return null;
    }

    /** @return list<string> the families a material text names, in the order of the text */
    private static function families(string $text): array
    {
        $found = [];
        $rest = mb_strtolower($text);
        foreach (self::FAMILIES as $family => $words) {
            foreach ($words as $word) {
                $at = preg_match('/\b'.preg_quote($word, '/').'/', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : null;
                if ($at !== null) {
                    $found[$family] = $at;
                    // What one family has read, another does not read again: stainless steel is no steel, glass fibre no glass.
                    $rest = substr_replace($rest, str_repeat(' ', strlen($word)), $at, strlen($word));
                    break;
                }
            }
        }
        asort($found);

        return array_keys($found);
    }

    /**
     * @return array<string, mixed> a material of Moto3DModel@1.1.0
     */
    private static function look(string $family, string $text, string $finish, ?string $hex, ?string $colorId, string $label): array
    {
        $look = self::LOOKS[$family];
        $metal = in_array($family, self::METALS, true);
        $says = static fn (string $words): bool => preg_match('/\b('.$words.')/i', $finish) === 1;
        if (preg_match('/\bcast\b/i', $text) === 1 && $metal) {
            $look = ['roughness' => 0.5, 'finish' => 'cast'] + $look;
        }
        if ($says('semi-matte|eggshell')) {
            $look['roughness'] = 0.56;
        } elseif ($says('matte|matt')) {
            $look['roughness'] = max($look['roughness'], 0.66);
        } elseif ($says('satin')) {
            $look['roughness'] = $metal ? 0.4 : $look['roughness'];
        } elseif ($says('polish|mirror|bright')) {
            $look = ['roughness' => $metal ? 0.1 : 0.3, 'finish' => $metal ? 'plain' : $look['finish']] + $look;
        }
        if ($metal) {
            if ($says('brush')) {
                $look = ['roughness' => 0.44, 'finish' => 'brushed'] + $look;
            } elseif ($says('machin|turned|knurl')) {
                $look = ['roughness' => $says('satin') ? 0.36 : 0.28, 'finish' => 'machined'] + $look;
            }
            if ($says('anodi')) {
                $look = ['metalness' => 0.8, 'finish' => $look['finish'] === 'brushed' ? 'brushed' : 'plain'] + $look;
            }
            $painted = $says('gloss|enamel|lacquer|clear|paint|pearl|candy|flake|layered');
            $coated = $says('powder|ceramic|e-coat');
            if (in_array($family, self::SHOWN, true)) {
                $look = match (true) {
                    $says('patina|verdigris|oxid') => ['metalness' => 0.25, 'roughness' => 0.62, 'finish' => 'plain'] + $look,
                    $says('brown|chemical|aged') => ['metalness' => 0.9, 'roughness' => 0.36, 'finish' => $painted ? 'gloss' : 'plain'] + $look,
                    $painted => ['roughness' => min($look['roughness'], 0.24), 'finish' => 'gloss'] + $look,
                    default => $look,
                };
            } elseif ($coated) {
                $look = ['metalness' => 0.1, 'roughness' => 0.5, 'finish' => 'powder', 'color' => '#2B2C2F'] + $look;
            } elseif ($painted) {
                $soft = $says('satin|pearl|matte');
                $look = ['metalness' => $says('pearl|flake|candy|layered') ? 0.35 : 0.0, 'roughness' => $soft ? 0.4 : 0.28, 'finish' => $soft ? 'plain' : 'gloss'] + $look;
            } elseif ($hex !== null && ! $says('brush|machin|turned|knurl|anodi|polish') && in_array($family, ['aluminium', 'steel', 'iron'], true) && ! self::metallic($hex)) {
                $look = ['metalness' => 0.35] + $look;
            }
        }
        if ($hex === null && $says('hidden|concealed')) {
            $look = ['color' => '#242528', 'roughness' => 0.6, 'metalness' => $metal ? 0.5 : 0.0, 'finish' => 'plain'] + $look;
        }
        $colour = null;
        foreach (self::COLOURS as $word => $value) {
            if ($hex === null && $says($word)) {
                $colour = $value;
                $word === 'smoked' && ($says('red') && $colour = '#6E1014');
                break;
            }
        }
        // The colour of a patina is its own: without a palette colour the metal under it is shown.
        $look['color'] = strtoupper($hex ?? $colour ?? $look['color']);

        return ['color' => $look['color'], 'roughness' => $look['roughness'], 'metalness' => $look['metalness'], 'label' => $label, 'finish' => $look['finish']] + ($colorId === null ? [] : ['color_id' => $colorId]);
    }

    /** @return bool whether a colour is warm enough to be the metal itself (bronze, brass, copper tones) rather than a paint over it */
    private static function metallic(string $hex): bool
    {
        [$r, $g, $b] = [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];

        return $r > $g && $g > $b && $r - $b > 60 && $r > 110 && $g < 190;
    }
}
