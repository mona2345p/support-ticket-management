# Support Ticket Management System Constitution

## Core Principles

### I. Role-Based Access Control (NON-NEGOTIABLE)
Authorization MUST be enforced with Spatie Laravel Permission roles and Laravel
Policies at the model boundary. The system recognizes exactly three roles —
Admin, Supervisor, Agent — and each role MUST be bound to its own Filament
panel. Every ticket, customer, and report query MUST pass through a custom
query scope that restricts results to the authenticated user's permitted data.
Visibility boundaries MUST be enforced as follows:
- Admin: full system access, subject to security controls.
- Supervisor: only tickets, customers, and reports within their authorized
  supervisory scope.
- Agent: only assigned tickets and the customer information required to handle
  them.
Detailed business rules for these boundaries MUST be defined during
specification, not in this constitution.
Policy denial MUST be the default when no explicit grant exists.
Rationale: cross-panel data leakage is the highest-risk failure mode; a single
authorization path keeps isolation verifiable and auditable.

### II. Panel-Bounded UI, Separated Business Logic
Filament resources MUST render and delegate only; domain rules, state changes,
and side effects MUST live in services, actions, or model-layer code outside
the UI. All panels MAY reuse shared business logic through common services or
domain actions. Panel separation MUST NOT duplicate business rules or bypass
authorization. A panel MUST NOT read or mutate another panel's domain objects
unless a policy explicitly grants the action.
Rationale: separated logic is unit-testable without HTTP or UI, and prevents
panel-specific shortcuts from bypassing shared rules.

### III. Explicit Domain State
Ticket status and priority MUST be represented by PHP enums from database to
UI. Raw strings and unvalidated integers MUST NOT be used for domain state.
Every state transition MUST be declared and validated in the domain layer.
Rationale: exhaustive enum cases make invalid states unrepresentable and give
all three panels identical behavior.

### IV. Test-First Delivery (NON-NEGOTIABLE)
Each implementation task MUST begin with failing tests covering the required
behavior, including role, policy, and query-scope cases for all three roles.
Implementation MUST follow red-green-refactor; a task is complete only when its
tests pass and no authorization test is skipped.
Rationale: authorization and data-isolation defects are high impact, so tests
are the primary compliance gate rather than manual inspection.

### V. Auditable Ticket Lifecycle
Every ticket status or assignment change MUST append an immutable ticket-history
entry recording the change, actor, and timestamp. Other auditable changes MAY be
added when required by the specification. Comments and attachments MUST be
attributed to an authenticated user. Notifications MUST be dispatched from
domain events, never directly from Filament pages.
Rationale: support work requires traceability and reproducible timelines across
Admin, Supervisor, and Agent views.

## Technology & Data Constraints
- Stack MUST be Laravel with FilamentPHP, MySQL, and Spatie Laravel Permission.
- Schema changes MUST be delivered through versioned Laravel migrations.
- CSV/Excel exports MUST reuse the authorized query scope and MUST NOT bypass
  policies; large exports MUST stream rather than buffer the full result set.
- Secrets and environment-specific configuration MUST come from `.env` and
  MUST NOT be committed.

## Development Workflow & Quality Gates
Work MUST progress through Spec Kit artifacts in order: `/speckit.specify`,
`/speckit.clarify` when needed, `/speckit.plan`, `/speckit.tasks`, then
`/speckit.implement`. Application code MUST NOT be written before a reviewed
specification, plan, and task list exist. ChatGPT supports analysis and code
review; OpenCode performs implementation; Git records every change. Each change
MUST reference a task ID, pass the automated test suite, and receive a policy
review before merge. `PROJECT-CONTEXT.md` is the runtime guidance file for scope
and role definitions.

## Governance
This constitution supersedes conflicting local practice for all Spec Kit
artifacts and implementation work. Amendments MUST be proposed through
`/speckit.constitution`, reviewed with the preceding Sync Impact Report, and
versioned semantically: MAJOR for removed or redefined principles, MINOR for new
or materially expanded guidance, PATCH for clarifications and non-semantic
fixes. Every pull request MUST verify compliance with all five principles;
complexity that deviates from them MUST be justified in the plan. The temporary
Sync Impact Report MUST be removed before the amended file is committed.

**Version**: 1.0.1 | **Ratified**: 2026-11-30 | **Last Amended**: 2026-11-30
