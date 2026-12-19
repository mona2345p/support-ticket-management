# Export Contract

**Feature**: `001-support-ticket-system`  
**Source**: [spec.md](../spec.md), [data-model.md](../data-model.md), [authorization.md](./authorization.md)

## Purpose

Define how dashboards, reports, and exports produce CSV or XLSX files without bypassing visibility rules or exposing restricted staff data.

## Inputs

- Authorized actor and current panel context.
- Resource type: tickets, the Admin-only customer directory/customer records, or report results.
- Filters, sort order, and selected columns allowed by the surface.
- Format: `CSV` or `XLSX`.

## Authorization

- Authorize export before generating the query.
- Reuse the same scoped query and filters as the corresponding list/report query.
- Do not call `withoutGlobalScope()` and do not export preloaded collections.
- Raw SQL or query-builder exports must compile the same visibility predicates as Eloquent scopes.
- Recheck authorization and scope when the generated file is downloaded.

## Role Matrix

| Export Surface | Admin | Supervisor | Agent | Customer |
|---|---|---|---|---|
| Ticket export | All tickets | Assigned departments only | Assigned tickets only | Own tickets, customer-visible fields only |
| Customer-list export (customer directory/customer records) | All customers; Admin only | Not available | Not available | Not available |
| Report export | System-wide reports | Assigned-department reports only | Assigned-ticket reports only | Not available |

Only Admin exports customer directory/customer records. Customer exports must contain only own tickets and customer-visible fields and must never include internal notes, internal-note attachment metadata, customer directory data, restricted staff fields, or another customer's data.

## Output Rules

- Use Filament's first-party `ExportAction` as the baseline export path.
- CSV and XLSX files include headers even when zero records are authorized.
- Queue or chunk large exports; do not buffer the full result set in memory.
- Store generated export files on private storage and require an authorized download.
- Free-text cells beginning with spreadsheet formula prefixes (`=`, `+`, `-`, `@`, tab, or carriage return) are sanitized before output.
- Exports contain only fields permitted by the actor's role and visibility scope.
- Export generation failures do not alter ticket or customer data.

## Test Expectations

- Admin export covers all authorized rows and is the only export of customer directory/customer records; Supervisor export excludes other departments and exposes no customer records; Agent export excludes unassigned and other-Agent tickets and includes only assigned-ticket reports; Customer export includes only own customer-visible ticket data and no report export.
- Agent and Customer panels do not expose customer-list exports; Customer has no report export; Agent report exports are limited to assigned tickets.
- Empty export contains headers and no data rows in both CSV and XLSX.
- Filtered export respects both filters and visibility boundaries.
- Large fixture export uses queued/chunked generation and stays within memory expectations.
- Generated files are private, and download authorization is rechecked for the actor, row set, and panel scope.
- Formula-prefixed cells are neutralized.
- Internal note content and restricted staff data are never included in customer-visible exports.
