<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintPreviewCheck;
use App\Models\User;
use App\Services\Operations\OperationsReworkService;
use App\Services\PrintingFilePreviewService;
use App\Services\TaskAttachmentCatalog;
use GdImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks that every artwork in the printing files has a corresponding picture in the task's Progress Updates.
 *
 * An artwork is one picture on a Print Details sheet (found above its caption) or, for a file without extracted
 * rows, the whole file. Each is compared by content with every Progress Update image and every JPG inside its ZIPs.
 * File names never make a match: they only decide which preview an artwork is said to differ from.
 *
 * advance() does the work in short steps asked for by the browser and keeps the result of each artwork;
 * report() only reads. Uploads, Progress Update records and Print Details rows are never changed here.
 */
class PreviewMatchService
{
    /** Label of a check whose printing file was replaced later (it is no longer in the task's file list). */
    public const REPLACED = 'Artwork of a file that was replaced';

    /** Part of every result: raise it when the comparison changes, and everything is compared again. */
    private const VERSION = 2;

    private const IMAGES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Largest drop shadow around a picture on a sheet, as part of the sheet's width. */
    private const SHADOW = 0.005;

    public const REASON_MIN = 5;

    public function __construct(
        private readonly PrintingFilePreviewService $previews,
        private readonly TaskAttachmentCatalog $catalog,
        private readonly ImageMatcher $matcher,
        private readonly ArtworkCropper $cropper,
    ) {}

    /**
     * The state of every artwork, without comparing anything.
     *
     * @return array{items: list<array<string, mixed>>, counts: array{total: int, matched: int, mismatch: int, missing: int, review: int, pending: int, open: int, confirmed: int, acknowledged: int}, key: string}
     */
    public function report(DesignTask $task): array
    {
        $files = $this->catalog->progressFiles($task);
        $current = $this->candidatesKey($files);
        $items = $this->items($task);
        $checks = $items === [] ? collect() : PrintPreviewCheck::query()->with('decider:id,name')->where('design_task_id', $task->id)->whereIn('item_key', array_column($items, 'key'))->get()->keyBy('item_key');

        $counts = ['total' => count($items), 'matched' => 0, 'mismatch' => 0, 'missing' => 0, 'review' => 0, 'pending' => 0, 'open' => 0, 'confirmed' => 0, 'acknowledged' => 0];
        foreach ($items as $k => $item) {
            $check = $checks->get($item['key']);
            $known = $item['why'] !== null || $check?->candidates_key === $current;
            $status = $item['why'] !== null ? PrintPreviewCheck::REVIEW : ($known ? $check->status : 'pending');
            $decision = $known ? $check?->decision : null;
            $items[$k] += [
                'status' => $status,
                'decision' => $decision,
                'decision_reason' => $decision ? (string) $check->decision_reason : '',
                'decided_by' => $decision ? ($check->decider?->name ?? '') : '',
                'resolved' => $status === PrintPreviewCheck::MATCHED || $decision !== null,
                'reason' => $item['why'] ?? ($known ? $check->reason : 'Waiting to be compared.'),
                'likeness' => $known ? $check?->likeness : null,
                'candidate' => $known && $check?->candidate_key ? ['key' => $check->candidate_key, 'name' => $check->candidate_name, 'reference' => $check->candidate_reference] : null,
            ];
            $counts[$status]++;
            $counts['open'] += $items[$k]['resolved'] || $status === 'pending' ? 0 : 1;
            if ($decision) {
                $counts[$decision]++;
            }
        }

        return ['items' => $items, 'counts' => $counts, 'key' => $current];
    }

