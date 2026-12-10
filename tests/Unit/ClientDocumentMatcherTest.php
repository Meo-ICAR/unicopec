<?php

namespace Tests\Unit;

use App\Services\Mail\ClientDocumentMatcher;
use PHPUnit\Framework\TestCase;

class ClientDocumentMatcherTest extends TestCase
{
    public function test_riconosce_i_documenti_del_cliente_dal_nome_del_file(): void
    {
        $m = new ClientDocumentMatcher;

        foreach (['BP-CECATI-OTTOBRE.pdf', 'busta-paga-novembre.pdf', 'CUD-2025.PDF', 'Certificato-stipendio-Rossi.pdf', 'cedolino pensione.pdf', 'UNILAV trasformazione.pdf'] as $f) {
            $this->assertTrue($m->isClientDocument($f), $f);
        }

        foreach (['Fattura-123.pdf', 'Documento-identita.pdf', 'bpm-schema.pdf', 'bpmn.pdf'] as $f) {
            $this->assertFalse($m->isClientDocument($f), $f);
        }
    }
}
