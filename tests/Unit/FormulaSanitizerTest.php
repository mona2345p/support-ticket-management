<?php

use App\Enums\TicketStatus;
use App\Support\Exports\FormulaSanitizer;
use Stringable;

it('neutralizes spreadsheet formula prefixes', function (mixed $value, string $expected): void {
    expect(FormulaSanitizer::sanitize($value))->toBe($expected);
})->with([
    'equals' => ['=SUM(1+1)', "'=SUM(1+1)"],
    'plus' => ['+CMD', "'+CMD"],
    'minus' => ['-CMD', "'-CMD"],
    'at' => ['@CMD', "'@CMD"],
    'tab' => ["\t=CMD", "'\t=CMD"],
    'carriage return' => ["\r=CMD", "'\r=CMD"],
    'plain' => ['Plain value', 'Plain value'],
]);

it('converts supported values before sanitizing', function (): void {
    $stringable = new class implements Stringable
    {
        public function __toString(): string
        {
            return '@STRINGABLE';
        }
    };

    expect(FormulaSanitizer::sanitize(TicketStatus::New))->toBe(TicketStatus::New->value)
        ->and(FormulaSanitizer::sanitize(new DateTimeImmutable('2026-01-02 03:04:05')))->toBe('2026-01-02 03:04:05')
        ->and(FormulaSanitizer::sanitize($stringable))->toBe("'@STRINGABLE")
        ->and(FormulaSanitizer::sanitize(['ignored']))->toBe('');
});

it('sanitizes lists of values', function (): void {
    expect(FormulaSanitizer::sanitizeMany([1, TicketStatus::New, '=CMD', null]))->toBe([
        '1',
        TicketStatus::New->value,
        "'=CMD",
        '',
    ]);
});
