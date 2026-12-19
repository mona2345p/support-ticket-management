---
description: "Task list for Support Ticket Management System implementation"
---

# Tasks: Support Ticket Management System

**Input**: Design documents from `/specs/001-support-ticket-system/`

**Prerequisites**: plan.md (required), spec.md (required for user stories), research.md, data-model.md, quickstart.md, contracts/, checklists/requirements.md, `.specify/memory/constitution.md`

**Tests**: Required by Constitution Principle IV and by the approved specification. Tests are written first and must fail before implementation.

**Organization**: Tasks are grouped by user story in priority order from spec.md, after shared setup and foundational prerequisites.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependencies)
- **[Story]**: Which user story this task belongs to (US1-US10)
- Include exact file paths in descriptions
- Include FR/SC traceability tags in descriptions

## Path Conventions

- Single Laravel application at repository root, per `plan.md`
- Application code: `app/`, `database/`, `resources/`, `routes/`, `config/`
- Tests: `tests/`
- Feature docs: `specs/001-support-ticket-system/`

---

## Phase 1: Setup (Shared Infrastructure)

**Purpose**: Establish the Laravel/Filament project skeleton, verified dependency constraints, environment, and test harness without implementing feature behavior.

- [ ] T001 Scaffold Laravel application files at `composer.json`, `artisan`, `bootstrap/app.php`, `bootstrap/providers.php`, `.env.example`, `config/app.php`, `config/database.php`, `config/queue.php`, `config/mail.php`, `config/filesystems.php`, and `phpunit.xml` using `composer create-project laravel/laravel` per `specs/001-support-ticket-system/plan.md` and `specs/001-support-ticket-system/research.md`; create these baseline files once and do not duplicate them; `bootstrap/app.php` is later modified only by T025 for exception handling and `config/filesystems.php` is later modified only by T026 for private storage (FR-014, FR-020, SC-008)
- [ ] T002 Define verified dependency constraints in `composer.json` for PHP `^8.4`, Laravel `^13.23`, Filament `^5.4`, Livewire `^4.4.9`, Spatie Permission `^8.5.2`, and Pest `^5.0` (FR-014, SC-008)
- [ ] T003 After T001 and T002, verify `composer.json` contains the approved dependency set and verify `composer.lock`; because Laravel 13.x skeleton repository does not commit `composer.lock` but `composer create-project` generates it, prefer `composer install --no-interaction` when `composer.lock` already represents the approved constraints; if `composer.lock` is absent or stale after T002, run `composer update --no-install --no-interaction` once only to resolve the initial approved dependency set and regenerate `composer.lock`, then run `composer install --no-interaction` once; do not run duplicate install commands; verify `vendor/autoload.php` exists and installed packages satisfy PHP `^8.4`, Laravel `^13.23`, Filament `^5.4`, Livewire `^4.4.9`, Spatie Permission `^8.5.2`, and Pest `^5.0`; ensure `composer.lock` is tracked by Git and committed with the project changes (FR-014, SC-008)
- [ ] T004 [P] After T003 succeeds, run `php artisan filament:install --panels` exactly once using the official Filament 5 panel-builder workflow; do not run a separate `composer require` because Filament is already constrained in T002 and installed in T003; generate and register the initial provider exactly once at `app/Providers/Filament/AdminPanelProvider.php` with namespace `App\Providers\Filament`, and verify `bootstrap/providers.php` registers it once; later adapt that generated provider rather than generating a duplicate, and do not create Supervisor, Agent, or Customer providers in this task (FR-014, FR-027, SC-008)
- [ ] T005 [P] Configure MySQL 8.4, database queue, Mailpit, and private-storage environment settings in `.env.example`, `config/database.php`, `config/queue.php`, and `config/mail.php` without committing secrets; set `DB_CONNECTION=mysql`, `DB_DATABASE=support_ticket_management`, `QUEUE_CONNECTION=database`, and `FILESYSTEM_DISK=private`; fold the previous Mailpit-only setup into this task so queue/mail configuration is not duplicated; do not edit `config/filesystems.php`, which T026 owns after T001 scaffolding (FR-012, FR-016, FR-017, SC-006, SC-025)
- [ ] T006 [P] After T003 succeeds, configure Pest 5, `RefreshDatabase`, and Spatie permission cache reset in `tests/Pest.php`, `tests/TestCase.php`, and `phpunit.xml`; do not run database-dependent tests in this task (FR-013, FR-014, SC-003)
- [ ] T007 After T005 succeeds, verify the MySQL 8.4 service is running and the connection settings in `.env` and `config/database.php` are valid, then create the exact application database `support_ticket_management` using `mysql -u <local-admin-user> -p -e "CREATE DATABASE IF NOT EXISTS support_ticket_management CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"`, create/grant only the documented local application user privileges as needed, and verify the database exists; keep credentials only in `.env`; do not run migrations or seeders in this task (FR-014, SC-008)

**Checkpoint**: Project skeleton, dependency constraints and lock file, Filament Admin panel provider, environment template, MySQL database, queues, mail, and test harness are ready; no domain behavior is implemented yet.

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: Create persisted schema, enums, models, access context, scopes, policies, panel providers, seed data, and shared infrastructure that every user story depends on.

**CRITICAL**: No user story work may begin until this phase is complete.

