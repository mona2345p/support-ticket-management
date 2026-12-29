# Research: Support Ticket Management System

**Feature**: `001-support-ticket-system`  
**Date**: 2026-11-30  
**Status**: Complete — all 18 approved planning decisions (13 earlier plus 5 follow-up) are incorporated and no Technical Context unknowns remain.

## Resolved Unknowns

- Language/runtime version: PHP `^8.4`; PHP 8.4 and 8.5 are supported by the selected stack, and PHP 8.5 is not required.
- Framework versions: Laravel `^13.23`, Filament `^5.4`, Livewire `^4.4.9`, Spatie Permission `^8.5.2`.
- Testing framework: Pest `^5.0` with `pestphp/pest-plugin-laravel` `^5.0.1`.
- Storage: MySQL 8.4 plus a private filesystem disk for attachments and generated exports, with Laravel database notifications/jobs tables.
- Target platform: browser web app with four Filament panels in one Laravel application.
- Local development: Laravel Sail with MySQL 8.4 and Mailpit; Laravel Herd/native MySQL fallback for Windows.
- Performance interpretation: use the spec's measurable goals and bounded export processing rather than invented throughput targets.

## Decisions

### Verified stack versions

- **Decision**: Record these final constraints: PHP `^8.4`, Laravel `^13.23`, Filament `^5.4`, Livewire `^4.4.9`, `spatie/laravel-permission` `^8.5.2`, Pest `^5.0` with `pestphp/pest-plugin-laravel` `^5.0.1`, and MySQL 8.4. Use Filament `ExportAction` as the baseline export mechanism. Laravel Excel 4.x is optional only if a custom spreadsheet requirement cannot be met with Filament.
- **Rationale**: The proposed majors are compatible only with verified minimum patch floors. Pest 5 requires PHP `^8.4`; `pestphp/pest-plugin-laravel` 5.0.1 requires Laravel `^13.23.0`; Filament's Laravel 13 support begins at 5.4; current Filament 5.12.x requires Livewire `^4.4.9`; Spatie 8.5.2 declares Laravel 13 support; MySQL 8.4 is the selected LTS line.
- **Compatibility alternatives**: The proposed "Laravel 13" must resolve to at least 13.23.0 because earlier Laravel 13 releases are rejected by the Pest Laravel plugin. The proposed "Livewire 4" must resolve to at least 4.4.9 with current Filament; Livewire 4.1 alone is not a compatible floor for Filament 5.12.x. PHP 8.5 is compatible but not required, so PHP 8.4 remains the minimum. If a future dependency update changes these floors, the lock file and these planning constraints must be revalidated before implementation.
- **Current verified package state**: Laravel 13.44.1 requires PHP `^8.3`; Pest 5.3.7 requires PHP `^8.4` and PHPUnit `^13.4.7`; `pestphp/pest-plugin-laravel` 5.0.1 requires PHP `^8.4`, Laravel `^13.23.0`, and Pest `^5.0.1`; Filament 5.12.3 requires PHP `^8.2` and Livewire `^4.4.9`; Livewire 4.4.10 supports Laravel 13; Spatie Permission 8.5.2 requires PHP `^8.3` and Laravel `^12.0|^13.0`; Laravel Excel 4.0.7 supports PHP `^8.3` and Laravel `^12.0|^13.0`.
- **Sources**: Packagist metadata for `laravel/framework`, `filament/filament`, `filament/support`, `livewire/livewire`, `pestphp/pest`, `pestphp/pest-plugin-laravel`, `spatie/laravel-permission`, and `maatwebsite/excel`; Laravel 13 releases `https://laravel.com/docs/13.x/releases`; Filament installation and version policy `https://filamentphp.com/docs/5.x/introduction/installation`, `https://filamentphp.com/docs/5.x/introduction/version-support-policy`; Spatie releases `https://github.com/spatie/laravel-permission/releases`.

### PHP runtime

- **Decision**: Use PHP `^8.4`, covering PHP 8.4 and 8.5.
- **Rationale**: Pest 5 requires PHP `^8.4`; Laravel 13 supports PHP `^8.3`; PHP 8.5 remains inside the supported range of the selected dependencies. Using 8.4 as the floor avoids excluding the approved minimum while preserving 8.5 compatibility.
- **Alternatives considered**: PHP 8.3 (supported by Laravel but below the Pest 5 floor), PHP 8.5-only (unnecessarily strict), PHP 8.6 (outside the verified dependency range).
- **Sources**: PHP supported versions `https://www.php.net/supported-versions.php`; Packagist requirements listed above.

### Panel architecture and ownership

