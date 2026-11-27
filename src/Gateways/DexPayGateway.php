<?php

namespace SunuCode\AfriPay\Gateways;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use SunuCode\AfriPay\Contracts\ChargesViaOperator;
use SunuCode\AfriPay\Contracts\SettlesFromGateway;
use SunuCode\AfriPay\Enums\TransactionStatus;
use SunuCode\AfriPay\Models\Transaction;
use SunuCode\AfriPay\Support\SignatureVerifier;

/**
 * DexPay (Dexchange Pay) : Sénégal, Côte d'Ivoire, Cameroun, Bénin, Burkina,
 * Guinée, selon les opérateurs ouverts sur le compte.
 *
 * Agrégateur à page hébergée : on crée une « session de paiement », DexPay rend
 * une adresse, et le client choisit Wave, Orange Money ou sa carte chez eux.
 *
 * LE MODE « TENTATIVE » N'EST PAS COUVERT, délibérément. Il permettrait de
 * choisir l'opérateur depuis notre propre interface, mais c'est la partie de
 * leur documentation qui se contredit le plus : deux adresses différentes pour
 * le même appel (`/attempts` dans le guide, `/transaction-attempt` dans la
 * référence), et deux casses pour `payment_method` selon la page. Le couvrir
 * sans l'avoir éprouvé sur leur bac à sable reviendrait à deviner.
 *
 * DEUX CLÉS, ET ELLES NE FONT PAS LA MÊME CHOSE. La clé publique (`pk_...`)
 * part en en-tête `x-api-key` sur chaque appel. La clé secrète (`sk_...`) ne
 * part jamais : elle signe les webhooks entrants. Il n'y a pas de secret de
 * webhook séparé, donc faire tourner la clé API change du même coup la
 * signature des webhooks.
 *
 * Doc : https://docs.dexpay.africa/introduction
 */
class DexPayGateway extends AbstractGateway implements ChargesViaOperator, SettlesFromGateway
{
    public function name(): string
    {
        return 'dexpay';
    }

    /**
     * Ouvre une session de paiement et rend l'adresse de la page hébergée.
     *
     * Le montant part en entier. Leur référence annonce un format sans
     * décimale (« 1000 = 1 000 XOF ») quand leur guide parle de « centimes » :
     * pour le XOF, qui n'a pas de subdivision en usage, les deux formulations
     * désignent le même nombre. Pour une devise à centimes, il faudra trancher
     * sur leur bac à sable avant d'ouvrir cette passerelle ailleurs.
     */
    public function charge(array $params): array
    {
        $amount = (int) $params['amount'];
        $currency = $params['currency'] ?? $this->defaultCurrency();
        $reference = $params['reference'] ?? $this->generateReference('DEX');

        $body = array_filter([
            'reference' => $reference,
            'item_name' => $params['description'] ?? 'Paiement '.$reference,
            'amount' => $amount,
            'currency' => $currency,
            // La référence voyage dans l'adresse de retour, comme chez PayDunya
            // et PayTech. DEXPAY N'AJOUTE RIEN À CETTE ADRESSE : vérifié le
            // 26 novembre 2026 sur un paiement réel, l'acheteur revient sur
            // une adresse nue, sans référence ni identifiant. Sans ce repère,
            // une page de retour ne sait pas quelle commande vient d'être
            // payée, et ne peut donc ni l'afficher ni livrer quoi que ce soit.
            'success_url' => $this->avecLaReference($params['success_url'], $reference),
            'failure_url' => $this->avecLaReference($params['error_url'], $reference),
            // Déclaré session par session : DexPay n'a pas de réglage de
            // webhook côté tableau de bord pour l'encaissement. Oublier cette
            // adresse, c'est n'être jamais prévenu qu'on a été payé.
            'webhook_url' => $this->webhookUrl(),
            'metadata' => $params['metadata'] ?? null,
        ], fn ($value) => $value !== null);

        $session = $this->ouvrirLaSession($body);

        $transaction = $this->createTransaction(array_merge($params, [
            'reference' => $reference,
            'amount' => $amount,
            'currency' => $currency,
        ]));

        // Chez DexPay, c'est NOTRE référence qui ouvre leur endpoint de
        // statut, pas un identifiant à eux : la session s'interroge par
        // `/checkout-sessions/{reference}`. On ne garde donc ici que ce qu'ils
        // ajoutent de leur côté, quand ils en ajoutent.
        $transaction->update([
            'gateway_reference' => $this->identifiant($session),
            'gateway_response' => $session,
        ]);

        return [
            'redirect_url' => $session['payment_url'],
            'transaction' => $transaction,
            'session' => $session,
        ];
    }