- [x] T008 After T003 succeeds, publish only Spatie Permission migrations with `php artisan vendor:publish --tag=permission-migrations`; rename the published migration to `database/migrations/2026_12_02_000000_create_permission_tables.php` so it runs before the custom migration; create `database/migrations/2026_12_02_000001_create_users_and_roles_tables.php` to add `users.active` as a boolean column with default `true` and add a unique index on `(model_id, model_type)` in `model_has_roles` enforcing at most one role per model, citing data-model.md `User.email`, `User.active`, and `Role.name`; in `down()`, remove only the custom index and `users.active` column; do not recreate or drop the existing Laravel `users` table or any Spatie-owned tables; do not run migrations in this task (FR-001, FR-002, FR-013, SC-019)
- [x] T009 [P] Create departments and staff membership migrations in `database/migrations/2026_12_02_000002_create_departments_table.php` and `database/migrations/2026_12_02_000003_create_department_user_table.php`, citing data-model.md `Department.name`, `User.departments`, `Department.users`, and pivot `department_user`; create `departments` with an auto-incrementing bigint `id` primary key, `name` as a string with a unique constraint, and Laravel timestamps, with uniqueness following the configured case-insensitive MySQL collation; create `department_user` with `department_id` and `user_id` foreign ID columns referencing `departments.id` and `users.id`, both using cascading deletes, and a composite unique constraint on `(department_id, user_id)` preventing duplicate memberships, with no separate `id`, timestamps, or role column; this pivot represents staff department membership, and only Supervisor and Agent users may be added through application-level validation in T060, not through role eligibility enforcement in this migration; in `2026_12_02_000003_create_department_user_table.php`, the `down()` method must drop only the `department_user` table, and in `2026_12_02_000002_create_departments_table.php`, the `down()` method must drop only the `departments` table, ensuring the pivot table is dropped before the departments table; do not run migrations in this task (FR-006, FR-033, SC-029, SC-032)
- [x] T010 [P] Create customer and account migrations in `database/migrations/2026_12_02_000004_create_customers_table.php` and `database/migrations/2026_12_02_000005_create_customer_accounts_table.php`, citing data-model.md `Customer.name`, `Customer.contact_identity`, `Customer.contact_details`, `CustomerAccount.user_id`, `CustomerAccount.customer_id`, `CustomerAccount.status`, `CustomerAccount.approved_by_user_id`, and `CustomerAccount.approved_at`; create `customers` with an auto-incrementing bigint `id` primary key, `name` as a required string, `contact_identity` as a required string with maximum length 255, `contact_details` as a nullable JSON column, and Laravel timestamps; create `customer_accounts` with an auto-incrementing bigint `id` primary key, `user_id` as a required unique foreign ID referencing `users.id` with restrict-on-delete behavior, `customer_id` as a required unique foreign ID referencing `customers.id` with restrict-on-delete behavior, `status` as a required string with default `Pending` and allowed `Pending` and `Active` values enforced by the application enum and application validation rather than a database enum, `approved_by_user_id` as a nullable foreign ID referencing `users.id` with null-on-delete behavior, `approved_at` as a nullable timestamp, and Laravel timestamps; self-registered customer accounts start as `Pending` with both approval fields NULL, Admin-created `Pending` accounts also have both approval fields NULL, and when an Admin creates an account as `Active`, record that Admin in `approved_by_user_id` and set `approved_at`; enforce Customer-role eligibility for `user_id` and active-Admin eligibility for `approved_by_user_id` in application actions and tests rather than this migration; in `down()`, the `customer_accounts` migration must drop only `customer_accounts` and the `customers` migration must drop only `customers`, ensuring `customer_accounts` is dropped before `customers`; do not run migrations in this task (FR-003, FR-023, FR-024, SC-027, SC-028)
- [x] T011 [P] Create ticket-domain migrations in `database/migrations/2026_12_02_000006_create_tickets_table.php`, `database/migrations/2026_12_02_000007_create_ticket_comments_table.php`, `database/migrations/2026_12_02_000008_create_attachments_table.php`, and `database/migrations/2026_12_02_000009_create_ticket_activities_table.php`, citing data-model.md `Ticket.title`, `Ticket.description`, `Ticket.customer_id`, `Ticket.department_id`, `Ticket.status`, `Ticket.priority`, `Ticket.assignee_user_id`, `Ticket.due_date`, `Ticket.created_by_user_id`, `Ticket.version`, `TicketComment.ticket_id`, `TicketComment.author_user_id`, `TicketComment.visibility`, `TicketComment.body`, `Attachment.ticket_id`, `Attachment.ticket_comment_id`, `Attachment.uploader_user_id`, `Attachment.storage_key`, `Attachment.original_name`, `Attachment.mime_type`, `Attachment.size_bytes`, `Attachment.uploaded_at`, `TicketActivity.ticket_id`, `TicketActivity.actor_user_id`, `TicketActivity.event`, `TicketActivity.before`, `TicketActivity.after`, and `TicketActivity.created_at`; create `tickets` with an auto-incrementing bigint `id` primary key, `title` as string(255), `description` as text, required `customer_id`, `department_id`, and `created_by_user_id` foreign IDs referencing `customers.id`, `departments.id`, and `users.id` with restrict-on-delete behavior, nullable `assignee_user_id` foreign ID referencing `users.id` with null-on-delete behavior, `status` and `priority` as strings storing the exact capitalized values defined in data-model.md (`New`, `In Progress`, `Pending Response`, `Resolved`, `Closed` and `Low`, `Medium`, `High`, `Urgent`) enforced by PHP enum and application validation rather than database enums, `due_date` as date, `version` as unsignedInteger default 0 with no index, and Laravel timestamps; create `ticket_comments` with an auto-incrementing bigint `id` primary key, required `ticket_id` and `author_user_id` foreign IDs referencing `tickets.id` and `users.id` with restrict-on-delete behavior, `visibility` as a string storing `CustomerVisible` and `InternalNote` enforced by PHP enum and application validation rather than a database enum, `body` as text, and Laravel timestamps; create `attachments` with an auto-incrementing bigint `id` primary key, required `ticket_id` and `uploader_user_id` foreign IDs referencing `tickets.id` and `users.id` with restrict-on-delete behavior, nullable `ticket_comment_id` foreign ID referencing `ticket_comments.id` with restrict-on-delete behavior so a comment cannot be deleted while attachments reference it and must not use null-on-delete, `storage_key`, `original_name`, and `mime_type` as strings with maximum length 255, `size_bytes` as unsignedBigInteger, `uploaded_at` as a required timestamp, and Laravel timestamps; create `ticket_activities` with an auto-incrementing bigint `id` primary key, required `ticket_id` and `actor_user_id` foreign IDs referencing `tickets.id` and `users.id` with restrict-on-delete behavior, `event` as string(64) with allowed values enforced by PHP enum and application validation rather than a database enum, `before` and `after` as nullable JSON columns, and a required `created_at` timestamp with no `updated_at`, without database triggers or immutability mechanisms in T011 and preserving activity immutability through application behavior as specified elsewhere; application logic must ensure an attachment's comment belongs to the same ticket, enforce the 10 MB size limit and allowed file formats through application validation following data-model.md and FR-031, and must not use an unsupported composite foreign key or database CHECK constraint; T011 creates tables, primary keys, foreign keys, and only unavoidable foreign-key indexes, while T014 owns `attachments.storage_key` uniqueness and the query indexes; rollback order is `ticket_activities`, `attachments`, `ticket_comments`, then `tickets`, with each migration's `down()` dropping only its own table; do not run migrations in this task (FR-004, FR-009, FR-019, FR-031, SC-004, SC-015, SC-022, SC-024)
- [x] T012 [P] Create the notification migration in `database/migrations/2026_12_02_000010_create_notifications_table.php`, citing data-model.md `Notification.type`, `Notification.notifiable_type`, `Notification.notifiable_id`, `Notification.data`, and `Notification.read_at`; do not run migrations in this task (FR-016, SC-006)
- [x] T013 [P] After T001, T003, and T005, inspect `database/migrations` and ensure the Laravel queue tables are represented exactly once: if the scaffolded Laravel migration `database/migrations/0001_01_01_000002_create_jobs_table.php` or equivalent defines `jobs`, `job_batches`, and `failed_jobs`, retain it; if `jobs` is missing, generate only with `php artisan make:queue-table`; if `job_batches` is missing, generate only with `php artisan make:queue-batches-table`; if `failed_jobs` is missing, generate only with `php artisan make:queue-failed-table`; do not run all three commands unconditionally; do not add `database/migrations/2026_12_02_000011_create_jobs_tables.php`; verify exactly one migration exists per table (FR-016, SC-006)
- [x] T014 After T008-T013 are authored and verified, add uniqueness and query indexes in `database/migrations/2026_12_02_000012_add_ticket_and_customer_indexes.php`, citing data-model.md `users.email`, `customers.contact_identity`, `customer_accounts.user_id`, `customer_accounts.customer_id`, `attachments.storage_key`, `tickets.department_id`, `tickets.assignee_user_id`, `tickets.status`, `tickets.customer_id`, `tickets.due_date`, `ticket_comments.ticket_id`, `ticket_comments.visibility`, `attachments.ticket_id`, `ticket_activities.ticket_id`, and `ticket_activities.created_at`; do not run migrations in this task (FR-003, FR-009, FR-012, FR-031, SC-003)
- [x] T015 [P] Implement backed enums in `app/Enums/TicketStatus.php`, `app/Enums/TicketPriority.php`, `app/Enums/CommentVisibility.php`, and `app/Enums/CustomerAccountStatus.php`, citing data-model.md `Ticket.status`, `Ticket.priority`, `TicketComment.visibility`, and `CustomerAccount.status` (FR-007, FR-024, FR-030, SC-018, SC-027)
- [x] T016 [P] Implement core Eloquent models and relationships in `app/Models/User.php`, `app/Models/Customer.php`, `app/Models/CustomerAccount.php`, `app/Models/Department.php`, `app/Models/Ticket.php`, `app/Models/TicketComment.php`, `app/Models/Attachment.php`, and `app/Models/TicketActivity.php` (FR-001, FR-003, FR-009, FR-019, FR-031, SC-019, SC-028)
- [x] T017 [P] Implement request-scoped access context and visibility predicates in `app/Support/Access/AccessContext.php` and `app/Support/Access/Visibility.php` (FR-012, FR-013, FR-014, FR-021, FR-022, SC-003, SC-010)
- [x] T018 [P] Implement named global scopes in `app/Scopes/VisibleTicketScope.php`, `app/Scopes/VisibleCustomerScope.php`, `app/Scopes/VisibleTicketCommentScope.php`, and `app/Scopes/VisibleAttachmentScope.php`, citing data-model.md `Ticket.department_id`, `Ticket.assignee_user_id`, `Ticket.customer_id`, `TicketComment.visibility`, and `Attachment.ticket_comment_id` (FR-012, FR-018, FR-021, FR-028, FR-031, SC-003)
- [x] T019 [P] Implement default-deny policies in `app/Policies/TicketPolicy.php`, `app/Policies/CustomerPolicy.php`, `app/Policies/CustomerAccountPolicy.php`, `app/Policies/DepartmentPolicy.php`, `app/Policies/UserPolicy.php`, `app/Policies/TicketCommentPolicy.php`, and `app/Policies/AttachmentPolicy.php` (FR-013, FR-014, FR-027, SC-003)
- [x] T020 After T004 and T019 succeed, configure the four panel providers by adapting the generated `app/Providers/Filament/AdminPanelProvider.php` and generating the other three with `php artisan make:filament-panel supervisor`, `php artisan make:filament-panel agent`, and `php artisan make:filament-panel customer`; keep all four at `app/Providers/Filament/{Admin,Supervisor,Agent,Customer}PanelProvider.php` with namespace `App\Providers\Filament`, verify `bootstrap/providers.php` registers each provider exactly once, do not move providers to `app/Filament/Panels/`, and do not create a duplicate Admin provider or registration (FR-001, FR-014, FR-023, FR-024, FR-027, SC-019, SC-027)
- [x] T021 Register policies, scopes, and permission behavior in `app/Providers/AppServiceProvider.php` created by T001 and already registered in `bootstrap/providers.php`, using Laravel 13 policy discovery/attributes and `Gate::policy()`/`Gate::define()` only where explicit registration is needed; do not assume `app/Providers/AuthServiceProvider.php` exists and do not create it unless a documented Laravel 13 requirement justifies explicit creation and registration (FR-013, FR-014, FR-027, SC-003)
- [x] T022 [P] Create role/permission and reference-data seeders in `database/seeders/RolePermissionSeeder.php`, `database/seeders/DepartmentSeeder.php`, and `database/seeders/DemoUserSeeder.php` (FR-001, FR-020, FR-033, SC-019, SC-032)
- [x] T023 [P] Create model factories in `database/factories/UserFactory.php`, `database/factories/CustomerFactory.php`, `database/factories/CustomerAccountFactory.php`, `database/factories/DepartmentFactory.php`, `database/factories/TicketFactory.php`, `database/factories/TicketCommentFactory.php`, `database/factories/AttachmentFactory.php`, and `database/factories/TicketActivityFactory.php` (FR-020, SC-008)
- [x] T024 Create shared domain events in `app/Events/TicketCreated.php`, `app/Events/TicketAssigned.php`, `app/Events/TicketStatusChanged.php`, and `app/Events/CustomerVisibleReplyAdded.php` (FR-016, SC-006)
- [x] T025 Create shared domain exceptions in `app/Exceptions/TicketConcurrencyException.php` and `app/Exceptions/AuthorizationDenialException.php`, and modify the `withExceptions(function (Exceptions $exceptions): void { ... })` hook in `bootstrap/app.php` scaffolded by T001 to render these exceptions as neutral 409/403 responses and preserve Laravel 13 JSON rendering; do not create `app/Exceptions/Handler.php` and do not let T001 overwrite this configuration (FR-013, FR-018, FR-035, SC-009, SC-023)
- [x] T026 [P] Configure private storage and streamed file responses in `config/filesystems.php` and `app/Support/Storage/PrivateFileStream.php`; own `config/filesystems.php` after its T001 scaffolding, while T005 owns only `.env.example`, `config/database.php`, `config/queue.php`, and `config/mail.php` and T121 verifies this file without editing it (FR-017, FR-031, SC-025)- [ ] T027 [P] Create shared domain action helpers in `app/Actions/Concerns/TransactionalAction.php` and `app/Support/Domain/ActionResult.php` for transaction, version, and result handling (FR-014, FR-035, SC-023)
- [ ] T028 After T007 has verified/created `support_ticket_management` and T008-T027 are authored and verified, run `php artisan migrate --seed` exactly once to apply all application, Spatie, queue, and index migrations and load T022/T023 fixtures; do not seed before this task and do not run database-dependent actions before this point (FR-014, SC-008)