- **Decision**: Use four Filament panel providers in one Laravel application: Admin, Supervisor, Agent, and Customer. Share models, relationships, enums, actions, policies, scopes, services, events, and notifications. Use panel-specific resources/pages/widgets only for presentation and panel scopes.
- **Ownership**: Admin owns user/role management, full customer provisioning, department management, all tickets, system-wide reports, and all authorized exports, including the customer directory/customer records. Supervisor owns department-scoped tickets, read-only scoped customers and departments, assignment within assigned departments, assigned-department reports, and scoped ticket/report exports; Supervisors may create the first ticket for any Active customer in an assigned department, including a customer with no prior tickets, using minimum customer information, and cannot create or edit customer records or login accounts. Agent owns assigned tickets, My Tickets, replies, attachments, allowed status changes, dashboards, and assigned-ticket reports/exports; Agents cannot assign tickets or manage customers/departments. Customer owns the public Register page, own tickets, own permitted profile fields, customer-visible replies, direct own-ticket attachments with or without a comment, notifications, dashboard, and own-ticket exports with customer-visible fields only and no internal notes.
- **Rationale**: Filament supports multiple panels natively; the constitution requires four separated panels with shared domain logic. A single business layer prevents drift between panels while per-panel discovery and policies enforce separation.
- **Alternatives considered**: One large panel with role-based menu hiding (weak separation), separate Laravel applications (duplicated logic), custom frontends (outside the Filament constraint), duplicating ticket actions per panel (drift and authorization bypass risk).
- **Sources**: Filament panel configuration `https://filamentphp.com/docs/5.x/panel-configuration`; Filament users/security `https://filamentphp.com/docs/5.x/users/overview`, `https://filamentphp.com/docs/5.x/advanced/security`.

### Role, permission, creation, and assignment model

- **Decision**: Use Spatie Permission for role/permission storage and Laravel policies as the enforcement layer. Roles are exactly Admin, Supervisor, Agent, and Customer; a user has one application role and role changes replace it. Enumerate permissions as capabilities such as view-all-tickets, view-department-tickets, view-assigned-tickets, view-own-tickets, create-ticket, assign-ticket, view-customer, manage-customer, manage-department, export-ticket, and download-attachment.
- **Creation matrix**: Admin creates tickets for any customer and any department and may set an eligible assignee. Supervisor creates tickets for any Active customer in assigned departments, including a customer with no prior tickets, using only minimum customer information and eligible assignees in those departments; Supervisors do not create customer accounts or edit customer records. Agent creates tickets for existing Active customers; new Agent-created tickets remain unassigned and Agents cannot assign/reassign. Customer creates tickets only for themselves.
- **Assignment eligibility**: Only Admin and Supervisor may assign or reassign. An eligible assignee is an active Agent belonging to the ticket's department. Admin may assign within any department; Supervisor only within assigned departments. Agents cannot assign or reassign under any permission.
- **Rationale**: Roles are permission bundles; application code checks permissions and policies rather than scattered role-name checks. An explicit matrix prevents ambiguous "authorized user" rules and keeps four panels consistent.
- **Alternatives considered**: Gates only (less suitable for role/permission CRUD), raw `hasRole()` checks (drift-prone), broad "eligible user" assignment (would allow non-Agents), Agent self-assignment (conflicts with approved decision), Spatie teams/tenancy (unnecessary for this scope).
- **Sources**: Spatie roles vs permissions `https://spatie.be/docs/laravel-permission/v8/best-practices/roles-vs-permissions`; Spatie policies `https://spatie.be/docs/laravel-permission/v8/best-practices/using-policies`; Laravel authorization `https://laravel.com/docs/13.x/authorization`.

### Single authorization source of truth

- **Decision**: Build a request-scoped `AccessContext` containing the authenticated user, role permissions, panel, department memberships, assignment relations, and customer ownership. Policies, named global scopes, resources, widgets, reports, dashboards, exports, downloads, and notifications call the same visibility predicates.
- **Rationale**: One predicate set prevents drift between UI and non-UI entry points and makes default-deny testable across role × surface × record.
- **Alternatives considered**: Per-panel checks, per-resource checks, hidden navigation/buttons as security, duplicating scopes in raw SQL.
- **Sources**: Filament security `https://filamentphp.com/docs/5.x/advanced/security`; Laravel Eloquent scopes `https://laravel.com/docs/13.x/eloquent`.

### Query visibility, dashboards, and reports

