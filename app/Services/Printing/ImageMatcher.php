<?php

namespace App\Services\Printing;

use GdImage;

/**
 * Tells how alike two pictures are, whatever their size, compression or quarter turn.
 *
 *  1. sketch(): each picture as a 16 x 16 brightness pattern (as it is, and without its paper margin). The
 *     correlation of two patterns finds the likely partners and how they fit on each other.
 *  2. compare(): the two pictures at the same small size, tile by tile. A tile may move a little, so scaling and
 *     compression do not count, but a changed text or product shows as a tile that fits nowhere.
 */
class ImageMatcher
{
    private const GRID = 16;

    /** Pixels of the pictures compared tile by tile; FINE for a print picture with more detail than a sheet thumbnail. */
    private const AREA = 9000;

    private const FINE = 36000;

    /*
     * Measured on a real 31-artwork sheet. The same artwork resized, recompressed, turned, sharpened or lightened:
     * alike 0.98 to 1, top 0.4 to 14. Boards of one template that differ in one small picture: top 20 and more.
     * Print files in CMYK against the RGB picture of the sheet: alike 0.97 and more, top up to 16. So top tells
     * artworks apart, not alike. A white board with an extra white margin sometimes stays below and goes to a person.
     */
    private const SAME = ['alike' => 0.965, 'top' => 16, 'stretch' => 0.08, 'colour' => 30];

    private const UNSURE = ['alike' => 0.75, 'top' => 50];

    /** Pictures with less contrast than this (nearly one colour) say too little to compare. */
    public const PLAIN = 5;

    private const TILE = 10;

    private const SHIFT = 2;

    /**
     * @param  float  $shadow  largest drop shadow to try without, on the right and the bottom (part of the longer side)
     * @return array{w: int, h: int, spread: float, views: list<array{rect: array{0: float, 1: float, 2: float, 3: float}, v: list<float>}>}
     */
    public function sketch(GdImage $im, float $shadow = 0): array
    {
        [$w, $h] = [imagesx($im), imagesy($im)];
        $rects = [[0.0, 0.0, 1.0, 1.0]];
        if ($trim = $this->withoutMargin($im)) {
            $rects[] = $trim;
        }
        for ($i = 1; $shadow > 0 && $i <= 4; $i++) {
            $cut = $i / 4 * $shadow * max($w, $h);
            if ($cut >= 1 && $cut < 0.25 * min($w, $h)) {
                $rects[] = $last = [0.0, 0.0, 1 - $cut / $w, 1 - $cut / $h];
            }
        }
        // A white board on white paper: without its shadow only its content is left to compare.
        if (isset($last) && $trim = $this->withoutMargin($this->fit($im, $last, max(1, (int) ($w * $last[2])), max(1, (int) ($h * $last[3]))))) {
            $rects[] = [$trim[0] * $last[2], $trim[1] * $last[3], $trim[2] * $last[2], $trim[3] * $last[3]];
        }

        $views = [];
        foreach ($rects as $rect) {
            [$v, $spread] = $this->normal($this->grey($this->fit($im, $rect, self::GRID, self::GRID)));
            $views[] = ['rect' => $rect, 'v' => array_map(fn ($x) => round($x, 4), $v), 'spread' => $spread];
        }

        return ['w' => $w, 'h' => $h, 'spread' => round(max(array_column($views, 'spread')), 1), 'views' => $views];
    }

    /**
     * The best fits of picture B on picture A: pattern correlation (-1 to 1), views, quarter turns of B.
     *
     * @return list<array{score: float, a: int, b: int, turn: int}>
     */
    public function fits(array $a, array $b, int $keep = 2): array
    {
        $found = [];
        foreach ($b['views'] as $bi => $vb) {
            for ($turn = 0; $turn < 4; $turn++) {
                $turned = $this->turn($vb['v'], $turn);
                foreach ($a['views'] as $ai => $va) {
                    $score = 0.0;
                    foreach ($va['v'] as $k => $x) {
                        $score += $x * $turned[$k];
                    }
                    // Proportions decide between fits that look the same.
                    $found[] = ['score' => $score, 'a' => $ai, 'b' => $bi, 'turn' => $turn, 'stretch' => $this->stretch($a, $ai, $b, $bi, $turn)];
                }
            }
        }
        usort($found, fn ($p, $q) => $q['score'] - 0.3 * $q['stretch'] <=> $p['score'] - 0.3 * $p['stretch']);

        return array_slice($found, 0, $keep);
    }

