<?php

namespace Database\Seeders;

use App\Models\DesignerHandoverItem;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\DesignTaskEodRecord;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewStage;
use App\Models\User;
use App\Services\Operations\OperationsReworkService;
use App\Services\Operations\SubmissionReviewService;
use App\Services\OperationsHandoverService;
use App\Services\Printing\PreviewMatchService;
use App\Support\Designer\HandoverChecklist;
use App\Support\Operations\OperationsTaskWriter;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: tickets of the designer srbedev@adinn.co.in at Operations and in every step of the
 * Operation Rework. They go through the real services, so the statuses, checklists and history are the genuine ones.
 * Nobody is notified, and pictures are only written when uploads are kept on this machine (STORAGE_TYPE=local).
 *
 * Tagged task_id "SRB-OPS-xx". Tickets that exist are left as they are:
 *   php artisan db:seed --class=MockOperationReworkSeeder
 */
class MockOperationReworkSeeder extends Seeder
{
    private const ONE = ['content_verification' => ['text_spelling' => 'The shop name is spelt wrong in the second line. Correct it as in the brief.']];

    private const MANY = [
        'content_verification' => ['contact_details' => 'Use the new phone number 98400 12345.', 'logos_brands' => 'The old logo is used. Take the 2026 logo from the attachments.'],
        'size_dimension_check' => ['width' => 'Width must be 20 ft. The file is 18 ft.'],
        'artwork_quality_check' => ['image_quality' => 'The product photo is blurred at full size.', 'text_not_cut' => 'The offer text is cut at the right edge.'],
    ];

    private const COLOUR = ['artwork_quality_check' => ['colours' => 'The brand red looks orange. Use the CMYK value from the brand guide.']];

    /** [vertical, nature, client, name, creatives, where the ticket stops, what Operations failed] */
    private const JOBS = [
        ['outdoor', 'new_creative_design', 'Kalyan Jewellers', 'Bypass Hoarding Print', 2, 'received', []],
        ['signage', 'creative_adaptation', 'Saravana Stores', 'Lobby Sign Board Print', 1, 'under_review', []],
        ['events_activations', 'element_design_with_creative', 'Hyundai', 'Welcome Arch Print', 2, 'approved', []],
        ['outdoor', 'new_creative_design', 'Lalithaa Jewellery', 'Signal Hoarding Rework', 2, 'rework', self::ONE],
        ['fixtures', 'design_with_creative', 'Reliance Trends', 'Wall Bay Panel Rework', 4, 'rework', self::MANY],
        ['media', 'own_creative', 'Bata', 'Bus Back Panel Rework (deadline passed)', 2, 'overdue', self::COLOUR],
        ['pop_offsets', 'creative_design', 'Aachi Masala', 'Counter Standee Rework (sent back by BD)', 3, 'sent_back', self::MANY],
        ['roadshow', 'new_creative_design', 'TVS Motors', 'Van Wrap Second Rework', 2, 'second_rework', self::ONE],
        ['signage', 'creative_adaptation', 'Pothys', 'Fascia Board Rework (with BD)', 2, 'with_bd', self::MANY],
        ['outdoor', 'new_creative_design', 'GRT Jewellers', 'Bus Shelter Rework (BD approved)', 2, 'bd_approved', self::ONE],
        ['fixtures', 'design_with_creative', 'Max Fashion', 'Endcap Display Rework (resubmitted)', 2, 'resubmitted', self::COLOUR],
    ];

    private User $bd;