- **Decision**: Use named Eloquent global scopes for mandatory visibility and local scopes only for opt-in views such as My Tickets. Supervisor Customer visibility requires at least one Ticket in the Supervisor's assigned departments. Dashboards and exports reuse the same scoped query and filters; raw SQL must compile the same predicates.
- **Metric definitions**: Admin sees total tickets, status counts, priority counts, unassigned tickets, overdue tickets, and staff workload/performance. Supervisor sees open tickets, overdue tickets, and staff workload in assigned departments. Agent sees assigned, open, overdue, and resolved tickets. Customer sees own total, open, in-progress, resolved, and closed tickets. Open means New, In Progress, or Pending Response. Overdue means due date before today and not Resolved or Closed. Workload means Open assigned ticket counts by staff member; performance means resolved or closed ticket counts by staff member.
- **Rationale**: Global scopes cover normal Eloquent queries automatically, while named scopes allow controlled removal. Explicit metric definitions prevent different panels from counting the same concept differently. Filament table filters and client state are not authorization.
- **Alternatives considered**: Local scopes only, `modifyQueryUsing()` only, post-filtering in PHP, exporting all rows then filtering, undefined "open" or "workload" labels.
- **Sources**: Laravel scopes `https://laravel.com/docs/13.x/eloquent`; Filament resources/security `https://filamentphp.com/docs/5.x/resources`, `https://filamentphp.com/docs/5.x/advanced/security`.

### Customer provisioning and activation semantics

- **Decision**: Keep `User.active` as global login enablement and `CustomerAccount.status` as Customer Panel approval. Admin alone creates and maintains Customer records and creates the linked Customer-role User login and CustomerAccount through the Admin Panel, except for public self-registration. Admin chooses Pending or Active. Self-registration creates one Customer, one Customer-role User, and one Pending CustomerAccount. Pending customers cannot access the Customer Panel or submit tickets. Customer access requires both an active User and an Active CustomerAccount. A Customer has one linked User login account and one CustomerAccount in the current project scope.
- **Rationale**: Separating authentication enablement from customer approval prevents deactivated users from logging in while still preserving the customer approval workflow. One-to-one provisioning avoids orphaned or duplicate customer identities.
- **Alternatives considered**: Global customer-status middleware only, adding an Approved ticket status, email verification as approval, allowing multiple CustomerAccounts per Customer, treating `User.active` as panel approval.
- **Sources**: Filament users `https://filamentphp.com/docs/5.x/users/overview`; spec `specs/001-support-ticket-system/spec.md`.

### Department management

- **Decision**: Admin alone creates, edits, deletes departments and assigns Supervisors to departments. Supervisors have read-only access to assigned departments. Agents see department information relevant to assigned tickets. Customers see only department information explicitly allowed for their tickets.
- **Rationale**: Department ownership drives Supervisor scope and assignment eligibility; Admin-only management prevents privilege escalation through department reassignment.
- **Alternatives considered**: Supervisor-managed departments, Agent-managed departments, free-form department names on tickets.
- **Sources**: spec `specs/001-support-ticket-system/spec.md`; authorization contract.

### Ticket state and transitions

- **Decision**: Use a string-backed `TicketStatus` enum containing `New`, `In Progress`, `Pending Response`, `Resolved`, and `Closed`. Route all writes through domain actions with the complete transition map in data-model.md: customer submissions force `New`; staff submissions start at `New`, or at `In Progress` only with an eligible assigned Agent; allowed edges are `New→In Progress`, `New→Resolved`, `In Progress→Pending Response`, `In Progress→Resolved`, `Pending Response→In Progress`, `Pending Response→Resolved`, `Resolved→Closed`, and reopening from `Resolved`/`Closed` to `In Progress`/`Pending Response`. Admin may use all edges, the assigned Agent may use the edges from `New`, `In Progress`, and `Pending Response`, Supervisor may use the closing and reopening edges from `Resolved` and `Closed` in assigned departments, and Customers may not change status; every other edge is rejected. No ticket may enter `In Progress` without an assigned Agent, at creation or on a status change, for any role. Agents may set `Resolved` without Supervisor approval.
- **Rationale**: Backed enums round-trip safely through MySQL and validation; strict `match`/transition maps fail loudly when new cases appear. Central actions keep actor, history, and events consistent.
- **Alternatives considered**: Free-form strings, controller-only checks, state-machine packages, direct Eloquent/Filament status assignment, requiring Supervisor approval for Agent resolution.
- **Sources**: PHP enums/backed enums `https://www.php.net/manual/en/language.enumerations.php`, `https://www.php.net/manual/en/language.enumerations.backed.php`; Laravel enum casting `https://laravel.com/docs/13.x/eloquent-mutators`; spec `specs/001-support-ticket-system/spec.md`.

### Replies and internal notes

