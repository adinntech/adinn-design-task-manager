<?php

namespace App\Services\Printing;

use GdImage;

/**
 * Finds the picture of each artwork on a Print Details sheet: the picture stands above its caption, between the
 * captions beside it and the section heading (or caption) above it. Boxes and results are fractions of the sheet.
 */
class ArtworkCropper
{
    private const WORK_WIDTH = 2000;

    /** A pixel darker than this in any channel belongs to a picture or a text; the paper is lighter. */
    private const INK = 240;

    private GdImage $im;

    private int $w;

    private int $h;

    /**
     * @param  array<int|string, array{0: float, 1: float, 2: float, 3: float}>  $captions  x0, x1, y0, y1 of each caption's first line
     * @return array<int|string, list<array{0: float, 1: float, 2: float, 3: float}>> possible pictures of each caption (x, y, width, height), the likeliest first; none when nothing was found
     */
    public function find(GdImage $sheet, array $captions): array
    {
        $this->im = $this->workCopy($sheet);
        [$this->w, $this->h] = [imagesx($this->im), imagesy($this->im)];
        $boxes = array_map(fn ($b) => ['x0' => $b[0] * $this->w, 'x1' => $b[1] * $this->w, 'y0' => $b[2] * $this->h, 'h' => max(4.0, ($b[3] - $b[2]) * $this->h), 'cx' => ($b[0] + $b[1]) / 2 * $this->w], $captions);
        $bands = $this->bands();

        $out = [];
        foreach ($boxes as $i => $b) {
            $out[$i] = $this->pictures($b, $boxes, $bands);
        }

        // A caption in the first line without a picture above it: this sheet is laid out in another way, and the
        // pictures found for the other captions may belong to their neighbours.
        $first = $boxes === [] ? 0 : min(array_column($boxes, 'y0'));
        foreach ($boxes as $i => $b) {
            if ($out[$i] === [] && 2 * $b['h'] > $b['y0'] - $first) {
                return array_map(fn () => [], $out);
            }
        }

        return $out;
    }

    /** @return list<array{0: float, 1: float, 2: float, 3: float}> */
    private function pictures(array $b, array $boxes, array $bands): array
    {
        $edge = (int) ceil($this->w * 0.006);
        [$left, $right] = [$edge, $this->w - 1 - $edge];
        $bottom = $this->textTop($b);
        $mates = array_filter($boxes, fn ($o) => abs($o['y0'] - $b['y0']) < 1.5 * $b['h']);

        // The blank column nearest to the middle between two captions separates their pictures.
        $above = max([0, ...array_map(fn ($o) => $o['y0'], array_filter($boxes, fn ($o) => $o['y0'] < $b['y0'] - 2 * $b['h']))]);
        $from = (int) max($above + $b['h'], ...array_map(fn ($r) => $r[1] < $bottom ? $r[1] : 0, $bands ?: [[0, 0]]));
        foreach ($mates as $o) {
            if ($o['cx'] < $b['cx'] - 1) {
                $left = max($left, $this->gutter($o['cx'], $b['cx'], $from, $bottom));
            } elseif ($o['cx'] > $b['cx'] + 1) {
                $right = min($right, $this->gutter($b['cx'], $o['cx'], $from, $bottom));
            }
        }

        $top = $edge;
        foreach ($bands as $r) {
            if ($r[1] < $bottom) {
                $top = max($top, $r[1] + 2);
            }
        }
        foreach ($boxes as $o) {
            if ($o['y0'] < $b['y0'] - 2 * $b['h'] && $o['x1'] > $left && $o['x0'] < $right && $top < $o['y0'] + $o['h']) {
                $top = max($top, $this->textBottom($o, $left, $right, $bottom));
            }
        }
        if ($bottom - $top < 2 * $b['h'] || $right - $left < 2 * $b['h']) {
            return [];
        }

        // Lines with ink; a high blank gap may part the picture from something else above it.
        $lines = [];
        for ($y = $top; $y <= $bottom; $y++) {
            $n = 0;
            for ($x = $left; $x <= $right && $n < 2; $x++) {
                $n += $this->ink($x, $y) ? 1 : 0;
            }
            if ($n > 1) {
                $lines[] = $y;
            }
        }
        if ($lines === []) {
            return [];
        }

        $gap = max(1.2 * $b['h'], 0.03 * ($bottom - $top));
        $start = $lines[0];
        $cuts = [$start];
        foreach ($lines as $k => $y) {
            if ($k > 0 && $y - $lines[$k - 1] > $gap) {
                $cuts[] = $y;
            }
        }

        $found = [];
        foreach (array_unique([$cuts[0], end($cuts)]) as $y0) {
            $rect = $this->bounds($left, $right, $y0, end($lines));
            if ($rect !== null && $rect[2] >= 1.5 * $b['h'] && $rect[3] >= 1.5 * $b['h']) {
                $found[] = [$rect[0] / $this->w, $rect[1] / $this->h, $rect[2] / $this->w, $rect[3] / $this->h];
            }
        }

        return $found;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int}|null x, y, width, height */
    private function bounds(int $left, int $right, int $y0, int $y1): ?array
    {
        $column = function (int $x) use ($y0, $y1): bool {
            for ($y = $y0, $n = 0; $y <= $y1; $y++) {
                if ($this->ink($x, $y) && ++$n > 1) {
                    return true;
                }
            }

            return false;
        };
        while ($left < $right && ! $column($left)) {
            $left++;
        }
        while ($right > $left && ! $column($right)) {
            $right--;
        }

        return $right > $left ? [$left, $y0, $right - $left + 1, $y1 - $y0 + 1] : null;
    }

