# Attachment Download Contract

**Feature**: `001-support-ticket-system`  
**Source**: [spec.md](../spec.md), [data-model.md](../data-model.md), [authorization.md](./authorization.md)

## Purpose

Define the only supported way to read attachment file contents. This contract prevents clients from bypassing panel or record authorization with a guessed or captured URL.

## Endpoint Contract

- **Route purpose**: Authenticated download of an Attachment by its id.
- **Input**: Attachment id; authenticated session.
- **Lookup**: Resolve the attachment id through the same visible-ticket scope used by ticket list/detail queries and through the parent comment visibility scope when a comment id is present.
- **Authorization**: Evaluate `download` ability on the resolved attachment using [authorization.md](./authorization.md), including parent comment visibility.
- **Success response**: Private file streamed as an attachment download with original filename and non-sniffable content handling.
- **Denial response**: Neutral not-found response with no file content and no indication that the id exists.

## Upload Validation

- Maximum file size: 10 MB per file.
- Allowed formats: JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, and CSV.
- Validate extension, MIME type, and file signature; all three must agree with an allowed format.
- Reject SVG, archives, executables, empty files, signature mismatches, and any other unsafe format before creating attachment metadata or storing a file.
- Storage keys are generated, not user-supplied; files are stored on a private disk.

## Visibility Rules

- Customers may download attachments only on their own tickets and only when parent ticket/comment visibility allows it.
- Customers cannot download attachments from another customer's ticket or from an internal note.
- Authorized staff may download attachments on tickets permitted by role and assignment scope.
- Admin access remains subject to security controls.
- Customer access requires an active User and an Active CustomerAccount.

## Test Expectations

- Allowed customer downloads own-ticket attachments.
- Denied attempts include other-customer ticket ids, internal-note attachment ids, staff-panel attachment ids, guests, and tampered ids.
- Denials return no content and create no audit or notification side effects.
- Invalid uploads, including files over 10 MB, disallowed formats, SVG, archives, executables, and MIME/signature mismatches, produce no attachment metadata and no stored file.
- Direct download never exposes a public storage path or file content before authorization succeeds.