- **Decision**: Use one comment/reply model with an explicit `CommentVisibility` enum: `CustomerVisible` or `InternalNote`. Customer queries combine own-ticket scope and customer-visible scope; staff policies allow both types. Customers cannot create internal notes; UI filtering mirrors, but does not replace, server enforcement.
- **Rationale**: Explicit typing plus server-side scopes satisfies the customer/staff separation and blocks direct URL/Livewire bypasses.
- **Alternatives considered**: Separate tables with drift risk, nullable boolean flag, UI-only filtering, generic comments without an access invariant.
- **Sources**: Laravel authorization `https://laravel.com/docs/13.x/authorization`; OWASP IDOR prevention `https://cheatsheetseries.owasp.org/cheatsheets/Insecure_Direct_Object_Reference_Prevention_Cheat_Sheet.html`; spec `specs/001-support-ticket-system/spec.md`.

### Attachments and downloads

- **Decision**: Store attachment metadata with ticket, optional comment, uploader, `uploaded_at`, storage key, original filename, MIME type, and size. Keep files on a private disk with generated keys; uploads and downloads resolve through the visible-ticket scope and parent comment visibility, with a neutral 404 on denial. Limit each file to 10 MB. Allow JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, and CSV. Validate extension, MIME type, and file signature; reject SVG, archives, executables, and signature mismatches. Customers may attach files directly to their own tickets when creating a ticket without a comment and when adding a customer-visible reply. Customers cannot attach files to internal notes.
- **Rationale**: Object-level authorization is required for direct downloads; UUIDs and private storage are defense-in-depth, not access control. Extension, MIME, and signature checks together reduce malicious-upload risk without accepting dangerous formats.
- **Alternatives considered**: Public disk URLs, unguessable IDs alone, inline file responses, database blobs, signed URLs minted before authorization, trusting only extension or only browser-provided MIME type, allowing SVG or generic archives.
- **Sources**: OWASP file upload and IDOR guidance `https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html`, `https://cheatsheetseries.owasp.org/cheatsheets/Insecure_Direct_Object_Reference_Prevention_Cheat_Sheet.html`; Laravel responses/filesystem `https://laravel.com/docs/13.x/responses`, `https://laravel.com/docs/13.x/filesystem`.

### Ticket history

- **Decision**: Append-only `ticket_activities` rows record event name, actor, timestamp, and structured before/after values. Events include ticket creation, status changes, assignment changes, and priority or department changes. Write history in the same transaction as the state change; corrections become new events rather than updating existing rows. Do not copy internal note bodies into audit payloads. Enforce immutability with model-level guards that reject update/delete, no edit/delete UI, and database-level protection that rejects direct `UPDATE`/`DELETE` on the history table.
- **Rationale**: Atomic state plus proof of state is auditable and prevents silent history rewriting. Layered protection covers application, UI, and direct database access paths.
- **Alternatives considered**: Spatie automatic model logging alone, full event sourcing, mutable history columns, UI-only protection, relying on model guards without database protection.
- **Sources**: Spatie activity log `https://spatie.be/docs/laravel-activitylog/v5/advanced-usage/logging-model-events`; Laravel transactions `https://laravel.com/docs/13.x/database`; MySQL triggers `https://dev.mysql.com/doc/refman/8.4/en/triggers.html`; OWASP logging cheat sheet `https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html`.

### Notifications

- **Decision**: Dispatch domain events after commit. Notify the assigned Agent about assignment, status changes, and new customer-visible replies. Notify a staff creator about status changes on a ticket they created. Notify relevant Supervisors about ticket creation, status changes, and assignment changes in their assigned departments. Admin can monitor system-level events through authorized dashboard/audit views and is not a routine per-ticket recipient solely because of the Admin role; the staff-creator status-change rule still applies when an Admin created the ticket. Customers receive database and mail notifications only for status changes and new customer-visible replies on their own tickets. Never notify the actor about their own action. Internal notes generate no notification and never expose their content.
- **Rationale**: Laravel notifications natively support the required channels; `afterCommit` avoids notifications for rolled-back writes; explicit recipient rules prevent noise and disclosure.
- **Alternatives considered**: Synchronous mail in controllers, generic observers that fire for all comments, database-only or mail-only delivery, notifying the actor, copying all reply content into notification payloads.
- **Sources**: Laravel notifications `https://laravel.com/docs/13.x/notifications`; queues and transactions `https://laravel.com/docs/13.x/queues`; spec `specs/001-support-ticket-system/spec.md`.

### Exports