**Checkpoint**: Foundation ready; all schema, enums, models, policies, scopes, panels, seed data, queue tables, exception handling, private storage, and shared action infrastructure are in place.

---

## Phase 3: User Story 1 - Record and Track a Support Ticket (Priority: P1, MVP)

**Goal**: Staff and Active Customers record a ticket and track it in an authorized work queue with role-permitted details.

**Independent Test**: Create one complete ticket for one customer and confirm it appears in the actor's authorized queue with the entered values and permitted fields.

### Tests for User Story 1

- [ ] T029 [P] [US1] Write failing create/validation tests in `tests/Feature/Tickets/CreateTicketTest.php` for the four-role creation matrix, Supervisor first-ticket lookup, Agent unassigned creation, Customer self-creation, required fields, initial status, and due-date validation (FR-004, FR-005, FR-021, FR-022, FR-025, SC-001, SC-009, SC-013, SC-033)
- [ ] T030 [P] [US1] Write failing authorized queue/view tests in `tests/Feature/Tickets/ViewTicketTest.php` for status, priority, assignee, due date, and role-permitted customer details (FR-012, FR-014, FR-027, SC-001, SC-002, SC-010)

### Implementation for User Story 1

- [ ] T031 [US1] Implement `CreateTicket` in `app/Actions/CreateTicket.php` with creation matrix, initial-status rules, `version = 0`, creation activity, and domain events, citing data-model.md `Ticket.title`, `Ticket.description`, `Ticket.customer_id`, `Ticket.department_id`, `Ticket.status`, `Ticket.priority`, `Ticket.due_date`, `Ticket.assignee_user_id`, and `Ticket.version` (FR-004, FR-009, FR-016, FR-021, FR-022, FR-025, SC-013, SC-033)
- [ ] T032 [US1] Add create-ticket validation and field-specific messages in `app/Http/Requests/StoreTicketRequest.php` (FR-005, SC-009)
- [ ] T033 [P] [US1] Add Admin ticket creation, list, and view surface in `app/Filament/Admin/Resources/TicketResource.php` (FR-004, FR-014, FR-027, SC-001)
- [ ] T034 [P] [US1] Add Supervisor ticket surface with department scope and minimum-information Active-customer lookup in `app/Filament/Supervisor/Resources/TicketResource.php` (FR-004, FR-021, FR-033, SC-020, SC-033)
- [ ] T035 [P] [US1] Add Agent ticket surface that creates unassigned tickets without assignment controls in `app/Filament/Agent/Resources/TicketResource.php` (FR-022, FR-027, SC-010, SC-011)
- [ ] T036 [P] [US1] Add Customer self-service ticket creation and view surface in `app/Filament/Customer/Resources/TicketResource.php` (FR-025, FR-028, SC-013)
- [ ] T037 [US1] Add demo ticket fixtures in `database/seeders/DemoDataSeeder.php` and `database/factories/TicketFactory.php` (FR-020, SC-008)

**Checkpoint**: US1 is independently testable: a complete ticket can be created and viewed only within the actor's authorized scope.

---

## Phase 4: User Story 2 - Work an Assigned Ticket (Priority: P1)

**Goal**: An Agent works only assigned tickets, using comments, attachments, and allowed status changes, while Customers see only customer-visible replies.

**Independent Test**: Assign one ticket to an Agent and confirm the Agent can comment, attach, resolve, and reopen it while another Agent's ticket is denied.

### Tests for User Story 2

- [ ] T038 [P] [US2] Write failing assigned-ticket workflow tests in `tests/Feature/Tickets/WorkAssignedTicketTest.php` for comments, attachments, Agent resolve without approval, reopening, and out-of-scope denial (FR-007, FR-008, FR-019, FR-022, FR-031, SC-014, SC-018, SC-021)
- [ ] T039 [P] [US2] Write failing reply/internal-note visibility tests in `tests/Feature/Comments/CommentVisibilityTest.php` (FR-029, FR-030, SC-014)
- [ ] T040 [P] [US2] Write failing My Tickets test in `tests/Feature/Filament/MyTicketsTest.php` (FR-026, SC-011)

### Implementation for User Story 2

