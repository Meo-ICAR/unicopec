<?php

return [
    /*
     * Organigramma di ripiego. Le società che non hanno ancora dipendenti censiti (es. HASSISTO) usano, per smistare
     * le PEC, i ruoli e i referenti di questa società: in simulazione è RACES (company_id 1).
     */
    'org_fallback_company_id' => (int) env('PEC_ORG_FALLBACK_COMPANY_ID', 1),

    'forward' => [
        // Se l'organigramma è quello di ripiego (simulazione) gli inoltri non vanno ai referenti veri ma a questo indirizzo di prova.
        // Vuoto = l'inoltro viene solo registrato come «simulato».
        'simulation_to' => env('PEC_FORWARD_SIMULATION_TO', ''),
        // Casella (mail_accounts.id) da cui partono gli inoltri, es. pechub@races.it. Se è impostata e non può inviare, l'inoltro fallisce: mai un altro mittente.
        'from_account_id' => env('PEC_FORWARD_FROM_ACCOUNT_ID'),
    ],

    // Indirizzi da evidenziare nell'elenco delle email: quelle ricevute da loro («Da») o che li hanno tra destinatari e copia («A»).
    'highlight_addresses' => array_filter(array_map('trim', explode(',', (string) env('PEC_HIGHLIGHT_ADDRESSES', 'paolo.bacci@tin.it')))),

    // Fuso orario che decide l'anno del protocollo (la numerazione riparte a Capodanno italiano, non UTC).
    'protocol_timezone' => env('PEC_PROTOCOL_TIMEZONE', 'Europe/Rome'),

    'archive' => [
        // Servizio di archiviazione a norma: per ora esiste solo `fake`, che non invia nulla.
        'driver' => env('PEC_ARCHIVE_DRIVER', 'fake'),
        // Giorni di attesa della presa in carico, poi si archivia con il solo protocollo di smistamento.
        'max_wait_days' => (int) env('PEC_ARCHIVE_MAX_WAIT_DAYS', 7),
    ],

    // Destinatario delle richieste che l'assistente AI non risolve (l'utente è in copia).
    'support_email' => env('PEC_SUPPORT_EMAIL', 'info@hassisto.com'),

    // Catalogo chiuso delle richieste che l'AI riconosce in un'email (mail:intent). Il codice è anche il `richiesta` dell'evento email.richiesta per UnicoBPM.
    'intents' => [
        'rettifica_iban' => 'Il mittente comunica un IBAN nuovo o cambiato per ricevere i pagamenti (compensi, rimborsi).',
        'rettifica_proforma' => 'Il mittente segnala un errore in un proforma e ne chiede la modifica (importi o pratiche mancanti, dati errati).',
        'chiarimenti_proforma' => 'Il mittente chiede informazioni su un proforma o su un pagamento (stato, importo, trattenute) senza chiedere modifiche.',
        'fattura_ricevuta' => 'Un fornitore o un agente invia una fattura o un documento contabile.',
        'candidatura_rete' => 'Una persona si candida o propone di collaborare con la rete commerciale come agente o collaboratore di mediatore creditizio (invia CV, chiede di entrare in rete, risponde a una campagna di recruiting).',
        'audit_periodico' => 'Verifiche ispettive o audit periodici (es. semestrali) sulla rete: il legale, il compliance o un organismo di controllo trasmette il testo standard da inviare a una lista di collaboratori, con questionario di verifica ispettiva e/o checklist dei documenti da allegare e raccogliere. Anche un oggetto come "Verifiche ispettive 1/5 rete" o "audit semestrale".',
        'nessuna' => 'Nessuna richiesta operativa: ringraziamenti, conferme, newsletter, risposte interne.',
    ],

    // Richieste (intents) che `mail:intent --send` comunica a UnicoBPM come evento email.richiesta. Le altre si leggono e si registrano, ma non partono:
    // ogni intento si aggiunge qui solo quando in UnicoBPM c'è il processo che lo aspetta.
    'bpm_intents' => ['audit_periodico'],

    'ai' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        // Caratteri del corpo email inviati all'AI: il resto è tagliato.
        'body_chars' => 4000,
    ],
];