    /**
     * Les opérateurs que ce compte peut vraiment débiter, pour un pays.
     *
     * Lus chez eux plutôt qu'écrits ici : ce qui est ouvert dépend du compte
     * marchand, et une liste en dur proposerait à l'acheteur un opérateur qui
     * le refusera. Gardés une heure en cache, parce que cette liste bouge en
     * semaines et qu'un tunnel de paiement ne doit pas attendre un appel
     * réseau pour afficher trois boutons.
     *
     * Une liste vide n'est pas une erreur : elle dit « je ne sais pas », et la
     * boutique retombe alors sur la page hébergée, qui marche toujours.
     *
     * CHAQUE OPÉRATEUR DIT SA DEVISE, et c'est le champ qui décide. Relevé le
     * 27 novembre 2026 sur le compte SAMABAC : Orange Money Guinée encaisse en
     * GNF et les deux opérateurs camerounais en XAF, quand les neuf autres
     * sont en XOF. Une boutique qui facture en XOF ne peut donc pas proposer
     * la tuile guinéenne sans savoir si la passerelle convertit. Le package
     * rend l'information et ne tranche pas : c'est à l'appelant de comparer.
     *
     * @return array<int, array{code: string, name: string, type: string, currency: string, logo: string, fee: float|null}>
     */
    public function operators(string $country = 'SN'): array
    {
        $pays = strtoupper($country);
        $cle = 'afripay.dexpay.operateurs.'.$pays;

        $enCache = Cache::get($cle);

        if (is_array($enCache)) {
            return $enCache;
        }

        $operateurs = $this->lireLeCatalogue($pays);

        // Une lecture incomplète ne va pas en cache : garder une heure une
        // liste tronquée priverait l'acheteur de son opérateur sans que rien
        // ne le signale. Faute de liste, la boutique retombe sur la page
        // hébergée et on réessaiera à la requête suivante.
        if ($operateurs !== null) {
            Cache::put($cle, $operateurs, now()->addHour());
        }

        return $operateurs ?? [];
    }