    /**
     * Compares for some seconds and keeps what is finished. Called again until nothing is pending.
     *
     * @return array{pending: int, done: int, total: int}
     */
    public function advance(DesignTask $task, float $seconds = 6): array
    {
        $end = microtime(true) + $seconds;
        $report = $this->report($task);
        $todo = array_values(array_filter($report['items'], fn ($i) => $i['status'] === 'pending'));
        $total = count($report['items']);
        if ($todo === []) {
            return ['pending' => 0, 'done' => $total, 'total' => $total];
        }

        $sources = $this->candidates($task, $end);
        $progress = fn (int $left) => ['pending' => $left, 'done' => $sources['ready'] + $total - $left, 'total' => $sources['size'] + $total];
        if (! $sources['complete']) {
            return $progress(count($todo));
        }

        foreach ($todo as $n => $item) {
            if ($n > 0 && microtime(true) >= $end) {
                return $progress(count($todo) - $n);
            }

            $result = $this->check($task, $item, $sources);
            $kept = PrintPreviewCheck::query()->where('design_task_id', $task->id)->where('item_key', $item['key'])->first();
            // A confirmed pair stays confirmed while its preview is there. New previews reopen an acknowledged gap.
            if ($kept?->decision === PrintPreviewCheck::CONFIRMED && isset($sources['list'][$kept->candidate_key]) && $result['status'] !== PrintPreviewCheck::MATCHED) {
                $result = ['likeness' => $kept->likeness, 'candidate_key' => $kept->candidate_key, 'candidate_name' => $kept->candidate_name, 'candidate_reference' => $kept->candidate_reference] + $result;
            } else {
                $result += ['decision' => null, 'decision_reason' => null, 'decided_by' => null, 'decided_at' => null];
            }
            PrintPreviewCheck::query()->updateOrCreate(['design_task_id' => $task->id, 'item_key' => $item['key']], $result + ['candidates_key' => $report['key']]);
        }

        return $progress(0);
    }

    /** The Designer compared both pictures: this preview shows the same artwork. */
    public function confirm(DesignTask $task, User $designer, string $itemKey, string $candidateKey): array
    {
        $item = $this->decidable($task, $itemKey);
        $candidate = $this->candidates($task)['list'][$candidateKey] ?? null;
        if (! $candidate || ! $item['file']) {
            throw ValidationException::withMessages(['previewCheck' => 'Choose a Progress Update preview of this ticket.']);
        }

        // Another preview than the compared one: the measured likeness belongs to that one.
        $likeness = ($item['candidate']['key'] ?? null) === $candidateKey ? $item['likeness'] : null;
        $this->decide($task, $designer, $item, ['decision' => PrintPreviewCheck::CONFIRMED, 'decision_reason' => null, 'likeness' => $likeness, 'candidate_key' => $candidateKey, 'candidate_name' => $candidate['name'], 'candidate_reference' => $candidate['reference']]);

        return $item + ['confirmed_with' => $candidate['name']];
    }

