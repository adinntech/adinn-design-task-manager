# Adinn Design Task Manager — Complete Project Documentation

Multi-vertical **design task management system** for Adinn. Business Development (BD) staff raise design requests, Designers execute them, the Designer Head and Admin supervise, and Operations receives the final handover. It ships as a **Laravel web app** plus a **Flutter mobile app** (BD + Designer only) that share one REST API.

---

## 1. Tech Stack

### 1.1 Backend (web + API)

| Area | Technology |
|---|---|
| Language / Framework | PHP 8.3+ (Docker image runs PHP 8.5.9), **Laravel 13** |
| Realtime UI | **Livewire 4** (kanban boards, task detail, notification bell) |
| Websockets | **Laravel Reverb** (port 8081 locally; private channel `App.Models.User.{id}`) |
| API auth | **Laravel Sanctum** (personal access tokens for the mobile app) |
| Database | MySQL / MariaDB 10.4 (XAMPP locally, Docker in prod). SQLite only in `phpunit.xml` |
| Queue / Cache / Session | `database` driver for all three |
| File storage | `public` disk + **`spaces`** disk (S3-compatible **DigitalOcean Spaces**, `league/flysystem-aws-s3-v3`) |
| Large uploads | Multipart cloud upload (`CloudMultipartUploadService`, `FileUploadController`) with resumable parts, abandoned-upload cleanup hourly |
| Excel / reports | `phpoffice/phpspreadsheet`; Google Sheets live sync (`GoogleSheetsClient`, `LiveSheetSyncService`) |
| Push notifications | Web Push (`minishlink/web-push`, VAPID) + **Firebase Cloud Messaging** (`FcmService`) for mobile |
| Attendance | **Zoho People** API (`ZohoAttendanceService`, OAuth refresh-token flow) |
| Mail | External HTTP mail API (`deploy/mail-api`) for Daily Report; SMTP config for OTP mail |
| Testing / Lint | PHPUnit 12, Laravel Pint |

### 1.2 Frontend (web)
- **Blade** templates + **Livewire** components.
- **Tailwind via CDN** `<script>` tag (`resources/views/layouts/app.blade.php`) — **no Node/npm/Vite build step**.
- Custom styles in a static file: `public/css/adinn-premium.css`.

### 1.3 Mobile app (`/mobile`)
- **Flutter** (Dart SDK ^3.13), package `adinn_tasks`, version `1.0.7+7`.
- State: **Riverpod**; routing: **go_router**; HTTP: **dio**; secure token storage: `flutter_secure_storage`.
- Firebase Messaging (push), `web_socket_channel` (Reverb realtime), `local_auth` (biometrics), `file_picker`, `record` + `audioplayers` (voice notes), `open_filex`.
- APK distribution: `/app/download` (BD + Designer), version-check endpoint `/api/v1/app-update`, release publishing via `php artisan app:publish-apk` / `/api/v1/internal/app-release` (token-protected).

### 1.4 Infra / DevOps
- `Dockerfile` (php:8.5-apache), `docker-compose.yml` (local), `docker-compose.prod.yml` (app + **queue worker** + db).
- Deployed behind an **adinntech.in reverse proxy** at path `/design-workflow` (trusted proxies configured in `bootstrap/app.php`).
- Scheduler: `uploads:cleanup-abandoned` hourly; `reports:live-sheet-sync` daily 23:59 IST. (Daily-designer-progress mail and overdue reminders are currently commented out / manual.)

---

## 2. Roles

`users.role` is a plain **string** column (not enum). Authorization = route middleware `role:<roles>` (`App\Http\Middleware\EnsureRole`).

| Role | Purpose | Web area | Mobile app |
|---|---|---|---|
| `admin` | Full control: users, monitoring, reports, approvals, masters | `/admin/*` | ✗ (blocked) |
| `bd` | Creates tasks, reviews delivered work, rates designer, hands over to Operations | `/bd/*` | ✓ |
| `designer` | Executes tasks, EOD updates, requests decline/split/swap | `/designer/*` | ✓ |
| `designer_head` | Manages a team of designers, approves their requests | `/designer-head/*` | ✗ (blocked) |
| `operations` | Receives tasks handed over by BD (read-only board) | `/operations/*` | ✗ |
| `printing_manager`, `printer`, `store_manager` | **Foundation only** — roles exist, no workflow yet | profile only | ✗ |

Mobile access is governed by `config/mobile.php` (`MOBILE_APP_ROLES`, default `bd,designer`); `EnsureMobileAppRole` revokes tokens of other roles.

