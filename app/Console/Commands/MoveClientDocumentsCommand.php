<?php

namespace App\Console\Commands;

use App\Services\Mail\ClientDocumentMatcher;
use Illuminate\Console\Command;
use Unico\Core\Models\Document;

class MoveClientDocumentsCommand extends Command
{
    protected $signature = 'mail:move-client-documents {--dry-run : Mostra senza spostare}';

    protected $description = 'Sposta dalle schede dei produttori alla pratica o al cliente i documenti dei clienti (buste paga, cedolini, certificati di stipendio) arrivati per email';

    public function handle(ClientDocumentMatcher $matcher): int
    {
        $moved = $skipped = 0;

        Document::query()->where('documentable_type', 'fornitore')->where('metadata->source', 'like', 'incoming_email:%')->orderBy('id')->each(function (Document $d) use ($matcher, &$moved, &$skipped) {
            if (! $matcher->isClientDocument((string) $d->name)) {
                return;
            }

            $meta = (array) $d->metadata;
            $target = $matcher->match((string) ($meta['subject'] ?? ''), (string) $d->name);

            if ($target === null) {
                $skipped++;
                $this->warn(sprintf('#%d %s [scheda %s]: nessun abbinamento sicuro, resta dov\'è (oggetto: %s)', $d->id, $d->name, $d->documentable_id, mb_substr((string) ($meta['subject'] ?? ''), 0, 60)));

                return;
            }

            $this->line(sprintf('#%d %s → %s #%d (%s)', $d->id, $d->name, $target['type'], $target['id'], $target['how']));

            if (! $this->option('dry-run')) {
                $d->forceFill([
                    'documentable_type' => $target['type'],
                    'documentable_id' => (string) $target['id'],
                    'document_type_id' => $matcher->typeIdFor((string) $d->name) ?? $d->document_type_id,
                    'metadata' => $meta + ['forwarded_by_fornitore' => $d->documentable_id, 'match' => $target['how']],
                ])->save();
            }

            $moved++;
        });

        $this->info("Spostati {$moved}, senza abbinamento {$skipped}".($this->option('dry-run') ? ' (dry-run: nulla spostato)' : '').'.');

        return self::SUCCESS;
    }
}