    /**
     * The Designer goes on without a matching preview for these artworks, and says why.
     *
     * @param  array<int, string>  $itemKeys
     * @return list<array<string, mixed>>
     */
    public function acknowledge(DesignTask $task, User $designer, array $itemKeys, string $reason): array
    {
        $reason = trim($reason);
        if ($itemKeys === []) {
            throw ValidationException::withMessages(['previewCheck' => 'Select the artworks first.']);
        }
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['previewReason' => 'Say why there is no matching preview ('.self::REASON_MIN.' to 300 characters).']);
        }

        $items = array_map(fn ($key) => $this->decidable($task, (string) $key), array_values(array_unique($itemKeys)));
        foreach ($items as $item) {
            $this->decide($task, $designer, $item, ['decision' => PrintPreviewCheck::ACKNOWLEDGED, 'decision_reason' => $reason]);
        }

        return $items;
    }

    /** Takes a decision back; the artwork is compared again, so its first result returns. */
    public function undo(DesignTask $task, string $itemKey): void
    {
        PrintPreviewCheck::query()->where('design_task_id', $task->id)->where('item_key', $itemKey)->whereNotNull('decision')->delete();
    }

    /** Forgets the automatic results that are not settled, so they are compared again. */
    public function restart(DesignTask $task): void
    {
        foreach ($this->catalog->progressFiles($task) as $file) {
            Cache::forget($this->failure($file));
            Cache::forget($this->failure($file).':pictures');
        }
        PrintPreviewCheck::query()->where('design_task_id', $task->id)->whereNull('decision')->where('status', '!=', PrintPreviewCheck::MATCHED)->delete();
    }

    /**
     * What the check said and the Designer decided, as saved. Nothing is compared again, so it also holds for a ticket
     * that was handed over long ago.
     *
     * @return list<array{label: string, status: string, candidate: ?string, reason: string, decision: ?string, decision_reason: ?string, decided_by: ?string, decided_at: ?string}>
     */
    public function decisions(DesignTask $task): array
    {
        $checks = PrintPreviewCheck::query()->with('decider:id,name')->where('design_task_id', $task->id)->orderBy('id')->get();
        if ($checks->isEmpty()) {
            return [];
        }

        $labels = array_column($this->items($task), 'label', 'key');
        $order = array_flip(array_keys($labels));

        return $checks->sortBy(fn (PrintPreviewCheck $c) => $order[$c->item_key] ?? PHP_INT_MAX)->values()->map(fn (PrintPreviewCheck $c) => [
            'label' => $labels[$c->item_key] ?? self::REPLACED,
            'status' => $c->status,
            'candidate' => $c->candidate_name,
            'reason' => (string) $c->reason,
            'decision' => $c->decision,
            'decision_reason' => $c->decision_reason,
            'decided_by' => $c->decider?->name,
            'decided_at' => $c->decided_at?->format('d M Y, h:i A'),
        ])->all();
    }

    /** Before the handover: every artwork is matched, or the Designer settled it. */
    public function assertSettled(DesignTask $task): void
    {
        $counts = $this->report($task)['counts'];
        $message = match (true) {
            $counts['pending'] > 0 => 'The printing files are still being compared with the Progress Update previews. Wait until the Preview check is finished.',
            $counts['open'] > 0 => $counts['open'].' artwork(s) have no confirmed preview. Under Preview check, compare them, correct the file, or acknowledge that there is no preview.',
            default => null,
        };
        if ($message !== null) {
            throw ValidationException::withMessages(['previewCheck' => $message, 'handover' => $message]);
        }
    }

    /**
     * Local path of the picture of one artwork, as cut from its printing file.
     */
    public function artwork(DesignTask $task, string $itemKey): ?string
    {
        $item = collect($this->items($task))->firstWhere('key', $itemKey);
        if (! $item || $item['why'] !== null) {
            return null;
        }
        $view = $this->views($task, $item)[0] ?? null;

        return $view['path'] ?? null;
    }

    /**
     * Every preview picture of the task's Progress Updates.
     *
     * @return array{list: array<string, array{key: string, name: string, reference: string, file: array<string, mixed>, item: int}>, missed: list<string>, complete: bool, ready: int, size: int}
     */
    public function candidates(DesignTask $task, ?float $end = null): array
    {
        $out = ['list' => [], 'missed' => [], 'complete' => true, 'ready' => 0, 'size' => 0];
        $late = fn () => $end !== null && microtime(true) >= $end;
        $files = array_filter($this->catalog->progressFiles($task), fn ($f) => in_array(self::extension($f['name']), [...self::IMAGES, 'zip'], true));

        foreach ($files as $file) {
            if ($out['size'] > 0 && $late()) {
                $out['size'] = max($out['size'], count($files));
                $out['complete'] = false;

                return $out;
            }
            // A file that failed is not fetched again at every step.
            $info = Cache::get($this->failure($file)) ?? $this->previews->describe($file);
            if ($info['state'] === 'error') {
                Cache::put($this->failure($file), $info, now()->addMinutes(10));
            }
            array_push($out['missed'], ...($info['unread'] ?? []));
            if ($info['state'] !== 'ok') {
                if ($info['state'] !== 'unsupported' && ($info['unread'] ?? []) === []) { // a ZIP without JPGs holds no preview, that is certain
                    $out['missed'][] = $file['name'];
                }

                continue;
            }
            if (count($info['items']) >= PrintingFilePreviewService::MAX_ZIP_IMAGES) {
                $out['missed'][] = $file['name'].' (more than '.PrintingFilePreviewService::MAX_ZIP_IMAGES.' images)';
            }
            $id = PrintingFilePreviewService::keyFor($file);
            foreach ($info['items'] as $n => $picture) {
                $out['list'][$id.'-'.$n] = ['key' => $id.'-'.$n, 'name' => $picture['name'], 'reference' => ($info['kind'] === 'zip' ? $file['name'].' · ' : '').$file['reference'], 'file' => $file, 'item' => $n];
                $out['size']++;
            }
        }

        if ($end === null) {
            return $out;
        }

        // The small pattern of each preview, made once.
        foreach ($out['list'] as $key => $c) {
            if ($out['ready'] > 0 && $late()) {
                $out['complete'] = false;

                return $out;
            }
            // Neither is a picture that failed: opening a print-size image takes seconds.
            $failures = $this->failure($c['file']).':pictures';
            $failed = Cache::get($failures, []);
            $sketch = in_array($c['item'], $failed, true) ? null : $this->sketchOf($c['file'], $c['item']);
            if ($sketch === null) {
                if (! in_array($c['item'], $failed, true)) {
                    Cache::put($failures, [...$failed, $c['item']], now()->addMinutes(10));
                }
                $out['missed'][] = $c['name'];
                unset($out['list'][$key]);
            } else {
                $out['list'][$key]['sketch'] = $sketch;
            }
            $out['ready']++;
        }

        return $out;
    }

    /** @return array{sketch: array<string, mixed>, path: string}|null */
    private function sketchOf(array $file, int $item): ?array
    {
        $path = $this->previews->sample($file, $item);
        if ($path === null) {
            return null;
        }
        $kept = $this->previews->keep($file, $item.'-sketch'.self::VERSION.'.json', fn (string $target) => file_put_contents($target, json_encode($this->matcher->sketch($this->previews->load($path)))));
        $sketch = $kept ? json_decode((string) file_get_contents($kept), true) : null;

        return is_array($sketch) ? ['sketch' => $sketch, 'path' => $path] : null;
    }

    /** @return array<string, mixed> columns of PrintPreviewCheck */
    private function check(DesignTask $task, array $item, array $sources): array
    {
        $result = fn (string $status, string $reason, ?array $c = null) => [
            'status' => $status, 'reason' => Str::limit($reason, 495, '…'), 'likeness' => $c && isset($c['alike']) ? (int) floor($c['alike'] * 100) : null,
            'candidate_key' => $c['key'] ?? null, 'candidate_name' => isset($c['name']) ? Str::limit($c['name'], 250, '') : null, 'candidate_reference' => isset($c['reference']) ? Str::limit($c['reference'], 250, '') : null,
        ];

        $views = $this->views($task, $item);
        if ($views === []) {
            return $result(PrintPreviewCheck::REVIEW, $item['whole'] ? 'This printing file could not be opened for comparing.' : 'No picture was found above this caption on the sheet.');
        }
        if ($views[0]['symbol']) {
            return $result(PrintPreviewCheck::REVIEW, 'The sheet shows the same picture for artworks of different proportions here, such as a cutting symbol. It cannot be compared with a preview.');
        }

        // Likely partners by pattern, and those that go by the same name whatever they look like.
        $ranked = [];
        foreach ($sources['list'] as $key => $c) {
            foreach ($views as $v => $view) {
                foreach ($this->matcher->fits($view['sketch'], $c['sketch']['sketch']) as $k => $fit) {
                    if ($k === 0) {
                        $ranked[$key] = max($ranked[$key] ?? -1, $fit['score']);
                    }
                    $fits[$key][] = $fit + ['view' => $v];
                }
            }
        }
        arsort($ranked);
        $named = array_filter($sources['list'], fn ($c) => $this->sameName($item, $c['name']));
        $try = array_slice(array_keys(array_filter($ranked, fn ($s) => $s >= 0.55)), 0, 4);
        $try = array_unique([...$try, ...array_slice(array_keys($named), 0, 3), ...array_slice(array_keys($ranked), 0, 1)]);

        $pairs = [];
        foreach ($try as $key) {
            $c = $sources['list'][$key];
            $picture = $this->previews->load($c['sketch']['path']);
            usort($fits[$key], fn ($p, $q) => $q['score'] - 0.3 * $q['stretch'] <=> $p['score'] - 0.3 * $p['stretch']);
            $best = null;
            foreach ($fits[$key] as $n => $fit) {
                if ($n > 0 && ($best['verdict'] === 'same' || $n > 2 || $fits[$key][0]['score'] - $fit['score'] > 0.04)) {
                    break;
                }
                $view = $views[$fit['view']];
                $r = $this->matcher->compare($view['image'], $view['sketch'], $picture, $c['sketch']['sketch'], $fit, false);
                if ($r['verdict'] === 'same' && $item['whole']) {
                    $fine = $this->matcher->compare($view['image'], $view['sketch'], $picture, $c['sketch']['sketch'], $fit, true);
                    $r = $fine['verdict'] === 'same' ? $r : ['verdict' => 'unsure'] + $fine;
                }
                if ($best === null || $r['alike'] - $r['top'] / 200 + ($r['verdict'] === 'same' ? 1 : 0) > $best['alike'] - $best['top'] / 200) {
                    $best = $r;
                }
            }
            $pairs[] = $best + $c + ['named' => isset($named[$key]), 'other' => $this->otherOrder($item, $c['name']), 'picture' => $picture];
        }
        usort($pairs, fn ($p, $q) => [$q['named'], $q['alike'] - $q['top'] / 200] <=> [$p['named'], $p['alike'] - $p['top'] / 200]);
        $of = fn (string $verdict) => array_values(array_filter($pairs, fn ($p) => $p['verdict'] === $verdict));

        if ($same = $of('same')) {
            $best = collect($same)->first(fn ($p) => ! $p['other']);
            if (! $best) {
                return $result(PrintPreviewCheck::REVIEW, 'This preview looks the same, but its file name has another order number.', $same[0]);
            }
            foreach ($same as $p) {
                if ($best['named'] || $p['key'] === $best['key']) {
                    continue;
                }
                $fit = $this->matcher->fits($best['sketch']['sketch'], $p['sketch']['sketch'], 1)[0];
                if ($this->matcher->compare($best['picture'], $best['sketch']['sketch'], $p['picture'], $p['sketch']['sketch'], $fit)['verdict'] !== 'same') {
                    return $result(PrintPreviewCheck::REVIEW, 'Two previews that differ from each other look like this artwork: '.$best['name'].' and '.$p['name'].'.', $best);
                }
            }

            return $result(PrintPreviewCheck::MATCHED, 'Corresponding preview image found.', $best);
        }

        if ($unsure = $of('unsure')) {
            return $result(PrintPreviewCheck::REVIEW, 'This preview looks alike, but a part, the proportions or the colours differ. Compare both pictures.', $unsure[0]);
        }

        $missed = array_values(array_unique($sources['missed']));
        $note = $missed === [] ? '' : ' Not compared, because they could not be read: '.implode(', ', array_slice($missed, 0, 5)).(count($missed) > 5 ? ' and '.(count($missed) - 5).' more' : '').'.';
        if ($pairs !== [] && $pairs[0]['named']) {
            return $result(PrintPreviewCheck::MISMATCH, 'The preview with this name shows a different picture.', $pairs[0]);
        }
        if ($note !== '') {
            return $result(PrintPreviewCheck::REVIEW, 'No corresponding preview was found among those that could be read.'.$note, $pairs[0] ?? null);
        }

        return $sources['list'] === []
            ? $result(PrintPreviewCheck::MISSING, 'There are no preview images in the Progress Updates of this ticket.')
            : $result(PrintPreviewCheck::MISSING, 'None of the '.count($sources['list']).' Progress Update preview(s) shows this artwork. The closest one is named here.', $pairs[0] ?? null);
    }

    /** The current artworks of the printing files. @return list<array{key: string, row: ?int, label: string, file: ?array<string, mixed>, file_name: string, box: ?array<int, float>, whole: bool, why: ?string}> */
    private function items(DesignTask $task): array
    {
        $files = [];
        $older = [];
        foreach ($task->printing_attachments ?? [] as $f) {
            if (is_array($f) && empty($f['removed_at'])) {
                $name = ' '.self::sourceName((string) $f['name']); // the space keeps a numeric name a string key
                if (isset($files[$name])) {
                    $older[] = $files[$name];
                }
                $files[$name] = $f; // rows belong to the latest file of a name
            }
        }

        $rows = [];
        foreach (array_values((array) ($task->print_detail_rows ?? [])) as $i => $row) {
            if (is_array($row)) {
                $rows[' '.($row['source'] ?? '')][$i] = $row;
            }
        }

        $items = [];
        $seen = [];
        foreach ($rows as $source => $group) {
            $file = $files[$source] ?? null;
            foreach ($group as $i => $row) {
                $label = trim((string) ($row['file_name'] ?? '')) ?: 'Row '.($i + 1);
                $box = $row['box'] ?? null;
                $whole = $box === null && count($group) === 1;
                $id = trim($source).'|'.$label;
                $seen[$id] = ($seen[$id] ?? 0) + 1;
                $why = match (true) {
                    in_array($source, [' ', ' manual'], true) => 'This row was added by hand, so there is no picture to compare.',
                    $file === null => 'The printing file of this row is not saved on this ticket. Save it under Attachments and it is compared.',
                    $box === null && ! $whole => 'The place of this artwork on the sheet is not known. Compare it by eye, or upload the sheet again.',
                    default => $this->unreadable($file),
                };
                $items[] = [
                    'key' => sha1($why === null ? PrintingFilePreviewService::keyFor($file).'|'.($whole ? 'whole' : implode(',', array_map(fn ($n) => number_format((float) $n, 3, '.', ''), $box))) : 'row|'.$id.'|'.$seen[$id]),
                    'row' => $i, 'label' => $label, 'file' => $file, 'file_name' => $file['name'] ?? (trim($source) === 'manual' ? 'Added manually' : trim($source)),
                    'box' => $whole ? null : $box, 'whole' => $whole, 'why' => $why,
                ];
            }
        }

        // After an Operation Rework the files of the earlier submission are only history: Operations gets the corrected ones.
        $active = $task->hasOpenOperationsCorrection() ? OperationsReworkService::uploadVersion($task) : OperationsReworkService::submittedVersion($task);
        foreach ([...array_values(array_diff_key($files, $rows)), ...$older] as $file) {
            if (OperationsReworkService::fileVersion($file) < $active) {
                continue;
            }
            $items[] = [
                'key' => sha1(PrintingFilePreviewService::keyFor($file).'|whole'), 'row' => null, 'label' => (string) $file['name'], 'file' => $file, 'file_name' => (string) $file['name'],
                'box' => null, 'whole' => true, 'why' => $this->unreadable($file),
            ];
        }

        return $items;
    }

    private function unreadable(array $file): ?string
    {
        return in_array(self::extension((string) $file['name']), self::IMAGES, true) ? null : 'A file of this type cannot be compared with a preview. Compare it by eye.';
    }

    /**
     * The possible pictures of an artwork, cut from its file, the likeliest first.
     *
     * @return list<array{path: string, image: GdImage, sketch: array<string, mixed>, symbol: bool}>
     */
    private function views(DesignTask $task, array $item): array
    {
        $info = $this->previews->describe($item['file']);
        if ($info['state'] !== 'ok' || $info['kind'] !== 'original') {
            return [];
        }

        // All artworks of a sheet are cut at once: the captions around a picture show where it ends.
        $sheet = $item['whole'] ? [$item] : array_values(array_filter($this->items($task), fn ($i) => $i['why'] === null && ! $i['whole'] && $i['file']['path'] === $item['file']['path']));
        $name = 'art-'.substr(sha1(self::VERSION.implode(',', array_column($sheet, 'key'))), 0, 16);
        $plan = $this->previews->keep($item['file'], $name.'.json', fn (string $target, string $dir) => file_put_contents($target, json_encode($this->cut($sheet, $task, $dir, $name))));
        $found = $plan ? json_decode((string) file_get_contents($plan), true)[$item['key']] ?? null : null;

        $views = [];
        foreach ($found['views'] ?? [] as $v) {
            $path = dirname($plan).'/'.$v['file'];
            $views[] = ['path' => $path, 'image' => $this->previews->load($path), 'sketch' => $v['sketch'], 'symbol' => $found['symbol']];
        }

        return $views;
    }

    /** @return array<string, array{views: list<array{file: string, sketch: array<string, mixed>}>, symbol: bool}> item key => its pictures */
    private function cut(array $items, DesignTask $task, string $dir, string $name): array
    {
        $image = $this->previews->load($dir.'/original');
        [$w, $h] = [imagesx($image), imagesy($image)];
        $whole = $items[0]['whole'];
        $cmyk = $this->previews->isCmyk($dir.'/original');
        $rects = $whole ? [$items[0]['key'] => [[0, 0, 1, 1]]] : $this->cropper->find($image, array_combine(array_column($items, 'key'), array_column($items, 'box')));

        $out = [];
        foreach (array_values($items) as $n => $item) {
            $out[$item['key']] = ['views' => [], 'symbol' => false];
            foreach ($rects[$item['key']] ?? [] as $v => [$x, $y, $rw, $rh]) {
                [$pw, $ph] = [max(1, (int) round($rw * $w)), max(1, (int) round($rh * $h))];
                $scale = min(1, 1400 / max($pw, $ph));
                $part = imagecreatetruecolor(max(1, (int) round($pw * $scale)), max(1, (int) round($ph * $scale)));
                imagefill($part, 0, 0, 0xFFFFFF); // for pictures with transparent parts
                imagecopyresampled($part, $image, 0, 0, (int) round($x * $w), (int) round($y * $h), imagesx($part), imagesy($part), $pw, $ph);
                if ($cmyk) {
                    $this->previews->paperColours($part);
                }
                $this->previews->save($part, $dir.'/'.($file = $name.'-'.$n.'-'.$v.'.jpg'), 90);
                $out[$item['key']]['views'][] = ['file' => $file, 'sketch' => $this->matcher->sketch($part, $whole ? 0 : self::SHADOW * $w / max($pw, $ph))];
            }
        }

        // One picture used for artworks of other proportions is a symbol (e.g. for cutting), not the artwork.
        $rows = array_values((array) $task->print_detail_rows);
        $shape = fn (array $i) => ($r = $rows[$i['row']] ?? []) && (float) ($r['width'] ?? 0) > 0 && (float) ($r['height'] ?? 0) > 0 ? log($r['width'] / $r['height']) : null;
        foreach ($whole ? [] : $items as $p => $a) {
            foreach (array_slice($items, $p + 1) as $b) {
                [$va, $vb] = [$out[$a['key']]['views'][0]['sketch'] ?? null, $out[$b['key']]['views'][0]['sketch'] ?? null];
                [$sa, $sb] = [$shape($a), $shape($b)];
                if (! $va || ! $vb || $sa === null || $sb === null || abs($sa - $sb) < 0.15 || abs(log($va['w'] / $va['h'] * $vb['h'] / $vb['w'])) > 0.06) {
                    continue;
                }
                $score = array_sum(array_map(fn ($m, $n) => $m * $n, $va['views'][0]['v'], $vb['views'][0]['v']));
                if ($score > 0.995) {
                    $out[$a['key']]['symbol'] = $out[$b['key']]['symbol'] = true;
                }
            }
        }

        return $out;
    }

    private function decidable(DesignTask $task, string $itemKey): array
    {
        $item = collect($this->report($task)['items'])->firstWhere('key', $itemKey);
        if (! $item || $item['status'] === 'pending') {
            throw ValidationException::withMessages(['previewCheck' => 'This artwork has changed or is still being compared. Check the list again.']);
        }

        return $item;
    }

    private function decide(DesignTask $task, User $designer, array $item, array $values): void
    {
        PrintPreviewCheck::query()->updateOrCreate(['design_task_id' => $task->id, 'item_key' => $item['key']], $values + [
            'status' => $item['status'], 'reason' => $item['reason'], 'candidates_key' => $this->candidatesKey($this->catalog->progressFiles($task)),
            'decided_by' => $designer->id, 'decided_at' => now(),
        ]);
    }

    private function candidatesKey(array $files): string
    {
        return sha1(self::VERSION.'|'.collect($files)->map(PrintingFilePreviewService::keyFor(...))->sort()->implode(','));
    }

    private function failure(array $file): string
    {
        return 'preview-check-failed:'.PrintingFilePreviewService::keyFor($file);
    }

    /** The preview goes by the name of this artwork: the same order number, or nearly the same words and numbers. */
    private function sameName(array $item, string $candidate): bool
    {
        if ($orders = self::orders($candidate)) {
            return array_intersect($orders, self::orders($item['label'])) !== [];
        }
        $names = $item['whole'] ? [$item['label'], $item['file_name']] : [$item['label']];

        return collect($names)->contains(function (string $name) use ($candidate) {
            [$a, $b] = [self::plain($name), self::plain($candidate)];
            [$da, $db] = [self::numbers($name), self::numbers($candidate)];
            if (min(mb_strlen($a), mb_strlen($b)) < 4 || ($da !== [] && $db !== [] && array_intersect($da, $db) === [])) {
                return false; // "IMG_001" and "IMG_002" are two names
            }
            similar_text($a, $b, $percent);

            return $percent >= 80 || str_contains($a, $b) || str_contains($b, $a);
        });
    }

    private function otherOrder(array $item, string $candidate): bool
    {
        [$a, $b] = [self::orders($item['label']), self::orders($candidate)];

        return $a !== [] && $b !== [] && array_intersect($a, $b) === [];
    }

    /** @return list<string> */
    private static function orders(string $name): array
    {
        preg_match_all('/ORD\W*0*(\d{3,})/i', $name, $m);

        return $m[1];
    }

    /** @return list<string> */
    private static function numbers(string $name): array
    {
        preg_match_all('/\d+/', self::stem($name), $m);

        return array_map(fn ($n) => ltrim($n, '0'), $m[0]);
    }

    private static function plain(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(self::stem($name)));
    }

    /** Without the extension; a caption such as "19.5 X 57 inch" has none. */
    private static function stem(string $name): string
    {
        return in_array(self::extension($name), [...self::IMAGES, 'zip'], true) ? pathinfo($name, PATHINFO_FILENAME) : $name;
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /** The name a file has in the "source" of its Print Details rows. */
    public static function sourceName(string $fileName): string
    {
        return trim(Str::limit(basename($fileName), 150, ''));
    }
}