    /**
     * alike: correlation (0 to 1) of the small pictures; top: brightness difference (0 to 255) of the three worst tiles;
     * colour: largest colour difference; stretch: difference of the proportions (0 = the same).
     *
     * @return array{verdict: string, alike: float, top: float, colour: float, stretch: float} verdict: same, unsure, different
     */
    public function compare(GdImage $a, array $sa, GdImage $b, array $sb, array $fit, bool $fine = false): array
    {
        $ra = $sa['views'][$fit['a']]['rect'];
        $rb = $sb['views'][$fit['b']]['rect'];
        [$wa, $ha] = [$ra[2] * $sa['w'], $ra[3] * $sa['h']];
        $scale = min(1, sqrt(($fine ? self::FINE : self::AREA) / max(1, $wa * $ha)));
        [$w, $h] = [max(12, (int) round($wa * $scale)), max(12, (int) round($ha * $scale))];

        $pa = $this->fit($a, $ra, $w, $h);
        $pb = $fit['turn'] % 2 ? $this->fit($b, $rb, $h, $w) : $this->fit($b, $rb, $w, $h);
        if ($fit['turn']) {
            $pb = imagerotate($pb, -90 * $fit['turn'], 0);
        }
        imagefilter($pa, IMG_FILTER_GAUSSIAN_BLUR);
        imagefilter($pb, IMG_FILTER_GAUSSIAN_BLUR);

        [$ga, $gb] = [$this->grey($pa), $this->grey($pb)];
        [$na] = $this->normal($ga);
        [$nb] = $this->normal($gb);
        $alike = 0.0;
        foreach ($na as $k => $x) {
            $alike += $x * $nb[$k];
        }

        // One brightness for the whole picture: a lighter copy is still the same artwork.
        $n = count($ga);
        $shift = array_sum($ga) / $n - array_sum($gb) / $n;
        $gb = array_map(fn ($x) => $x + $shift, $gb);
        $tiles = [];
        $t = self::TILE;
        $enough = 4 * $t * $t; // nobody sees less than that
        $shifts = [];
        for ($dy = -self::SHIFT; $dy <= self::SHIFT; $dy++) {
            for ($dx = -self::SHIFT; $dx <= self::SHIFT; $dx++) {
                $shifts[] = [$dx, $dy];
            }
        }
        usort($shifts, fn ($p, $q) => $p[0] ** 2 + $p[1] ** 2 <=> $q[0] ** 2 + $q[1] ** 2);
        foreach ($this->steps($h, $t) as $y) {
            foreach ($this->steps($w, $t) as $x) {
                $best = INF;
                foreach ($shifts as [$dx, $dy]) {
                    if ($y + $dy < 0 || $x + $dx < 0 || $y + $dy + $t > $h || $x + $dx + $t > $w) {
                        continue;
                    }
                    $sum = 0.0;
                    for ($j = 0; $j < $t && $sum < $best; $j++) {
                        $p = ($y + $j) * $w + $x;
                        $q = ($y + $dy + $j) * $w + $x + $dx;
                        for ($i = 0; $i < $t; $i++) {
                            $sum += abs($ga[$p + $i] - $gb[$q + $i]);
                        }
                    }
                    $best = min($best, $sum);
                    if ($best < $enough) {
                        break;
                    }
                }
                $tiles[] = $best / ($t * $t);
            }
        }
        rsort($tiles);

        $r = [
            'alike' => round(max(0, $alike), 4), 'top' => round(array_sum(array_slice($tiles, 0, 3)) / min(3, count($tiles)), 2),
            'colour' => round($this->colourGap($pa, $pb), 1), 'stretch' => round($this->stretch($sa, $fit['a'], $sb, $fit['b'], $fit['turn']), 3),
        ];
        $same = $r['alike'] >= self::SAME['alike'] && $r['top'] <= self::SAME['top'] && $r['stretch'] <= self::SAME['stretch'] && $r['colour'] <= self::SAME['colour'];
        $unsure = $r['alike'] >= self::UNSURE['alike'] && $r['top'] <= self::UNSURE['top'];
        if (min($sa['spread'], $sb['spread']) < self::PLAIN) {
            [$same, $unsure] = [false, $same || $unsure];
        }

        return ['verdict' => $same ? 'same' : ($unsure ? 'unsure' : 'different')] + $r;
    }

    private function stretch(array $a, int $ai, array $b, int $bi, int $turn): float
    {
        $ra = $a['views'][$ai]['rect'];
        $rb = $b['views'][$bi]['rect'];
        $pa = ($ra[2] * $a['w']) / max(0.001, $ra[3] * $a['h']);
        $pb = ($rb[2] * $b['w']) / max(0.001, $rb[3] * $b['h']);

        return abs(log($pa / ($turn % 2 ? 1 / $pb : $pb)));
    }

