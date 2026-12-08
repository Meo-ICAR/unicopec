<?php

namespace App\Services\Mail;

use App\Models\IncomingEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Unico\Core\Documents\Listeners\AnalyzeUploadedDocument;
use Unico\Core\Enums\DocumentStatus;
use Unico\Core\Models\Audit;
use Unico\Core\Models\Document;
use Unico\Core\Models\DocumentType;

/**
 * Risposte dei produttori a una verifica ispettiva: gli allegati vanno tra i documenti dell'audit, non su quelli del produttore.
 * Il questionario firmato sostituisce quello in bianco già sull'audit, che resta visibile come vecchia versione.
 */
class AuditReplyDocuments
{
    public const TYPE_CODE = 'VERIFICA_ISPETTIVA';

    /** Oggetto delle email di verifica (la richiesta e le risposte dei produttori). */
    private const SUBJECT = '/verific(a|he)\s+(collaborator|ispettiv)/i';

    /** Firme e loghi inseriti dai programmi di posta. */
    private const SIGNATURE_NAME = '/^image\d*\.(png|gif)$/i';

    private const SIGNATURE_MAX_BYTES = 204800;

    public function __construct(private ProducerDocuments $producers) {}

    /**
     * Le email con allegati che sembrano risposte a una verifica. Si esaminano tutte a ogni giro: il comando generale prende
     * solo le più vecchie, e le risposte recenti non verrebbero mai raggiunte. Il controllo preciso resta in store().
     *
     * @return Builder<IncomingEmail>
     */
    public function candidates(): Builder
    {
        return IncomingEmail::query()
            ->where(fn ($q) => $q->where('subject', 'like', '%verifica collaborator%')->orWhere('subject', 'like', '%verifiche ispettiv%')
                ->orWhere('subject', 'like', '%verifica ispettiv%')->orWhere('subject', 'like', '%verifiche collaborator%'))
            ->whereHas('media', fn ($q) => $q->where('collection_name', IncomingEmail::ATTACHMENTS))
            ->orderBy('received_at');
    }

    /**
     * @return Collection<int, Document>|null null se l'email non risponde a un audit aperto del suo mittente; altrimenti i documenti creati ora
     */
    public function store(IncomingEmail $email): ?Collection
    {
        if (! preg_match(self::SUBJECT, (string) $email->subject)) {
            return null;
        }

        $producer = $this->producers->producerOf($email);
        $audit = $producer === null ? null : $this->openAudit((string) $producer->getKey());

        if ($audit === null) {
            return null;
        }

        $type = DocumentType::query()->where('code', self::TYPE_CODE)->first();
        $created = new Collection;

        foreach ($email->getMedia(IncomingEmail::ATTACHMENTS) as $media) {
            if ($type === null || $this->isSignature($media) || $this->exists($audit, $media)) {
                continue;
            }

            $document = $this->copy($email, $audit, $media, $type);
            $created->push($document);

            if (preg_match('/questionario/i', (string) $media->file_name)) {
                $this->replaceBlankQuestionnaire($audit, $document);
            }
        }

        return $created;
    }

    private function openAudit(string $producerId): ?Audit
    {
        return Audit::query()->where('auditable_type', 'fornitore')->where('auditable_id', $producerId)->where('status', 'planned')->orderByDesc('id')->first();
    }

    private function isSignature(Media $media): bool
    {
        return str_starts_with((string) $media->mime_type, 'image/')
            && preg_match(self::SIGNATURE_NAME, (string) $media->file_name) === 1
            && $media->size < self::SIGNATURE_MAX_BYTES;
    }

    /** Lo stesso file (nome e dimensione) può arrivare in più email, per esempio in una risposta e nel suo inoltro. */
    private function exists(Audit $audit, Media $media): bool
    {
        return Document::withTrashed()->where('documentable_type', 'audit')->where('documentable_id', (string) $audit->getKey())->where('name', $media->file_name)->get()
            ->contains(fn (Document $document): bool => (int) $document->getFirstMedia(Document::COLLECTION)?->size === (int) $media->size);
    }

    private function copy(IncomingEmail $email, Audit $audit, Media $media, DocumentType $type): Document
    {
        $document = Document::query()->create([
            'company_id' => $email->company_id,
            'documentable_type' => 'audit',
            'documentable_id' => (string) $audit->getKey(),
            'document_type_id' => $type->getKey(),
            'name' => $media->file_name,
            'status' => DocumentStatus::UPLOADED,
            'metadata' => [
                'source' => "incoming_email:{$email->id}:media:{$media->id}",
                'incoming_email_id' => $email->id,
                'subject' => mb_substr((string) $email->subject, 0, 200),
                'received_at' => $email->received_at?->toIso8601String(),
            ],
        ]);

        AnalyzeUploadedDocument::suspendedWhile(fn () => $document->addMedia($media->getPath())->preservingOriginal()->usingFileName($media->file_name)->toMediaCollection(Document::COLLECTION));

        return $document->fresh();
    }

    /** Il questionario in bianco, anche se è stato eliminato, torna visibile come versione sostituita da quello firmato. */
    private function replaceBlankQuestionnaire(Audit $audit, Document $signed): void
    {
        $blank = Document::withTrashed()->where('documentable_type', 'audit')->where('documentable_id', (string) $audit->getKey())
            ->where('document_type_id', $signed->document_type_id)->where('name', 'like', 'Questionario%')
            ->whereNull('replaced_by_id')->whereKeyNot($signed->getKey())->orderBy('id')->first();

        if ($blank === null) {
            return;
        }

        if ($blank->trashed()) {
            $blank->restore();
        }

        $blank->refresh()->forceFill(['replaced_by_id' => $signed->getKey()])->saveQuietly();
    }
}
