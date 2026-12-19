<?php

namespace App\Exports;

use App\Models\Ticket;
use App\Support\Access\AccessContext;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

final class VisibleTicketsExport
{
    private const CHUNK_SIZE = 500;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function generate(string $format = 'csv', array $filters = []): string
    {
        $context = AccessContext::current();

        $this->authorize($context);

        $format = strtolower($format);

        if (! in_array($format, ['csv', 'xlsx'], true)) {
            throw new RuntimeException('Unsupported export format ['.$format.'].');
        }

        $query = $this->query($context, $filters);
        $headings = $this->headings($context);
        $path = 'exports/tickets/'.Str::uuid()->toString().'.'.$format;

        if ($format === 'csv') {
            $this->writeCsv($path, $headings, $query, $context);
        } else {
            $this->writeXlsx($path, $headings, $query, $context);
        }

        return $path;
    }

    private function authorize(AccessContext $context): void
    {
        if (
            ! $context->isAuthenticated()
            || ! $context->isActive()
            || ! in_array($context->role(), [
                AccessContext::ROLE_ADMIN,
                AccessContext::ROLE_SUPERVISOR,
                AccessContext::ROLE_AGENT,
                AccessContext::ROLE_CUSTOMER,
            ], true)
        ) {
            throw new AuthorizationException;
        }

        if ($context->isCustomer() && ! $context->isCustomerAccountActive()) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(AccessContext $context, array $filters): Builder
    {
        $query = Ticket::query()
            ->select([
                'tickets.id',
                'tickets.title',
                'tickets.description',
                'tickets.status',
                'tickets.priority',
                'tickets.department_id',
                'tickets.customer_id',
                'tickets.assignee_user_id',
                'tickets.due_date',
                'tickets.created_at',
            ])
            ->with(['department:id,name', 'customer:id,name'])
            ->tap(fn (Builder $tickets) => $context->visibility()->constrainTickets($tickets));

        $this->applyFilters($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        foreach (['status', 'priority'] as $field) {
            if (! array_key_exists($field, $filters)) {
                continue;
            }

            $value = $filters[$field];

            if ($value === null || $value === '') {
                continue;
            }

            if (is_array($value)) {
                $query->whereIn('tickets.'.$field, array_map($this->filterValue(...), $value));

                continue;
            }

            $query->where('tickets.'.$field, $this->filterValue($value));
        }

        foreach (['department_id', 'customer_id', 'assignee_user_id'] as $field) {
            if (! array_key_exists($field, $filters) || $filters[$field] === null || $filters[$field] === '') {
                continue;
            }

            $value = $filters[$field];

            if (is_array($value)) {
                $query->whereIn('tickets.'.$field, array_map(static fn (mixed $item): int => (int) $item, $value));

                continue;
            }

            $query->where('tickets.'.$field, (int) $value);
        }
    }

    private function filterValue(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    /**
     * @return array<int, string>
     */
    private function headings(AccessContext $context): array
    {
        if ($context->isCustomer()) {
            return [
                'ID',
                'Title',
                'Description',
                'Status',
                'Priority',
                'Department',
                'Due Date',
                'Created At',
            ];
        }

        return [
            'ID',
            'Title',
            'Description',
            'Status',
            'Priority',
            'Department',
            'Customer',
            'Assignee ID',
            'Due Date',
            'Created At',
        ];
    }

    /**
     * @param  array<int, string>  $headings
     */
    private function writeCsv(string $path, array $headings, Builder $query, AccessContext $context): void
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException('Unable to create CSV export stream.');
        }

        try {
            fputcsv($handle, array_map($this->sanitizeCell(...), $headings));

            $query->chunkById(self::CHUNK_SIZE, function ($tickets) use ($handle, $context): void {
                foreach ($tickets as $ticket) {
                    fputcsv($handle, array_map($this->sanitizeCell(...), $this->row($ticket, $context)));
                }
            });

            rewind($handle);

            $stream = fopen('php://temp', 'r+');

            if ($stream === false) {
                throw new RuntimeException('Unable to open CSV export stream.');
            }

            stream_copy_to_stream($handle, $stream);
            rewind($stream);
            Storage::disk('private')->writeStream($path, $stream);
            fclose($stream);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<int, string>  $headings
     */
    private function writeXlsx(string $path, array $headings, Builder $query, AccessContext $context): void
    {
        $rows = [$this->rowXml(1, $headings)];
        $rowNumber = 2;

        $query->chunkById(self::CHUNK_SIZE, function ($tickets) use (&$rows, &$rowNumber, $context): void {
            foreach ($tickets as $ticket) {
                $rows[] = $this->rowXml($rowNumber, $this->row($ticket, $context));
                $rowNumber++;
            }
        });

        $tempPath = tempnam(sys_get_temp_dir(), 'visible-tickets-');

        if ($tempPath === false) {
            throw new RuntimeException('Unable to create XLSX export file.');
        }

        try {
            $archive = new ZipArchive;

            if ($archive->open($tempPath, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create XLSX export archive.');
            }

            $archive->addFromString('[Content_Types].xml', $this->contentTypesXml());
            $archive->addFromString('_rels/.rels', $this->rootRelationshipsXml());
            $archive->addFromString('xl/workbook.xml', $this->workbookXml());
            $archive->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationshipsXml());
            $archive->addFromString('xl/worksheets/sheet1.xml', $this->worksheetXml($rows));
            $archive->close();

            $stream = fopen($tempPath, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Unable to read XLSX export file.');
            }

            Storage::disk('private')->writeStream($path, $stream);
            fclose($stream);
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $cells
     */
    private function rowXml(int $rowNumber, array $cells): string
    {
        $xml = '<row r="'.$rowNumber.'">';

        foreach ($cells as $index => $cell) {
            $reference = $this->columnName($index + 1).$rowNumber;
            $value = htmlspecialchars($this->sanitizeCell($cell), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml .= '<c r="'.$reference.'" t="inlineStr"><is><t>'.$value.'</t></is></c>';
        }

        return $xml.'</row>';
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';
    }

    private function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Tickets" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function workbookRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  array<int, string>  $rows
     */
    private function worksheetXml(array $rows): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'.implode('', $rows).'</sheetData>'
            .'</worksheet>';
    }

    /**
     * @return array<int, mixed>
     */
    private function row(mixed $ticket, AccessContext $context): array
    {
        $row = [
            $ticket->id,
            $ticket->title,
            $ticket->description,
            $ticket->status,
            $ticket->priority,
            $ticket->department?->name,
        ];

        if (! $context->isCustomer()) {
            $row[] = $ticket->customer?->name;
            $row[] = $ticket->assignee_user_id;
        }

        $row[] = $ticket->due_date;
        $row[] = $ticket->created_at;

        return $row;
    }

    private function sanitizeCell(mixed $value): string
    {
        $text = $this->cellText($value);

        return preg_match('/\A[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    private function cellText(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private function columnName(int $index): string
    {
        $name = '';

        while ($index > 0) {
            $index--;
            $name = chr(65 + $index % 26).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }
}
