<?php

namespace App\Filament\Customer\Resources;

use App\Actions\AddAttachment;
use App\Actions\AddTicketReply;
use App\Enums\TicketPriority;
use App\Exports\VisibleTicketsExport;
use App\Filament\Customer\Resources\TicketResource\Pages\CreateTicket as CreateTicketPage;
use App\Filament\Customer\Resources\TicketResource\Pages\ListTickets;
use App\Filament\Customer\Resources\TicketResource\Pages\ViewTicket;
use App\Filament\Customer\Resources\TicketResource\RelationManagers\ActivitiesRelationManager;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Attachments\AttachmentValidator;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('title')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Textarea::make('description')
                    ->required()
                    ->rows(5)
                    ->columnSpanFull(),
                Select::make('department_id')
                    ->label('Department')
                    ->relationship('department', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('priority')
                    ->options(self::priorityOptions())
                    ->required()
                    ->native(false),
                DatePicker::make('due_date')
                    ->required()
                    ->native(false)
                    ->minDate(now()->toDateString()),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Actions::make([
                    self::replyAction(),
                    self::attachmentAction(),
                ])->columnSpanFull(),
                TextEntry::make('title')
                    ->columnSpanFull(),
                TextEntry::make('description')
                    ->columnSpanFull(),
                TextEntry::make('department.name')
                    ->label('Department'),
                TextEntry::make('priority')
                    ->badge(),
                TextEntry::make('status')
                    ->badge(),
                TextEntry::make('assignee.name')
                    ->label('Assignee')
                    ->placeholder('Unassigned'),
                TextEntry::make('due_date')
                    ->date(),
                TextEntry::make('created_at')
                    ->dateTime(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->limit(50),
                TextColumn::make('department.name')
                    ->label('Department')
                    ->sortable(),
                TextColumn::make('priority')
                    ->badge()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('assignee.name')
                    ->label('Assignee')
                    ->placeholder('Unassigned')
                    ->sortable(),
                TextColumn::make('due_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                self::exportAction('csv'),
                self::exportAction('xlsx'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ActivitiesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'create' => CreateTicketPage::route('/create'),
            'view' => ViewTicket::route('/{record}'),
        ];
    }

    protected static function exportAction(string $format): Action
    {
        $label = strtoupper($format);

        return Action::make("exportTickets{$label}")
            ->label("Export {$label}")
            ->action(function (Table $table) use ($format) {
                $path = app(VisibleTicketsExport::class)->generate($format, self::exportFilters($table));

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

    public static function replyAction(): Action
    {
        return Action::make('reply')
            ->label('Reply')
            ->modalHeading('Reply to support')
            ->schema([
                Textarea::make('body')
                    ->label('Reply')
                    ->required()
                    ->rows(4)
                    ->columnSpanFull(),
            ])
            ->successNotificationTitle('Reply added.')
            ->action(function (Ticket $record, array $data): void {
                app(AddTicketReply::class)->execute([
                    'ticket_id' => $record->getKey(),
                    'body' => $data['body'],
                ], self::currentUser());
            });
    }

    public static function attachmentAction(): Action
    {
        return Action::make('attachment')
            ->label('Attach file')
            ->modalHeading('Attach file to ticket')
            ->schema([
                FileUpload::make('file')
                    ->label('File')
                    ->required()
                    ->storeFiles(false)
                    ->maxSize(intdiv(AttachmentValidator::MAX_SIZE_BYTES, 1024))
                    ->helperText('JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, or CSV. Maximum 10 MB.')
                    ->columnSpanFull(),
            ])
            ->successNotificationTitle('Attachment uploaded.')
            ->action(function (Ticket $record, array $data): void {
                $file = $data['file'] ?? null;

                if (! $file instanceof UploadedFile) {
                    throw new AuthorizationException('The selected file could not be uploaded.');
                }

                app(AddAttachment::class)->execute([
                    'file' => $file,
                    'ticket_id' => $record->getKey(),
                ], self::currentUser());
            });
    }

    private static function currentUser(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw new AuthorizationException('You are not authorized to perform this action.');
        }

        return $user;
    }

    /**
     * @return array<string, string>
     */
    public static function priorityOptions(): array
    {
        return collect(TicketPriority::cases())
            ->mapWithKeys(fn (TicketPriority $priority): array => [$priority->value => $priority->value])
            ->all();
    }
}