- [ ] T041 [US2] Implement `AddTicketReply` in `app/Actions/AddTicketReply.php` for CustomerVisible comments, Customer ownership, attribution, and reply events, citing data-model.md `TicketComment.ticket_id`, `TicketComment.author_user_id`, `TicketComment.visibility`, and `TicketComment.body` (FR-008, FR-016, FR-029, FR-030, SC-015)
- [ ] T042 [US2] Implement `AddInternalNote` in `app/Actions/AddInternalNote.php` with no notification and no customer-visible payload (FR-030, FR-032, SC-014, SC-017)
- [ ] T043 [US2] Implement `AddAttachment` in `app/Actions/AddAttachment.php` and validation in `app/Support/Attachments/AttachmentValidator.php` for 10 MB, allowed formats, extension/MIME/signature agreement, comment-less Customer ticket uploads, private storage, and uploader/timestamp, citing data-model.md `Attachment.ticket_id`, `Attachment.ticket_comment_id`, `Attachment.uploader_user_id`, `Attachment.storage_key`, `Attachment.original_name`, `Attachment.mime_type`, `Attachment.size_bytes`, and `Attachment.uploaded_at` (FR-008, FR-019, FR-031, SC-015, SC-021, SC-022)
- [ ] T044 [US2] Implement `ChangeTicketStatus` in `app/Actions/ChangeTicketStatus.php` with complete transition map, role scope, Agent resolve/no-close, version check, history, and events, citing data-model.md `Ticket.status`, `Ticket.version`, `TicketActivity.event`, `TicketActivity.before`, and `TicketActivity.after` (FR-007, FR-035, SC-018, SC-023, SC-024)
- [ ] T045 [US2] Extend staff ticket resources with reply, internal-note, attachment, and status controls in `app/Filament/Admin/Resources/TicketResource.php`, `app/Filament/Supervisor/Resources/TicketResource.php`, and `app/Filament/Agent/Resources/TicketResource.php` (FR-014, FR-027, FR-030, FR-031, SC-014, SC-017)
- [ ] T046 [US2] Extend Customer ticket resource with customer-visible replies and direct ticket-level attachments in `app/Filament/Customer/Resources/TicketResource.php` (FR-028, FR-029, FR-030, FR-031, SC-014, SC-015)
- [ ] T047 [US2] Implement Agent My Tickets page in `app/Filament/Agent/Pages/MyTickets.php` using the assignment scope only (FR-026, SC-011)

**Checkpoint**: US2 is independently testable: assigned ticket work, reply separation, attachments, and My Tickets operate without assignment or customer management.

---

## Phase 5: User Story 3 - Enforce Role Visibility Boundaries (Priority: P1)

**Goal**: Admin, Supervisor, Agent, and Customer users only see and act on records within their defined boundaries, with default deny and neutral denials.

**Independent Test**: For each role, attempt access outside the role boundary and confirm denial without revealing record existence.

### Tests for User Story 3

- [ ] T048 [P] [US3] Write failing panel-access matrix tests in `tests/Feature/Access/PanelAccessTest.php` for four roles, Customer staff-panel denial, pending/inactive gates, and zero-role default deny (FR-001, FR-013, FR-014, FR-023, FR-024, FR-027, SC-003, SC-019, SC-027)
- [ ] T049 [P] [US3] Write failing visibility-scope tests in `tests/Feature/Access/VisibilityScopeTest.php` for wrong-department Supervisor access, Agent unassigned/other-assignee access, Customer other-customer access, and full Customer records only with scoped tickets (FR-012, FR-018, FR-021, FR-022, FR-028, SC-003, SC-010, SC-020)
- [ ] T050 [P] [US3] Write failing internal-note and attachment denial tests in `tests/Feature/Access/CustomerIsolationTest.php` for notes, internal-note attachments, other-customer direct downloads, and tampered ids (FR-028, FR-030, FR-031, SC-014, SC-016, SC-021)
- [ ] T051 [P] [US3] Write failing Supervisor first-ticket customer lookup test in `tests/Feature/Access/SupervisorCustomerScopeTest.php` (FR-004, FR-021, SC-020, SC-033)

### Implementation for User Story 3

- [ ] T052 [US3] Enforce `canAccessPanel()` gates in `app/Models/User.php` and the `T020`-adapted `app/Providers/Filament/CustomerPanelProvider.php` for role, `User.active`, `CustomerAccount.status`, and the public Register exemption (FR-001, FR-023, FR-024, FR-027, SC-019, SC-027)
- [ ] T053 [US3] Enforce default-deny abilities and neutral denial behavior in `app/Policies/TicketPolicy.php`, `app/Policies/CustomerPolicy.php`, `app/Policies/CustomerAccountPolicy.php`, `app/Policies/DepartmentPolicy.php`, `app/Policies/UserPolicy.php`, `app/Policies/TicketCommentPolicy.php`, and `app/Policies/AttachmentPolicy.php` and the `withExceptions` hook in `bootstrap/app.php` configured by `T025`; do not create or depend on `app/Exceptions/Handler.php` (FR-013, FR-018, SC-003)
- [ ] T054 [US3] Add minimum-information Supervisor customer lookup in `app/Support/Access/Visibility.php` and `app/Filament/Supervisor/Resources/CustomerResource.php` (FR-004, FR-021, FR-033, SC-020, SC-033)
- [ ] T055 [US3] Add direct-download authorization in `app/Http/Controllers/AttachmentDownloadController.php` using visible-ticket and parent-comment scopes (FR-031, SC-016, SC-021)

**Checkpoint**: US3 is independently testable: every role is denied outside its boundary without disclosure.

---

## Phase 6: User Story 4 - Manage Users and Roles (Priority: P1)

**Goal**: Admin manages users, exactly one role per user, department memberships, deactivation, and departments while preserving Customer accounts and history.

**Independent Test**: Create a user, assign Agent role and department, sign in, and confirm only Agent panel access; then reject direct Customer-to-staff conversion.

### Tests for User Story 4

- [ ] T056 [P] [US4] Write failing one-role and deactivation tests in `tests/Feature/Access/UserRoleManagementTest.php` (FR-001, FR-002, SC-019, SC-032)
- [ ] T057 [P] [US4] Write failing department-management tests in `tests/Feature/Departments/DepartmentManagementTest.php` (FR-006, FR-033, SC-029, SC-032)
- [ ] T058 [P] [US4] Write failing customer-to-staff preservation test in `tests/Feature/Customers/CustomerStaffSeparationTest.php` (FR-001, FR-036, SC-031)

### Implementation for User Story 4

- [ ] T059 [US4] Implement application-role replacement and validation in `app/Actions/AssignApplicationRole.php`, citing data-model.md `Role.name`, `User.email`, and `User.active`; replace a user's role with `syncRoles([$role])` or an equivalent detach-and-attach operation inside a transaction, and do not use plain `assignRole()` for role replacement because it appends roles (FR-001, FR-002, SC-019, SC-031)
- [ ] T060 [US4] Implement department membership action in `app/Actions/ManageDepartmentMembership.php`, citing data-model.md `User.departments`, `Department.users`, and pivot `department_user` (FR-001, FR-006, FR-033, SC-032)
- [ ] T061 [P] [US4] Implement Admin user resource with deactivation warning and reassignment decision in `app/Filament/Admin/Resources/UserResource.php` (FR-001, FR-002, SC-019)
- [ ] T062 [P] [US4] Implement Admin department management resource in `app/Filament/Admin/Resources/DepartmentResource.php` (FR-033, SC-029)
- [ ] T063 [P] [US4] Implement Supervisor read-only department resource in `app/Filament/Supervisor/Resources/DepartmentResource.php` (FR-033, SC-029)
- [ ] T064 [US4] Reject direct Customer-to-staff conversion while preserving linked records and history in `app/Actions/AssignApplicationRole.php` and `app/Filament/Admin/Resources/UserResource.php` (FR-036, SC-031)

**Checkpoint**: US4 is independently testable: roles, memberships, departments, and Customer preservation follow Admin-only governance.

---

## Phase 7: User Story 10 - Register and Approve a Customer Account (Priority: P1)

**Goal**: Customers self-register as Pending or Admins provision accounts, and authenticated Customer Panel access requires both active User and Active CustomerAccount.

**Independent Test**: Register a customer, confirm Pending denial, approve as Admin, then confirm ticket submission becomes available.

### Tests for User Story 10

- [ ] T065 [P] [US10] Write failing public registration and activation-gate tests in `tests/Feature/Customers/CustomerRegistrationTest.php` (FR-023, FR-024, FR-025, SC-012, SC-027)
- [ ] T066 [P] [US10] Write failing Admin provisioning tests in `tests/Feature/Customers/CustomerProvisioningTest.php` (FR-002, FR-003, FR-024, SC-028)
- [ ] T067 [P] [US10] Write failing Customer profile allowlist tests in `tests/Feature/Customers/CustomerProfileTest.php` (FR-003, FR-023, SC-028)

