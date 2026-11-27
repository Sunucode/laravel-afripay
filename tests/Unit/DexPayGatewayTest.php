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

/**
 * La réponse de création, relevée sur leur bac à sable le 26 novembre 2026,
 * et non inventée d'après leur documentation.
 *
 * Deux choses qu'elle apprend et que la documentation ne dit pas : la racine
 * de `data` ne porte NI `id` NI `transaction_id`, et le bac à sable ouvre
 * d'office une tentative de paiement sous `payment_attempt`, ce qui n'arrive
 * pas en production.
 */
function dexpaySession(string $reference, string $paymentUrl = 'https://checkout.dexpay.africa/sandbox/REF'): array
{
    return [
        'status' => 201,
        'message' => 'Checkout session created successfully (Sandbox mode - Payment attempt auto-created)',
        'data' => [
            'reference' => $reference,
            'amount' => 1500,
            'currency' => 'XOF',
            'success_url' => 'https://prepa.sn/retour',
            'failure_url' => 'https://prepa.sn/erreur',
            'webhook_url' => 'https://prepa.sn/afripay/webhooks/dexpay',
            'payment_url' => $paymentUrl,
            'expires_at' => '2026-11-27T15:10:26.334Z',
            'status' => 'initiated',
            'isSandbox' => true,
            'payment_attempt' => [
                'id' => '6b084be30e6f0ae4570e2cdc',
                'transaction_id' => 'dex_tx_1',
                'operator' => 'sandbox',
                'status' => 'pending',
            ],
            'sandbox_payment_url' => $paymentUrl,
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

    // L'hôte réel de leur page de paiement, relevé le 26/11/2026.
    expect($result['redirect_url'])->toBe('https://checkout.dexpay.africa/sandbox/REF');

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
            // La référence voyage dans l'adresse de retour : DexPay n'ajoute
            // rien de son côté, et sans elle la page de retour ne sait pas
            // quelle commande vient d'être payée.
            && $body['success_url'] === 'https://prepa.sn/retour?reference=CMD-26-0001'
            && $body['failure_url'] === 'https://prepa.sn/erreur?reference=CMD-26-0001'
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
        // Pris sous payment_attempt : la racine de la réponse de création
        // n'en porte aucun.
        ->and($transaction->gateway_reference)->toBe('dex_tx_1');
});

it('remonte le refus quand la reference existe deja', function () {
    // Relevé le 26/11/2026 : un doublon de référence répond 400, et non le
    // 409 que leur référence annonce. Le message est explicite, on le laisse
    // remonter tel quel dans l'exception.
    Http::fake([DEXPAY_SESSIONS => Http::response([
        'statusCode' => 400,
        'message' => 'A checkout session with reference "CMD-26-0001" already exists',
        'error' => 'Bad Request',
    ], 400)]);

    app(PaymentManager::class)->via('dexpay')->charge([
        'amount' => 1500,
        'reference' => 'CMD-26-0001',
        'success_url' => 'https://prepa.sn/retour',
        'error_url' => 'https://prepa.sn/erreur',
    ]);
})->throws(RuntimeException::class, 'already exists');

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

    // La lecture rend la session À PLAT, sans enveloppe « data », à la
    // différence de la création. Relevé sur leur bac à sable le 26/11/2026.
    Http::fake([DEXPAY_SESSIONS.'/CMD-26-0011' => Http::response([
        'id' => '6b084be20e6f0ae4570e2cd0',
        'reference' => 'CMD-26-0011',
        'item_name' => 'Annales ASECNA',
        'amount' => 1500,
        'currency' => 'XOF',
        'status' => 'completed',
        'isSandbox' => true,
    ], 200)]);

    // Chez DexPay la session s'interroge par NOTRE référence, pas par un
    // identifiant à eux : rien n'est perdu si leur réponse de création n'a
    // pas été conservée.
    config(['afripay.trust_webhook_only' => false]);

    $regle = app(PaymentManager::class)->verifyAndProcess($transaction);

    expect($regle->status)->toBe(TransactionStatus::Completed);
});

