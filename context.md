# Operational Team module: context

Working notes for the Operations module (web + mobile). Last updated 2026-12-17.

## What exists

### Admin: User Onboarding / Operation Onboarding
- "Create User" is renamed **User Onboarding** (`resources/views/admin/users/create.blade.php`).
- **Operation Onboarding** (`/admin/operation-onboarding`, Admin only) bulk-creates `operations` users. Its features:
  - email chips with Manage Email autocomplete;
  - one or more **verticals per email group** (multi-select);
  - a common password;
  - preview, edit, then confirm, all in one DB transaction.
- Code: `Admin\OperationOnboardingController`, `resources/views/admin/operation-onboarding/create.blade.php` (kept pure ASCII on purpose).
- An Operation user's verticals are stored in `users.operation_verticals` (JSON list). The keys come from `User::OPERATION_VERTICALS`: outdoor, roadshow, fixtures, signage, pop_offsets, events_activations, media.
  - `User::assignedOperationVerticals()` returns `[]` unless the user has role `operations` and is active.

### Screen 02: Incoming Submissions (web)
- `/operations/submissions` (Livewire `Operations\IncomingSubmissions`). Operations users land here after login.
  - **Filters (one row on desktop):** Current Status (the five statuses), Zoho Project Number, Vertical (own only; labels from `IncomingSubmissionService::VERTICAL_LABELS`, e.g. RoadShow, POP and Offsets, Events and Activations), Media Type, searchable Designer, Clear Filters. There is no date filter on the web page. Filters live in the URL.
  - **Media Type** is never entered by anyone. `DesignTask::mediaType()` reads it from what the project already says: the Designer's handover Material and Print Type, then the BD requirement fields (board type, illumination, material, media, sign/fixture/product type…), then the task name and description. The six types are `DesignTask::MEDIA_TYPES` (Backlit, Nonlit, Frontlit, Acrylic, Sunboard, Vinyl; rename them there). The dropdown lists only types found on the user's submissions; a job that mentions none shows a dash. It is worked out in PHP per request (`IncomingSubmissionService::mediaTypes()`), not stored.
  - **Header search:** Print Job ID, Zoho number or Client.
  - **Table:** a count, the 11-column table (Print Job ID, Zoho Project Number, Task Name, Client, Vertical, Designer Name, Media Type, Material & Sq. Ft., Requested Delivery Date & Time, Current Status, Action) with column lines, and pagination ("Showing X–Y of Z submissions") at 4 per page.
  - **Typography/layout:** the same as the Designer module tables (Poppins; table text sizes come from `adinn-premium.css`), 46px filter controls, ADINN palette. Tablet: compact sidebar (901–1280px), filters in two rows, the table scrolls sideways. Phone: filters behind a Filters toggle and stacked, each row a compact record with a full-width View button.
- `/operations/submissions/{printJobId}` is a read-only detail page. It downloads printing files through the existing `tasks.printing-attachments.download` route.
- Sidebar: Incoming Submissions (with a "new" count); Dashboard, Job Review, Correction Queue, Job Monitoring, Issues & Rework and Collection Monitor are shown as **Soon** (not built). The avatar opens a profile dropdown.
- Styles: `public/css/operations.css`, loaded only on these pages.