### Implementation for User Story 10

- [ ] T068 [US10] Implement `RegisterCustomer` in `app/Actions/RegisterCustomer.php` for public Pending registration with no staff-role selection, citing data-model.md `Customer.contact_identity`, `Customer.contact_details`, `CustomerAccount.status`, `CustomerAccount.user_id`, and `CustomerAccount.customer_id` (FR-023, FR-025, SC-012, SC-027, SC-028)
- [ ] T069 [US10] Implement `CreateCustomerAccount` and Admin maintenance actions in `app/Actions/CreateCustomerAccount.php` and `app/Actions/MaintainCustomer.php` for Admin-only Pending/Active provisioning (FR-002, FR-003, FR-024, SC-028)
- [ ] T070 [US10] Implement `ApproveCustomerAccount` in `app/Actions/ApproveCustomerAccount.php` with approver and timestamp (FR-024, SC-027)
- [ ] T071 [US10] Implement `UpdateCustomerProfile` allowlist action in `app/Actions/UpdateCustomerProfile.php` (FR-003, FR-023, SC-028)
- [ ] T072 [US10] Implement public Register page in `app/Filament/Customer/Pages/CustomerRegister.php` (FR-023, SC-012)
- [ ] T073 [US10] Implement Customer profile page in `app/Filament/Customer/Pages/Profile.php` (FR-003, SC-028)
- [ ] T074 [US10] Implement Admin customer and account resources in `app/Filament/Admin/Resources/CustomerResource.php` and `app/Filament/Admin/Resources/CustomerAccountResource.php` (FR-002, FR-003, FR-024, SC-028)
- [ ] T075 [US10] Enforce Supervisor/Agent customer-management denial in `app/Policies/CustomerPolicy.php` and `app/Policies/CustomerAccountPolicy.php` (FR-003, FR-004, SC-028)

**Checkpoint**: US10 is independently testable: registration, provisioning, approval, and profile allowlists enforce the approved activation gates.

---

## Phase 8: User Story 5 - Assign and Schedule Tickets (Priority: P2)

**Goal**: Admin and Supervisor assign or reassign eligible Agents and update scheduling fields with optimistic concurrency.

**Independent Test**: Reassign one ticket to a different active Agent in the ticket's department and confirm the new assignee sees it while the previous assignee does not.

### Tests for User Story 5

- [ ] T076 [P] [US5] Write failing assignment matrix tests in `tests/Feature/Tickets/AssignTicketTest.php` (FR-006, FR-013, FR-035, SC-023, SC-032)
- [ ] T077 [P] [US5] Write failing concurrency tests in `tests/Feature/Concurrency/TicketConcurrencyTest.php` (FR-035, SC-023)
- [ ] T078 [P] [US5] Write failing scheduling validation tests in `tests/Feature/Tickets/SchedulingValidationTest.php` (FR-004, FR-005, FR-007, SC-009, SC-018)

### Implementation for User Story 5

- [ ] T079 [US5] Implement `AssignTicket` in `app/Actions/AssignTicket.php` with transaction locking, expected version, eligible active Agent in department, Supervisor scope, history, and events, citing data-model.md `Ticket.assignee_user_id`, `Ticket.version`, `Ticket.department_id`, and `TicketActivity.event` (FR-006, FR-035, SC-023)
- [ ] T080 [US5] Add Admin/Supervisor assignment actions in `app/Filament/Admin/Resources/TicketResource.php` and `app/Filament/Supervisor/Resources/TicketResource.php`, with Agent controls absent in `app/Filament/Agent/Resources/TicketResource.php` (FR-006, FR-014, FR-022, SC-010)
- [ ] T081 [US5] Add scheduling fields and validation in `app/Filament/Admin/Resources/TicketResource.php` and `app/Filament/Supervisor/Resources/TicketResource.php` for department, priority, status, and due date (FR-004, FR-005, FR-007, SC-009, SC-018)
- [ ] T082 [US5] Add conflict response refresh handling in `app/Filament/Agent/Resources/TicketResource.php` and `app/Filament/Supervisor/Resources/TicketResource.php` using expected ticket version (FR-035, SC-023)

**Checkpoint**: US5 is independently testable: assignment, scheduling, and stale-version rejection preserve accepted changes.

---

## Phase 9: User Story 6 - Review Ticket Activity History (Priority: P2)

**Goal**: Authorized users review immutable chronological ticket history; Customers see only creation and status events.

**Independent Test**: Change a ticket's status and assignee, then confirm both changes appear with actor and timestamp and cannot be edited or deleted.

### Tests for User Story 6

- [ ] T083 [P] [US6] Write failing history event tests in `tests/Feature/History/TicketHistoryTest.php` (FR-009, FR-011, SC-004, SC-024)
- [ ] T084 [P] [US6] Write failing immutability direct-mutation tests in `tests/Feature/History/TicketHistoryImmutabilityTest.php` (FR-010, SC-024)
- [ ] T085 [P] [US6] Write failing Customer history restriction test in `tests/Feature/History/CustomerHistoryTest.php` (FR-011, FR-028, SC-014, SC-024)

### Implementation for User Story 6

- [ ] T086 [US6] Implement `TicketHistoryRecorder` in `app/Support/History/TicketHistoryRecorder.php` and wire it into create, status, assignment, priority, and department changes (FR-009, FR-010, FR-011, SC-004, SC-024)
- [ ] T087 [US6] Add immutable model guards in `app/Models/TicketActivity.php`, citing data-model.md `TicketActivity.event`, `TicketActivity.before`, `TicketActivity.after`, and `TicketActivity.created_at` (FR-010, SC-024)
- [ ] T088 [US6] Add database immutability trigger migration in `database/migrations/2026_12_02_000013_add_ticket_activity_immutability_trigger.php` (FR-010, SC-024)
- [ ] T089 [US6] Add read-only history relation managers in `app/Filament/Admin/Resources/TicketResource/RelationManagers/ActivitiesRelationManager.php`, `app/Filament/Supervisor/Resources/TicketResource/RelationManagers/ActivitiesRelationManager.php`, `app/Filament/Agent/Resources/TicketResource/RelationManagers/ActivitiesRelationManager.php`, and `app/Filament/Customer/Resources/TicketResource/RelationManagers/ActivitiesRelationManager.php` (FR-011, FR-014, SC-004)
- [ ] T090 [US6] Restrict Customer history to creation and status events in `app/Support/Access/Visibility.php` and `app/Filament/Customer/Resources/TicketResource/RelationManagers/ActivitiesRelationManager.php` (FR-011, FR-028, SC-014)

**Checkpoint**: US6 is independently testable: all required changes are auditable, immutable, and role-filtered.

---

## Phase 10: User Story 7 - Monitor Workload with Dashboard and Reports (Priority: P2)

**Goal**: Each panel shows role-appropriate dashboard and report metrics derived from the same authorized scope.

**Independent Test**: Compare a Supervisor's report totals with tickets in assigned departments and confirm no out-of-scope records are counted.

### Tests for User Story 7

- [ ] T091 [P] [US7] Write failing dashboard metric tests in `tests/Feature/Dashboards/DashboardMetricsTest.php` (FR-015, FR-034, SC-005, SC-026)
- [ ] T092 [P] [US7] Write failing report scope tests in `tests/Feature/Dashboards/ReportMetricsTest.php` (FR-012, FR-015, FR-034, SC-005, SC-026)

### Implementation for User Story 7

- [ ] T093 [US7] Implement shared scoped metric service in `app/Support/Metrics/TicketMetrics.php` with Open, Overdue, workload, and performance definitions (FR-015, FR-034, SC-026)
- [ ] T094 [P] [US7] Implement Admin dashboard widgets in `app/Filament/Admin/Widgets/TicketStatsOverview.php` and `app/Filament/Admin/Widgets/StaffWorkloadTable.php` (FR-015, FR-034, SC-026)
- [ ] T095 [P] [US7] Implement Supervisor dashboard widgets in `app/Filament/Supervisor/Widgets/TicketStatsOverview.php` and `app/Filament/Supervisor/Widgets/StaffWorkloadTable.php` (FR-015, FR-034, SC-026)
- [ ] T096 [P] [US7] Implement Agent dashboard widget in `app/Filament/Agent/Widgets/AssignedTicketStats.php` (FR-015, FR-034, SC-026)
- [ ] T097 [P] [US7] Implement Customer dashboard widget in `app/Filament/Customer/Widgets/CustomerTicketStats.php` (FR-015, FR-034, SC-026)
- [ ] T098 [P] [US7] Implement Admin report page in `app/Filament/Admin/Pages/Reports.php` (FR-015, FR-034, SC-005)
- [ ] T099 [P] [US7] Implement Supervisor report page in `app/Filament/Supervisor/Pages/Reports.php` (FR-015, FR-034, SC-005)

