
# Support Ticket Management System

## Project Overview
A Support Ticket Management System built with Laravel and FilamentPHP.

## Project Goal
Build a production-like support ticket management system as an independent training project.

## Required Technologies
- Laravel
- FilamentPHP
- MySQL
- Spatie Laravel Permission
- Git & GitHub
- Spec-Kit
- OpenCode

## Approved Technology Baseline
- PHP `^8.4` (8.4 and 8.5 supported)
- Laravel `^13.23`
- Filament `^5.4`
- Livewire `^4.4.9` (required by current Filament 5.x)
- Spatie Laravel Permission `^8.5.2`
- Pest `^5.0` with `pestphp/pest-plugin-laravel` `^5.0.1`
- MySQL 8.4

## User Roles
1. Admin
2. Supervisor
3. Agent
4. Customer

## Filament Panels
1. Admin Panel
2. Supervisor Panel
3. Agent Panel
4. Customer Panel

## Main Modules
- User Management
- Roles & Permissions
- Customer Management
- Ticket Management
- Comments & Attachments
- Ticket History
- Notifications
- Dashboard & Reports
- Export CSV / XLSX
- My Tickets Custom Page

## Architecture Decisions
- One Laravel application with four Filament Panels sharing models, actions, policies, scopes, events, and notifications.
- Spatie for Roles & Permissions.
- Laravel Policies for authorization.
- Custom Query Scoping for data isolation.
- Enums for ticket statuses and priorities.
- Business logic separated from Filament UI.
- Filament `ExportAction` for CSV/XLSX exports with queued/chunked private files and download-time authorization; Laravel Excel remains an optional fallback only if Filament cannot satisfy a later custom spreadsheet requirement.
- Optimistic ticket version checks plus transactions and row locks for assignment and status changes.
- Immutable ticket history enforced at model, UI, and database levels.
- Separate `User.active` login gate and `CustomerAccount.status` Customer Panel gate.
- Admin-only customer provisioning through the Admin Panel, with public self-registration limited to Pending accounts; one linked User and one CustomerAccount per Customer. Admin-only department management. Customer accounts are never converted to staff roles; staff access requires a separate staff User while preserving Customer records and ticket history.
- Supervisor and Agent department membership is stored through `department_user`; assignment eligibility requires an active Agent belonging to the ticket's department. Supervisors may create the first ticket for any Active customer in an assigned department using only minimum customer information.
- Only Admin exports the customer directory/customer records. Admin exports system-wide reports; Supervisor exports reports scoped to assigned departments; Agent exports reports scoped to assigned tickets; Customer exports only own tickets and customer-visible fields.
- Attachments limited to 10 MB with extension, MIME, and signature validation. Customers may attach files directly to their own tickets with or without a customer-visible reply.

## Development Workflow
- ChatGPT: Analysis, explanation, prompts, code review.
- Spec-Kit: Specifications, planning and task management.
- OpenCode: Code implementation.
- Git: Version control.

## Current Progress
- Core application implementation completed.
- Four Filament panels implemented: Admin, Supervisor, Agent, and Customer.
- Ticket management, authorization, notifications, reporting, and exports implemented.
- Automated Pest test suite and authorization tests executed successfully.
- End-to-end scenarios and export security checks verified.

## Project Status
The project is implemented and undergoing final review and repository preparation.