    /**
     * Le catalogue complet d'un pays, ou null si la lecture a échoué.
     *
     * LEUR CATALOGUE EST PAGINÉ, ce que leur documentation ne dit pas : dix
     * lignes par page et un drapeau `hasNextPage`. Ne lire que la première
     * page, comme on le faisait, tronque la liste dès qu'un compte ouvre plus
     * de dix opérateurs. Constaté le 27 novembre 2026 : le catalogue complet
     * en compte treize, et les trois opérateurs béninois manquaient à l'appel.
     *
     * @return array<int, array{code: string, name: string, type: string, currency: string, logo: string, fee: float|null}>|null
     */
    private function lireLeCatalogue(string $pays): ?array
    {
        $operateurs = [];

        // La borne évite une boucle sans fin si le drapeau restait vrai.
        for ($page = 1; $page <= 10; $page++) {
            try {
                $response = Http::withHeaders(['x-api-key' => $this->apiKey()])
                    ->acceptJson()
                    ->get($this->baseUrl().'/payment-providers', [
                        'filters[provider_country]' => $pays,
                        'filters[provider_status]' => 'active',
                        'page' => $page,
                    ]);
            } catch (\Throwable $e) {
                Log::warning('AfriPay DexPay: catalogue des opérateurs injoignable', [
                    'pays' => $pays,
                    'erreur' => $e->getMessage(),
                ]);

                return null;
            }

            if (! $response->successful()) {
                Log::warning('AfriPay DexPay: catalogue des opérateurs refusé', [
                    'pays' => $pays,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $corps = is_array($response->json()) ? $response->json() : [];

            foreach ($corps['data'] ?? [] as $fournisseur) {
                $code = $fournisseur['provider_short_name'] ?? null;

                if (! is_string($code) || $code === '') {
                    continue;
                }

                $operateurs[] = [
                    'code' => $code,
                    // Leur champ porte parfois une espace finale, « MTN ».
                    'name' => trim((string) ($fournisseur['provider_name'] ?? $code)),
                    'type' => (string) ($fournisseur['provider_type'] ?? 'mobile_money'),
                    'currency' => strtoupper((string) ($fournisseur['provider_currency'] ?? '')),
                    // Ils hébergent les logos : une boutique multi-pays n'a
                    // donc aucune image à aller chercher ailleurs. Vide pour
                    // Celtiis Bénin, que l'appelant doit savoir afficher sans.
                    'logo' => (string) ($fournisseur['provider_logo'] ?? ''),
                    // Commission annoncée, en pourcentage. Informative : elle
                    // n'entre dans aucun calcul ici, mais elle va de 1,5 à
                    // 2,7 % selon l'opérateur et le marchand a le droit de la
                    // voir sans ouvrir leur tableau de bord.
                    'fee' => is_numeric($fournisseur['provider_fee'] ?? null)
                        ? (float) $fournisseur['provider_fee']
                        : null,
                ];
            }

            if (! ($corps['hasNextPage'] ?? false)) {
                return $operateurs;
            }
        }

        // Dix pages lues et le drapeau en annonce encore : on préfère ne rien
        // rendre plutôt qu'une liste dont on sait qu'elle est incomplète.
        Log::warning('AfriPay DexPay: catalogue des opérateurs anormalement long', ['pays' => $pays]);

        return null;
    }

    /**
     * Ouvre un paiement sur un opérateur nommé, sans passer par leur page.
     */
    public function chargeViaOperator(array $params, string $operator): array
    {
        $ouverture = $this->charge($params);
        $transaction = $ouverture['transaction'];

        $tentative = $this->ouvrirLaTentative((string) $transaction->reference, $operator, $params);

        if ($tentative === null) {
            // Repli sur la page hébergée : un acheteur devant un cul-de-sac
            // coûte plus cher qu'un acheteur avec un écran de trop.
            return [
                'transaction' => $transaction,
                'redirect_url' => $ouverture['redirect_url'],
                'mode' => 'redirect',
            ];
        }

        $transaction->update(['gateway_response' => array_merge(
            is_array($transaction->gateway_response) ? $transaction->gateway_response : [],
            ['payment_attempt' => $tentative],
        )]);

        $lien = $tentative['cashout_url'] ?? null;
        $redirige = is_string($lien) && $lien !== '';

        return [
            'transaction' => $transaction,
            'redirect_url' => $redirige ? $lien : null,
            // Wave rend un lien à ouvrir. Orange Money ne rend rien : il a
            // envoyé une demande sur le téléphone de l'acheteur, qui valide
            // sur son combiné. Les deux se paient, mais pas sur le même écran.
            'mode' => $redirige ? 'redirect' : 'push',
        ];
    }

    /**
     * La tentative de paiement, qui désigne l'opérateur.
     *
     * Rend null dès que quelque chose manque ou cloche, et l'appelant retombe
     * alors sur la page hébergée. Relevé le 27/11/2026 sur leur API : le
     * chemin est `/transaction-attempt` et non `/attempts` comme l'écrit leur
     * guide, et l'appel n'exige aucune clé.
     *
     * @return array<string, mixed>|null
     */
    private function ouvrirLaTentative(string $reference, string $operateur, array $params): ?array
    {
        $client = $params['metadata']['customer'] ?? null;
        $telephone = is_array($client) ? ($client['phone'] ?? null) : null;

        // Sans numéro utilisable, l'opérateur ne sait pas qui débiter. La page
        // hébergée, elle, saura le demander.
        if (! is_string($telephone) || preg_match('/^\+\d{8,15}$/', $telephone) !== 1) {
            Log::info('AfriPay DexPay: pas de numéro exploitable, retour à la page hébergée', [
                'reference' => $reference,
            ]);

            return null;
        }

        try {
            $response = Http::asJson()->post(
                $this->baseUrl().'/checkout-sessions/'.rawurlencode($reference).'/transaction-attempt',
                [
                    'payment_method' => 'mobile_money',
                    'operator' => $operateur,
                    'countryISO' => $this->pays($operateur, $params),
                    'customer' => [
                        'name' => (string) ($client['name'] ?? ''),
                        'phone' => $telephone,
                        'email' => (string) ($client['email'] ?? ''),
                    ],
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('AfriPay DexPay: tentative injoignable, retour à la page hébergée', [
                'reference' => $reference,
                'erreur' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('AfriPay DexPay: tentative refusée, retour à la page hébergée', [
                'reference' => $reference,
                'operateur' => $operateur,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            return null;
        }

        $corps = $response->json();

        return is_array($corps) ? (is_array($corps['data'] ?? null) ? $corps['data'] : $corps) : null;
    }

    /**
     * Le code pays de la tentative.
     *
     * Déduit du code opérateur, que DexPay construit lui-même en suffixant le
     * pays (« wave_sn », « om_sn »). On ne devine rien : faute de suffixe
     * lisible, la valeur vient des métadonnées de l'appel, et faute des deux
     * la tentative échoue et la page hébergée reprend la main.
     */
    private function pays(string $operateur, array $params): string
    {
        $suffixe = str_contains($operateur, '_') ? substr((string) strrchr($operateur, '_'), 1) : '';

        if (preg_match('/^[a-z]{2}$/i', $suffixe) === 1) {
            return strtoupper($suffixe);
        }

        return strtoupper((string) ($params['metadata']['country'] ?? ''));
    }

    /**
     * La session de paiement chez DexPay, ou une exception.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function ouvrirLaSession(array $body): array
    {
        $response = Http::withHeaders(['x-api-key' => $this->apiKey()])
            ->asJson()
            ->post($this->baseUrl().'/checkout-sessions', $body);

        $data = is_array($response->json()) ? $response->json() : [];
        $session = is_array($data['data'] ?? null) ? $data['data'] : $data;
        $paymentUrl = $session['payment_url'] ?? null;

        if (! $response->successful() || ! is_string($paymentUrl) || $paymentUrl === '') {
            Log::error('AfriPay DexPay: ouverture du paiement refusée', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new \RuntimeException('DexPay checkout failed: '.($data['message'] ?? mb_substr($response->body(), 0, 200)));
        }

        return $session;
    }

    /**
     * Règle la transaction depuis la notification de DexPay.
     *
     * LEUR DOCUMENTATION DÉCRIT DEUX CORPS DIFFÉRENTS pour le même événement :
     * le guide des webhooks montre les champs à plat, la référence des
     * événements les montre sous une clé `data`, et le statut s'y écrit
     * « completed » dans l'un, « success » dans l'autre. Les deux formes sont
     * acceptées ici plutôt que de parier sur la bonne : se tromper
     * signifierait des paiements encaissés que la plateforme ignore.
     */
    public function handleWebhook(array $data): ?Transaction
    {
        $corps = is_array($data['data'] ?? null) ? $data['data'] : $data;

        $reference = $corps['reference'] ?? null;

        if (! is_string($reference) || $reference === '') {
            return null;
        }

        // L'événement prime sur le champ `status` quand les deux sont là :
        // c'est lui que DexPay répète dans l'en-tête `X-Webhook-Event`, donc
        // celui dont la valeur est la mieux arrêtée.
        $statut = $this->mapStatus($data['event'] ?? null, $corps['status'] ?? null);

        if ($statut === TransactionStatus::Pending) {
            return null;
        }

        // Un remboursement arrive APRÈS un paiement réussi, et `transition()`
        // ne touche qu'une transaction encore en attente : sur une transaction
        // déjà réglée il ne fera rien, et l'argent serait reparti sans que
        // personne ne le sache. Aucun remboursement n'est prononcé tout seul,
        // c'est une décision métier.
        if ($statut === TransactionStatus::Refunded) {
            Log::warning('AfriPay DexPay: remboursement annoncé, à traiter à la main', [
                'reference' => $reference,
                'montant' => $corps['amount'] ?? null,
            ]);

            return null;
        }

        return $this->transition(
            $reference,
            $statut,
            $data,
            isset($corps['amount']) ? (float) $corps['amount'] : null,
            is_string($corps['currency'] ?? null) ? $corps['currency'] : null,
            $this->identifiant($corps),
        );
    }

    /**
     * Statut lu à la demande, sans rien enregistrer.
     *
     * La session s'interroge par NOTRE référence. Leur réponse n'est pas
     * détaillée champ par champ dans la documentation : on la lit comme celle
     * de la création, sous `data` ou à plat, et le montant sert au contrôle
     * anti-fraude d'`AbstractGateway`. À confirmer sur leur bac à sable.
     */
    protected function fetchStatus(Transaction $transaction): ?array
    {
        $response = Http::withHeaders(['x-api-key' => $this->apiKey()])
            ->acceptJson()
            ->get($this->baseUrl().'/checkout-sessions/'.rawurlencode($transaction->reference));

        if (! $response->successful()) {
            return null;
        }

        $data = is_array($response->json()) ? $response->json() : [];
        $session = is_array($data['data'] ?? null) ? $data['data'] : $data;

        return [
            'status' => $this->mapStatus(null, $session['status'] ?? null),
            'amount' => isset($session['amount']) ? (float) $session['amount'] : null,
            'currency' => is_string($session['currency'] ?? null) ? $session['currency'] : null,
            'data' => $session,
        ];
    }

    /**
     * Régler depuis la page de retour, quand la configuration l'autorise.
     *
     * Le contrôle anti-fraude d'`AbstractGateway` a besoin du montant payé :
     * sans lui, un paiement pourtant réussi serait déclaré en échec. Or la
     * documentation de DexPay ne détaille pas la réponse de la lecture de
     * session, et rien ne garantit qu'elle porte le montant.
     *
     * Un succès annoncé sans montant est donc laissé au webhook, qui le porte.
     * Les échecs, eux, se règlent ici : le contrôle ne s'applique pas à eux, et
     * un acheteur qui revient sur la page d'erreur doit la voir dire vrai.
     */
    public function settle(Transaction $transaction): ?Transaction
    {
        $remote = $this->fetchStatus($transaction);

        if ($remote === null || $remote['status'] === TransactionStatus::Pending) {
            return null;
        }

        if ($remote['status'] === TransactionStatus::Completed && $remote['amount'] === null) {
            Log::info('AfriPay DexPay: statut payé sans montant, règlement laissé au webhook', [
                'reference' => $transaction->reference,
            ]);

            return null;
        }

        return $this->transition(
            $transaction->reference,
            $remote['status'],
            $remote['data'],
            $remote['amount'],
            $remote['currency'],
        );
    }

    public function verifySignature(string $signature, string $rawBody): bool
    {
        return SignatureVerifier::verifyDexPaySignature(
            $signature,
            $rawBody,
            (string) ($this->config['api_secret'] ?? ''),
        );
    }

    /**
     * Statuts DexPay, lus d'abord dans le nom de l'événement puis dans le
     * champ `status`.
     *
     * « initiated », « pending » et « processing » restent en attente : le
     * paiement n'est pas joué. Tout ce qui n'est pas reconnu reste en attente
     * aussi, parce qu'une transaction laissée en attente se rattrape par la
     * vérification à la demande, là qu'un échec prononcé à tort ne se rattrape
     * pas.
     */
    private function mapStatus(mixed $event, mixed $status): TransactionStatus
    {
        $valeur = is_string($event) && $event !== ''
            ? mb_strtolower(str_replace('checkout.', '', $event))
            : (is_string($status) ? mb_strtolower($status) : '');

        return match ($valeur) {
            'completed', 'success', 'succeeded' => TransactionStatus::Completed,
            'failed', 'cancelled', 'canceled', 'expired' => TransactionStatus::Failed,
            'refunded' => TransactionStatus::Refunded,
            default => TransactionStatus::Pending,
        };
    }

    /**
     * L'identifiant de la transaction chez eux, quand ils en donnent un. Il ne
     * sert jamais à interroger le statut, qui s'ouvre avec NOTRE référence :
     * il sert à rapprocher un paiement de leur tableau de bord le jour où il
     * faut en discuter avec leur support.
     *
     * IL EST SOUVENT ABSENT À LA CRÉATION, et c'est normal. Relevé sur leur
     * bac à sable le 26 novembre 2026 : la réponse de création ne porte ni
     * `id` ni `transaction_id` à sa racine. En bac à sable une tentative de
     * paiement est ouverte d'office et l'identifiant se trouve sous
     * `payment_attempt`, ce qui n'arrive pas en production où personne n'a
     * encore choisi d'opérateur. Le webhook, lui, le porte.
     *
     * @param  array<string, mixed>  $corps
     */
    private function identifiant(array $corps): ?string
    {
        $attempt = is_array($corps['payment_attempt'] ?? null) ? $corps['payment_attempt'] : [];

        $candidats = [
            $corps['transaction_id'] ?? null,
            $attempt['transaction_id'] ?? null,
            $corps['checkout_session_id'] ?? null,
            $corps['external_transaction_id'] ?? null,
            // L'identifiant de la session, que seule la lecture rend.
            $corps['id'] ?? null,
        ];

        foreach ($candidats as $valeur) {
            if (is_string($valeur) && $valeur !== '') {
                return $valeur;
            }
        }

        return null;
    }

    /**
     * L'adresse de retour, avec la référence du paiement accrochée.
     *
     * Une adresse qui porte déjà une interrogation garde la sienne : le
     * paramètre s'ajoute, il ne remplace pas.
     */
    private function avecLaReference(string $url, string $reference): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'reference='.rawurlencode($reference);
    }

    /**
     * La clé publique ouvre les sessions et lit les statuts. Absente, DexPay
     * répond 401 « API key is required (x-api-key header) ».
     */
    private function apiKey(): string
    {
        $key = (string) ($this->config['api_key'] ?? '');

        if ($key === '') {
            throw new \RuntimeException('DexPay: la clé publique DEXPAY_API_KEY n\'est pas configurée.');
        }

        return $key;
    }

    /**
     * L'adresse où DexPay annoncera le paiement. Elle doit être publique et en
     * HTTPS : leur documentation prévient qu'une adresse locale ne reçoit
     * rien, ce qui en développement se confond avec un paiement qui n'aboutit
     * pas.
     */
    private function webhookUrl(): string
    {
        return $this->callbackUrl(rtrim((string) config('afripay.webhook_path', '/afripay/webhooks'), '/').'/dexpay');
    }

    private function baseUrl(): string
    {
        return rtrim((string) ($this->config['base_url'] ?? 'https://api.dexpay.africa/api/v1'), '/');
    }
}