### Visibility rule (backend, single source)
`App\Services\Operations\IncomingSubmissionService::scopeFor()` decides what a user can see:
- A submission is a `design_tasks` row with `operations_status` not null and either `status = completed`, or `status = rework` with `operations_status = correction_required` (a job sent back to the Designer by Screen 03 stays visible).
- `design_tasks.vertical` (the BD's vertical) must be in the user's `assignedOperationVerticals()`.
- No verticals means nothing is visible.
- An `operations_head` has no vertical filter and sees every vertical, read-only (`canReview()` is true only for role `operations` within its verticals).

Everything goes through it: the list, filters, detail (`findFor`, which returns 404 outside scope), the API, the printing-file download and WeTransfer link changes (`canView`). Filters are validated, and a vertical outside the user's own is rejected with "You can only filter by your own verticals."

### Operations workflow statuses
`DesignTask::OPERATIONS_WORKFLOW` (updated 2026-12-19). The six job statuses, plus the two outsource statuses that follow verification:

| Key | Label | Set by |
|---|---|---|
| `received` | New | Designer's Move to Operations (the Print ID is stored here) |
| `under_review` | Yet to Review | An Operations reviewer of the vertical first opens the job (`markYetToReview`); the review runs in this status |
| `correction_required` | Rework | Send Rework to Designer |
| `hold` | Hold | Put on Hold (reason required); Resume returns to `operations_status_before_hold` |
| `resubmitted` | Resubmitted | Designer's Resubmit to Operations |
| `approved` | Verified | In-house final approval (Correction Queue – Print > In-house Print) |
| `outsource_details_pending` | Outsource Details Pending | Outsource verification completed |
| `outsource_pending` | Outsource Pending | Outsource Details confirmed |

Flow: New → Yet to Review → Rework → Resubmitted → Yet to Review → Verified (or the outsource statuses). Hold is allowed from New, Yet to Review and Resubmitted (`OPERATIONS_HOLDABLE`); every review action is refused while on Hold. The Operations Head opening a job changes nothing. Legacy `submitted` is shown as New.

**Print ID:** `design_tasks.print_id` (unique), `PF-` + the Task ID without `DT-`, written once in `OperationsHandoverService::handover` and never changed by rework. `IncomingSubmissionService::printIdOf()` falls back to the derived value. The list search also matches it.

**Media Type:** 14 types in `DesignTask::MEDIA_TYPES` (Frontlit Flex … Glossy Finish Vinyl), still read from the job text (earliest mention wins; at the same position the longer match). A plain "Nonlit" or "Lamination" is not mapped. The list dropdown always shows all 14 + All Media Types. Old keys keep a label via `LEGACY_MEDIA_TYPES`.

### Printing Details captured at handover
- On the Designer's Prepare Printing File tab, a new **Printing Details** card requires four fields before **Move to Operations**:
  - Print Type (`DesignTask::PRINT_TYPES`, 17 types including OTHER)
  - Material
  - Sq. Ft.
  - Requested Delivery Date & Time
- `OperationsHandoverService::handover($task, $designer, $team, ?array $print)` validates them and saves them in the same locked update.
- Tickets handed over earlier show a dash for these fields.

### Mobile API (Sanctum, `/api/v1`, role `operations`)
- `GET /operations/submissions`: filters `status, zoho, vertical, print_type, designer, date_from, date_to, search`, plus `page` and `per_page` (max 50). Returns `{data, meta:{total,current_page,last_page,per_page,from,to}}`. Invalid filters return 422.
- `GET /operations/submissions/filters`: ordered `{key,label}` lists; verticals are the user's own only.
- `GET /operations/submissions/{printJobId}`: the detail, with `wetransfer_links` and `files[].url`. Each file URL is a **10-minute signed link** (`api.operations.files`), issued only after the vertical check. 404 when out of scope.
- `config/mobile.php` now allows `bd,designer,operations` by default. **If production sets `MOBILE_APP_ROLES` in `.env`, add `operations` there.**

### Flutter (`mobile/lib/features/operations/`)
- `submissions_data.dart`: models, `OperationsApi`, providers (filters, paginated list with load-more, filter options, detail).
- `incoming_submissions_screen.dart`:
  - debounced search;
  - a Filters bottom sheet with searchable pickers and a date range;
  - count, cards, pull-to-refresh, load-more;
  - loading skeleton, empty and error/retry states.
- `submission_detail_screen.dart`: read-only detail, opens links, downloads files.
- Operations users get the tabs **Submissions, Alerts, Profile** (`tabsFor('operations')`). Route `/operations/submission/:id`.

### Screen 03: Submission Details & Creative Review (web only)
Page: `operations.submissions.show` → `resources/views/operations/submissions/show.blade.php` hosting the Livewire component `App\Livewire\Operations\SubmissionReview` (view `livewire/operations/submission-review.blade.php`, styles `public/css/operations-review.css`). Routes allow `role:operations,operations_head`; every action re-checks `IncomingSubmissionService::canView/canReview` on the server.

Three tabs, switched client-side (Alpine) so unsaved input survives a tab change. A job bar above the tabs shows Print Job ID, Zoho Project Number, Client, Designer, Current Status and Rework Count.
- **Overview** (`SubmissionOverview`):
  - Task Information (11 read-only fields from the task) and Task Requirements (every scalar requirement field, dimensions, the Designer's printing details, the resubmission note).
  - Submitted Attachments, grouped as Client Call Recording / Creative / Company Details Upload / Other Attachments. Files are **downloaded** to be checked; only audio recordings play inline (`SubmissionFileController` previews audio only). WeTransfer links open externally. A file with no stored path shows an error state.
  - Operations Production Details: **Production Method** In-house / Outsource. Choosing **In-house** asks for the **Flex Ready Deadline as one date-and-time field** (`datetime-local`, must be in the future); Outsource asks nothing. **Save & Start Review** saves both and opens the Review tab. Start Review is idempotent (row lock, one cycle per `cycle_no`).
- **Review:**
  - "X of 7 stages completed" progress bar and a horizontal 7-step stepper (scrolls sideways on phones). Stages (`ReviewChecklist`): Client Details & Spelling, Size/Dimension & Sq. Ft., Material, Colour Code, Image Quality, Creative & File, Final.
  - Each stage is a checkbox checklist. All ticked = Verified; any unticked = Correction Required, and Operations Remarks are then required. Save Review / Previous / Next, with the unsaved-changes dialog.
  - **Return for Correction** is available as soon as any saved stage has unticked items (no need to finish all 7 stages). Its dialog lists the unticked items and remarks per stage.
  - When all 7 stages are Verified a Final Decision card appears. **Approve & Proceed** opens a confirmation dialog; for **In-house** it **asks again to confirm the Flex Ready Deadline** (prefilled with the saved value, editable). Outsource approval asks no deadline.
  - On a resubmitted cycle, stages that passed before are carried over (except Final); corrected stages and Final are reviewed again.
- **History:** read-only timeline grouped by cycle, **latest first**. Filters: All Activities / Designer Activities / Operations Activities / File Uploads / Review Decisions / Approval Activities. Data from `operations_activity_logs` (append-only) plus the handover rows from status history.
Correction / rework flow:
1. `SubmissionReviewService::sendCorrectionRequest` (one per cycle, row lock):
   - creates remarks `{task_id}-R01, R02…` (`max(sequence)+1` under the lock, with unique indexes);
   - sets the task to `status=rework` and `operations_status=correction_required`;
   - writes a `DesignTaskStatusHistory` row with `change_source=operations_correction_requested`;
   - notifies the Designer (bell + push). The ticket shows in the Designer's Rework column.
2. The Designer's Operations tab (`PreparePrintingFile`, correction mode):
   - shows the open remarks;
   - uploads new files as version `rework_count+2`. Earlier versions can't be removed, and existing links can't be edited;
   - **Resubmit to Operations** (`OperationsReworkService::resubmit`) needs at least one file of the new version. It then:
     - marks the remarks addressed;
     - sets the task back to `completed`, with `operations_status=resubmitted`;
     - increments `operations_rework_count`;
     - opens the next review cycle;
     - writes history `operations_rework_resubmitted`;
     - notifies Operations users of that vertical.
   - The Print Job ID never changes.
   - While the correction is open, the Designer's normal "Move to Waiting for BD Review" and rework submit are blocked (`DesignTask::awaitsOperationsRework()`).
3. `completeVerification`:
   - sets `operations_status=approved` and resolves the remarks (the cycle itself is stored as verified);
   - fires `App\Events\Operations\SubmissionVerified`, the integration point for Screen 04 (In-house) and Outsource. **No listener exists yet**, so nothing schedules the job.
   - In-house: requires the confirmed Flex Ready Deadline. If it differs from the saved one, a `revision` row (reason "Confirmed at final approval.") is added to `operations_deadline_histories`; the initial deadline is kept. A `deadline_confirmed` activity is logged either way. (`reviseDeadline` still exists in the service but the page no longer uses it.)

### Designer module: Move to Operations with six-stage verification (web only)
Where: the Designer task page, Operations tab (`App\Livewire\Designer\PreparePrintingFile`, view `livewire/designer/prepare-printing-file.blade.php`). The BD read-only Operations panel is unchanged.

- **Vertical and team:**
  - The Operations Team always follows the ticket's own vertical (`DesignTask::VERTICAL_OPERATIONS_TEAMS`, the existing Operations Team dropdown is pre-selected from it and disabled; no separate vertical box). Added `pop_offsets` and `media` teams (`OPERATIONS_TEAMS` + the map). Digital (`digital_inhouse`, `digital_marketing`) has no team of its own and is unchanged: the Designer still picks one.
  - `OperationsHandoverService::handover` enforces it under the row lock: a missing vertical or a team that does not match the vertical is refused (`vertical` / `operationsTeam` errors). The Livewire component ignores any posted team for a mapped vertical.
- **Flow:** **Move to Operations** (`startVerification`) first validates the Printing Details and vertical, saves a pending link/upload, then opens the stepper dialog. Nothing is handed over until **Confirm & Move to Operations** → confirmation modal → **Confirm Handover** (`moveToOperations`, the unchanged handover transaction).
- **Six stages** (`App\Support\Designer\HandoverChecklist`, 23 items, separate from the seven-stage Operations review): Client Details & Content, Size & Dimension, Media & Material, Design & Artwork Quality, Reference & Requirement Matching, Final Printing File. Each item is a plain checkbox (no Verified / Not Verified wording, no remarks, no voice): ticked = verified; on Save Verification an unticked item is stored as Not Verified (stage red); Previous / Next save ticked items and only un-tick items that were saved before.
- **Stage colours** (`DesignerHandoverChecklistService::states`): green tick = saved with every item Verified; red X = any item Not Verified; blue = visited but incomplete; grey = not visited. Opening a stage never turns it green; an unmarked item has no row and never counts as verified. Save Verification advances only after a fully verified stage. Previous / Next / a stepper click save the marked items of the stage first, so nothing is lost.
- **Gate:** `handover()` re-checks `isComplete()` (all six stages verified) inside the transaction; a failed or incomplete item blocks it. The history row note gains "Designer verification: 6 of 6 stages verified." The success popup reads "Project successfully handed over to the Operations Team."
- **Unchanged:** Operations correction and Designer resubmission (`resubmitToOperations`) do not use this checklist; `startVerification` is forbidden in correction mode. Existing tickets have no checklist rows, so every stage starts grey. Printing Details typed but not saved are lost on refresh, as before. The Print ID is not generated here.
- **Storage:** `designer_handover_stages` (visited_at, status open/verified/not_verified, saved_by/at; unique per ticket+stage) and `designer_handover_items` (result verified/not_verified, checked_by/at; unique per ticket+item). Models `DesignerHandoverStage` / `DesignerHandoverItem`.

### Job Review, Outsource Details and Correction Queue – Print (web only, 2026-12-18)
Supersedes the Screen 03 stage list and approval flow above; the page route is the same (`operations.submissions.show`, title "Job Review").
- **Sidebar (Operations only):** Dashboard, Incoming Submissions, Correction Queue – Print, Outsource Tasks, My Profile. No "Soon" items. `/operations` redirects to the dashboard.
- **Tabs:** Overview (job information, design details, campaign & delivery, download files, voice messages, Review Job button) / Review (locked until a production type is chosen) / History (read-only, backend-generated, latest first).
- **Select Production Type popup:** In-house needs the Flex Production Deadline as a separate date and time; Outsource asks nothing. Sets `under_review`.
- **7 stages** (`ReviewChecklist`, replaces the old 7): Client & Content, Size & Sq. Ft., Material, Colour, Design File, Production, Final Production. Unticked items = failed (red X); each needs a stage-specific reason and a text or voice remark (record / stop / play / delete & re-record). Old-stage results stay read-only in History (`LEGACY_STAGES`).
- **Rework:** all failed items go to the Designer as one grouped correction request (remark codes `TASKID-R01…`, reason + text or "See the voice remark recorded by Operations."). Designer resubmits; Operations verifies again.
- **In-house:** "Approve Job for Printing" popup with editable date + time → `approved`, `moved_to_print_queue` log, appears under In-house Print.
- **Outsource:** "Operational Verification Completed" popup → Outsource Details form (`Livewire\Operations\OutsourceDetails`, `OutsourceDetailsService`): reason (5 options), media type, decimal sq ft, vendor details + attachments (max 10), Zoho URL or Zoho PO document (at least one), verified design file (a creative of the approved version, or a new upload). Confirm → `operations_outsource_jobs` row, `outsource_pending`, shows under Outsource Print and Outsource Tasks. One outsource job per task (unique + lock).
- **Files:** voice remarks and outsource files are on the private `local` disk (`operations/voice-remarks/{task_id}/`, `operations/outsource/{task_id}/`) and served through authorized routes (`operations.submissions.voice`, `operations.outsource.files`). Earlier files and review records are never overwritten.
- **Routes:** `operations.dashboard`, `operations.queue` (`?tab=in_house|outsource`), `operations.outsource.index`, `operations.outsource.edit`, `operations.outsource.files`, `operations.submissions.voice` (`PrintQueueController`, `SubmissionFileController`).
- **Styles:** `public/css/operations-job-review.css` (`jr-*`).

### Reset a Verified job to New (testing)

`php artisan operations:reset-job-to-new PF-2026-00112 --force` (dry run without `--force`): only a Verified In-house job (`operations_status=approved`, latest cycle `verified`). Sets `operations_status=received` only, adds a new `pending` review cycle and a `reset_to_new` activity row; earlier cycles, stages, items and every other job field are kept. Carry-over of passed stages now happens only after a rework (previous cycle `correction_requested`), so a reset job is reviewed in all 7 stages. Used on the dev DB on 2026-12-19 for DT-2026-00112 / PF-2026-00112 (backup `E:\xampp\db-backups\adinn_design_task_manager_before_reset_PF-2026-00112_20261219_205421.sql`).

### Review tab: Passed / Failed / Not checked (web + API, 2026-12-19)
Keeps the seven stages (`ReviewChecklist`). Replaces the per-item reason/remark/voice of the earlier Review tab.
- **Items:** each is Passed (`operations_review_items.result = verified`), Failed (`failed`) or Not checked (`not_reviewed` / no row). Not checked is never a failure. Every click is saved at once (`setItemStatus`); a completed stage that changes goes back to `incomplete`.
- **Reasons:** one reason per item (`item_reasons` in `ReviewChecklist`; older reason keys stay for labels). A failed item stores its reason in `reason_key`; the stage dropdown shows them as tags and cannot select anything else.
- **Remark and voice per stage:** `operations_review_stages.remarks` (+ `remarks_by/at`) and `voice_path/mime/size/by/at` (private `local` disk, `operations.submissions.stage-voice`). The remark is required (not blank) when any item failed. The voice is optional.
- **Completing a stage** (`completeStage`, Save Stage / Next Stage): every item assessed, reasons = the failed items' reasons, remark when failed. A failed stage does not block later stages.
- **Final approval:** `approvalCheck()` reads the database (all seven stages completed, every item Passed). The final card lists blocking stages with failed items, reasons and "Go to stage"; `completeVerification` re-checks under the lock before the existing approval popup/routing runs.
- **Rework to Designer:** only completed failed stages are sent; each remark gets the stage remark and stage voice.
- **API** (Sanctum, `role:operations`, `Api\Operations\ReviewController`): `GET …/submissions/{id}/review`, `GET …/review/approval-check`, `PUT …/stages/{stage}/items/{item}`, `PUT …/stages/{stage}/remark`, `POST …/stages/{stage}/complete`, `GET|POST|DELETE …/stages/{stage}/voice`.
## Migrations (new, reversible, additive only)
1. `2026_12_17_000000_add_operation_verticals_to_users_table`: `users.operation_verticals` JSON, nullable.
2. `2026_12_17_000001_add_print_details_to_design_tasks_table`:
   - nullable columns `print_type`, `print_material`, `print_sq_ft`, `requested_delivery_at`;
   - indexes on `print_type`, on (`vertical`, `operations_status`), and on `operations_handed_over_at`.

3. `2026_12_17_000002_add_operations_review_fields_to_design_tasks_table`: nullable `printing_method`, `printing_method_set_by`, `printing_method_set_at`, `flex_ready_deadline_initial_at`, `flex_ready_deadline_at`; `operations_rework_count` (default 0).
4. `2026_12_17_000003_create_operations_review_tables`: new tables `operations_review_cycles`, `operations_review_stages`, `operations_review_items`, `operations_correction_remarks`, `operations_deadline_histories`, `operations_activity_logs`. `down()` drops only these new tables.

5. `2026_12_18_000000_create_designer_handover_verification_tables`: new tables `designer_handover_stages` and `designer_handover_items`. `down()` drops only these two. **Run on the scratch DB `adinn_scratch` only; not run on the dev or production database.**

6. `2026_12_19_000000_add_job_review_remarks_and_outsource_jobs`: adds reason_key/voice columns to `operations_review_items` and `operations_correction_remarks`, `approved_version` to `operations_review_cycles`, and the new table `operations_outsource_jobs`. `down()` drops only these. Run on `adinn_scratch`, and on the dev DB `adinn_design_task_manager` on 2026-12-18 after a backup (`E:\xampp\db-backups\adinn_design_task_manager_before_2026_12_19_20261218_234842.sql`).

7. `2026_12_20_000000_add_print_id_and_hold_to_design_tasks`: `design_tasks.print_id` (unique), `operations_status_before_hold`, `operations_held_at`, `operations_held_by`; backfills `print_id` only where empty for handed-over jobs. `down()` drops only these. Run on `adinn_scratch` (up, down, up) and on the dev DB on 2026-12-19 after a backup.
8. `2026_12_21_000000_add_stage_remark_and_voice_to_operations_review_stages`: `remarks_by`, `remarks_at`, `voice_path`, `voice_mime`, `voice_size`, `voice_by`, `voice_at` and an index on (`review_cycle_id`, `result`). Run on scratch (up, down, up) and on the dev DB on 2026-12-19 (backup `E:\xampp\db-backups\adinn_design_task_manager_before_2026_12_20_21_20261219_195141.sql`).

Migrations 7 and 8 have been run on the dev DB (2026-12-19, after a backup). Migrations 1 and 2 have been run on the dev DB (after a backup) and on scratch. Migrations 3 and 4 have been run (up, down, up) on the scratch DB `adinn_scratch` only. **They have not been run on the dev or production database.**

## Sample data (dev/test only)
`php artisan db:seed --class=OperationsSampleSubmissionsSeeder` adds DP-2026-0101 to DP-2026-0104 from the reference.
- It refuses to run in production, is not registered in `DatabaseSeeder`, creates no user accounts (it reuses existing BD and Designer users), and is idempotent.

## Tests
- PHP:
  - `tests/Feature/Operations/IncomingSubmissionsTest.php` (18 tests, including Media Type detection/filter and the refined page): visibility, tampering, files/links, filters, pagination, Livewire, roles, mobile login.
  - `tests/Feature/Admin/OperationOnboardingTest.php` (20 tests).
  - Additions to `PreparePrintingFileWorkflowTest` (5 tests) and `OperationsAccessTest`.
  - `tests/Feature/Operations/SubmissionReviewTest.php` (19 tests, Screen 03 redesign): access per vertical and head, method + single date-time deadline validation, outsource without deadline, checkbox stages and remarks, save and reload, correction from any stage, carried-over stages on rework, approval with deadline confirmation, outsource approval, history order and filters.
  - Full suite on scratch (2026-12-17, after the Screen 02 refinement): 340 passed, 1 skipped (pre-existing).
  - Browser walkthrough of the refined Screen 02 (scratch DB): 26/26 checks passed on desktop 1440, tablet 1024/820 and phone 390.
  - Full suite on scratch (2026-12-17, after the Screen 03 redesign): 342 passed, 1 skipped (pre-existing).
  - Browser walkthrough of the redesigned Screen 03 (Node + Chrome DevTools, scratch DB): 41/41 checks passed (in-house approval with deadline confirmation, outsource approval, return for correction, unsaved guard, phone 390 and tablet 1024).
  - `tests/Feature/Designer/HandoverVerificationTest.php` (17 tests): vertical/team lock and the POP and Offsets / Media routing, missing vertical, wrong team, Digital picker, exact checklist items, grey start for existing tickets, stage colours and persistence, navigation saving, input validation, the final gate, confirm modal, handover details, duplicate handover, access, Operations correction unaffected. `PreparePrintingFileWorkflowTest` and `OperationsWorkflowTest` were adapted (team follows the vertical; a test helper `tests/Concerns/CompletesHandoverChecklist.php` seeds a completed checklist).
  - Full suite on scratch (2026-12-18, after the Designer verification): 361 passed, 1 skipped (pre-existing).
  - Browser walkthrough of the Designer verification (Node + Chrome DevTools, scratch DB): 30/30 checks passed (vertical lock, stepper colours, refresh persistence, final modal, handover to Operations, Operations Head sees it, out-of-vertical executive does not, phone 390 and tablet 1024).
  - Job Review / Outsource (2026-12-18): `SubmissionReviewTest` rewritten (19 tests), new `tests/Feature/Operations/OutsourceAndPrintQueueTest.php` (5 tests), `IncomingSubmissionsTest` updated (18). Operations tests 42 passed; full suite on scratch 366 passed, 1 skipped (pre-existing).
  - Browser walkthrough of Job Review / Outsource / Print Queue (Node + Chrome DevTools, fake mic, scratch DB): 44/44 checks passed, incl. phone 390.
  - Print ID / statuses / media types (2026-12-19): new `tests/Feature/Operations/PrintIdAndJobStatusTest.php` (5 tests), Incoming/Outsource/Review tests updated. Operations tests 47 passed; full suite on scratch 371 passed, 1 skipped (pre-existing). Browser walkthrough 28/28 (Print ID from the real handover, 14 media options, filter combinations, Yet to Review on open, Hold/Resume, history, phone 390).
  - Review tab (2026-12-19): new `tests/Feature/Operations/ReviewTabTest.php` (11 tests: reason mapping, three states, stage validation, voice, navigation, approval check, rework, API, page). Full suite on scratch 380 passed, 1 skipped. Browser walkthrough 38/38.
  - `tests/Feature/.gitignore` ignores everything in that folder, so commit with `git add -f`.
- Flutter: `mobile/test/operations_submissions_test.dart` (7 tests).
- Run PHP tests only against the scratch DB (see CLAUDE.md).

## Remaining work / known gaps
- Screen 04 (In-house scheduling), Job Monitoring and Collection Monitor are not built. There is no Printing Head screen; outsource tasks are visible in the Ops pages only.
- The Designer cannot play Operations voice remarks (Designer module unchanged); they see a text pointer instead.
- Outsource jobs approved under the old flow (`approved` + outsource) appear in neither queue tab.
- Voice recording needs HTTPS or localhost. Livewire's temporary upload limit (~12 MB) is lower than the service's 50 MB.
- `operations_head` users are created through Admin → User Onboarding (the role dropdown), not Operation Onboarding.
- The Printing Method is locked once the first review starts. Only the deadline can be revised, and only after verification.
- Cost data does not exist yet, so Cost Details shows a message.
- The API returns the five statuses and a new `media_type`/`media_type_label` per row (and accepts a `media_type` filter); it still accepts `print_type` and the date range so the current Flutter app keeps working. Flutter was not changed and has no Screen 03 (web only, by request).
- The brief's vertical list names "Digital Marketing"; the app has no such vertical. The seventh Operations vertical is still Media.
- CLAUDE.md still says Operations users land on their profile and that there is no Operations page. That text is now outdated.
- `operations_team` (chosen by the Designer) is shown but not used for routing; visibility follows `design_tasks.vertical`.