**Checkpoint**: US7 is independently testable: dashboards and reports count only authorized records using the approved metric definitions.

---

## Phase 11: User Story 8 - Receive Ticket Notifications (Priority: P2)

**Goal**: Approved recipients receive queued in-app and customer email notifications, with actor exclusion and no internal-note disclosure.

**Independent Test**: Assign a ticket and add a customer-visible reply, then confirm the intended recipients receive the defined notifications.

### Tests for User Story 8

- [ ] T100 [P] [US8] Write failing notification matrix tests in `tests/Feature/Notifications/NotificationMatrixTest.php` (FR-016, FR-032, SC-006, SC-017, SC-030)
- [ ] T101 [P] [US8] Write failing actor-exclusion and internal-note absence tests in `tests/Feature/Notifications/NotificationContentTest.php` (FR-016, FR-030, FR-032, SC-017, SC-030)
- [ ] T102 [P] [US8] Write failing mail-failure test in `tests/Feature/Notifications/MailFailureTest.php` (FR-016, SC-006)

### Implementation for User Story 8

- [ ] T103 [P] [US8] Implement staff notification class in `app/Notifications/TicketEvent.php` (FR-016, SC-006)
- [ ] T104 [P] [US8] Implement Supervisor notification class in `app/Notifications/SupervisorTicketEvent.php` (FR-016, SC-030)
- [ ] T105 [P] [US8] implement Customer status notification class in `app/Notifications/CustomerTicketStatusChanged.php` with database and mail channels (FR-032, SC-017)
- [ ] T106 [P] [US8] Implement Customer reply notification class in `app/Notifications/CustomerVisibleReplyAdded.php` with database and mail channels (FR-032, SC-017)
- [ ] T107 [US8] Implement queued event listeners in `app/Listeners/NotifyTicketEventRecipients.php`, `app/Listeners/NotifySupervisorTicketEvent.php`, and `app/Providers/EventServiceProvider.php` with after-commit dispatch (FR-016, SC-006, SC-030)
- [ ] T108 [US8] Implement Admin notification monitoring in `app/Filament/Admin/Pages/Reports.php` using authorized system-level data only (FR-016, SC-005)

**Checkpoint**: US8 is independently testable: notification recipients, channels, actor exclusion, and failure isolation match the contract.

---

## Phase 12: User Story 9 - Export Authorized Data (Priority: P3)

**Goal**: Authorized users export tickets or permitted report results as CSV or XLSX with scoped rows, private storage, and download reauthorization.

**Independent Test**: Export ticket data as an Agent and confirm the file contains only assigned tickets and permitted fields.

### Tests for User Story 9

- [ ] T109 [P] [US9] Write failing export matrix tests in `tests/Feature/Exports/ExportMatrixTest.php` (FR-017, SC-025)
- [ ] T110 [P] [US9] Write failing private download and reauthorization tests in `tests/Feature/Exports/PrivateExportDownloadTest.php` (FR-017, SC-025)
- [ ] T111 [P] [US9] Write failing empty/filter/formula-injection tests in `tests/Feature/Exports/ExportOutputTest.php` (FR-017, SC-025)

### Implementation for User Story 9

- [ ] T112 [P] [US9] Implement scoped ticket export in `app/Exports/VisibleTicketsExport.php` with CSV/XLSX fields limited by role (FR-017, FR-031, SC-025)
- [ ] T113 [P] [US9] Implement Admin customer directory export in `app/Exports/CustomerDirectoryExport.php` (FR-017, SC-025)
- [ ] T114 [P] [US9] Implement scoped report export in `app/Exports/VisibleReportExport.php` for Admin, Supervisor, and Agent only (FR-017, SC-025)
- [ ] T115 [US9] Implement formula sanitizer in `app/Support/Exports/FormulaSanitizer.php` for `=`, `+`, `-`, `@`, tab, and carriage return prefixes (FR-017, SC-025)
- [ ] T116 [US9] Implement private export download authorization in `app/Http/Controllers/ExportDownloadController.php` and `routes/web.php` (FR-017, SC-025)
- [ ] T117 [P] [US9] Add export actions to Admin ticket, customer, and report surfaces in `app/Filament/Admin/Resources/TicketResource.php`, `app/Filament/Admin/Resources/CustomerResource.php`, and `app/Filament/Admin/Pages/Reports.php` (FR-017, FR-027, SC-025)
- [ ] T118 [P] [US9] Add scoped export actions to Supervisor ticket and report surfaces in `app/Filament/Supervisor/Resources/TicketResource.php` and `app/Filament/Supervisor/Pages/Reports.php` (FR-017, SC-025)
- [ ] T119 [P] [US9] Add assigned-ticket and assigned-ticket report export actions to `app/Filament/Agent/Resources/TicketResource.php` (FR-017, FR-022, SC-025)
- [ ] T120 [US9] Add customer-visible own-ticket export action to `app/Filament/Customer/Resources/TicketResource.php` with no internal notes or restricted fields (FR-017, FR-028, SC-025)

**Checkpoint**: US9 is independently testable: exports follow the role matrix and downloads are privately stored and reauthorized.

---

## Phase 13: Polish and Cross-Cutting Concerns

**Purpose**: Run the full validation suite, verify quality gates, and confirm traceability without changing approved requirements.

- [ ] T121 Run full Pest suite in `tests/Pest.php`, `tests/TestCase.php`, and `phpunit.xml` and fix failures without skipping authorization tests (FR-013, SC-003, SC-008)
- [ ] T122 [P] Execute the ten end-to-end validation scenarios in `specs/001-support-ticket-system/quickstart.md` and reconcile defects in `tests/Feature/Tickets/CreateTicketTest.php`, `tests/Feature/Tickets/WorkAssignedTicketTest.php`, `tests/Feature/Access/VisibilityScopeTest.php`, `tests/Feature/Exports/ExportMatrixTest.php`, and `tests/Feature/Notifications/NotificationMatrixTest.php` (FR-020, SC-007, SC-008)
- [ ] T123 [P] Verify no skipped authorization tests and all role × panel/scope/action cases pass in `tests/Feature/Access/PanelAccessTest.php`, `tests/Feature/Access/VisibilityScopeTest.php`, `tests/Feature/Access/CustomerIsolationTest.php`, `tests/Feature/Access/SupervisorCustomerScopeTest.php`, and `tests/Feature/Access/UserRoleManagementTest.php` (FR-013, FR-014, SC-003)
- [ ] T124 [P] Validate queued notification and export paths with Mailpit in `config/queue.php`, `config/mail.php`, `tests/Feature/Notifications/MailFailureTest.php`, and `tests/Feature/Exports/PrivateExportDownloadTest.php` (FR-016, FR-017, SC-006, SC-025)
- [ ] T125 [P] Verify formula sanitization, private storage, and chunked/queued export behavior in `app/Support/Exports/FormulaSanitizer.php`, `app/Exports/VisibleTicketsExport.php`, and `config/filesystems.php` (FR-017, SC-025)
Click to expand
+ Thought: 3.1s
T124 queue verification passed.
Process-only overrides active: mail.default .. smtp, mail.mailers.smtp.host .. 127.0.0.1, mail.mailers.smtp.port .. 1025, queue.default .. database.
Fixture IDs: admin 1, customer user 2, customer 1, department 1, ticket 1, comment 1.
Jobs: 0 before dispatch → 1 after AddTicketReply (App\Listeners\NotifyTicketEventRecipients) → 0 after worker.
Mailpit totals: 1 before dispatch and before worker → 2 after worker; no mail sent during dispatch.
Worker: php artisan queue:work database --queue=default --once --tries=1 --timeout=60 — job DONE.
Captured email: ID 4EDpy2BiUFCOX8M5TW16ym, subject New reply on ticket #1, recipient bettye.jacobson@example.net.
No project files, .env, or tasks.md were modified; no unrelated jobs processed.

