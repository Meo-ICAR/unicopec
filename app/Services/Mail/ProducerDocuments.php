<?php

namespace App\Services\Mail;

use App\Models\IncomingEmail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Unico\Core\Documents\DocumentFile;
use Unico\Core\Documents\DocumentPipeline;
use Unico\Core\Documents\Listeners\AnalyzeUploadedDocument;
use Unico\Core\Enums\DocumentStatus;
use Unico\Core\Models\Document;
use Unico\Core\Models\DocumentType;
use Unico\Core\Models\Fornitore;

/**
 * Gli allegati delle email di un produttore (agente o collaboratore: `fornitori` del core) diventano suoi documenti nel core
 * (`documents`, `documentable_type = fornitore`), con il tipo documento scelto dall'AI tra quelli plausibili (fattura, nota di credito,
 * IBAN...) oppure, se non riconosciuto, «PEC / comunicazione istituzionale». Il mittente deve coincidere con email, email privata o PEC del produttore.
 * È idempotente: ogni allegato è riconosciuto da `metadata.source` e non viene copiato due volte. Le immagini piccole (firme, loghi) si scartano.
 */
class ProducerDocuments
{
    /** Codici dei tipi tra cui scegliere; l'ultimo è anche il ripiego. */
    private const TYPE_CODES = ['FATTURA_COLLABORATORE', 'NOTA_CREDITO_COLLABORATORE', 'COORDINATE_BANCARIE', 'DOCUMENTO_IDENTIFICATIVO', 'COMUNICAZIONE_PEC'];

    private const FALLBACK_CODE = 'COMUNICAZIONE_PEC';

    /** Sotto questa dimensione un'immagine è quasi sempre una firma o un logo. */
    private const MIN_IMAGE_BYTES = 40960;

    public function __construct(private DocumentPipeline $pipeline, private ClientDocumentMatcher $clientDocs) {}

    public function producerOf(IncomingEmail $email): ?Fornitore
    {
        $from = mb_strtolower(trim((string) $email->from_email));

        if ($from === '') {
            return null;
        }

        return Fornitore::query()
            ->where(fn ($q) => $q->whereRaw('lower(email) = ?', [$from])->orWhereRaw('lower(email_private) = ?', [$from])->orWhereRaw('lower(pec) = ?', [$from]))
            ->orderByDesc('is_active')->first();
    }

