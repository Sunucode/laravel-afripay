<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use SunuCode\AfriPay\Enums\TransactionStatus;
use SunuCode\AfriPay\Events\PaymentCompleted;
use SunuCode\AfriPay\Models\Transaction;
use SunuCode\AfriPay\PaymentManager;
use SunuCode\AfriPay\Tests\TestCase;

uses(TestCase::class);

/*
 * DexPay, page hébergée.
 *
 * Ce qui est éprouvé ici n'est pas leur API, qu'on ne peut pas appeler depuis
 * un essai, mais NOTRE lecture de leur documentation. Elle se contredit sur
 * plusieurs points, et chaque contradiction se paie en argent encaissé que la
 * plateforme ignorerait :
 *
 *   - le corps du webhook, à plat dans leur guide, imbriqué sous `data` dans
 *     leur référence des événements ;
 *   - le statut du succès, « completed » ici, « success » là ;
 *   - la devise et le montant, « sans décimale » ici, « en centimes » là.
 *
 * Les deux formes sont donc acceptées, et ces essais le vérifient plutôt que
 * de parier sur celle qui arrivera vraiment.
 */

const DEXPAY_SESSIONS = 'api-sandbox.dexpay.africa/api/v1/checkout-sessions';

function dexpaySession(string $reference, string $paymentUrl = 'https://pay.dexpay.africa/checkout/abc'): array
{
    return [
        'status' => 'success',
        'message' => 'Checkout session created',
        'data' => [
            'reference' => $reference,
            'amount' => 1500,
            'currency' => 'XOF',
            'payment_url' => $paymentUrl,
            'status' => 'initiated',
            'transaction_id' => 'dex_tx_1',
        ],
    ];
}

function dexpayPending(string $reference, float $amount = 1500, string $currency = 'XOF'): Transaction
{
    return Transaction::create([
        'gateway' => 'dexpay',
        'reference' => $reference,
        'amount' => $amount,
        'currency' => $currency,
        'status' => TransactionStatus::Pending,
    ]);
}

/** Poste une notification signée comme DexPay la signe : HMAC du corps brut. */
function postDexPay(array $payload, string $secret = 'sk_test_cle_secrete', ?string $event = null)
{
    $body = json_encode($payload);

    $headers = ['CONTENT_TYPE' => 'application/json'];
    $headers['HTTP_X_WEBHOOK_SIGNATURE'] = hash_hmac('sha256', $body, $secret);

    if ($event !== null) {
        $headers['HTTP_X_WEBHOOK_EVENT'] = $event;
    }

    return test()->call('POST', '/afripay/webhooks/dexpay', [], [], [], $headers, $body);
}

it('ouvre une session avec le corps attendu par DexPay', function () {
    Http::fake([DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0001'), 201)]);

    $result = app(PaymentManager::class)->via('dexpay')->charge([
        'amount' => 1500,
        'reference' => 'CMD-26-0001',
        'description' => 'Annales ASECNA',
        'success_url' => 'https://prepa.sn/retour',
        'error_url' => 'https://prepa.sn/erreur',
    ]);

    expect($result['redirect_url'])->toBe('https://pay.dexpay.africa/checkout/abc');

    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->hasHeader('x-api-key', 'pk_test_cle_publique')
            // La clé secrète ne part JAMAIS dans un appel : elle ne sert
            // qu'à vérifier les notifications reçues.
            && ! $request->hasHeader('x-api-secret')
            && $body['reference'] === 'CMD-26-0001'
            && $body['item_name'] === 'Annales ASECNA'
            && $body['amount'] === 1500
            && $body['currency'] === 'XOF'
            && $body['success_url'] === 'https://prepa.sn/retour'
            && $body['failure_url'] === 'https://prepa.sn/erreur'
            // Déclarée session par session : sans elle, on n'est jamais
            // prévenu d'un paiement.
            && str_ends_with($body['webhook_url'], '/afripay/webhooks/dexpay');
    });
});