**Checkpoint**: Full suite, quickstart scenarios, quality gates, and traceability are complete and ready for review.

---

## Dependencies & Execution Order

### Phase Dependencies

- **Phase 1 Setup**: No dependencies; can start immediately.
- **Phase 2 Foundational**: Depends on Phase 1; blocks every user story.
- **User Story Phases**: All depend on Phase 2 completion.
  - P1 sequence: US1, US2, US3, US4, US10.
  - P2 sequence: US5, US6, US7, US8.
  - P3 sequence: US9.
- **Phase 13 Polish**: Depends on all user stories being complete.

### User Story Dependencies

- **US1 (P1)**: Starts after Phase 2; uses seeded Active customers from T022/T023 for independent testing; no other story dependency.
- **US2 (P1)**: Starts after Phase 2; uses tickets from US1 fixtures and T041-T044 for workflow behavior.
- **US3 (P1)**: Starts after Phase 2; uses foundational scopes and policies plus US1/US2 fixtures for denial tests.
- **US4 (P1)**: Starts after Phase 2; supplies stable role, department, and membership management for later stories.
- **US10 (P1)**: Starts after Phase 2; supplies registration, provisioning, and activation flows; US1 tests use seeded accounts so US10 remains independently testable.
- **US5 (P2)**: Depends on US1 ticket creation and US2 `ChangeTicketStatus` for scheduling/concurrency integration.
- **US6 (P2)**: Depends on US1, US2, and US5 actions emitting history events; adds recorder and immutability protection.
- **US7 (P2)**: Depends on scoped ticket/customer queries from Phase 2 and fixtures from earlier stories.
- **US8 (P2)**: Depends on domain events created in Phase 2 and dispatched by US1, US2, and US5 actions.
- **US9 (P3)**: Depends on all scoped queries and export-field decisions from earlier stories.
- **Phase 13**: Depends on all implementation phases and their tests.

### Within Each User Story

1. Write the listed tests first and confirm they fail.
2. Implement models/migrations before actions where a story adds schema.
3. Implement domain actions before Filament pages/resources/widgets.
4. Wire events, history, policies, and scope checks before UI affordances.
5. Run the story checkpoint independently before moving on.

### Parallel Opportunities

- Setup: `T001` scaffolds baseline files; `T004`, `T005`, `T006` parallel after prerequisites; `T004` owns Admin provider/`bootstrap/providers.php` before `T020`; `T007` after `T005`.
- Foundational: `T009`-`T013`, `T015`-`T019`, `T022`, `T023`, `T026`, `T027` parallel by file; `T013` verifies/generates queue migrations; `T008` before `T014`; `T014` after `T008`-`T013`; `T020` after `T004`/`T019`; `T021` sequential after `T018`/`T019`; `T028` after `T007` and `T008`-`T027`.
- US1: `T029`, `T030` parallel; `T033`-`T036` `[P]` parallel after `T031`/`T032`.
- US2: `T038`-`T040` parallel.
- US3: `T048`-`T051` parallel; `T052`-`T055` sequential after tests.
- US4: `T056`-`T058` parallel; `T061`-`T063` `[P]` parallel after `T059`/`T060`; `T064` sequential after `T059`/`T061`.
- US10: `T065`-`T067` parallel.
- US5: `T076`-`T078` parallel.
- US6: `T083`-`T085` parallel.
- US7: `T091`-`T092` parallel; `T094`-`T099` parallel after `T093`.
- US8: `T100`-`T106` parallel by test/notification file; `T107` sequential after `T103`-`T106`.
- US9: `T109`-`T111` parallel; `T112`-`T114` parallel after `T111`; `T115`/`T116` sequential support integrations; `T117`-`T119` `[P]` parallel after `T112`-`T116`; `T120` sequential.
- Polish: `T122`-`T125` parallel.

### Parallel Example: US7

```text
Parallel tests:
  T091 DashboardMetricsTest.php
  T092 ReportMetricsTest.php
Parallel widgets/pages after T091/T092 and T093:
  T094 Admin widgets
  T095 Supervisor widgets
  T096 Agent widget
  T097 Customer widget
  T098 Admin Reports page
  T099 Supervisor Reports page
```

---

## Implementation Strategy

### MVP First

1. Complete Phase 1 and Phase 2.
2. Complete P1 stories US1, US2, US3, US4, and US10.
3. Stop and validate P1 checkpoints and quickstart scenarios 1-6 and 10.
4. Demonstrate four panels, ticket creation, assigned work, isolation, role management, and customer activation.

### Incremental Delivery

1. Setup + Foundational -> shared architecture ready.
2. US1 -> ticket capture and tracking.
3. US2 -> assigned ticket work and reply/note separation.
4. US3 -> role visibility boundaries.
5. US4 and US10 -> governance and customer activation.
6. US5-US8 -> scheduling, history, dashboards, and notifications.
7. US9 -> exports.
8. Phase 13 -> full validation.

### Parallel Team Strategy

- Team completes Setup and Foundational together.
- After Phase 2, P1 stories can be split across developers because their tests and primary files differ.
- P2 stories can then be split by capability: assignment/history, dashboards, notifications.
- P3 exports depend on scoped queries from all earlier stories and should be assigned after scoped behavior is stable.

---

## Traceability Matrix

### Functional Requirements

| Requirement | Task IDs |
|---|---|
| FR-001 | T008, T016, T020, T022, T048, T052, T056, T058, T059, T060, T061, T064 |
| FR-002 | T008, T056, T059, T061, T066, T069, T074 |
| FR-003 | T010, T014, T016, T066, T067, T069, T071, T073, T074, T075 |
| FR-004 | T011, T029, T031, T033, T034, T035, T036, T051, T054, T075, T078, T081 |
| FR-005 | T029, T032, T078, T081 |
| FR-006 | T009, T022, T057, T060, T062, T076, T079, T080 |
| FR-007 | T015, T038, T044, T078, T081 |
| FR-008 | T038, T041, T043, T045 |
| FR-009 | T011, T014, T016, T031, T044, T079, T083, T086, T087 |
| FR-010 | T084, T086, T087, T088, T089 |
| FR-011 | T083, T085, T086, T089, T090 |
| FR-012 | T005, T014, T017, T018, T019, T030, T049, T053, T092, T109, T110 |
| FR-013 | T006, T008, T017, T019, T021, T025, T048, T053, T075, T076, T121, T123 |
| FR-014 | T001, T002, T003, T004, T006, T007, T017, T019, T020, T021, T027, T028, T030, T033, T045, T048, T080, T089, T123 |
| FR-015 | T091, T092, T093, T094, T095, T096, T097, T098, T099 |
| FR-016 | T005, T012, T013, T024, T031, T041, T044, T079, T100, T101, T102, T103, T104, T105, T106, T107, T108, T124 |
| FR-017 | T005, T026, T109, T110, T111, T112, T113, T114, T115, T116, T117, T118, T119, T120, T124, T125 |
| FR-018 | T018, T025, T049, T053, T055 |
| FR-019 | T011, T016, T038, T041, T043, T045 |
| FR-020 | T001, T022, T023, T037, T122 |
| FR-021 | T017, T018, T029, T031, T034, T049, T051, T054, T079, T080, T095 |
| FR-022 | T017, T029, T031, T035, T038, T049, T080, T119 |
| FR-023 | T010, T020, T048, T052, T065, T067, T068, T071, T072, T075 |
| FR-024 | T010, T015, T020, T048, T052, T065, T066, T068, T069, T070, T074 |
| FR-025 | T029, T031, T036, T065, T068 |
| FR-026 | T040, T047 |
| FR-027 | T004, T019, T020, T021, T030, T033, T035, T045, T048, T052, T117, T118, T119, T120 |
| FR-028 | T018, T036, T046, T049, T050, T085, T090, T120 |
| FR-029 | T039, T041, T046 |
| FR-030 | T015, T039, T041, T042, T045, T046, T050, T101 |
| FR-031 | T011, T014, T015, T016, T018, T026, T038, T043, T045, T046, T050, T055, T112 |
| FR-032 | T042, T100, T101, T102, T105, T106 |
| FR-033 | T009, T022, T034, T054, T057, T060, T062, T063 |
| FR-034 | T091, T092, T093, T094, T095, T096, T097, T098, T099 |
| FR-035 | T025, T027, T044, T076, T077, T079, T082 |
| FR-036 | T058, T064 |

