<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

final class ExportDownloadController extends Controller
{
    private const PATH_PATTERN = '/\Aexports\/(tickets|reports|customers)\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(csv|xlsx)\z/i';

    private const MAX_AGE_SECONDS = 3600;

    public function __invoke(Request $request, string $export): Response
    {
        $path = rawurldecode($export);

        if (preg_match(self::PATH_PATTERN, $path, $matches) !== 1) {
            $this->notFound();
        }

        $user = $request->user();

        if (! $user instanceof User) {
            $this->notFound();
        }

        $user = $user->fresh() ?? $user;
        $context = new AccessContext($user);
        $type = $matches[1];
        $format = $matches[2];

        if (! $this->authorizeContext($context, $type)) {
            $this->notFound();
        }

        $disk = Storage::disk('private');

        if (! $disk->exists($path)) {
            $this->notFound();
        }

        $modified = $disk->lastModified($path);

        if ($modified === false || $modified < now()->subSeconds(self::MAX_AGE_SECONDS)->getTimestamp()) {
            $this->notFound();
        }

        if (! $this->authorizeContents($disk->get($path), $context, $type, $format)) {
            $this->notFound();
        }

        return $disk->download($path, 'export.'.$format, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function authorizeContext(AccessContext $context, string $type): bool
    {
        if (! $context->isAuthenticated() || ! $context->isActive()) {
            return false;
        }

        if ($type === 'customers') {
            return $context->isAdmin();
        }

        if (! in_array($context->role(), [
            AccessContext::ROLE_ADMIN,
            AccessContext::ROLE_SUPERVISOR,
            AccessContext::ROLE_AGENT,
            AccessContext::ROLE_CUSTOMER,
        ], true)) {
            return false;
        }

        if ($type === 'reports' && $context->isCustomer()) {
            return false;
        }

        if ($context->isCustomer()) {
            return $context->isCustomerAccountActive() && $context->customerId() !== null;
        }

        if ($context->isSupervisor() && $context->departmentIds() === []) {
            return false;
        }

        return in_array($context->role(), [
            AccessContext::ROLE_ADMIN,
            AccessContext::ROLE_SUPERVISOR,
            AccessContext::ROLE_AGENT,
        ], true);
    }

    private function authorizeContents(?string $contents, AccessContext $context, string $type, string $format): bool
    {
        if ($contents === null) {
            return false;
        }

        if ($type === 'customers') {
            return true;
        }

        $ids = $format === 'csv' ? $this->csvTicketIds($contents) : $this->xlsxTicketIds($contents);

        if ($ids === null) {
            return false;
        }

        foreach ($ids as $id) {
            if (! $this->canViewTicket($context, $id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, int>|null
     */
    private function csvTicketIds(string $contents): ?array
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return null;
        }

        try {
            fwrite($handle, $contents);
            rewind($handle);

            $header = fgetcsv($handle);

            if ($header === false) {
                return null;
            }

            $header = array_map(static fn (mixed $cell): string => trim((string) $cell), $header);
            $idIndex = array_search('ID', $header, true);

            if ($idIndex === false) {
                return null;
            }

            $ids = [];

            while (($row = fgetcsv($handle)) !== false) {
                $value = trim((string) ($row[$idIndex] ?? ''));

                if ($value === '') {
                    continue;
                }

                if (! ctype_digit($value)) {
                    return null;
                }

                $ids[] = (int) $value;
            }

            return $ids;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array<int, int>|null
     */
    private function xlsxTicketIds(string $contents): ?array
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'export-download-');

        if ($tempPath === false) {
            return null;
        }

        try {
            file_put_contents($tempPath, $contents);

            $archive = new ZipArchive;

            if ($archive->open($tempPath) !== true) {
                return null;
            }

            $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
            $archive->close();

            return is_string($sheet) ? $this->ticketIdsFromSheet($sheet) : null;
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * @return array<int, int>|null
     */
    private function ticketIdsFromSheet(string $sheet): ?array
    {
        if (preg_match_all('/<row\b[^>]*>(.*?)<\/row>/s', $sheet, $matches) < 1) {
            return null;
        }

        $header = $this->xlsxRowCells($matches[1][0]);
        $idColumn = array_search('ID', $header, true);

        if ($idColumn === false) {
            return null;
        }

        $ids = [];

        for ($index = 1; $index < count($matches[1]); $index++) {
            $cells = $this->xlsxRowCells($matches[1][$index]);
            $value = trim($cells[$idColumn] ?? '');

            if ($value === '') {
                continue;
            }

            if (! ctype_digit($value)) {
                return null;
            }

            $ids[] = (int) $value;
        }

        return $ids;
    }

    /**
     * @return array<string, string>
     */
    private function xlsxRowCells(string $rowXml): array
    {
        if (preg_match_all('/<c\b([^>]*)>(.*?)<\/c>/s', $rowXml, $matches) < 1) {
            return [];
        }

        $cells = [];

        foreach ($matches[1] as $index => $attributes) {
            if (preg_match('/\br="([A-Z]+)\d+"/', $attributes, $reference) !== 1) {
                continue;
            }

            if (preg_match('/<t\b[^>]*>(.*?)<\/t>/s', $matches[2][$index], $text) !== 1) {
                continue;
            }

            $cells[$reference[1]] = trim(html_entity_decode(strip_tags($text[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $cells;
    }

    private function canViewTicket(AccessContext $context, int $id): bool
    {
        return Ticket::query()
            ->tap(fn (Builder $tickets) => $context->visibility()->constrainTickets($tickets))
            ->whereKey($id)
            ->exists();
    }

    private function notFound(): never
    {
        $response = new class(static function (): void {}, 404) extends StreamedResponse
        {

            public function getContent(): string|false
            {
                return '';
            }
        };

        abort($response);
    }
}
