<?php

namespace App\Services\Printing;

/**
 * Turns OCR text lines of a "Print Details" sheet into artwork rows.
 *
 * The sheet has a section heading (the print type, e.g. "UV Backlit Fabric", "Vinyl"), then artwork captions
 * like "01 - 38 X 12 inch - UV Backlit Fabric - Sellers Hypermarket", then section Qty / Total lines.
 * Square feet are NEVER read from the OCR: they are always (width x height) / 144 (inches).
 * Serial numbers are kept as printed, duplicates included.
 */
class PrintDetailsParser
{
    /** Below this OCR confidence (0-100) a row is flagged for the Designer to check. */
    public const LOW_CONFIDENCE = 75;

    /** "QTY : n" of each section of the sheet parsed last. @var array<string, int> */
    public array $quantities = [];

    private const MAX_DIMENSION = 100000;

    public static function sqFt(float $widthIn, float $heightIn): float
    {
        return round(($widthIn * $heightIn) / 144, 2);
    }

    /**
     * Each line is one text segment from the OCR: text, conf and (optionally) its box x0,x1,y0,y1. With boxes the
     * parser reads columns and wrapped captions by position and takes section headings from the QTY / Sq.feet bands;
     * without boxes it falls back to line order.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>> rows: sno, file_name, print_type, width, height, sq_ft, section, source, low_confidence, note and, with boxes, box (x0, x1, y0, y1 of the caption's first line)
     */
    public function parse(array $lines, string $source = ''): array
    {
        $this->quantities = [];
        $segs = [];
        foreach ($this->joinSameLine($lines) as $line) {
            $text = $this->clean((string) ($line['text'] ?? ''));
            if (mb_strlen($text) < 2) {
                continue;
            }
            $box = isset($line['x0'], $line['x1'], $line['y0'], $line['y1']) ? array_map('floatval', [$line['x0'], $line['x1'], $line['y0'], $line['y1']]) : null;
            $conf = isset($line['conf']) ? (float) $line['conf'] : null;

            // Several captions OCR'd as one line (side by side): split at each caption start.
            $parts = preg_split('/(?=(?<![\d.])\d{1,3}\s*[-–—]\s*\d+(?:\.\d+)?\s*[xX×*]\s*\d)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
            foreach ($parts as $part) {
                $part = $this->clean(preg_replace('/\s*[~=|]{1,3}\s*$/u', '', $part) ?? $part);
                if ($part !== '') {
                    $segs[] = ['text' => $part, 'conf' => $conf, 'box' => count($parts) > 1 ? null : $box];
                }
            }
        }

        $geo = count(array_filter($segs, fn ($g) => $g['box'] !== null)) > 0;
        if ($geo) {
            usort($segs, fn ($p, $q) => [$p['box'][2] ?? 0, $p['box'][0] ?? 0] <=> [$q['box'][2] ?? 0, $q['box'][0] ?? 0]);
        }

        // Section headings. Geometry: the text left of a "QTY" label, in the same red band (first line = print type).
        $sections = [];
        $isBand = fn ($t) => (bool) preg_match('/^\s*(qty|quantity)\b|sq\.?\s*fe*t|total\b/i', $t);
        $used = [];
        if ($geo) {
            foreach ($segs as $i => $g) {
                if (! $g['box'] || ! preg_match('/^\s*qty\b/i', $g['text'])) {
                    continue;
                }
                [$qx0, , $qy0, $qy1] = $g['box'];
                $h = max(1.0, $qy1 - $qy0);
                $names = [];
                foreach ($segs as $j => $o) {
                    if ($j === $i || ! $o['box'] || $isBand($o['text']) || $o['box'][1] > $qx0 + 5) {
                        continue;
                    }
                    if ($o['box'][2] >= $qy0 - 2.2 * $h && $o['box'][2] <= $qy1 + 2.2 * $h) {
                        $names[] = [$o['box'][2], $o['text']];
                        $used[$j] = true;
                    }
                }
                usort($names, fn ($p, $q) => $p[0] <=> $q[0]);
                if ($names) {
                    $sections[] = ['y' => $qy0 - 2.2 * $h, 'name' => $name = $this->title($names[0][1])];
                    if (preg_match('/qty\W*(\d{1,3})\b/i', $g['text'], $q)) {
                        $this->quantities[$name] = ($this->quantities[$name] ?? 0) + (int) $q[1];
                    }
                }
                $used[$i] = true;
            }
            usort($sections, fn ($p, $q) => $p['y'] <=> $q['y']);
        }

        // Captions, each with the wrapped lines below it (inside its column).
        $captions = [];
        $startRe = '/^\s*\d{1,3}\s*[-–—]?\s*\d+(?:\.\d+)?\s*[xX×*]\s*\d|^\s*\d{1,3}\s*[-–—.].*(?:inch|\d\s*[xX×*]\s*\d)/iu';
        foreach ($segs as $i => $g) {
            if (isset($used[$i]) || ! preg_match($startRe, $g['text'])) {
                continue;
            }
            $captions[$i] = $g + ['full' => $g['text']];
        }

        $section = '';
        $rows = [];
        foreach ($segs as $i => $g) {
            if (isset($used[$i])) {
                continue;
            }

            if (isset($captions[$i])) {
                $cap = $captions[$i];
                $text = $cap['text'];

                if ($geo && $cap['box']) {
                    [$cx0, $cx1, , $cy1] = $cap['box'];
                    $pad = 0.15 * ($cx1 - $cx0);
                    $h = max(1.0, $cy1 - $cap['box'][2]);
                    $last = $cy1;
                    foreach ($segs as $j => $o) {
                        if ($j === $i || isset($used[$j]) || isset($captions[$j]) || ! $o['box']) {
                            continue;
                        }
                        $mid = ($o['box'][0] + $o['box'][1]) / 2;
                        if ($mid >= $cx0 - $pad && $mid <= $cx1 + $pad && $o['box'][2] >= $last - 3 && $o['box'][2] - $last < 1.9 * $h && ! $isBand($o['text'])) {
                            $text .= ' '.$o['text'];
                            $last = $o['box'][3];
                            $used[$j] = true;
                        }
                    }
                    $sec = '';
                    foreach ($sections as $sx) {
                        if ($sx['y'] <= $cap['box'][2]) {
                            $sec = $sx['name'];
                        }
                    }
                } else {
                    $sec = $section;
                }

                $place = $cap['box'] ? ['box' => $cap['box']] : []; // where the caption stands: its picture is above it
                $parsed = $this->caption($this->clean($text));
                if ($parsed) {
                    $rows[] = $this->row($parsed, $sec, $cap['conf'], $source) + $place;
                } else {
                    $rows[] = [
                        'sno' => (string) (preg_match('/^\s*(\d{1,3})\b/', $text, $m) ? $m[1] : ''),
                        'file_name' => $text, 'print_type' => $sec, 'width' => null, 'height' => null, 'sq_ft' => null,
                        'section' => $sec, 'source' => $source, 'low_confidence' => true,
                        'note' => 'Dimensions could not be identified. Enter width and height.',
                    ] + $place;
                }

                continue;
            }

            // No boxes: a heading line sets the section, a short leftover line continues the caption before it.
            if (! $geo) {
                if ($rows !== [] && $this->lacksShop(end($rows)) && ! $this->isHeading($g['text'])) {
                    $last = array_key_last($rows);
                    $parsed = $this->caption($this->clean($rows[$last]['file_name'].' '.$g['text']));
                    if ($parsed) {
                        $rows[$last] = $this->row($parsed, $rows[$last]['section'], $g['conf'], $source);
                    }

                    continue;
                }
                if ($this->isHeading($g['text'])) {
                    $section = $g['text'];
                }
            }
        }

        return $rows;
    }

    /**
     * The OCR often cuts one caption into pieces ("02", "- 14 X 60 inch", "- Eco Solvent …"). Pieces on the same
     * baseline and close together are joined again; a bare serial number always starts a new piece, so
     * neighbouring captions never merge.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function joinSameLine(array $lines): array
    {
        $boxed = array_values(array_filter($lines, fn ($l) => isset($l['x0'], $l['x1'], $l['y0'], $l['y1'])));
        if ($boxed === []) {
            return $lines;
        }

        usort($boxed, fn ($p, $q) => [round($p['y0'] / 12), $p['x0']] <=> [round($q['y0'] / 12), $q['x0']]);
        $out = [];

        foreach ($boxed as $l) {
            $l = ['text' => trim((string) ($l['text'] ?? '')), 'conf' => $l['conf'] ?? null, 'x0' => (float) $l['x0'], 'x1' => (float) $l['x1'], 'y0' => (float) $l['y0'], 'y1' => (float) $l['y1']];
            $k = array_key_last($out);

            if ($k !== null && ! preg_match('/^qty\b/i', $l['text']) && ! preg_match('/^\d{1,3}(?:$|\s*[-–—]\s*\d+(?:\.\d+)?\s*[xX×*])/u', $l['text'])) {
                $m = $out[$k];
                $h = max(1.0, min($m['y1'] - $m['y0'], $l['y1'] - $l['y0']));
                $overlap = min($m['y1'], $l['y1']) - max($m['y0'], $l['y0']);
                $gap = $l['x0'] - $m['x1'];

                if ($overlap > 0.5 * $h && $gap >= -5 && $gap < 2.5 * $h) {
                    $out[$k] = ['text' => $m['text'].' '.$l['text'], 'conf' => min($m['conf'] ?? 100, $l['conf'] ?? 100), 'x0' => $m['x0'], 'x1' => max($m['x1'], $l['x1']), 'y0' => min($m['y0'], $l['y0']), 'y1' => max($m['y1'], $l['y1'])];

                    continue;
                }
            }
            $out[] = $l;
        }

        return $out;
    }

    private function lacksShop(array $row): bool
    {
        return preg_match('/inch/i', $row['file_name']) && substr_count($row['file_name'], ' - ') < 3;
    }

    /** The description already names the section (OCR typos tolerated: "Backlt" vs "Backlit"). */
    private function sameAs(string $type, string $section): bool
    {
        $a = mb_strtolower($type);
        $b = mb_strtolower($section);
        similar_text($a, $b, $pct);
        similar_text(mb_substr($a, 0, mb_strlen($b)), $b, $prefix);

        return str_contains($a, $b) || $pct >= 80 || $prefix >= 85;
    }

    private function title(string $t): string
    {
        $t = trim($t);

        if ($t !== mb_strtoupper($t)) {
            return $t;
        }

        // Abbreviations (MDF, PVC, UV, ACP, LED) stay in capitals.
        return implode(' ', array_map(
            fn ($w) => preg_match('/^(?:[^AEIOUY]{2,4}|UV|ACP|LED|ACM)$/', $w) ? $w : ($w === 'WITH' ? 'with' : mb_convert_case(mb_strtolower($w), MB_CASE_TITLE)),
            preg_split('/\s+/', $t) ?: [$t]
        ));
    }

    /** @return array{sno: string, w: string, h: string, desc: string, shop: string}|null */
    private function caption(string $text): ?array
    {
        $dash = '[-–—]';
        $x = '[xX×*]';
        $re = "/^\\s*(\\d{1,3})\\s*{$dash}?\\s*(\\d+(?:\\.\\d+)?)\\s*{$x}\\s*(\\d+(?:\\.\\d+)?)\\s*(?:inch(?:es)?|in\\b|\"|”)?\\s*{$dash}\\s*(.+)$/iu";

        if (! preg_match($re, $text, $m)) {
            return null;
        }

        // The rest is "print description - shop". The shop is the last segment; the description may hold dashes.
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s+[-–—]\s+/u', $m[4]) ?: []), fn ($p) => $p !== ''));
        // With an order number at the end ("Acrylic - Sri Krishna - Madurai - ORD#042386") only the first part is the print.
        if (count($parts) > 1 && preg_match('/^ORD\W*\d+/i', end($parts))) {
            return ['sno' => $m[1], 'w' => $m[2], 'h' => $m[3], 'desc' => array_shift($parts), 'shop' => implode(' - ', $parts)];
        }
        $shop = count($parts) > 1 ? array_pop($parts) : '';

        return ['sno' => $m[1], 'w' => $m[2], 'h' => $m[3], 'desc' => implode(' - ', $parts), 'shop' => $shop];
    }

    private function row(array $c, string $section, ?float $conf, string $source): array
    {
        $w = (float) $c['w'];
        $h = (float) $c['h'];
        $ok = $w > 0 && $h > 0 && $w <= self::MAX_DIMENSION && $h <= self::MAX_DIMENSION;

        // "Vinyl" + "Eco Solvent w Matt Lamination" => "Vinyl - Eco Solvent w Matt Lamination"; a description that
        // already contains the heading ("UV Backlit Fabric") is used as it is.
        $type = $c['desc'];
        // The heading says more than the description ("Acrylic Cutting" / "Acrylic"): the heading is the type.
        // A letter or two misread in the small caption ("Nonht" / "Nonlit") is settled by the heading as well.
        if ($section !== '' && $type !== '' && (str_starts_with(mb_strtolower($section), mb_strtolower($type))
            || levenshtein(mb_strtolower($type), mb_strtolower($section)) <= intdiv(strlen($section), 3))) {
            $type = $section;
        } elseif ($section !== '' && $type !== '' && ! $this->sameAs($type, $section)) {
            $type = $section.' - '.$type;
        } elseif ($type === '') {
            $type = $section;
        }

        $name = trim($c['sno'].' - '.$this->num($w).' X '.$this->num($h).' inch'.($c['desc'] !== '' ? ' - '.$c['desc'] : '').($c['shop'] !== '' ? ' - '.$c['shop'] : ''));
        $low = ! $ok || ($conf !== null && $conf < self::LOW_CONFIDENCE) || $type === '';

        return [
            'sno' => $c['sno'],
            'file_name' => $name,
            'print_type' => $type,
            'width' => $ok ? $w : null,
            'height' => $ok ? $h : null,
            'sq_ft' => $ok ? self::sqFt($w, $h) : null,
            'section' => $section,
            'source' => $source,
            'low_confidence' => $low,
            'note' => ! $ok ? 'Dimensions could not be identified. Enter width and height.' : ($low ? 'Low OCR confidence. Please check this row.' : ''),
        ];
    }

    /** A line that starts like a caption (serial number) and mentions a size unit or an "x", but did not parse. */
    private function looksLikeBrokenCaption(string $text): bool
    {
        return (bool) preg_match('/^\s*\d{1,3}\s*[-–—.]/u', $text) && (bool) preg_match('/inch|\d\s*[xX×*]\s*\d|\bin\b/iu', $text);
    }

    /** Section heading: short text, no digits-led caption, not a Qty / Total / Sq.ft line. */
    private function isHeading(string $text): bool
    {
        if (mb_strlen($text) > 70 || preg_match('/\b(qty|quantity|total|sq\.?\s*ft|sqft|square|nos?\.?)\b/i', $text) || preg_match('/\d{2,}/', $text)) {
            return false;
        }

        return (bool) preg_match('/[A-Za-z]{3,}/', $text);
    }

    private function clean(string $text): string
    {
        $text = preg_replace('/[\x{00A0}\x{2009}\t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s{2,}/', ' ', $text) ?? $text;

        $text = preg_replace('/\bORD\s*[#=+:*]+\s*(?=\d)/i', 'ORD#', $text) ?? $text; // the small "#" is often misread

        return trim($text, " \t\n\r|_•·");
    }

    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
