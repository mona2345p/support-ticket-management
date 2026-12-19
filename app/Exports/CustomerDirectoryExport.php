<?php

namespace App\Exports;

use App\Models\Customer;
use App\Policies\CustomerPolicy;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

final class CustomerDirectoryExport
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

        $query = $this->query($filters);
        $headings = ['ID', 'Name', 'Email', 'Phone'];
        $path = 'exports/customers/'.Str::uuid()->toString().'.'.$format;

        if ($format === 'csv') {
            $this->writeCsv($path, $headings, $query);
        } else {
            $this->writeXlsx($path, $headings, $query);
        }

        return $path;
    }

    private function authorize(AccessContext $context): void
    {
        $user = $context->user;

        if ($user === null || ! (new CustomerPolicy($context))->create($user)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(array $filters): Builder
    {
        $query = Customer::query()->select(['id', 'name', 'contact_details']);

        $this->applyFilters($query, $filters);

        return $query->orderBy('id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        foreach (['name' => 'name', 'email' => 'contact_identity'] as $filterKey => $column) {
            if (! array_key_exists($filterKey, $filters) || $filters[$filterKey] === null || $filters[$filterKey] === '') {
                continue;
            }

            $value = $filters[$filterKey];

            if (is_array($value)) {
                $query->whereIn($column, array_map(static fn (mixed $item): string => (string) $item, $value));

                continue;
            }

            $query->where($column, (string) $value);
        }

        if (array_key_exists('search', $filters) && $filters['search'] !== null && $filters['search'] !== '') {
            $search = '%'.(string) $filters['search'].'%';

            $query->where(function (Builder $customers) use ($search): void {
                $customers->where('name', 'like', $search)
                    ->orWhere('contact_identity', 'like', $search);
            });
        }
    }

    /**
     * @param  array<int, string>  $headings
     */
    private function writeCsv(string $path, array $headings, Builder $query): void
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException('Unable to create CSV export stream.');
        }

        try {
            fputcsv($handle, array_map($this->sanitizeCell(...), $headings));

            $query->chunkById(self::CHUNK_SIZE, function ($customers) use ($handle): void {
                foreach ($customers as $customer) {
                    fputcsv($handle, array_map($this->sanitizeCell(...), $this->row($customer)));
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
    private function writeXlsx(string $path, array $headings, Builder $query): void
    {
        $rows = [$this->rowXml(1, $headings)];
        $rowNumber = 2;

        $query->chunkById(self::CHUNK_SIZE, function ($customers) use (&$rows, &$rowNumber): void {
            foreach ($customers as $customer) {
                $rows[] = $this->rowXml($rowNumber, $this->row($customer));
                $rowNumber++;
            }
        });

        $tempPath = tempnam(sys_get_temp_dir(), 'customer-directory-');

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
            .'<sheets><sheet name="Customers" sheetId="1" r:id="rId1"/></sheets>'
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
    private function row(Customer $customer): array
    {
        $details = $customer->contact_details;
        $details = is_array($details) ? $details : [];

        return [
            $customer->id,
            $customer->name,
            $details['email'] ?? '',
            $details['phone'] ?? '',
        ];
    }

    private function sanitizeCell(mixed $value): string
    {
        $text = $this->cellText($value);

        return preg_match('/\A[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    private function cellText(mixed $value): string
    {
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
