<?php

namespace App\Services\Mail;

use Illuminate\Support\Str;
use Unico\Core\Models\Client;
use Unico\Core\Models\DocumentType;
use Unico\Core\Models\Pratica;

/**
 * Riconosce gli allegati che sono documenti di un cliente (busta paga, cedolino, certificato di stipendio, CUD, UNILAV) e li abbina
 * alla pratica (codice QT… nell'oggetto o nel nome del file) oppure al cliente (cognome e nome presenti, abbinamento univoco).
 * Nessuna chiamata AI: solo regole. Senza un abbinamento sicuro non si archivia nulla.
 */
class ClientDocumentMatcher
{
    private const CLIENT_DOC = '/busta|(^|[^a-z])bp([^a-z]|$)|cedolin|stipend|(^|[^a-z])cud([^a-z]|$)|unilav/i';

    /** @var array<int, array{cognome: string, nome: string, pratica: int, codice: string}>|null */
    private ?array $pratiche = null;

    /** @var array<int, array{cognome: string, nome: string, client: int}>|null */
    private ?array $clients = null;

    public function isClientDocument(string $fileName): bool
    {
        return (bool) preg_match(self::CLIENT_DOC, Str::ascii($fileName));
    }

    /** Tipo documento (id) dal nome del file: busta paga, cedolino pensione, certificato di stipendio; altrimenti «Da classificare». */
    public function typeIdFor(string $fileName): ?int
    {
        $n = Str::lower(Str::ascii($fileName));
        $name = match (true) {
            (bool) preg_match('/cedolin/', $n) => 'Cedolino Pensione',
            (bool) preg_match('/stipend|quota cedibile/', $n) => 'Certificato di stipendio e quota cedibile',
            (bool) preg_match('/busta|(^|[^a-z])bp([^a-z]|$)/', $n) => 'Busta paga',
            default => null,
        };

        return DocumentType::query()->when($name, fn ($q) => $q->where('name', $name), fn ($q) => $q->where('code', 'DA_CLASSIFICARE'))->value('id');
    }

    /** @return array{type: string, id: int, how: string}|null type = pratica | client */
    public function match(string ...$texts): ?array
    {
        $hay = ' '.$this->norm(implode(' ', $texts)).' ';

        if (preg_match('/\bQT\d{4,6}\b/i', implode(' ', $texts), $m) && ($p = Pratica::query()->where('codice_pratica', strtoupper($m[0]))->value('id'))) {
            return ['type' => 'pratica', 'id' => (int) $p, 'how' => 'codice '.strtoupper($m[0])];
        }

        $clients = collect($this->clients())->filter(fn ($c) => $this->has($hay, $c['cognome']) && $this->has($hay, $c['nome']))->pluck('client')->unique();

        if ($clients->count() === 1) {
            return ['type' => 'client', 'id' => (int) $clients->first(), 'how' => 'nome cliente'];
        }

        if ($clients->count() > 1) {
            return null;
        }

        $rows = collect($this->pratiche())->filter(fn ($c) => $this->has($hay, $c['cognome']) && $this->has($hay, $c['nome']));
        $people = $rows->map(fn ($c) => $c['cognome'].'|'.$c['nome'])->unique();

        if ($people->count() !== 1) {
            return null;
        }

        $latest = $rows->sortByDesc('pratica')->first();

        return ['type' => 'pratica', 'id' => $latest['pratica'], 'how' => 'nome cliente'.($rows->count() > 1 ? ' (più pratiche: la più recente)' : '')];
    }

    private function has(string $hay, string $needle): bool
    {
        return $needle !== '' && str_contains($hay, ' '.$needle.' ');
    }

    private function norm(?string $s): string
    {
        return trim(preg_replace('/[^a-z]+/', ' ', Str::lower(Str::ascii((string) $s))) ?? '');
    }

    private function pratiche(): array
    {
        return $this->pratiche ??= Pratica::query()->whereNotNull('cognome_cliente')->get(['id', 'codice_pratica', 'nome_cliente', 'cognome_cliente'])
            ->map(fn ($p) => ['cognome' => $this->norm($p->cognome_cliente), 'nome' => $this->norm($p->nome_cliente), 'pratica' => (int) $p->id, 'codice' => (string) $p->codice_pratica])
            ->filter(fn ($p) => strlen($p['cognome']) >= 3 && strlen($p['nome']) >= 3)->values()->all();
    }

    private function clients(): array
    {
        return $this->clients ??= Client::query()->where('is_person', true)->get(['id', 'first_name', 'last_name'])
            ->map(fn ($c) => ['cognome' => $this->norm($c->last_name), 'nome' => $this->norm($c->first_name), 'client' => (int) $c->id])
            ->filter(fn ($c) => strlen($c['cognome']) >= 3 && strlen($c['nome']) >= 3)->values()->all();
    }
}