it('encaisse la notification reelle relevee sur leur bac a sable', function () {
    Event::fake([PaymentCompleted::class]);

    Transaction::create([
        'gateway' => 'dexpay',
        'reference' => 'RECETTE-153556',
        'amount' => 1000,
        'currency' => 'XOF',
        'status' => TransactionStatus::Pending,
    ]);

    /*
     * Le corps EXACT reçu de DexPay le 26 novembre 2026 à 15h45, octet pour
     * octet, après un paiement validé sur leur page de bac à sable. Ce n'est
     * pas une reconstitution : il a été relevé dans le journal du serveur qui
     * l'a reçu.
     *
     * Il tranche trois choses que leur documentation donnait en double :
     * le corps arrive À PLAT et non sous une clé « data », le succès s'écrit
     * « completed », et la signature est bien le HMAC-SHA256 du corps brut
     * avec la clé secrète du compte. Les trois hypothèses concurrentes
     * (signature avec la clé publique, horodatage préfixé au corps, simple
     * empreinte du corps) ont été essayées et aucune ne correspond.
     */
    $corps = '{"event":"checkout.completed","reference":"RECETTE-153556","checkout_session_id":"6b0851de0e6f0ae4570e2e04","transaction_id":"6b0851df0e6f0ae4570e2e0e","status":"completed","amount":1000,"currency":"XOF","timestamp":"2026-11-26T15:45:02.419Z","payment_attempt_id":"6b0851df0e6f0ae4570e2e10","operator":"sandbox","payment_method":"mobile_money","customer":{"name":"Sandbox User","phone":"+221000000000","email":"sandbox@example.com"},"metadata":{"merchant_id":"69ef5a07c417cdf400e9f16a"}}';

    $response = test()->call('POST', '/afripay/webhooks/dexpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $corps, 'sk_test_cle_secrete'),
        'HTTP_X_WEBHOOK_EVENT' => 'checkout.completed',
        // Envoyé par DexPay mais JAMAIS signé : il ne peut servir à rien.
        'HTTP_X_WEBHOOK_TIMESTAMP' => '2026-11-26T15:45:02.420Z',
        'HTTP_USER_AGENT' => 'DexPay-Webhook/1.0',
    ], $corps);

    $response->assertOk()->assertJson(['status' => 'ok']);

    $transaction = Transaction::where('reference', 'RECETTE-153556')->first();

    expect($transaction->status)->toBe(TransactionStatus::Completed)
        ->and($transaction->gateway_reference)->toBe('6b0851df0e6f0ae4570e2e0e');

    Event::assertDispatched(PaymentCompleted::class);
});

it('accroche la reference sans ecraser une interrogation deja presente', function () {
    Http::fake([DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0012'), 201)]);

    app(PaymentManager::class)->via('dexpay')->charge([
        'amount' => 1500,
        'reference' => 'CMD-26-0012',
        'success_url' => 'https://prepa.sn/retour?langue=fr',
        'error_url' => 'https://prepa.sn/erreur',
    ]);

    Http::assertSent(function ($request) {
        $body = $request->data();

        return $body['success_url'] === 'https://prepa.sn/retour?langue=fr&reference=CMD-26-0012'
            && $body['failure_url'] === 'https://prepa.sn/erreur?reference=CMD-26-0012';
    });
});

/*
|--------------------------------------------------------------------------
| Le mode opérateur : éviter la page de DexPay
|--------------------------------------------------------------------------
|
| Leur page hébergée demande le pays, le moyen de paiement, l'opérateur et un
| numéro que la boutique a déjà. Trois ou quatre écrans avant qu'un franc ne
| bouge, et chaque écran perd des acheteurs : sur SAMABAC, 41 à 44 % des
| paiements ouverts n'ont jamais été terminés, quelle que soit la passerelle.
|
| Les formes de réponse employées ici sont celles relevées sur leur API le
| 27 novembre 2026, avec de vraies clés.
|
*/

const DEXPAY_TENTATIVE = 'api-sandbox.dexpay.africa/api/v1/checkout-sessions/*/transaction-attempt';
const DEXPAY_OPERATEURS = 'api-sandbox.dexpay.africa/api/v1/payment-providers*';

function dexpayAvecClient(string $telephone = '+221770000000'): array
{
    return [
        'amount' => 1500,
        'reference' => 'CMD-26-0100',
        'success_url' => 'https://samabac.sn/retour',
        'error_url' => 'https://samabac.sn/erreur',
        'metadata' => ['customer' => ['name' => 'Awa Ndiaye', 'phone' => $telephone, 'email' => 'awa@exemple.test']],
    ];
}

it('envoie l acheteur directement chez Wave, sans la page DexPay', function () {
    Http::fake([
        DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0100'), 201),
        DEXPAY_TENTATIVE => Http::response([
            'id' => '6b09cf29627aaf737cb50896',
            'transaction_id' => '6b09cf29627aaf737cb50890',
            'operator' => 'wave_sn',
            'status' => 'processing',
            'is_active' => true,
            'cashout_url' => 'https://pay.wave.com/c/cos-28rvyxjkr1zae?a=1500&c=XOF',
        ], 201),
    ]);

    $resultat = app(PaymentManager::class)->via('dexpay')->chargeViaOperator(dexpayAvecClient(), 'wave_sn');

    expect($resultat['mode'])->toBe('redirect')
        // L'adresse de Wave lui-même, pas celle de DexPay.
        ->and($resultat['redirect_url'])->toBe('https://pay.wave.com/c/cos-28rvyxjkr1zae?a=1500&c=XOF')
        ->and($resultat['transaction']->status)->toBe(TransactionStatus::Pending);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'transaction-attempt')) {
            return false;
        }

        $corps = $request->data();

        return $corps['operator'] === 'wave_sn'
            && $corps['payment_method'] === 'mobile_money'
            // Le pays se déduit du code opérateur, que DexPay suffixe lui-même.
            && $corps['countryISO'] === 'SN'
            && $corps['customer']['phone'] === '+221770000000';
    });
});