    private function gutter(float $a, float $b, int $y0, int $y1): int
    {
        $mid = (int) (($a + $b) / 2);
        $reach = (int) (($b - $a) * 0.35);
        for ($d = 0; $d <= $reach; $d++) {
            foreach ([$mid - $d, $mid + $d] as $x) {
                for ($y = $y0, $n = 0; $y <= $y1 && $n < 2; $y += 2) {
                    $n += $this->ink($x, $y) ? 1 : 0;
                }
                if ($n < 2) {
                    return $x;
                }
            }
        }

        return $mid;
    }

    /** The last line above a caption: its box may reach into the picture, so the blank line between them is looked for. */
    private function textTop(array $b): int
    {
        [$x0, $x1] = [max(0, (int) $b['x0']), min($this->w - 1, (int) $b['x1'])];
        for ($y = max(0, (int) ($b['y0'] - 0.5 * $b['h'])); $y < min($this->h, $b['y0'] + 1.4 * $b['h']); $y++) {
            for ($x = $x0, $blank = true; $x <= $x1 && $blank; $x++) {
                $blank = ! $this->ink($x, $y);
            }
            if ($blank) {
                return $y;
            }
        }

        return (int) $b['y0'] - 2;
    }

    /** Where the wrapped lines of a caption end: at the first blank gap. */
    private function textBottom(array $o, int $left, int $right, int $limit): int
    {
        $last = (int) ($o['y0'] + $o['h']);
        for ($y = $last; $y < $limit && $y - $last <= 0.9 * $o['h']; $y++) {
            for ($x = $left; $x <= $right; $x++) {
                if ($this->ink($x, $y)) {
                    $last = $y;
                    break;
                }
            }
        }

        return $last + 1;
    }

    /** The red bands that head each section, seen at the left edge. @return list<array{0: int, 1: int}> */
    private function bands(): array
    {
        $x = (int) round($this->w * 0.012);
        $runs = [];
        for ($y = 0; $y < $this->h; $y++) {
            $c = imagecolorat($this->im, $x, $y);
            if ((($c >> 16) & 255) > 170 && (($c >> 8) & 255) < 90 && ($c & 255) < 90) {
                $k = array_key_last($runs);
                if ($k !== null && $y - $runs[$k][1] <= 3) {
                    $runs[$k][1] = $y;
                } else {
                    $runs[] = [$y, $y];
                }
            }
        }

        return array_values(array_filter($runs, fn ($r) => $this->w * 0.02 < $r[1] - $r[0] && $this->w * 0.12 > $r[1] - $r[0]));
    }

    /** imagescale() is not used: its rounded steps move the content by several pixels on a long sheet. */
    private function workCopy(GdImage $sheet): GdImage
    {
        [$w, $h] = [imagesx($sheet), imagesy($sheet)];
        if ($w <= self::WORK_WIDTH) {
            return $sheet;
        }

        $copy = imagecreatetruecolor(self::WORK_WIDTH, max(1, (int) round($h * self::WORK_WIDTH / $w)));
        imagecopyresampled($copy, $sheet, 0, 0, 0, 0, self::WORK_WIDTH, imagesy($copy), $w, $h);

        return $copy;
    }

    private function ink(int $x, int $y): bool
    {
        $c = imagecolorat($this->im, $x, $y);

        return min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) < self::INK;
    }
}