Extra user attributes: `designer_head_id` (team link), `can_approve_requests` (a Designer the Admin allows to approve teammates' Swap/Split), `experienced_verticals`, `skills`, `employee_code`, `username`, `web_push_enabled`, `is_active`, `last_login_at`.

**Seeded demo logins** (password `Password@123`): `bd@adinn.com`, `designer1/2/3@adinn.com`, `head@adinn.com`. No seeded admin.

---

## 3. Verticals & Task Natures (BD task creation)

`Bd\TaskController::NATURES` — each vertical has its own valid task natures and its own dynamic required-field set.

| Vertical | Task natures |
|---|---|
| Outdoor | mockup_requirements, creative_adaptation, new_creative_design, cutout_size_calculation |
| Road Show | creative_adaptation_requirements, new_creative_design |
| Fixtures | design_with_creative, design_without_creative |
| Signage | mockup, creative_adaptation, new_creative, technical_drawing, three_d_design, technical_and_three_d |
| Print / POP | mockup_design, design_adaptation, creative_design |
| Events & Activations | proposal_designs, element_design_with_creative, element_design_without_creative, three_d_layout |
| Media | creative_adaptation, own_creative |
| Digital / Inhouse | digital, inhouse |

- **In-house tasks** use the same natures plus `agreement`, `vehicle_permit_document` (Road Show) and `others` (free text).
- Common fields: task name, party type (client/agency), party name, contact person, mobile, priority (low/medium/high/urgent), due date, assigned designer, total creatives, Zoho project number, task category.
- All vertical-specific fields go into the JSON column `design_tasks.requirements`. Board width/height (ft) are converted to `board_size` with auto-computed `square_feet`.
- Files: single-file and array-file fields (max 20 each) stored on Spaces under
  `{DO_SPACES_ROOT}/{year}/{vertical}/{task_id}_{task-name}/{nature}/{field}/…`. If any upload fails the task row and partial folder are rolled back.
- Task ID is two-phase: placeholder `PENDING-<uuid>` → real `DT-{year}-{zero-padded id}`.

---

## 4. Task Status Workflow

Owned by `App\Services\DesignTaskStatusService` (state machine) — never update `status` directly for designer moves.

```
assigned_tasks  → review_analysis → need_clarification → yet_to_start → in_progress → waiting_confirmation → completed
 (New Assign.)    (Req. Review)     (Clarification)      (Ready)         (In Progress)  (Waiting BD Review)
                                                                                 ↓                ↑
                                                                              rework  ──────────┘  (designer re-submits)
swap_tasks = "Transferred Tasks" (result of approved swap)
```

Special / non-board statuses:
- `pending_bd_approval` / `bd_rejected` — a **Designer-created** task awaits BD confirmation.
- `operations` (`DesignTask::STATUS_OPERATIONS`) — BD handed it to Operations; deliberately **not** in `STATUSES`.
- Deleted tasks use soft-delete (`deleted_at`).

Designer transition rules (`designerCanMove`):
- Can only move **forward** in the ordered pipeline; cannot jump to `rework` or `completed`.
- `rework` → only `waiting_confirmation` (corrected ZIP re-submitted).
- `waiting_confirmation` and `completed` are terminal for the designer.
- Cannot move while a pending **decline** request exists.
- Backward moves require a `status_change` request approved by the Designer Head.

Every transition writes a row to `design_task_status_histories` (`from_status`, `to_status`, `changed_by`, `change_source`, `note`) — always inside a transaction with a row lock.

---

## 5. End-to-End Flow

### 5.1 Main lifecycle
1. **BD creates task** (`/bd/tasks/create`) — picks vertical → nature → dynamic form, uploads files (multipart), chooses designer with the **Availability meter**, optionally clones an older task or saves as **draft**. Client search autocompletes from `client_details`. Zoho check-in status shown for designer availability.
2. Task lands in **`assigned_tasks`**; designer gets DB notification + Reverb push + Web/FCM push.
3. **Designer** works the kanban: Requirement Review → Clarification Needed (chat with BD via comments, optional voice notes/attachments) → Ready to Start → In Progress.
4. Designer submits progress via **EOD / Task Updation** (`design_task_eod_records`: creatives completed + uploaded files). Progress % is computed by `DesignTaskProgressService`.
5. When 100% progress → **`waiting_confirmation`** (Waiting for BD Review).
6. **BD reviews** (`/bd/tasks/{id}`):
   - **Rework** → picks # of creatives + comment + optional ZIP → status `rework` (`design_task_bd_reviews`); designer fixes and returns to `waiting_confirmation`.
   - **Complete with rating** → 5 star ratings in 0.5 steps (designer attitude, design satisfaction, rework iteration, meeting deadline, client satisfaction); overall = average snapped to 0.5; **comment mandatory if overall < 3**. Then choose:
     - **Move to Completed** → `completed`.
     - **Move to Operations** → `status='operations'`, `operations_status='received'`.
7. **Operations path:** ticket shows in the read-only *Operations* column of the Designer's My Tasks board and on `/operations/tasks`. Designer opens the task → Operations tab → **Submit Link** (WeTransfer links, `Designer\OperationsSubmitController` → `OperationsSubmissionService`) → `completed` / `operations_status='submitted'`, history row `designer_operations_submit`, BD notified. Second submit is rejected. No printing mail is sent anymore.

### 5.2 Designer-created tasks
Designer creates a task (`/designer/tasks/create`, also in-house) → `pending_bd_approval` → BD **approves** (→ `assigned_tasks`) or **rejects** (→ `bd_rejected`) via `DesignTaskBdApprovalService`.

### 5.3 Designer requests (dual approval)
`DesignTaskRequestService` — types: **decline, split, swap, status_change**.

| Task status | Allowed requests |
|---|---|
| assigned_tasks | decline |
| review_analysis, need_clarification | decline, split, swap |
| yet_to_start, in_progress | split, swap |

- Created with `overall_status = pending_designer_head`; independent `designer_head_status` and `admin_status` roll up into `overall_status`.
- **Decline / status_change:** only the Designer Head (own team only) decides.
- **Swap / Split:** Admin or Designer Head; also a *delegate approver* Designer (`can_approve_requests`) on the same team — never their own request or a task assigned to them.
- Approval executes the action: decline → task returns/unassigned, swap → task moves to another designer (`swap_tasks`), split → task cloned across designers with a split count validated against progress.
- Decisions notify requester + relevant roles.

### 5.4 BD edit of a task (`Bd\TaskEditController`)
- Only the creating BD; locked once `completed`.
- Editable: Priority, Due Date, Total Creatives + vertical-specific requirement fields.
- **Assigned designer** can be changed only in `assigned_tasks / review_analysis / need_clarification / yet_to_start` **and** with no open request. Writes `design_task_edit_histories` (one `edit_batch_id` per save), resets `assigned_at`, notifies new designer, flags old designer's board.

### 5.5 Admin flow
Dashboard → user management (create/edit/toggle/delete, assign designer head, approver flag) → **Task Monitoring** (list, edit, delete, activity feed, Progress Excel export, **Live Sheet** connect/sync/disconnect) → **Reports** (summary / preview / export) → **Daily Reporting** (recipients, manual "Send Mail" of designers with no progress) → **Manage Email** (`all_users_mail`; Excel import behind `config/features.php`) → **Master Controls** → **Activity** → approve/reject requests.

### 5.6 Designer Head flow
Dashboard (team stats, ratings, overdue, split rows) → Assigned Tasks board (Livewire) → task detail + comments → approve/reject team requests → export.

### 5.7 Auth
Web: `/login` (session) → `redirectForRole()` sends to the role's dashboard (others 403). Forgot password via **email OTP** (`password_reset_otps`, throttled). Mobile: `POST /api/v1/login` → Sanctum token.

---

## 6. Cross-cutting Features

- **Notifications:** `TaskNotificationService` — database notifications (bell, `Livewire\NotificationBell`), Reverb broadcast, Web Push, FCM. Events: task assigned/unassigned, status changed, moved to operations, BD approval requested/decided, rework, rated, comment added, request submitted/decided, approval access granted, task edited. Completed-task notifications cleaned by `CleanupCompletedTaskNotifications` job.
- **Activity flags:** `user_activity_flags` (unread/“new” markers acknowledged via `/activity/{scope}/ack`).
- **Comments:** `design_task_comments` + attachments, read-state tracking (`CommentReadStateService`), clarification flag.
- **Designer availability / workload** (`config/workload.php`): capacity 10 active tasks and 200 creatives (env-tunable); worse of the two bands → Available ≥70%, Moderate ≥40%, Busy ≥15%, else Critical.
- **Exports:** Excel exports per role (BD, Designer, Designer Head, Admin reports).
- **App updates:** `app_settings`, `config/app_update.php`, `AppUpdateAnnouncer` job to push "new version" notices.
- **Profiles:** shared profile page; designer profile (verticals/skills) and BD profile updates.
- **In-app tutorial:** `/bd/how-to` + `Tutorial/BD` assets.

---

## 7. Data Model (main tables)

| Table | Purpose |
|---|---|
| `users` | All accounts, role string, team link, flags |
| `design_tasks` | Core entity; `requirements` JSON; ops handover cols (`operations_status`, `wetransfer_links`…); soft-deletes; `cloned_from_task_id`; `zoho_project_number` |
| `design_task_status_histories` | Append-only status audit |
| `design_task_comments`, `…_comment_attachments` | Chat + files |
| `design_task_requests` | Decline/split/swap/status_change with dual approval |
| `design_task_eod_records` | Designer daily progress/"Task Updation" |
| `design_task_bd_reviews` | Rework + rating records |
| `design_task_edit_histories` | Field-level BD/Admin edit log |
| `design_task_printing_file_mails` | Legacy printing mail records |
| `client_details` | Client autocomplete source |
| `all_users_mail` | Admin-managed mailing list |
| `file_uploads` | Multipart upload sessions |
| `notifications`, `push_subscriptions`, `device_tokens` | Notification delivery |
| `personal_access_tokens` | Sanctum tokens |
| `password_reset_otps` | OTP reset |
| `app_settings`, `daily_report_runs`, `user_activity_flags` | Config, report runs, activity markers |

---

## 8. Code Layout

```
app/
  Http/Controllers/{Admin,Bd,Designer,DesignerHead,Operations,Auth,Api}/…
  Http/Middleware/        EnsureRole, EnsureMobileAppRole, EnsureReleaseToken
  Livewire/               Bd/, Designer/, DesignerHead/, NotificationBell
  Models/                 DesignTask, User, DesignTaskRequest, … (see §7)
  Services/               StatusService, RequestService, BdTaskReviewService, BdApprovalService,
                          NotificationService, AvailabilityService, ProgressService, Zoho, Fcm, WebPush, …
  Console/Commands/       uploads cleanup, live-sheet sync, daily report, app release, revert-to-bd-review, …
  Jobs/                   AnnounceAppUpdateJob, CleanupCompletedTaskNotifications
routes/                   web, auth, admin, designer, designer-head, operations, premium-ui (BD), profile, push, api (/api/v1), channels
config/                   features, workload, mobile, zoho, fcm, webpush, reverb, daily-report, google-sheets, app_update …
resources/views/          admin, bd, designer, designer-head, operations, livewire, partials, emails, layouts
mobile/                   Flutter app
deploy/mail-api, docker/  Infra helpers
```

---

## 9. REST API (`/api/v1`, Sanctum, mobile = BD + Designer)

- **Public:** `POST /login`, `/password/forgot`, `/password/reset`, `GET /app-update`; internal `POST /internal/app-release` (release token).
- **Shared (auth):** `/logout`, `/me`, `/profile*`, `/notifications*`, `/realtime`, `/devices` (FCM token register/remove), `/uploads/*` (multipart).
- **Designer:** dashboard, task list/detail, `move`, `backward-request`, `eod`, `rework`, requests + options, comments, approvals, task-form/create (incl. in-house).
- **BD:** task-form, create (client/in-house), drafts, clone search/data, dashboard, board, task detail, comments, rework, complete, approve/reject, client search, designer availability.
- **Admin / Designer Head:** dashboard/tasks/users/requests endpoints exist but are role-blocked on mobile by default.

---

## 10. Local Setup & Commands

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan serve              # app on :8000
php artisan reverb:start       # websockets on :8081
php artisan queue:work         # queue worker
php artisan schedule:work      # scheduler
php artisan test               # see CLAUDE.md for scratch-DB env overrides
vendor/bin/pint --test
```

Local quirks: XAMPP (Apache on 8080, MySQL/MariaDB 10.4), `php` at `D:\Ai-Development\xampp\php\php.exe`. Tests must run against a scratch MySQL DB (name contains `test`/`scratch`), never the dev DB.

Key `.env` groups: `APP_*`, `DB_*`, `QUEUE_CONNECTION/CACHE_STORE/SESSION_DRIVER=database`, `BROADCAST_CONNECTION=reverb` + `REVERB_*`, `DO_SPACES_*`, `MAIL_*`, `ZOHO_*`, `FCM_*`, VAPID keys, `GOOGLE_SHEETS_*`, `MOBILE_APP_ROLES`, `DESIGNER_CAPACITY`, `APP_*_BUILD/VERSION/APK_URL`.

---

## 11. Important Conventions / Gotchas

- Route designer status changes **only** through `DesignTaskStatusService::moveAsDesigner()`. Other paths (BD completion, request execution, BD edit) hand-roll lock + update + history — always write a history row with a **distinct `change_source`**.
- `requirements` JSON is not modelled as columns.
- `Auth\AuthenticatedSessionController` is the real login; `AuthController` (web) is legacy/unused.
- `prepare_printing_file` is a legacy alias of `operations` kept for the shipped mobile app.
- `tests/Feature/.gitignore` is `*` → use `git add -f` for new tests.
- Do not introduce Vite/Mix unless asked; edit `public/css/adinn-premium.css` directly.
