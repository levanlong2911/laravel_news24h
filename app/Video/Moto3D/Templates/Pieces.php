<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use App\Video\Moto3D\Moto3DModelCheck;

/** The pieces of one part while a recipe builds it: each a generator with its place, its material when that is not the material of the part, and its marks. */
final class Pieces
{
    /** @var float metres: what a piece may stand out before it is moved back */
    private const OVER = 0.0002;

    /** @var list<array<string, mixed>> */
    private array $children = [];

    /** @var list<array{joint: string, from: list<float>, to: list<float>, radius: float}> */
    private array $built = [];

    /** @param  array<string, mixed>  $material  the material of the part */
    public function __construct(public readonly array $material) {}

    /**
     * @param  array<string, mixed>|null  $material  null for the material of the part
     * @param  list<'lens'|'still'>  $marks
     */
    public function add(array $generator, ?array $material = null, array $at = [0.0, 0.0, 0.0], array $turn = [0.0, 0.0, 0.0], array $marks = []): self
    {
        $this->children[] = ['generator' => $generator, 'transform' => Shape::pose($at, $turn)] + ($material === null || $material === $this->material ? [] : ['material' => $material]) + array_fill_keys($marks, true);

        return $this;
    }

    /** A set of pieces of the same part, to be placed together by place(). */
    public function set(): self
    {
        return new self($this->material);
    }

    /** @param  list<'lens'|'still'>  $marks  given to every piece of the set */
    public function place(self $set, array $at = [0.0, 0.0, 0.0], array $turn = [0.0, 0.0, 0.0], array $marks = []): self
    {
        if ($set->children !== []) {
            $children = array_map(static fn (array $child): array => $child + array_fill_keys($marks, true), $set->children);
            $this->children[] = ['generator' => ['type' => 'assembly', 'params' => ['children' => $children]], 'transform' => Shape::pose($at, $turn)];
        }

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->children === [];
    }

    /** @return list<array<string, mixed>> */
    public function children(): array
    {
        return $this->children;
    }

    /**
     * Holds every piece inside the extent: one that stands out is moved back, one longer than the extent is also pressed along that axis.
     *
     * @return float the furthest a piece stood out, in metres
     */
    public function fit(PartFrame $f): float
    {
        $most = 0.0;
        foreach ($this->children as $i => $child) {
            $box = Moto3DModelCheck::bounds(['type' => 'assembly', 'params' => ['children' => [$child]]]);
            $scale = [1.0, 1.0, 1.0];
            $move = [0.0, 0.0, 0.0];
            $over = 0.0;
            foreach ([0, 1, 2] as $axis) {
                [$low, $high] = [$box['min'][$axis], $box['max'][$axis]];
                $over = max($over, $f->min[$axis] - $low, $high - $f->max[$axis]);
                $length = $high - $low;
                $scale[$axis] = $length > $f->size[$axis] ? $f->size[$axis] / $length : 1.0;
                $middle = ($low + $high) / 2;
                $half = $length * $scale[$axis] / 2;
                $move[$axis] = max($f->min[$axis] + $half, min($f->max[$axis] - $half, $middle)) - $scale[$axis] * $middle;
            }
            if ($over <= self::OVER) {
                continue;
            }
            $most = max($most, $over);
            if ($scale === [1.0, 1.0, 1.0]) {
                $this->children[$i]['transform']['position'] = Vec::add($child['transform']['position'], $move);
            } else {
                $this->children[$i] = ['generator' => ['type' => 'assembly', 'params' => ['children' => [$child]]], 'transform' => Shape::pose($move, [0.0, 0.0, 0.0], $scale)];
            }
        }

        return $most;
    }

    /**
     * Reaches every joint of the design the pieces do not reach with a thin straight lug from the nearest piece, as far as the face of the extent when the joint lies outside it.
     *
     * @param  array<string, mixed>|null  $material
     * @return list<string> the assumptions to record
     */
    public function lugs(PartFrame $f, ?array $material = null): array
    {
        $reach = new Reach($this->children);
        [$lugged, $short, $blocked] = [[], [], []];
        foreach ($f->joints as $id => $joint) {
            $target = $joint['inside'] ? $joint['at'] : $f->inside($joint['at']);
            if (! $joint['inside']) {
                $short[] = $id.' ('.round(Vec::distance($joint['at'], $target) * 1000, 1).' mm)';
            }
            $feet = $reach->feet($target);
            if ($feet === []) {
                continue;
            }
            if (! in_array($f->kind, ['front_wheel', 'rear_wheel', 'front_brake', 'rear_brake'], true) && $f->inWheel($target)) {
                $blocked[] = $id;

                continue;
            }
            $radius = min(0.011, min($f->size) * 0.08, max(0.004, $f->room($target)));
            foreach ($feet as $foot) {
                $this->add(Shape::rod($foot, $target, $radius, 12), $material);
                $this->built[] = ['joint' => (string) $id, 'from' => $foot, 'to' => $target, 'radius' => $radius];
            }
            $lugged[] = $id;
        }

        return array_values(array_filter([
            $lugged === [] ? '' : 'A joint of the design the geometry does not reach is reached by a straight lug from the nearest piece, from each when several are equally near: '.implode(', ', $lugged).'.',
            $short === [] ? '' : 'A joint outside the extent of the part is reached only as far as the face of the extent; distance left to the joint: '.implode(', ', $short).'.',
            $blocked === [] ? '' : 'A joint inside a turning wheel is left without a lug: '.implode(', ', $blocked).'.',
        ]));
    }

    /** @return list<array{joint: string, from: list<float>, to: list<float>, radius: float}> the lugs lugs() built, by the joint each runs to */
    public function built(): array
    {
        return $this->built;
    }

    /** @return array<string, mixed> the generator of the part, its numbers to a hundredth of a millimetre */
    public function generator(): array
    {
        return self::rounded(['type' => 'assembly', 'params' => ['children' => $this->children]]);
    }

    private static function rounded(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::rounded($item);
            } elseif (is_float($item)) {
                $value[$key] = round($item, 5) + 0.0;
            }
        }

        return $value;
    }
}