it('n a rien a ouvrir quand l operateur sonne le telephone', function () {
    Http::fake([
        DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0100'), 201),
        // Orange Money ne rend pas de lien : il envoie une demande sur le
        // combiné de l'acheteur, qui valide là-bas.
        DEXPAY_TENTATIVE => Http::response([
            'id' => 'att_om_1',
            'transaction_id' => 'dex_tx_om',
            'operator' => 'om_sn',
            'status' => 'pending',
            'cashout_url' => null,
        ], 201),
    ]);

    $resultat = app(PaymentManager::class)->via('dexpay')->chargeViaOperator(dexpayAvecClient(), 'om_sn');

    expect($resultat['mode'])->toBe('push')
        ->and($resultat['redirect_url'])->toBeNull();
});

it('retombe sur la page hebergee quand l operateur refuse', function () {
    Http::fake([
        DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0100'), 201),
        DEXPAY_TENTATIVE => Http::response(['statusCode' => 400, 'message' => 'Operator not available'], 400),
    ]);

    $resultat = app(PaymentManager::class)->via('dexpay')->chargeViaOperator(dexpayAvecClient(), 'wave_sn');

    // Un acheteur devant un cul-de-sac coûte plus cher qu'un acheteur avec un
    // écran de trop : on lui rend la page hébergée plutôt qu'une erreur.
    expect($resultat['mode'])->toBe('redirect')
        ->and($resultat['redirect_url'])->toBe('https://checkout.dexpay.africa/sandbox/REF');
});

it('ne tente meme pas l operateur sans numero utilisable', function () {
    Http::fake([
        DEXPAY_SESSIONS => Http::response(dexpaySession('CMD-26-0100'), 201),
        DEXPAY_TENTATIVE => Http::response([], 500),
    ]);

    // Sans indicatif, l'opérateur ne sait pas qui débiter. On ne lui invente
    // pas de pays, et la page hébergée saura le demander.
    $resultat = app(PaymentManager::class)->via('dexpay')->chargeViaOperator(dexpayAvecClient('770000000'), 'wave_sn');

    expect($resultat['mode'])->toBe('redirect')
        ->and($resultat['redirect_url'])->toBe('https://checkout.dexpay.africa/sandbox/REF');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'transaction-attempt'));
});

/*
 * Les réponses de ces trois tests sont celles relevées le 27 novembre 2026 sur
 * le compte SAMABAC, champ pour champ, espace finale de « MTN » comprise.
 */