### Success Criteria

| Criterion | Task IDs |
|---|---|
| SC-001 | T029, T030, T033 |
| SC-002 | T030 |
| SC-003 | T006, T014, T017, T018, T019, T021, T048, T049, T053, T121, T123 |
| SC-004 | T011, T083, T086, T089 |
| SC-005 | T091, T092, T098, T099, T108, T109, T110 |
| SC-006 | T005, T012, T013, T024, T100, T102, T103, T107, T124 |
| SC-007 | T029, T038, T047, T122 |
| SC-008 | T001, T002, T003, T004, T007, T023, T028, T037, T121, T122 |
| SC-009 | T025, T029, T032, T078, T081 |
| SC-010 | T017, T030, T035, T049, T080 |
| SC-011 | T035, T040, T047 |
| SC-012 | T065, T068, T072 |
| SC-013 | T029, T031, T036 |
| SC-014 | T038, T039, T042, T045, T046, T050, T085, T090 |
| SC-015 | T011, T041, T043, T046 |
| SC-016 | T050, T055 |
| SC-017 | T042, T045, T100, T101, T105, T106 |
| SC-018 | T015, T038, T044, T078, T081 |
| SC-019 | T008, T016, T020, T022, T048, T052, T056, T059, T061 |
| SC-020 | T034, T049, T051, T054 |
| SC-021 | T038, T043, T050, T055 |
| SC-022 | T011, T043 |
| SC-023 | T025, T027, T044, T076, T077, T079, T082 |
| SC-024 | T011, T044, T083, T084, T085, T086, T087, T088, T089, T090 |
| SC-025 | T005, T026, T109, T110, T111, T112, T113, T114, T115, T116, T117, T118, T119, T120, T124, T125 |
| SC-026 | T091, T092, T093, T094, T095, T096, T097, T098, T099 |
| SC-027 | T010, T015, T020, T048, T052, T065, T068, T070 |
| SC-028 | T010, T016, T066, T067, T068, T069, T071, T073, T074, T075 |
| SC-029 | T009, T057, T062, T063 |
| SC-030 | T100, T101, T104, T107 |
| SC-031 | T058, T059, T064 |
| SC-032 | T009, T022, T056, T057, T060, T076 |
| SC-033 | T029, T031, T034, T051, T054 |

### Constrained-Field Coverage

| Canonical fields | Implementing task IDs |
|---|---|
| `User.email`, `User.active`, `Role.name` | T008, T016, T059 |
| `Customer.contact_identity`, `Customer.contact_details` | T010, T016, T068, T069 |
| `CustomerAccount.user_id`, `CustomerAccount.customer_id`, `CustomerAccount.status`, `CustomerAccount.approved_by_user_id`, `CustomerAccount.approved_at` | T010, T015, T016, T068, T069, T070 |
| `Department.name`, `User.departments`, `Department.users`, `department_user` | T009, T016, T022, T060 |
| `Ticket.title`, `Ticket.description`, `Ticket.customer_id`, `Ticket.department_id`, `Ticket.status`, `Ticket.priority`, `Ticket.assignee_user_id`, `Ticket.due_date`, `Ticket.created_by_user_id`, `Ticket.version` | T011, T015, T016, T031, T044, T079, T081 |
| `TicketComment.ticket_id`, `TicketComment.author_user_id`, `TicketComment.visibility`, `TicketComment.body` | T011, T015, T016, T041, T042 |
| `Attachment.ticket_id`, `Attachment.ticket_comment_id`, `Attachment.uploader_user_id`, `Attachment.storage_key`, `Attachment.original_name`, `Attachment.mime_type`, `Attachment.size_bytes`, `Attachment.uploaded_at` | T011, T016, T043, T055 |
| `TicketActivity.ticket_id`, `TicketActivity.actor_user_id`, `TicketActivity.event`, `TicketActivity.before`, `TicketActivity.after`, `TicketActivity.created_at` | T011, T016, T044, T079, T086, T087, T088, T089 |
| `Notification.type`, `Notification.notifiable_type`, `Notification.notifiable_id`, `Notification.data`, `Notification.read_at` | T012, T016, T103, T104, T105, T106, T107 |
| `Report/Export Definition.filters`, `Report/Export Definition.authorized_scope`, `Report/Export Definition.columns`, `Report/Export Definition.format`, `Report/Export Definition.sort`, `Report/Export Definition.page/chunk` | T093, T112, T113, T114, T115, T116 |

### Approved Planning Decision Coverage

| Decision | Task IDs |
|---|---|
| 10 MB attachment limit with extension, MIME type, and signature validation | T043 |
| Filament CSV/XLSX exports with queued or chunked processing, private storage, and header-only empty files | T026, T111, T112, T113, T114, T116, T125 |
| Optimistic concurrency for assignment and status updates | T044, T076, T077, T079, T082 |
| Four-panel ownership with shared business logic | T017, T019, T020, T033, T034, T035, T036, T045, T046 |
| Ticket creation and assignment permissions | T029, T031, T034, T035, T079, T080 |
| immutable history for ticket events | T086, T087, T088, T089 |
| Export authorization matrix | T109, T110, T112, T113, T114, T117, T118, T119, T120 |
| Verified technology versions | T002, T003, T004, T005, T006, T007 |
| Separate `User.active` and `CustomerAccount.status` gates | T010, T015, T052, T065, T068, T070 |
| Staff and customer notification rules | T100, T101, T103, T104, T105, T106, T107 |
| Admin-only department management | T009, T022, T057, T062, T063 |
| Dashboard and report metric definitions | T093, T094, T095, T096, T097, T098, T099 |
| Admin-only customer provisioning with public Pending self-registration | T022, T068, T069, T070, T072, T074, T075 |
| Supervisor and Agent department membership through `department_user` | T009, T022, T060 |
| Direct Customer ticket-level attachments without a comment | T043, T046 |
| Customer account preservation; staff access requires a separate staff account | T058, T064 |
| Supervisor first-ticket creation for any Active customer in assigned departments | T034, T051, T054 |
| Corrected role-scoped export permissions | T109, T113, T114, T118, T119, T120 |

---

## Task Counts

| Phase | Task IDs | Count |
|---|---|---|
| Phase 1 Setup | T001-T007 | 7 |
| Phase 2 Foundational | T008-T028 | 21 |
| Phase 3 US1 | T029-T037 | 9 |
| Phase 4 US2 | T038-T047 | 10 |
| Phase 5 US3 | T048-T055 | 8 |
| Phase 6 US4 | T056-T064 | 9 |
| Phase 7 US10 | T065-T075 | 11 |
| Phase 8 US5 | T076-T082 | 7 |
| Phase 9 US6 | T083-T090 | 8 |
| Phase 10 US7 | T091-T099 | 9 |
| Phase 11 US8 | T100-T108 | 9 |
| Phase 12 US9 | T109-T120 | 12 |
| Phase 13 Polish | T121-T126 | 6 |

| User Story | Task IDs | Count |
|---|---|---|
| US1 | T029-T037 | 9 |
| US2 | T038-T047 | 10 |
| US3 | T048-T055 | 8 |
| US4 | T056-T064 | 9 |
| US5 | T076-T082 | 7 |
| US6 | T083-T090 | 8 |
| US7 | T091-T099 | 9 |
| US8 | T100-T108 | 9 |
| US9 | T109-T120 | 12 |
| US10 | T065-T075 | 11 |

**Total tasks**: 126

**Parallelizable tasks**: 73

---
## Notes

- `[P]` tasks have different files and no dependencies on incomplete tasks.
- `[Story]` labels map tasks to user stories from `spec.md`.
- FR/SC tags map every task to approved requirements and measurable outcomes.
- Tests must fail before implementation; no authorization test may be skipped.
- Four panels share models, actions, policies, scopes, events, and notifications; Filament resources only delegate and render.
- Planning documents and approved business requirements are not modified by this task list.
- Stop after task review and approval before any implementation work.
