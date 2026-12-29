<?php

namespace App\Filament\Concerns;

use App\Actions\AddAttachment;
use App\Actions\AddInternalNote;
use App\Actions\AddTicketReply;
use App\Actions\AssignTicket;
use App\Actions\ChangeTicketStatus;
use App\Exceptions\TicketConcurrencyException;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\TicketPolicy;
use App\Support\Access\AccessContext;
use App\Support\Attachments\AttachmentValidator;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

trait HasStaffTicketActions
{
    protected static function staffTicketActions(): Actions
    {
        return Actions::make([
            self::replyAction(),
            self::internalNoteAction(),
            self::attachmentAction(),
            self::changeStatusAction(),
        ])->columnSpanFull();
    }

    public static function replyAction(): Action
    {
        return Action::make('reply')
            ->label('Reply')
            ->modalHeading('Reply to customer')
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
                ], self::currentStaffUser());
            });
    }

    public static function internalNoteAction(): Action
    {
        return Action::make('internal_note')
            ->label('Internal note')
            ->modalHeading('Add internal note')
            ->schema([
                Textarea::make('body')
                    ->label('Internal note')
                    ->required()
                    ->rows(4)
                    ->columnSpanFull(),
            ])
            ->successNotificationTitle('Internal note added.')
            ->action(function (Ticket $record, array $data): void {
                app(AddInternalNote::class)->execute([
                    'ticket_id' => $record->getKey(),
                    'body' => $data['body'],
                ], self::currentStaffUser());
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
                ], self::currentStaffUser());
            });
    }

    public static function changeStatusAction(): Action
    {
        return Action::make('change_status')
            ->label('Change status')
            ->modalHeading('Change ticket status')
            ->schema([
                Hidden::make('expected_version')
                    ->required(),
                Select::make('status')
                    ->label('Status')
                    ->options(fn (Ticket $record): array => self::statusOptionsFor($record))
                    ->helperText(fn (Ticket $record): ?string => self::statusOptionsFor($record) === []
                        ? 'No status change is available to you for this ticket.'
                        : null)
                    ->required()
                    ->native(false),
            ])
            ->fillForm(fn (Ticket $record): array => [
                'expected_version' => (int) $record->version,
            ])
            ->successNotificationTitle('Status changed.')
            ->failureNotificationTitle('Status conflict')
            ->failureNotificationBody('This ticket changed since the form was opened. The latest ticket data has been loaded; please try again.')
            ->action(function (Action $action, Ticket $record, array $data): void {
                try {
                    $updated = app(ChangeTicketStatus::class)->execute([
                        'ticket_id' => $record->getKey(),
                        'status' => $data['status'],
                        'expected_version' => (int) $data['expected_version'],
                    ], self::currentStaffUser());
                } catch (TicketConcurrencyException) {
                    $action->failure();

                    $freshTicket = Ticket::withoutGlobalScopes()->find($record->getKey());

                    if ($freshTicket instanceof Ticket) {
                        self::refreshTicketRecord($action, $freshTicket);
                    }

                    return;
                }

                self::refreshTicketRecord($action, $updated);
            });
    }

    public static function assignTicketAction(): Action
    {
        return Action::make('assign_ticket')
            ->label('Assign')
            ->modalHeading('Assign ticket')
            ->visible(function (Ticket $record): bool {
                $user = self::currentStaffUser();
                $context = new AccessContext($user);

                return (new TicketPolicy($context))->assign($user, $record);
            })
            ->schema([
                Hidden::make('expected_version')
                    ->required(),
                Select::make('assignee_user_id')
                    ->label('Assignee')
                    ->options(fn (Ticket $record): array => self::assignableAgentOptions($record))
                    ->searchable()
                    ->required()
                    ->native(false)
                    ->helperText('Only active Agents in this ticket department can be assigned.'),
            ])
            ->fillForm(fn (Ticket $record): array => [
                'expected_version' => (int) $record->version,
                'assignee_user_id' => $record->assignee_user_id,
            ])
            ->successNotificationTitle('Ticket assigned.')
            ->failureNotificationTitle('Assignment conflict')
            ->failureNotificationBody('This ticket changed since the form was opened. The latest ticket data has been loaded; please try again.')
            ->action(function (Action $action, Ticket $record, array $data): void {
                try {
                    $updated = app(AssignTicket::class)->execute([
                        'ticket_id' => $record->getKey(),
                        'assignee_user_id' => (int) $data['assignee_user_id'],
                        'expected_version' => (int) $data['expected_version'],
                    ], self::currentStaffUser());
                } catch (TicketConcurrencyException) {
                    $action->failure();

                    $freshTicket = Ticket::withoutGlobalScopes()->find($record->getKey());

                    if ($freshTicket instanceof Ticket) {
                        self::refreshTicketRecord($action, $freshTicket);
                    }

                    return;
                }

                self::refreshTicketRecord($action, $updated);
            });
    }

    private static function currentStaffUser(): User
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
    private static function statusOptionsFor(Ticket $ticket): array
    {
        return collect(app(ChangeTicketStatus::class)->allowedTargetStatuses(
            $ticket,
            self::currentStaffUser()
        ))
            ->mapWithKeys(static fn (string $status): array => [$status => $status])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function assignableAgentOptions(Ticket $ticket): array
    {
        $user = self::currentStaffUser();
        $context = new AccessContext($user);

        if (! (new TicketPolicy($context))->assign($user, $ticket)) {
            return [];
        }

        $query = User::query()
            ->where('active', true)
            ->role(AccessContext::ROLE_AGENT)
            ->whereHas('departments', fn ($departments) => $departments->whereKey($ticket->department_id));

        if ($context->isSupervisor()) {
            $query->whereHas('departments', fn ($departments) => $departments->whereIn('departments.id', $context->departmentIds()));
        }

        return $query
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private static function refreshTicketRecord(Action $action, Ticket $ticket): void
    {
        $livewire = $action->getLivewire();

        if (! $livewire instanceof ViewRecord) {
            return;
        }

        $previousRecord = $livewire->record;

        $livewire->record = $ticket;
        $livewire->getSchema('infolist')?->replaceRecord($previousRecord, $ticket);
    }
}