it('garde la transaction en attente tant que personne n a paye', function () {
    Http::fake([DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0002'), 201)]);

    $transaction = app(PaymentManager::class)->via('dexpay')->charge([
        'amount' => 1500,
        'reference' => 'CMD-26-0002',
        'success_url' => 'https://prepa.sn/retour',
        'error_url' => 'https://prepa.sn/erreur',
    ])['transaction'];

    expect($transaction->status)->toBe(TransactionStatus::Pending)
        ->and($transaction->gateway_reference)->toBe('dex_tx_1');
});

it('refuse d ouvrir un paiement sans cle publique', function () {
    config(['afripay.gateways.dexpay.api_key' => '']);

    app(PaymentManager::class)->via('dexpay')->charge([
        'amount' => 1500,
        'success_url' => 'https://prepa.sn/retour',
        'error_url' => 'https://prepa.sn/erreur',
    ]);
})->throws(RuntimeException::class, 'DEXPAY_API_KEY');

it('encaisse la notification a plat, celle du guide', function () {
    Event::fake([PaymentCompleted::class]);
    dexpayPending('CMD-26-0003');

    $response = postDexPay([
        'event' => 'checkout.completed',
        'reference' => 'CMD-26-0003',
        'transaction_id' => 'dex_tx_3',
        'status' => 'completed',
        'amount' => 1500,
        'currency' => 'XOF',
    ]);

    $response->assertOk()->assertJson(['status' => 'ok']);

    expect(Transaction::where('reference', 'CMD-26-0003')->first()->status)
        ->toBe(TransactionStatus::Completed);

    Event::assertDispatched(PaymentCompleted::class);
});

it('encaisse la notification imbriquee, celle de la reference', function () {
    Event::fake([PaymentCompleted::class]);
    dexpayPending('CMD-26-0004');

    // Même événement, autre forme : les champs sous `data`, et le succès
    // écrit « success » au lieu de « completed ».
    $response = postDexPay([
        'event' => 'checkout.completed',
        'timestamp' => '2026-11-26T10:00:00Z',
        'data' => [
            'reference' => 'CMD-26-0004',
            'transaction_id' => 'dex_tx_4',
            'status' => 'success',
            'amount' => 1500,
            'currency' => 'XOF',
        ],
    ]);

    $response->assertOk()->assertJson(['status' => 'ok']);

    expect(Transaction::where('reference', 'CMD-26-0004')->first()->status)
        ->toBe(TransactionStatus::Completed);
});

it('refuse une notification mal signee', function () {
    dexpayPending('CMD-26-0005');

    $response = postDexPay([
        'event' => 'checkout.completed',
        'reference' => 'CMD-26-0005',
        'status' => 'completed',
        'amount' => 1500,
        'currency' => 'XOF',
    ], secret: 'sk_test_mauvaise_cle');

    $response->assertStatus(403);

    // Rien n'a bougé : une notification forgée ne doit pas pouvoir déclarer
    // une commande payée.
    expect(Transaction::where('reference', 'CMD-26-0005')->first()->status)
        ->toBe(TransactionStatus::Pending);
});

it('ne regle rien deux fois quand la notification est rejouee', function () {
    Event::fake([PaymentCompleted::class]);
    dexpayPending('CMD-26-0006');

    $charge = [
        'event' => 'checkout.completed',
        'reference' => 'CMD-26-0006',
        'status' => 'completed',
        'amount' => 1500,
        'currency' => 'XOF',
    ];

    postDexPay($charge)->assertJson(['status' => 'ok']);

    // DexPay prévient lui-même qu'un doublon est possible, et sa signature ne
    // porte aucun horodatage qui permettrait de borner l'âge d'un renvoi.
    // C'est donc ici que la protection doit tenir.
    postDexPay($charge)->assertJson(['status' => 'ignored']);

    Event::assertDispatchedTimes(PaymentCompleted::class, 1);
});

it('fait echouer la transaction quand le paiement echoue', function () {
    dexpayPending('CMD-26-0007');

    postDexPay([
        'event' => 'checkout.failed',
        'reference' => 'CMD-26-0007',
        'status' => 'failed',
        'amount' => 1500,
        'currency' => 'XOF',
    ])->assertJson(['status' => 'ok']);

    expect(Transaction::where('reference', 'CMD-26-0007')->first()->status)
        ->toBe(TransactionStatus::Failed);
});

it('ignore une notification de session seulement ouverte', function () {
    dexpayPending('CMD-26-0008');

    postDexPay([
        'event' => 'checkout.initiated',
        'reference' => 'CMD-26-0008',
        'status' => 'initiated',
        'amount' => 1500,
        'currency' => 'XOF',
    ])->assertJson(['status' => 'ignored']);

    expect(Transaction::where('reference', 'CMD-26-0008')->first()->status)
        ->toBe(TransactionStatus::Pending);
});

it('ne prononce aucun remboursement tout seul', function () {
    $transaction = dexpayPending('CMD-26-0009');
    $transaction->update(['status' => TransactionStatus::Completed]);

    // Un remboursement arrive après un paiement réussi, et il engage de
    // l'argent rendu : la plateforme le signale, elle ne le décide pas.
    postDexPay([
        'event' => 'checkout.refunded',
        'reference' => 'CMD-26-0009',
        'status' => 'refunded',
        'amount' => 1500,
        'currency' => 'XOF',
    ])->assertJson(['status' => 'ignored']);

    expect(Transaction::where('reference', 'CMD-26-0009')->first()->status)
        ->toBe(TransactionStatus::Completed);
});

it('refuse d encaisser un montant qui ne correspond pas', function () {
    dexpayPending('CMD-26-0010', amount: 1500);

    // Le contrôle anti-fraude d'AbstractGateway : on attendait 1 500, la
    // notification en annonce 100.
    postDexPay([
        'event' => 'checkout.completed',
        'reference' => 'CMD-26-0010',
        'status' => 'completed',
        'amount' => 100,
        'currency' => 'XOF',
    ]);

    expect(Transaction::where('reference', 'CMD-26-0010')->first()->status)
        ->toBe(TransactionStatus::Failed);
});

it('lit le statut d une session par notre propre reference', function () {
    $transaction = dexpayPending('CMD-26-0011');

    Http::fake([DEXPAY_SESSIONS.'/CMD-26-0011' => Http::response([
        'data' => [
            'reference' => 'CMD-26-0011',
            'status' => 'completed',
            'amount' => 1500,
            'currency' => 'XOF',
        ],
    ], 200)]);

    // Chez DexPay la session s'interroge par NOTRE référence, pas par un
    // identifiant à eux : rien n'est perdu si leur réponse de création n'a
    // pas été conservée.
    config(['afripay.trust_webhook_only' => false]);

    $regle = app(PaymentManager::class)->verifyAndProcess($transaction);

    expect($regle->status)->toBe(TransactionStatus::Completed);
});
