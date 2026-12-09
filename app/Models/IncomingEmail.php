<?php

namespace App\Models;

use App\Enums\EmailCategory;
use App\Services\Mail\EmailAnomalies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/** Email o PEC scaricata da una casella. Gli allegati stanno nella collection `email_attachments`. */
class IncomingEmail extends Model implements HasMedia
{
    use InteractsWithMedia, SoftDeletes;

    public const ATTACHMENTS = 'email_attachments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'to' => 'array',
            'cc' => 'array',
            'received_at' => 'datetime',
            'is_read' => 'boolean',
            'taken_at' => 'datetime',
            'awaiting_since' => 'datetime',
        ];
    }

    /** Ricevute e notifiche automatiche del gestore PEC (accettazione, consegna, errori): non hanno testo da analizzare e non vanno inviate all'AI. */
    public function isProviderNotification(): bool
    {
        return $this->classification === EmailCategory::ProviderNotification->value;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ATTACHMENTS);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(EmailEvent::class)->orderBy('id');
    }

    /** @return array<int, string> */
    public function anomalies(): array
    {
        return EmailAnomalies::for($this);
    }

    /** @return array{label: string, color: string} */
    /** Testo completo per l'inoltro (con la catena di risposte): body_full, altrimenti il corpo leggibile. */
    public function forwardBody(): string
    {
        return filled(trim((string) $this->body_full)) ? trim((string) $this->body_full) : $this->readableBody();
    }

    /** Corpo leggibile: il testo semplice, oppure (per le email solo HTML) il testo ricavato dall'HTML senza stili e script. */
    public function readableBody(): string
    {
        if (filled(trim((string) $this->body_text))) {
            return trim((string) $this->body_text);
        }

        $html = preg_replace('#<(style|script|head)\b.*?</\1>#is', '', (string) $this->body_html) ?? '';
        $html = preg_replace('#<br\s*/?>|</(p|div|li|tr|h[1-6]|table)>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace(['/[ \t\x{00A0}]+/u', '/ *\n */', '/\n{3,}/'], [' ', "\n", "\n\n"], $text) ?? $text;

        return trim($text);
    }

    /** @return array<int, string> indirizzi da evidenziare (config pec.highlight_addresses), in minuscolo */
    public static function highlightAddresses(): array
    {
        return array_values(array_map('mb_strtolower', (array) config('pec.highlight_addresses', [])));
    }

    /** «in» se l'email arriva da un indirizzo evidenziato, «out» se è indirizzata a uno di essi (A o copia), altrimenti null. */
    public function highlightDirection(): ?string
    {
        $addresses = self::highlightAddresses();

        if (in_array(mb_strtolower((string) $this->from_email), $addresses, true)) {
            return 'in';
        }

        $recipients = collect([...($this->to ?? []), ...($this->cc ?? [])])->pluck('email')->map(fn ($e) => mb_strtolower((string) $e));

        return $recipients->intersect($addresses)->isNotEmpty() ? 'out' : null;
    }

    public function scopeHighlighted($query, ?string $direction = null)
    {
        $addresses = self::highlightAddresses();

        return $query->where(function ($q) use ($addresses, $direction) {
            foreach ($addresses as $address) {
                if ($direction !== 'out') {
                    $q->orWhere('from_email', $address);
                }
                if ($direction !== 'in') {
                    $q->orWhere('to', 'like', '%"'.$address.'"%')->orWhere('cc', 'like', '%"'.$address.'"%');
                }
            }
            if ($addresses === []) {
                $q->whereRaw('0 = 1');
            }
        });
    }

    public function outcome(): array
    {
        return EmailAnomalies::outcome($this);
    }

    public function scopeWithAnomalies($query)
    {
        return EmailAnomalies::scope($query);
    }

    public function protocols(): HasMany
    {
        return $this->hasMany(Protocol::class)->orderBy('id');
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'taken_by_id');
    }

    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class);
    }

    /** Record a cui è stata smistata l'email (il referente: dipendente o consulente). */
    public function related(): MorphTo
    {
        return $this->morphTo();
    }
}