    /** @return list<int> tile positions, the last one at the edge */
    private function steps(int $length, int $tile): array
    {
        $out = range(0, max(0, $length - $tile), $tile - 3);
        if (end($out) !== $length - $tile) {
            $out[] = $length - $tile;
        }

        return $out;
    }

    /** Largest difference in colour (not brightness) of an 8 x 8 grid. */
    private function colourGap(GdImage $a, GdImage $b): float
    {
        [$a, $b] = [$this->fit($a, [0, 0, 1, 1], 8, 8), $this->fit($b, [0, 0, 1, 1], 8, 8)];
        $gaps = [];
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $tone = function (GdImage $im) use ($x, $y): array {
                    $c = imagecolorat($im, $x, $y);
                    [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];

                    return [$r - $g, $b - $g];
                };
                [$p, $q] = [$tone($a), $tone($b)];
                $gaps[] = hypot($p[0] - $q[0], $p[1] - $q[1]);
            }
        }
        rsort($gaps);

        return array_sum(array_slice($gaps, 0, 4)) / 4;
    }

    private function fit(GdImage $im, array $rect, int $w, int $h): GdImage
    {
        [$iw, $ih] = [imagesx($im), imagesy($im)];
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, 0xFFFFFF);
        imagecopyresampled($out, $im, 0, 0, (int) round($rect[0] * $iw), (int) round($rect[1] * $ih), $w, $h, max(1, (int) round($rect[2] * $iw)), max(1, (int) round($rect[3] * $ih)));

        return $out;
    }

    /** The picture without an even border in the colour of its corners; null when it has none. */
    private function withoutMargin(GdImage $im): ?array
    {
        [$w, $h] = [imagesx($im), imagesy($im)];
        $scale = min(1, 600 / max($w, $h));
        $s = $scale < 1 ? $this->fit($im, [0, 0, 1, 1], max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))) : $im;
        [$w, $h] = [imagesx($s), imagesy($s)];
        $corner = imagecolorat($s, 0, 0);
        foreach ([[$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1]] as [$x, $y]) {
            if ($this->far($corner, imagecolorat($s, $x, $y), 24)) {
                return null;
            }
        }
        $x0 = $w;
        $y0 = $h;
        $x1 = $y1 = -1;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($this->far($corner, imagecolorat($s, $x, $y), 24)) {
                    $x0 = min($x0, $x);
                    $x1 = max($x1, $x);
                    $y0 = min($y0, $y);
                    $y1 = max($y1, $y);
                }
            }
        }
        [$tw, $th] = [$x1 - $x0 + 1, $y1 - $y0 + 1];
        if ($x1 < 0 || $tw * $th < 0.05 * $w * $h || ($tw > 0.985 * $w && $th > 0.985 * $h)) {
            return null;
        }

        return [$x0 / $w, $y0 / $h, $tw / $w, $th / $h];
    }

    private function far(int $a, int $b, int $by): bool
    {
        return max(abs((($a >> 16) & 255) - (($b >> 16) & 255)), abs((($a >> 8) & 255) - (($b >> 8) & 255)), abs(($a & 255) - ($b & 255))) > $by;
    }

    /** @return list<float> */
    private function grey(GdImage $im): array
    {
        [$w, $h] = [imagesx($im), imagesy($im)];
        $out = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                $out[] = 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
            }
        }

        return $out;
    }

    /** @return array{0: list<float>, 1: float} mean 0 and length 1, and the spread it had */
    private function normal(array $v): array
    {
        $n = count($v);
        $mean = array_sum($v) / $n;
        $sum = 0.0;
        foreach ($v as $k => $x) {
            $v[$k] = $x - $mean;
            $sum += $v[$k] ** 2;
        }
        $length = sqrt($sum) ?: 1.0;

        return [array_map(fn ($x) => $x / $length, $v), sqrt($sum / $n)];
    }

    /** The pattern turned clockwise. */
    private function turn(array $v, int $turns): array
    {
        $n = self::GRID;
        for (; $turns > 0; $turns--) {
            $out = [];
            for ($y = 0; $y < $n; $y++) {
                for ($x = 0; $x < $n; $x++) {
                    $out[] = $v[($n - 1 - $x) * $n + $y];
                }
            }
            $v = $out;
        }

        return $v;
    }
}