it('lit les operateurs ouverts sur le compte, et ne les relit pas a chaque fois', function () {
    Http::fake([DEXPAY_OPERATEURS => Http::response(['data' => [
        ['provider_name' => 'Wave', 'provider_short_name' => 'wave_sn', 'provider_logo' => 'https://dexchange-s3.s3.eu-north-1.amazonaws.com/icons/wave.png', 'provider_country' => 'SN', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money', 'provider_status' => 'active', 'provider_fee' => 1.5],
        ['provider_name' => 'Orange Money', 'provider_short_name' => 'om_sn', 'provider_logo' => 'https://dexchange-s3.s3.eu-north-1.amazonaws.com/icons/om.png', 'provider_country' => 'SN', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money', 'provider_status' => 'active', 'provider_fee' => 1.5],
    ], 'hasNextPage' => false], 200)]);

    $attendu = [
        ['code' => 'wave_sn', 'name' => 'Wave', 'type' => 'mobile_money', 'currency' => 'XOF', 'logo' => 'https://dexchange-s3.s3.eu-north-1.amazonaws.com/icons/wave.png', 'fee' => 1.5],
        ['code' => 'om_sn', 'name' => 'Orange Money', 'type' => 'mobile_money', 'currency' => 'XOF', 'logo' => 'https://dexchange-s3.s3.eu-north-1.amazonaws.com/icons/om.png', 'fee' => 1.5],
    ];

    expect(app(PaymentManager::class)->via('dexpay')->operators('SN'))->toBe($attendu);

    // Un tunnel de paiement n'attend pas un appel réseau pour afficher trois
    // boutons : la liste bouge en semaines, elle est gardée une heure.
    //
    // `via()` est à usage unique, le gestionnaire l'oublie après chaque
    // opération : il faut le redemander. Sans cela ce test passait sans rien
    // prouver, le second appel retombant sur la passerelle par défaut, qui ne
    // sait rien des opérateurs et rend une liste vide sans appeler personne.
    expect(app(PaymentManager::class)->via('dexpay')->operators('SN'))->toBe($attendu);

    Http::assertSentCount(1);
});

it('rend la devise de l operateur, qui n est pas toujours celle de la boutique', function () {
    Http::fake([DEXPAY_OPERATEURS => Http::response(['data' => [
        ['provider_name' => 'Orange Money', 'provider_short_name' => 'om_gn', 'provider_logo' => 'https://dexchange-s3.s3.eu-north-1.amazonaws.com/icons/om.png', 'provider_country' => 'GN', 'provider_currency' => 'GNF', 'provider_type' => 'mobile_money', 'provider_status' => 'active', 'provider_fee' => 2.5],
    ], 'hasNextPage' => false], 200)]);

    // Orange Money Guinée encaisse en franc guinéen quand SAMABAC facture en
    // XOF. Le package ne tranche pas, il le dit : sans ce champ, la boutique
    // afficherait une tuile incapable de débiter le montant annoncé.
    expect(app(PaymentManager::class)->via('dexpay')->operators('GN'))->toBe([
        ['code' => 'om_gn', 'name' => 'Orange Money', 'type' => 'mobile_money', 'currency' => 'GNF', 'logo' => 'https://dexchange-s3.s3.eu-north-1.amazonaws.com/icons/om.png', 'fee' => 2.5],
    ]);
});

it('suit la pagination du catalogue, qui tronquait la liste a dix operateurs', function () {
    Http::fake([DEXPAY_OPERATEURS => Http::sequence()
        ->push(['data' => [
            ['provider_name' => 'Wave', 'provider_short_name' => 'wave_sn', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money'],
        ], 'hasNextPage' => true], 200)
        ->push(['data' => [
            // Leur champ porte une espace finale, et une tuile ne doit pas
            // l'afficher.
            ['provider_name' => 'MTN ', 'provider_short_name' => 'mtn_bj', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money'],
            ['provider_name' => 'Celtiis', 'provider_short_name' => 'celtiis_bj', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money'],
        ], 'hasNextPage' => false], 200),
    ]);

    // Leur catalogue rend dix lignes par page. Ne lire que la première
    // omettait les trois opérateurs béninois sans que rien ne le signale.
    $operateurs = app(PaymentManager::class)->via('dexpay')->operators('BJ');

    expect(array_column($operateurs, 'code'))->toBe(['wave_sn', 'mtn_bj', 'celtiis_bj'])
        ->and($operateurs[1]['name'])->toBe('MTN')
        // Celtiis Bénin n'a pas de logo chez eux : l'appelant doit savoir
        // afficher la tuile sans image plutôt que casser.
        ->and($operateurs[2]['logo'])->toBe('');

    Http::assertSentCount(2);
});

it('n offre aucun operateur plutot que d en inventer quand le catalogue tombe', function () {
    Http::fake([DEXPAY_OPERATEURS => Http::response([], 500)]);

    // Liste vide veut dire « je ne sais pas » : la boutique retombe alors sur
    // la page hébergée, qui marche toujours.
    expect(app(PaymentManager::class)->via('dexpay')->operators('CI'))->toBe([]);
});

it('ne garde pas en cache une liste qu il sait incomplete', function () {
    Http::fake([DEXPAY_OPERATEURS => Http::sequence()
        ->push(['data' => [
            ['provider_name' => 'Orange Money', 'provider_short_name' => 'om_ci', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money'],
        ], 'hasNextPage' => true], 200)
        ->push([], 500)
        ->push(['data' => [
            ['provider_name' => 'Orange Money', 'provider_short_name' => 'om_ci', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money'],
            ['provider_name' => 'MTN', 'provider_short_name' => 'mtn_ci', 'provider_currency' => 'XOF', 'provider_type' => 'mobile_money'],
        ], 'hasNextPage' => false], 200),
    ]);

    // La seconde page tombe : on ne rend rien, parce qu'une liste tronquée
    // gardée une heure priverait un acheteur de son opérateur en silence.
    expect(app(PaymentManager::class)->via('dexpay')->operators('CI'))->toBe([]);

    // Et comme rien n'a été mis en cache, la requête suivante réessaie.
    expect(array_column(app(PaymentManager::class)->via('dexpay')->operators('CI'), 'code'))
        ->toBe(['om_ci', 'mtn_ci']);
});
