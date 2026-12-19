<?php

namespace App\Filament\Admin\Resources;

use App\Exports\CustomerDirectoryExport;
use App\Models\Customer;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contact_identity')
                    ->label('Contact Identity')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                self::exportAction('csv'),
                self::exportAction('xlsx'),
            ]);
    }

    protected static function exportAction(string $format): Action
    {
        $label = strtoupper($format);

        return Action::make("exportCustomers{$label}")
            ->label("Export {$label}")
            ->action(function (Table $table) use ($format) {
                $path = app(CustomerDirectoryExport::class)->generate($format, self::exportFilters($table));

                return redirect()->route('exports.download', ['export' => $path]);
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected static function exportFilters(Table $table): array
    {
        $filters = $table->getFiltersForm()->getState();

        return is_array($filters) ? $filters : [];
    }
}