    private User $designer;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('MockOperationReworkSeeder is for development/testing only.');
        }
        if (config('filesystems.disks.spaces.driver') !== 'local-spaces') {
            throw new RuntimeException('Set STORAGE_TYPE=local first: mock pictures must not go to the live bucket.');
        }

        $this->bd = User::where('email', 'bd@adinn.com')->where('role', 'bd')->first() ?? throw new RuntimeException('Needs the BD user bd@adinn.com.');
        $this->designer = User::where('email', 'srbedev@adinn.co.in')->where('role', 'designer')->first() ?? throw new RuntimeException('Needs the designer srbedev@adinn.co.in.');

        Notification::fake();
        $created = 0;
        try {
            foreach (self::JOBS as $i => $job) {
                $ref = 'SRB-OPS-'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
                if (DesignTask::where('task_id', $ref)->exists()) {
                    continue;
                }
                DB::transaction(fn () => $this->ticket($ref, $i + 1, $job));
                $created++;
            }
        } finally {
            Carbon::setTestNow();
        }

        $this->command?->info("{$created} of ".count(self::JOBS)." mock tickets created for {$this->designer->email}.");
    }

    private function ticket(string $ref, int $n, array $job): void
    {
        [$vertical, $nature, $client, $name, $creatives, $stop, $failed] = $job;
        $ops = User::where('role', 'operations')->where('is_active', true)->whereJsonContains('operation_verticals', $vertical)->first()
            ?? throw new RuntimeException("Needs an Operations user for {$vertical}.");
        $review = app(SubmissionReviewService::class);
        $rework = app(OperationsReworkService::class);

        $this->at(120 + $n);
        $task = DesignTask::query()->create([
            'task_id' => $ref, 'assigned_at' => now(), 'assigned_by' => $this->bd->id, 'task_name' => '[MOCK] '.$name, 'zoho_project_number' => 'ZP-OPS-'.(4000 + $n),
            'vertical' => $vertical, 'task_nature' => $nature, 'task_category' => 'client', 'party_type' => 'client', 'party_name' => $client,
            'contact_person' => 'Mock Contact '.$n, 'mobile_number' => '9840200'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'priority' => ['low', 'medium', 'high', 'urgent'][$n % 4], 'due_at' => now()->addDays(8)->setTime(18, 0), 'designer_id' => $this->designer->id,
            'total_creatives' => $creatives, 'status' => 'assigned_tasks', 'requirements' => ['brief' => 'Mock job. Not real client data.'],
        ]);
        $this->moved($task, null, 'assigned_tasks', $this->bd, 'task_assigned');
        $this->at(110);
        $this->moved($task, 'assigned_tasks', 'in_progress', $this->designer, 'kanban_drag');

        // The creatives BD approved, on Progress Updates.
        $this->at(90);
        $files = [];
        for ($c = 1; $c <= $creatives; $c++) {
            $files[] = ['disk' => 'spaces', 'path' => $this->picture($task, "progress/creative-{$c}.png", $client, $name, "Creative {$c}", 1), 'name' => Str::slug($name)."-creative-{$c}.png"];
        }
        DesignTaskEodRecord::query()->create([
            'design_task_id' => $task->id, 'designer_id' => $this->designer->id, 'update_type' => 'progress', 'completed_count' => $creatives, 'total_creatives_snapshot' => $creatives,
            'cumulative_completed' => $creatives, 'remaining_creatives' => 0, 'rework_count_snapshot' => 0, 'attachment_disk' => 'spaces', 'attachment_path' => $files[0]['path'],
            'attachment_original_name' => $files[0]['name'], 'extra_attachments' => array_slice($files, 1) ?: null, 'submitted_at' => now(),
        ]);
        $this->moved($task, 'in_progress', 'waiting_confirmation', $this->designer, 'progress_completed');

        $this->at(80);
        DB::table('design_task_bd_reviews')->insert(['design_task_id' => $task->id, 'submitted_by' => $this->bd->id, 'action' => 'completed', 'number_of_creatives' => $creatives, 'comment' => 'Mock: approved, prepare the printing file.',
            'designer_attitude' => 4.5, 'design_satisfaction' => 4.5, 'rework_iteration' => 4.5, 'meeting_deadline' => 4.5, 'client_satisfaction' => 4.5, 'overall_rating' => 4.5, 'created_at' => now(), 'updated_at' => now()]);
        $this->moved($task, 'waiting_confirmation', DesignTask::STATUS_PREPARE_PRINTING_FILE, $this->bd, 'bd_move_to_prepare_printing_file');

        $this->at(72);
        OperationsTaskWriter::update($task, ['wetransfer_links' => ['https://we.tl/t-mock'.$n]]);
        $task = $this->handOver($task, $creatives, 1);
        if ($stop === 'received') {
            return;
        }

        $this->at(60);
        $review->startReview($task, $ops, null, null);
        if ($stop === 'under_review') {
            foreach (array_slice(array_keys(ReviewChecklist::STAGES), 0, 2) as $stage) {
                $this->check($task, $ops, $stage, []);
            }

            return;
        }
        if ($stop === 'approved') {
            $this->checkAll($task, $ops, []);
            $review->completeVerification($task->fresh(), $ops, now()->addDays(6)->format('Y-m-d\TH:i'), [], [], 'in_house');

            return;
        }

        $this->reject($task, $ops, $failed, $stop === 'overdue' ? 40 : 60 + 48);
        if (in_array($stop, ['rework', 'overdue'], true)) {
            return;
        }

        $this->at(40);
        $this->sendToBd($task, 1, 'All corrections are done. Please check the new creatives.');
        if ($stop === 'with_bd') {
            return;
        }

        $this->at(30);
        if ($stop === 'sent_back') {
            $rework->sendBackToDesigner($task->fresh(), $this->bd, 'The phone number is still the old one in creative 1. Correct it and send it again.');

            return;
        }
        $rework->moveToPreparePrintingFile($task->fresh(), $this->bd);
        if ($stop === 'bd_approved') {
            return;
        }

        $this->at(24);
        $task = $this->handOver($task->fresh(), $creatives, 2);
        if ($stop === 'second_rework') {
            $this->at(12);
            $review->startReview($task, $ops, null, null);
            $this->reject($task, $ops, ['content_verification' => ['text_spelling' => 'The first line is right now, but the address line still has a spelling mistake.']], 12 + 30);
        }
    }

    /** Everything below happens this many hours before now. */
    private function at(int $hoursAgo): void
    {
        Carbon::setTestNow();
        Carbon::setTestNow(now()->subHours($hoursAgo));
    }

    private function moved(DesignTask $task, ?string $from, string $to, User $by, string $source): void
    {
        OperationsTaskWriter::update($task, ['status' => $to]);
        DesignTaskStatusHistory::query()->create(['design_task_id' => $task->id, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $by->id, 'change_source' => $source, 'note' => 'Mock data.']);
    }

    /** Printing files, the six verification stages, the preview check and Move to Operations. */
    private function handOver(DesignTask $task, int $creatives, int $version): DesignTask
    {
        $files = array_values($task->printing_attachments ?? []);
        for ($c = 1; $c <= $creatives; $c++) {
            // A rework only changed creative 1.
            $path = $this->picture($task, "printing/v{$version}-print-{$c}.png", $task->party_name, Str::after($task->task_name, '[MOCK] '), "Creative {$c}", $c === 1 ? $version : 1);
            $files[] = ['disk' => 'spaces', 'path' => $path, 'name' => Str::slug($task->task_name)."-print-{$c}-v{$version}.png", 'size' => Storage::disk('spaces')->size($path), 'version' => $version];
        }
        OperationsTaskWriter::update($task, ['printing_attachments' => $files]);

        foreach (HandoverChecklist::STAGES as $stage => $definition) {
            DesignerHandoverStage::query()->updateOrCreate(['design_task_id' => $task->id, 'stage_key' => $stage],
                ['status' => DesignerHandoverStage::VERIFIED, 'visited_at' => now(), 'saved_at' => now(), 'saved_by' => $this->designer->id]);
            foreach (array_keys($definition['items']) as $item) {
                DesignerHandoverItem::query()->updateOrCreate(['design_task_id' => $task->id, 'item_key' => $item],
                    ['stage_key' => $stage, 'result' => DesignerHandoverItem::VERIFIED, 'checked_by' => $this->designer->id, 'checked_at' => now()]);
            }
        }

        $matches = app(PreviewMatchService::class);
        for ($i = 0; $i < 50 && $matches->advance($task->fresh())['pending'] > 0; $i++);
        $open = array_column(array_filter($matches->report($task->fresh())['items'], fn ($item) => ! $item['resolved']), 'key');
        if ($open !== []) {
            $matches->acknowledge($task->fresh(), $this->designer, $open, 'Mock data.');
        }

        return app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, DesignTask::defaultOperationsTeamFor($task->vertical), ['print_type' => 'uv', 'print_material' => 'Vinyl', 'print_sq_ft' => 80 * $creatives]);
    }

    private function check(DesignTask $task, User $ops, string $stage, array $bad): void
    {
        $results = array_map(fn () => 'passed', ReviewChecklist::STAGES[$stage]['items']);
        foreach (array_keys($bad) as $item) {
            $results[$item] = 'failed';
        }
        app(SubmissionReviewService::class)->completeStage($task->fresh(), $ops, $stage, $results, ReviewChecklist::reasonsForFailed($stage, array_keys($bad)), $bad === [] ? null : implode("\n", $bad));
    }

    /** Checks every stage that is still open (a second round keeps what passed before). */
    private function checkAll(DesignTask $task, User $ops, array $failed): void
    {
        $cycle = OperationsReviewCycle::query()->where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();
        $verified = $cycle->stages()->where('result', OperationsReviewStage::RESULT_VERIFIED)->pluck('stage_key')->all();
        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            if (! in_array($stage, $verified, true)) {
                $this->check($task, $ops, $stage, $failed[$stage] ?? []);
            }
        }
    }

    private function reject(DesignTask $task, User $ops, array $failed, int $deadlineInHours): void
    {
        $this->checkAll($task, $ops, $failed);
        app(SubmissionReviewService::class)->sendCorrectionRequest($task->fresh(), $ops, null, null, now()->addHours($deadlineInHours)->format('Y-m-d\TH:i'));
    }

    private function sendToBd(DesignTask $task, int $creatives, string $note): void
    {
        $task = $task->fresh();
        $staged = $this->picture($task, 'staging/new-creative-1.png', $task->party_name, Str::after($task->task_name, '[MOCK] '), 'Creative 1', 2);
        $upload = FileUpload::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->designer->id, 'design_task_id' => $task->id, 'purpose' => 'rework', 'original_filename' => Str::slug($task->task_name).'-creative-1-corrected.png',
            'size_bytes' => Storage::disk('spaces')->size($staged), 'cloud_disk' => 'spaces', 'cloud_key' => $staged, 'multipart_upload_id' => 'mock', 'part_size_bytes' => 5242880, 'status' => 'completed',
        ]);
        $answers = $task->correctionRemarks()->where('resolution_status', 'open')->pluck('id')->mapWithKeys(fn ($id, $i) => [$id => ['corrected' => true, 'remark' => $i === 0 ? 'Corrected as asked.' : null]])->all();
        app(OperationsReworkService::class)->submitForReview($task, $this->designer, $answers, $note, (string) $upload->id, $creatives);
    }

    /** A simple artwork picture. @return string its path on the spaces disk */
    private function picture(DesignTask $task, string $file, string $client, string $title, string $label, int $version): string
    {
        $seed = crc32($task->task_id.$label);
        $image = imagecreatetruecolor(1200, 720);
        $dark = imagecolorallocate($image, 20 + $seed % 90, 20 + intdiv($seed, 100) % 90, 40 + intdiv($seed, 10000) % 110);
        $light = imagecolorallocate($image, 200 + $seed % 55, 190 + intdiv($seed, 100) % 65, 150 + intdiv($seed, 10000) % 100);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $dark);
        imagefilledellipse($image, 780 + $seed % 250, 200 + $seed % 300, 520, 520, $light);
        imagefilledrectangle($image, 0, 590, 1200, 720, $light);
        $font = collect(['C:/Windows/Fonts/arialbd.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'])->first(fn ($f) => is_file($f));
        $write = function (string $text, int $size, int $y, int $colour) use ($image, $font) {
            $font ? imagettftext($image, $size, 0, 60, $y, $colour, $font, $text) : imagestring($image, 5, 60, $y - 15, $text, $colour);
        };
        $write($client, 48, 170, $white);
        $write(Str::before($title, ' ('), 28, 250, $white);
        $write($label.($version > 1 ? ' - corrected' : ''), 24, 320, $white);
        $write('MOCK ARTWORK - '.$task->task_id, 24, 665, $dark);
        ob_start();
        imagepng($image);
        $path = trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/').'/mock/'.$task->task_id.'/'.$file;
        Storage::disk('spaces')->put($path, (string) ob_get_clean());

        return $path;
    }
}