    /** @return Collection<int, Document> i documenti creati ora */
    public function store(IncomingEmail $email): Collection
    {
        $producer = $this->producerOf($email);
        $created = new Collection;

        if ($producer === null) {
            return $created;
        }

        $types = DocumentType::query()->whereIn('code', self::TYPE_CODES)->get();

        foreach ($email->getMedia(IncomingEmail::ATTACHMENTS) as $media) {
            if ($this->skip($media)) {
                continue;
            }

            try {
                // Buste paga, cedolini, certificati di stipendio... sono documenti dei clienti, non del produttore che li inoltra:
                // vanno alla pratica o al cliente se l'abbinamento è sicuro, altrimenti non si archiviano.
                if ($this->clientDocs->isClientDocument($media->file_name)) {
                    $target = $this->clientDocs->match((string) $email->subject, $media->file_name);

                    if ($target !== null && ! $this->exists($email, $media, $target['type'])) {
                        $created->push($this->copy($email, $producer, $media, $types, $target));
                    }

                    continue;
                }

                if (! $this->exists($email, $media, 'fornitore')) {
                    $created->push($this->copy($email, $producer, $media, $types));
                }
            } catch (\Throwable $e) {
                Log::warning('Allegato non archiviato tra i documenti del produttore', ['incoming_email_id' => $email->id, 'media_id' => $media->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $created;
    }

    /** Aggiunge alla scheda del produttore un allegato con il tipo documento deciso da chi chiama (es. documenti di audit), senza AI. */
    public function addToProducer(IncomingEmail $email, Fornitore $producer, Media $media, int $typeId, array $extraMeta = []): ?Document
    {
        if ($this->exists($email, $media, 'fornitore')) {
            return null;
        }

        $document = Document::query()->create([
            'company_id' => $email->company_id,
            'documentable_type' => 'fornitore',
            'documentable_id' => (string) $producer->getKey(),
            'name' => $media->file_name,
            'status' => DocumentStatus::UPLOADED,
            'document_type_id' => $typeId,
            'metadata' => ['source' => $this->source($email, $media), 'incoming_email_id' => $email->id, 'subject' => mb_substr((string) $email->subject, 0, 200), 'received_at' => $email->received_at?->toIso8601String()] + $extraMeta,
        ]);

        $extracted = array_filter(['extracted_text' => mb_substr((string) $media->getCustomProperty('extracted_text', ''), 0, 60000), 'extracted_method' => $media->getCustomProperty('extracted_method')]);

        AnalyzeUploadedDocument::suspendedWhile(fn () => $document->addMedia($media->getPath())->preservingOriginal()->usingFileName($media->file_name)->withCustomProperties($extracted)->toMediaCollection(Document::COLLECTION));

        return $document->fresh();
    }

    private function skip(Media $media): bool
    {
        if (! str_starts_with((string) $media->mime_type, 'image/')) {
            return false;
        }

        // Firme e loghi: immagini piccole oppure con i nomi generici che i programmi di posta danno alle immagini incorporate.
        return $media->size < self::MIN_IMAGE_BYTES
            || (bool) preg_match('/^(image|img|logo|outlook|screenshot|signature|firma|inline|cid)[-_ a-z0-9]{0,30}\.(png|jpe?g|gif|bmp|webp)$/i', (string) $media->file_name);
    }

    private function exists(IncomingEmail $email, Media $media, string $type = 'fornitore'): bool
    {
        return Document::query()->where('documentable_type', $type)->where('metadata->source', $this->source($email, $media))->exists();
    }

    private function source(IncomingEmail $email, Media $media): string
    {
        return "incoming_email:{$email->id}:media:{$media->id}";
    }

    /** @param Collection<int, DocumentType> $types */
    private function copy(IncomingEmail $email, Fornitore $producer, Media $media, Collection $types, ?array $target = null): Document
    {
        $document = Document::query()->create([
            'company_id' => $email->company_id,
            'documentable_type' => $target['type'] ?? 'fornitore',
            'documentable_id' => (string) ($target['id'] ?? $producer->getKey()),
            'name' => $media->file_name,
            'status' => DocumentStatus::PENDING,
            'metadata' => ['source' => $this->source($email, $media), 'incoming_email_id' => $email->id, 'subject' => mb_substr((string) $email->subject, 0, 200), 'received_at' => $email->received_at?->toIso8601String()]
                + ($target ? ['forwarded_by_fornitore' => $producer->getKey(), 'match' => $target['how']] : []),
            'document_type_id' => $target ? $this->clientDocs->typeIdFor($media->file_name) : null,
        ]);

        // L'analisi parte dopo, una volta sola, con i candidati scelti qui.
        // Il testo già estratto dall'allegato (con OCR) viaggia con il file: la lettura dei dati lo usa e non rimanda all'AI il PDF intero.
        $extracted = array_filter(['extracted_text' => mb_substr((string) $media->getCustomProperty('extracted_text', ''), 0, 60000), 'extracted_method' => $media->getCustomProperty('extracted_method')]);

        AnalyzeUploadedDocument::suspendedWhile(fn () => $document->addMedia($media->getPath())->preservingOriginal()->usingFileName($media->file_name)->withCustomProperties($extracted)->toMediaCollection(Document::COLLECTION));

        $document = $document->fresh();
        $fallback = $types->firstWhere('code', self::FALLBACK_CODE);

        // Documenti del cliente: tipo già deciso dal nome del file, nessuna chiamata AI.
        try {
            $result = $target ? null : $this->pipeline->run($document, ['classify' => true, 'candidates' => $types]);
            $document = $result ? $result->document->fresh('documentType') : $document;
        } catch (\Throwable $e) {
            Log::warning('Classificazione allegato non riuscita', ['document' => $document->getKey(), 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        if ($document->document_type_id === null && $fallback !== null) {
            $document->forceFill(['document_type_id' => $fallback->getKey()])->save();
        }

        if ($document->status === DocumentStatus::PENDING) {
            $document->update(['status' => DocumentStatus::UPLOADED]);
        }

        return $document->fresh('documentType');
    }
}
