<?php

namespace App\Filament\Resources\IncomingEmails\Tables;

use App\Enums\EmailCategory;
use App\Models\EmailEvent;
use App\Models\Employee;
use App\Models\IncomingEmail;
use App\Services\Mail\EmailAnomalies;
use App\Services\Mail\EmailClassifier;
use App\Services\Mail\EmailForwarder;
use App\Services\Mail\EmailHandover;
use App\Services\Protocol\PresaInCaricoProtocoller;
use App\Services\Mail\EmailPipeline;
use App\Services\Mail\EmailRouter;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class IncomingEmailsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['related', 'company', 'mailAccount', 'events']))
            ->columns([
                TextColumn::make('received_at')->label('Ricevuta')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('highlight')
                    ->label('Evidenziata')
                    ->badge()
                    ->state(fn (IncomingEmail $record) => match ($record->highlightDirection()) {'in' => 'Da Bacci', 'out' => 'A Bacci', default => null})
                    ->color(fn (?string $state) => $state === 'Da Bacci' ? 'warning' : 'info')
                    ->icon('heroicon-o-star')
                    ->placeholder('—'),
                TextColumn::make('from_email')->label('Mittente')->searchable()->limit(30)->tooltip(fn ($record) => $record->from_name),
                TextColumn::make('subject')->label('Oggetto')->searchable()->limit(55)->tooltip(fn ($record) => $record->subject)->wrap(),
                TextColumn::make('classification')
                    ->label('Classificazione')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => EmailCategory::tryFrom((string) $state)?->getLabel() ?? ($state ?: 'Da classificare'))
                    ->color(fn (?string $state) => EmailCategory::tryFrom((string) $state)?->getColor() ?? 'gray'),
                TextColumn::make('related.name')->label('Smistata a')->placeholder('—')->searchable(),
                TextColumn::make('outcome')
                    ->label('Esito')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw(EmailAnomalies::outcomeSql().' '.$direction))
                    ->badge()
                    ->state(fn (IncomingEmail $record) => $record->outcome()['label'])
                    ->color(fn (IncomingEmail $record) => $record->outcome()['color']),
                TextColumn::make('anomalies')
                    ->label('Anomalie')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy(EmailAnomalies::scope(IncomingEmail::query()->withoutGlobalScopes()->from('incoming_emails as ie')->selectRaw('count(*)')->whereColumn('ie.id', 'incoming_emails.id')), $direction))
                    ->badge()
                    ->state(fn (IncomingEmail $record) => count($record->anomalies()) ?: null)
                    ->color('danger')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->tooltip(fn (IncomingEmail $record) => implode("\n", $record->anomalies()) ?: null)
                    ->placeholder('—'),
                TextColumn::make('company.name')->label('Società')->toggleable()->visible(! Filament::hasTenancy()),
                TextColumn::make('mailAccount.email_address')->label('Casella')->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_read')->label('Letta')->boolean()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordClasses(fn (IncomingEmail $record) => $record->highlightDirection() ? 'bg-amber-50 dark:bg-amber-500/10' : null)
            ->defaultSort('received_at', 'desc')
            ->groups(self::groups())
            ->filters([
                Filter::make('oggi')->label('Ricevute oggi')->query(fn (Builder $query) => $query->whereDate('received_at', today())->where(fn ($q) => $q->whereNull('classification')->orWhere('classification', '!=', EmailCategory::ProviderNotification->value))),
                Filter::make('ultimi_7_giorni')->label('Ultimi 7 giorni')->query(fn (Builder $query) => $query->where('received_at', '>=', now()->subDays(7))->where(fn ($q) => $q->whereNull('classification')->orWhere('classification', '!=', EmailCategory::ProviderNotification->value))),
                Filter::make('inoltrate_7g')->label('Inoltrate negli ultimi 7 giorni')->query(fn (Builder $query) => $query->whereHas('events', fn ($e) => $e->where('kind', EmailEvent::FORWARDED)->whereIn('status', ['ok', 'warning'])->where('created_at', '>=', now()->subDays(7)))),
                Filter::make('bpm_7g')->label('Processo BPM avviato negli ultimi 7 giorni')->query(fn (Builder $query) => $query->whereHas('events', fn ($e) => $e->where('kind', EmailEvent::BPM_EVENT)->where('status', 'ok')->where('created_at', '>=', now()->subDays(7)))),
                Filter::make('evidenziate')->label('In entrata/uscita da '.implode(', ', IncomingEmail::highlightAddresses()))->query(fn (Builder $query) => $query->highlighted()),
                Filter::make('da_smistare')->label('Da smistare')->query(fn (Builder $query) => $query->where(fn ($q) => $q->whereNull('classification')->orWhere(fn ($q) => $q->whereIn('classification', collect(EmailCategory::cases())->filter->isRoutable()->map->value->all())->whereNull('related_id')))),
                Filter::make('con_anomalie')->label('Con anomalie')->query(fn (Builder $query) => $query->withAnomalies()),
                Filter::make('senza_referente')->label('Senza referente')->query(fn (Builder $query) => $query->whereNull('related_id')->whereNotIn('classification', [EmailCategory::ProviderNotification->value, EmailCategory::NonRilevante->value])),
                Filter::make('da_classificare')->label('Da classificare')->query(fn (Builder $query) => $query->whereNull('classification')),
                Filter::make('inoltrate')->label('Inoltrate al referente')->query(fn (Builder $query) => $query->whereHas('events', fn ($e) => $e->where('kind', EmailEvent::FORWARDED)->whereIn('status', ['ok', 'warning']))),
                Filter::make('in_attesa')->label('In attesa di presa in carico')->query(fn (Builder $query) => $query->whereNotNull('awaiting_since')->whereNull('taken_at')),
                Filter::make('processo_bpm')->label('Con processo BPM')->query(fn (Builder $query) => $query->whereHas('events', fn ($e) => $e->where('kind', EmailEvent::BPM_EVENT)->where('status', 'ok'))),
                SelectFilter::make('outcome')->label('Esito')->multiple()->options(EmailAnomalies::outcomeLabels())
                    ->query(fn (Builder $query, array $data) => filled($data['values'] ?? null) ? $query->whereRaw('('.EmailAnomalies::outcomeSql().') in ('.collect($data['values'])->map(fn ($v) => "'".str_replace("'", '', $v)."'")->implode(',').')') : $query),
                Filter::make('ricevuta')->label('Periodo di ricezione')
                    ->schema([DatePicker::make('dal')->label('Dal'), DatePicker::make('al')->label('Al')])
                    ->query(fn (Builder $query, array $data) => $query->when($data['dal'] ?? null, fn ($q, $d) => $q->whereDate('received_at', '>=', $d))->when($data['al'] ?? null, fn ($q, $d) => $q->whereDate('received_at', '<=', $d))),
                SelectFilter::make('related_id')->label('Smistata a')->searchable()
                    ->options(fn () => Employee::query()->where('company_id', app(EmailRouter::class)->orgCompanyId(Filament::getTenant()?->getKey()))->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->where('related_type', 'employee')->where('related_id', $data['value']) : $query),
                SelectFilter::make('classification')->label('Classificazione')->options(EmailCategory::options()),
                SelectFilter::make('company_id')->label('Società')->relationship('company', 'name')->visible(! Filament::hasTenancy()),
                SelectFilter::make('mail_account_id')->label('Casella')->relationship('mailAccount', 'email_address'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([DeleteBulkAction::make()]),
            ])
            ->recordActions([
                self::classifyAction(),
                self::routeAction(),
                self::forwardAction(),
                self::handoverAction(),
                self::takenAction(),
                EditAction::make()->label('Apri'),
            ]);
    }

    /** Raggruppamenti scelti dal menu «Raggruppa»: ogni gruppo si comprime con un clic sull'intestazione per nascondere i dettagli. */
    private static function groups(): array
    {
        $categoryLabel = fn (?string $state) => EmailCategory::tryFrom((string) $state)?->getLabel() ?? ($state ?: 'Da classificare');

        return [
            Group::make('from_email')->label('Mittente')->collapsible()
                ->getTitleFromRecordUsing(fn (IncomingEmail $record) => $record->from_name && $record->from_name !== $record->from_email ? "{$record->from_name} <{$record->from_email}>" : $record->from_email),
            Group::make('classification')->label('Classificazione')->collapsible()
                ->getTitleFromRecordUsing(fn (IncomingEmail $record) => $categoryLabel($record->classification)),
            Group::make('from_email')->id('mittente_classificazione')->label('Mittente e classificazione')->collapsible()
                ->getKeyFromRecordUsing(fn (IncomingEmail $record) => $record->from_email.'|'.$record->classification)
                ->getTitleFromRecordUsing(fn (IncomingEmail $record) => $record->from_email.' — '.$categoryLabel($record->classification))
                ->groupQueryUsing(fn (Builder $query) => $query->groupBy('from_email', 'classification'))
                ->orderQueryUsing(fn (Builder $query, string $direction) => $query->orderBy('from_email', $direction)->orderBy('classification', $direction))
                ->scopeQueryByKeyUsing(function (Builder $query, ?string $key) {
                    [$from, $classification] = array_pad(explode('|', (string) $key, 2), 2, '');

                    return $query->where('from_email', $from)->when(filled($classification), fn ($q) => $q->where('classification', $classification), fn ($q) => $q->whereNull('classification'));
                }),
        ];
    }

    public static function classifyAction(): Action
    {
        return Action::make('classifica')
            ->label('Classifica con AI')
            ->icon('heroicon-o-sparkles')
            ->action(function (IncomingEmail $record): void {
                try {
                    $result = app(EmailClassifier::class)->classify($record);
                } catch (\Throwable $e) {
                    EmailEvent::record($record, EmailEvent::ANOMALY, 'error', 'Classificazione non riuscita: '.mb_substr($e->getMessage(), 0, 200));
                    Notification::make()->title('Classificazione non riuscita')->body(mb_substr($e->getMessage(), 0, 200))->danger()->send();

                    return;
                }

                app(EmailPipeline::class)->classified($record, $result);
                Notification::make()->title($result->category->getLabel().' — urgenza '.$result->urgency)->body($result->summary)->success()->send();
            });
    }

    public static function routeAction(): Action
    {
        return Action::make('smista')
            ->label('Smista')
            ->icon('heroicon-o-arrows-right-left')
            ->visible(fn (IncomingEmail $record) => EmailCategory::tryFrom((string) $record->classification)?->isRoutable() === true)
            ->action(function (IncomingEmail $record): void {
                $category = EmailCategory::from($record->classification);
                $found = app(EmailRouter::class)->route($record, $category);

                if (! $found) {
                    app(EmailPipeline::class)->noReferent($record, $category);
                    Notification::make()->title('Nessun referente trovato')->warning()->send();

                    return;
                }

                app(EmailPipeline::class)->routed($record, $found);
                Notification::make()->title('Assegnata a '.$found['employee']->name)->body("Ruolo {$found['role']} ({$found['via']})")->success()->send();
            });
    }

    public static function forwardAction(): Action
    {
        return Action::make('inoltra')
            ->label('Inoltra al referente')
            ->icon('heroicon-o-paper-airplane')
            ->visible(fn (IncomingEmail $record) => $record->related_id !== null)
            ->requiresConfirmation()
            ->modalDescription('La PEC con i suoi allegati viene inviata all\'indirizzo email del referente. In simulazione non parte nessuna email vera.')
            ->action(function (IncomingEmail $record): void {
                $result = app(EmailForwarder::class)->forward($record->loadMissing('related', 'mailAccount', 'company'), 'inoltro manuale', force: true);

                Notification::make()->title($result['message'])->color(match ($result['status']) {
                    'ok' => 'success', 'warning' => 'warning', default => 'danger'
                })->send();
            });
    }

    /** Forza il referente: inoltra a una persona o a tutti quelli di un ruolo e aspetta la presa in carico. */
    public static function handoverAction(): Action
    {
        $handover = fn () => app(EmailHandover::class);

        return Action::make('inoltra_a')
            ->label('Inoltra a…')
            ->icon('heroicon-o-user-plus')
            ->modalDescription('Ogni destinatario riceve la PEC con gli allegati e un pulsante «Prendo in carico». Se scegli un gruppo, il referente diventa il primo che lo conferma.')
            ->schema(fn (IncomingEmail $record) => [
                Radio::make('mode')->label('Inoltra a')->options(['person' => 'Una persona', 'role' => 'Un gruppo (ruolo)'])->default('person')->live()->inline()->required(),
                Select::make('employee_id')->label('Persona')->searchable()->visible(fn (Get $get) => $get('mode') === 'person')->required(fn (Get $get) => $get('mode') === 'person')
                    ->options(fn () => $handover()->staff($record)->mapWithKeys(fn (Employee $e) => [$e->id => $e->name.($e->employee_roles ? ' — '.implode(', ', $e->employee_roles) : '')])->all()),
                Select::make('role')->label('Ruolo')->searchable()->visible(fn (Get $get) => $get('mode') === 'role')->required(fn (Get $get) => $get('mode') === 'role')
                    ->options(fn () => $handover()->staff($record)->flatMap(fn (Employee $e) => collect($e->employee_roles)->map(fn ($r) => mb_strtolower(trim((string) $r))))->unique()->sort()
                        ->mapWithKeys(fn ($r) => [$r => ucfirst($r).' ('.$handover()->holdersOf($record, $r)->count().')'])->all()),
                Textarea::make('note')->label('Nota per i destinatari (facoltativa)')->rows(3)->maxLength(500),
            ])
            ->action(function (IncomingEmail $record, array $data) use ($handover): void {
                $service = $handover();
                [$recipients, $target] = $data['mode'] === 'role'
                    ? [$service->holdersOf($record, $data['role']), 'ruolo '.$data['role']]
                    : [$service->staff($record)->where('id', (int) $data['employee_id']), Employee::find($data['employee_id'])?->name ?? 'persona'];

                $result = $service->send($record, $recipients, $data['note'] ?? null, $target);

                Notification::make()->title($result['message'])->color(match ($result['status']) {
                    'ok' => 'success', 'warning' => 'warning', default => 'danger'
                })->send();
            });
    }

    /** Registra a mano la presa in carico (es. la persona ha risposto fuori da UnicoPEC). */
    public static function takenAction(): Action
    {
        return Action::make('presa_in_carico')
            ->label('Segna presa in carico')
            ->icon('heroicon-o-check-circle')
            ->visible(fn (IncomingEmail $record) => $record->taken_at === null && $record->awaiting_since !== null)
            ->schema(fn (IncomingEmail $record) => [
                Select::make('employee_id')->label('Presa in carico da')->required()->searchable()->default($record->related_id)
                    ->options(fn () => app(EmailHandover::class)->staff($record)->pluck('name', 'id')->all()),
                Select::make('register_id')->label('Registro di protocollo')->searchable()
                    ->visible(fn () => app(PresaInCaricoProtocoller::class)->isInUse($record))
                    ->required(fn () => app(PresaInCaricoProtocoller::class)->isInUse($record))
                    ->options(fn () => app(PresaInCaricoProtocoller::class)->allFor($record)->mapWithKeys(fn ($r) => [$r->id => "{$r->code} · {$r->name}"])->all()),
            ])
            ->action(function (IncomingEmail $record, array $data): void {
                $result = app(EmailHandover::class)->take($record, Employee::findOrFail($data['employee_id']), 'manuale', $data['register_id'] ?? null, auth()->id());

                if ($result['error']) {
                    Notification::make()->title($result['error'])->danger()->send();

                    return;
                }

                Notification::make()->title('Presa in carico registrata'.($result['protocol'] ? ' · '.$result['protocol']->identifier : ''))->success()->send();
            });
    }
}