- **Decision**: Use Filament's first-party `ExportAction` for CSV and XLSX exports. Authorize export before generating the query, then pass the already-scoped query rather than a loaded collection. Queue or chunk large exports, store generated files privately, and enforce authorization and data scoping again on download. Empty exports contain headers only. Sanitize cells beginning with spreadsheet formula prefixes. Apply the matrix: Admin exports all tickets, the customer directory/customer records, and system-wide reports; Supervisor exports only tickets and reports in assigned departments and has no customer-record export; Agent exports only assigned tickets and assigned-ticket reports; Customer exports only own tickets and customer-visible fields, with no report export. Customer exports never include internal notes, internal-note attachments, customer directory data, restricted staff fields, or another customer's data.
- **Rationale**: Reusing the scoped query prevents authorization drift; queued/chunked processing caps memory; private storage plus download authorization prevents leaked export files; header-only empty files satisfy the acceptance scenario; sanitization prevents CSV formula injection.
- **Alternatives considered**: Exporting collections, raw SQL with duplicated filters, post-filtering after load, synchronous full-file generation, public export URLs, third-party Filament export plugins, Laravel Excel as the baseline.
- **Sources**: Filament export `https://filamentphp.com/docs/5.x/actions/export`; Laravel streamed downloads `https://laravel.com/docs/13.x/responses`; OWASP CSV injection guidance `https://community.owasp.org/attacks/CSV_Injection`; Laravel Excel optional support `https://docs.laravel-excel.com/4.x/exports/`.

### Concurrency

- **Decision**: Add an integer `version` to tickets. Assignment and status updates must receive the expected version, open a transaction, re-read and lock the ticket row with `lockForUpdate()` where appropriate, compare the stored version, reject stale writes with an actionable conflict message, and increment the version only on success. The accepted change and its history event commit atomically.
- **Rationale**: Optimistic locking handles concurrent assignment/status writes without silently overwriting another user's accepted change. Row locking protects the read-compare-write window inside the transaction.
- **Alternatives considered**: Last-write-wins updates, UI-only refresh, pessimistic locks without a version token, silent merge of conflicting changes.
- **Sources**: Laravel database transactions and pessimistic locking `https://laravel.com/docs/13.x/database`; MySQL locking reads `https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html`.

### Testing framework and strategy

- **Decision**: Use Pest 5 with `pestphp/pest-plugin-laravel` 5.0.1+. Cover the complete enum transition matrix and actions with unit tests; feature-test panel access, public registration, one-role enforcement, CustomerAccount uniqueness, Supervisor customer scope, parent-comment attachment visibility, policies, scopes, direct downloads, notifications, dashboard/report metrics, private export downloads, attachment size/type/signature rules, optimistic concurrency conflicts, and immutable history; maintain a role × surface × record authorization matrix; use `RefreshDatabase` and reset Spatie permission cache in test setup.
- **Rationale**: Pest is concise and first-class in Laravel; feature tests prove wiring while policy/unit tests prove logic; two-customer/two-department/two-agent fixtures expose IDOR and scope defects.
- **Alternatives considered**: PHPUnit 13 alone (valid but more verbose), UI/E2E-only coverage, happy-path-only tests, manual security review.
- **Sources**: Laravel testing `https://laravel.com/docs/13.x/testing`; Pest Laravel plugin `https://packagist.org/packages/pestphp/pest-plugin-laravel`; Spatie testing `https://spatie.be/docs/laravel-permission/v8/advanced-usage/testing`; OWASP authorization regression testing `https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Regression_Testing_Cheat_Sheet.html`.

### Local development, queues, and mail

- **Decision**: Use Laravel Sail with MySQL 8.4 LTS, the `database` queue driver, and Mailpit for local email inspection. Use Laravel Herd plus local MySQL/Mailpit when Docker/WSL2 is unavailable. Run a queue worker for notifications and queued exports.
- **Rationale**: Sail is official and reproducible; MySQL 8.0 is past EOL; database queues avoid Redis/Horizon overhead; Mailpit allows HTML inspection without an external account.
- **Alternatives considered**: Herd (fallback), native MySQL without Sail, Homestead/Valet, `sync` queue, `log` mail driver, hosted mail services.
- **Sources**: Laravel Sail/installation/database/queues/mail `https://laravel.com/docs/13.x/sail`, `https://laravel.com/docs/13.x/installation`, `https://laravel.com/docs/13.x/database`, `https://laravel.com/docs/13.x/queues`, `https://laravel.com/docs/13.x/mail`; MySQL 8.4 `https://dev.mysql.com/doc/relnotes/mysql/8.4/en/`.

## Remaining Clarifications

None. All 18 approved planning decisions (13 earlier plus 5 follow-up) have been reviewed and approved, and all Technical Context unknowns are resolved by the decisions above.
