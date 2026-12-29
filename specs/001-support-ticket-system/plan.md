# Implementation Plan: Support Ticket Management System

**Branch**: `001-support-ticket-system` | **Date**: 2026-11-30 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/001-support-ticket-system/spec.md`

## Summary

Build a greenfield Laravel web application containing four separate Filament panels: Admin, Supervisor, Agent, and Customer. All read and write paths share one authorization model: Spatie roles, Laravel policies, named Eloquent visibility scopes, and a single access context. Filament pages/resources stay thin; shared domain actions own ticket lifecycle changes, replies, attachments, approvals, history, concurrency, and domain events.

The approved planning baseline is: 10 MB attachments with extension/MIME/signature validation; Filament CSV/XLSX exports with queued/chunked processing and private storage; optimistic ticket version checks for assignment and status updates; four-panel ownership with no duplicated business rules; explicit ticket creation and assignment permissions; immutable history with model and database protection; the approved export authorization matrix; verified dependency versions; separate `User.active` and `CustomerAccount.status` gates; staff and customer notification rules; Admin-only department management; defined dashboard/report metrics; and Admin-only customer provisioning through the Admin Panel, with public self-registration limited to Pending accounts, and one linked User and one CustomerAccount per Customer. All 18 approved planning decisions (13 earlier plus 5 follow-up) are reflected, including `department_user` staff membership, direct Customer ticket-level attachments, Customer-account preservation instead of direct staff conversion, Supervisor first-ticket creation for any Active customer in assigned departments, and the corrected role-scoped export matrix.

## Technical Context

**Language/Version**: PHP `^8.4` (8.4 and 8.5 supported; PHP 8.4 is the verified minimum because Pest 5 requires `^8.4`)

**Primary Dependencies**: Laravel `^13.23`, Filament `^5.4` (currently 5.12.x), Livewire `^4.4.9` (current Filament 5.x requirement), `spatie/laravel-permission` `^8.5.2`, Pest `^5.0` with `pestphp/pest-plugin-laravel` `^5.0.1`, MySQL 8.4, and Mailpit for local mail inspection. Filament's first-party `ExportAction` is the baseline export mechanism; Laravel Excel 4.x is optional only if a later custom spreadsheet requirement cannot be met with Filament.

**Storage**: MySQL 8.4 for application data, Laravel `notifications` and `jobs`/`job_batches` tables for in-app notifications and queued delivery, a private filesystem disk for attachments, and private storage for generated export files. Generated export downloads are authorized again at download time.

**Testing**: Pest 5 with `RefreshDatabase`, unit tests for enums/actions/transition rules/concurrency, feature tests for role/panel/record access, policy and query-scope matrices, notification fakes, attachment signature/size tests, export row-set and private-download authorization tests, dashboard/report metric tests, and immutable-history/direct-mutation tests.

**Target Platform**: Browser-based web application; local development through Laravel Sail with MySQL 8.4 and Mailpit, or Laravel Herd/native MySQL on Windows where Docker is unavailable.

**Project Type**: Single Laravel web application with four panel providers and a shared domain layer.

**Performance Goals**: Complete ticket creation in under 3 minutes, locate an assigned ticket in under 30 seconds, at least 90% first-attempt success in evaluation walkthroughs, queue or chunk large exports without loading the full result set into memory, reject stale concurrent updates without data loss, and avoid blocking ticket operations on mail delivery.

**Constraints**: Constitution v1.1.0 is binding; exactly four roles and four panels with exactly one application role per user; Filament is the sole UI framework; default-deny authorization; every ticket, customer, report, dashboard, and export query uses the authorized visibility scope; status and priority are PHP enums; the complete ticket transition map is authoritative; ticket history is immutable; attachments are limited to 10 MB and the approved formats; ticket assignment and status updates use optimistic version checks plus transactions and row locks where appropriate; customer access requires both an active User and an Active CustomerAccount; all schema changes use versioned migrations; secrets come from `.env`; implementation tasks must be test-first; 7-working-day delivery prioritizes P1 capabilities; no separate ticket approval exists.

**Scale/Scope**: Greenfield training project with no legacy data migration, ten capability modules from project context, sample demonstration users across all four roles, and four role-specific panels in one application.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Gate | Status | Evidence |
|---|---|---|
| I. Role-Based Access Control (NON-NEGOTIABLE) | PASS | Four roles and four panels; Spatie roles plus Laravel policies; shared `AccessContext` and named global scopes enforce default-deny visibility for tickets, customers, reports, dashboards, exports, replies, attachments, history, and downloads. Creation, assignment, customer management, department management, and export matrices are explicit in the contracts. |
| II. Panel-Bounded UI, Separated Business Logic | PASS | Thin Filament providers/pages/resources delegate to shared domain actions; the panel ownership matrix prevents duplicated business rules; cross-panel access requires explicit policy grants. |
| III. Explicit Domain State | PASS | PHP backed enums for ticket status, priority, comment visibility, and customer account status; transition validation lives in the domain layer; invalid transitions are rejected. |
| IV. Test-First Delivery (NON-NEGOTIABLE) | PASS | Test strategy covers role, policy, scope, customer isolation, internal-note denial, staff-panel denial, My Tickets, attachment validation, concurrency, immutable history, dashboard/report metrics, private export downloads, and notification recipients. |
| V. Auditable Ticket Lifecycle | PASS | Append-only `ticket_activities`; creation, status, assignment, priority, and department changes recorded with actor and timestamp in the same transaction; model-level guards, no edit/delete UI, and database-level protection prevent mutation; internal note bodies never enter history, exports, or notifications. |
| Technology & Data Constraints | PASS | Verified versions: PHP `^8.4`, Laravel 13.23+, Filament 5.4+, Livewire 4.4.9+ as required by current Filament, Spatie Permission 8.5.2+, Pest 5, MySQL 8.4; Filament sole UI; versioned migrations; scoped exports through Filament export actions with queued/chunked private output; secrets from `.env`. |
| Development Workflow & Quality Gates | PASS | Spec and clarifications are approved; this plan precedes `/speckit.tasks`; no application code, tasks, dependency installation, or commit is created by the plan phase. |
| Governance | PASS | Plan follows constitution v1.1.0 and the approved `PROJECT-CONTEXT.md`; no conflicting local practice remains in those artifacts. |

No violations identified. Complexity tracking is not applicable.

**Post-Phase 1 re-check**: PASS. The data model, contracts, and quickstart preserve four-panel separation, shared business logic, one application role per user, default-deny authorization, scoped queries, the complete ticket transition map, public pre-panel registration, parent-comment attachment visibility, direct Customer ticket-level attachments, immutable history, optimistic concurrency, domain-event notifications, private scoped exports, and test-first validation. All 18 approved planning decisions (13 earlier plus 5 follow-up) are incorporated without introducing new business requirements: `department_user` membership for Supervisors and Agents, comment-less Customer ticket attachments, preservation of Customer accounts instead of direct staff conversion, Supervisor first-ticket creation for any Active customer in assigned departments, and the corrected export matrix.

## Panel Ownership Matrix

| Capability | Admin Panel | Supervisor Panel | Agent Panel | Customer Panel |
|---|---|---|---|---|
| Shared models/actions/policies/scopes | Shared | Shared | Shared | Shared |
| Users and roles | Manage | None | None | None |
| Customer records and login accounts | Manage all | Read-only, scoped; may select any Active customer in assigned departments for first-ticket creation only; no create/edit | Lookup Active customers for ticket creation | Own permitted profile fields only; no customer records |
| Departments and Supervisor assignments | Manage | Read-only, assigned | View on assigned tickets | View only when allowed for own ticket |
| Tickets | All | Assigned departments | Assigned only | Own only |
| Assignment/reassignment | Any eligible department | Assigned departments only | None | None |
| Ticket status (`In Progress` always requires an assigned Agent) | All allowed transitions | Close and reopen in scope | Start, progress, and resolve assigned tickets; no closing or reopening | None |
| History | View | View in scope | View on assigned tickets | Own creation/status history only; no staff-only events or internal note content |
| Dashboards | System metrics | Department metrics | Assigned metrics | Own metrics |
| Reports | System-wide reports | Assigned-department reports | Assigned-ticket reports | None |
| Exports | All tickets, customer directory/customer records, system-wide reports | Scoped tickets and assigned-department reports only; no customer records | Assigned tickets and assigned-ticket reports only; no customer lists | Own tickets and customer-visible fields only; no internal notes or customer records |
| Notifications | System-level monitoring | Department events | Assignment/status/replies | Own status/replies |

## Project Structure

### Documentation (this feature)

```text
specs/001-support-ticket-system/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── authorization.md
│   ├── ticket-actions.md
│   ├── attachment-download.md
│   ├── notifications.md
│   ├── exports.md
│   └── panel-ui.md
└── tasks.md
```

`tasks.md` is created by `/speckit.tasks`, not by this plan phase and not by this documentation update.

### Source Code (repository root)

```text
app/
├── Actions/
│   ├── CreateTicket.php
│   ├── AssignTicket.php
│   ├── ChangeTicketStatus.php
│   ├── AddTicketReply.php
│   ├── AddInternalNote.php
│   ├── AddAttachment.php
│   ├── RegisterCustomer.php
│   ├── CreateCustomerAccount.php
│   ├── ApproveCustomerAccount.php
│   └── UpdateCustomerProfile.php
├── Enums/
│   ├── TicketStatus.php
│   ├── TicketPriority.php
│   ├── CommentVisibility.php
│   └── CustomerAccountStatus.php
├── Events/
│   ├── TicketCreated.php
│   ├── TicketAssigned.php
│   ├── TicketStatusChanged.php
│   └── CustomerVisibleReplyAdded.php
├── Exceptions/
│   └── TicketConcurrencyException.php
├── Exports/
│   └── VisibleTicketsExport.php
├── Filament/
│   ├── Admin/
│   │   ├── Pages/
│   │   │   └── Reports.php
│   │   ├── Resources/
│   │   │   ├── CustomerAccountResource.php
│   │   │   ├── CustomerResource.php
│   │   │   ├── DepartmentResource.php
│   │   │   ├── TicketResource.php
│   │   │   └── UserResource.php
│   │   └── Widgets/
│   │       ├── StaffWorkloadTable.php
│   │       └── TicketStatsOverview.php
│   ├── Agent/
│   │   ├── Pages/
│   │   │   └── MyTickets.php
│   │   ├── Resources/
│   │   │   └── TicketResource.php
│   │   └── Widgets/
│   │       └── AssignedTicketStats.php
│   ├── Customer/
│   │   ├── Pages/
│   │   │   ├── CustomerRegister.php
│   │   │   └── Profile.php
│   │   ├── Resources/
│   │   │   └── TicketResource.php
│   │   └── Widgets/
│   │       └── CustomerTicketStats.php
│   └── Supervisor/
│       ├── Pages/
│       │   └── Reports.php
│       ├── Resources/
│       │   ├── CustomerResource.php (read-only)
│       │   ├── DepartmentResource.php (read-only)
│       │   └── TicketResource.php
│       └── Widgets/
│           ├── StaffWorkloadTable.php
│           └── TicketStatsOverview.php
├── Http/
│   └── Controllers/
│       └── AttachmentDownloadController.php
├── Models/
│   ├── Attachment.php
│   ├── Customer.php
│   ├── CustomerAccount.php
│   ├── Department.php
│   ├── Ticket.php
│   ├── TicketActivity.php
│   ├── TicketComment.php
│   └── User.php
├── Notifications/
│   ├── CustomerTicketStatusChanged.php
│   ├── CustomerVisibleReplyAdded.php
│   ├── SupervisorTicketEvent.php
│   └── TicketEvent.php
├── Policies/
│   ├── AttachmentPolicy.php
│   ├── CustomerAccountPolicy.php
│   ├── CustomerPolicy.php
│   ├── DepartmentPolicy.php
│   ├── TicketCommentPolicy.php
│   ├── TicketPolicy.php
│   └── UserPolicy.php
├── Providers/
│   └── Filament/
│       ├── AdminPanelProvider.php
│       ├── SupervisorPanelProvider.php
│       ├── AgentPanelProvider.php
│       └── CustomerPanelProvider.php
├── Scopes/
│   ├── VisibleAttachmentScope.php
│   ├── VisibleCustomerScope.php
│   ├── VisibleTicketCommentScope.php
│   └── VisibleTicketScope.php
└── Support/
    └── Access/
        ├── AccessContext.php
        └── Visibility.php
database/
├── migrations/
├── seeders/
└── factories/
resources/
└── views/
tests/
├── Contracts/
├── Feature/
│   ├── Access/
│   ├── Attachments/
│   ├── Concurrency/
│   ├── Customers/
│   ├── Dashboards/
│   ├── Departments/
│   ├── Exports/
│   ├── Filament/
│   ├── History/
│   └── Notifications/
└── Unit/
```

**Structure Decision**: Use one Laravel application with four Filament panel providers and a shared `app/Actions`, `app/Models`, `app/Policies`, `app/Scopes`, and `app/Support/Access` domain layer. Panel-specific resources/pages/widgets render shared domain behavior and enforce panel scopes; business rules are never duplicated per panel. No separate frontend repository, backend API service, or mobile application is introduced.

## Complexity Tracking

No constitution violations require justification.
