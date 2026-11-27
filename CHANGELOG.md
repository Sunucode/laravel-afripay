# Changelog

## 2.5.0

Le catalogue des opérateurs dit enfin sa devise, son logo et sa commission, et il n'est plus tronqué. Version mineure : les trois champs s'ajoutent à ceux rendus, rien ne disparaît.

### Ajouté

- **`currency` sur chaque opérateur**, sa devise d'encaissement, qui n'est pas toujours celle de la boutique. Relevé le 27 novembre 2026 sur un compte réel : Orange Money Guinée encaisse en **GNF** et les deux opérateurs camerounais en **XAF**, quand les neuf autres sont en XOF. Une boutique qui facture en XOF ne peut donc pas proposer la tuile guinéenne sans savoir si la passerelle convertit. Le package rend l'information et ne tranche pas : comparer les deux devises est le travail de l'appelant.
- **`logo` sur chaque opérateur**, une adresse que la passerelle héberge. Un tunnel multi-pays n'a donc aucune image à aller chercher ailleurs. Elle peut être vide, et c'est le cas de Celtiis Bénin : un appelant doit savoir afficher une tuile sans image plutôt que casser.
- **`fee`**, la commission annoncée en pourcentage, ou `null`. Informative, elle n'entre dans aucun calcul. Elle va de 1,5 % (Wave, Orange Money et Mixx au Sénégal, MTN Côte d'Ivoire) à 2,7 % (Cameroun), et le marchand a le droit de la voir sans ouvrir leur tableau de bord.

### Corrigé

- **Le catalogue était tronqué à dix opérateurs.** Leur API pagine, ce que leur documentation ne dit pas : dix lignes par page et un drapeau `hasNextPage`. On ne lisait que la première page. Sur le compte éprouvé, le catalogue complet en compte treize, et **les trois opérateurs béninois manquaient à l'appel** sans que rien ne le signale. `operators()` suit maintenant la pagination, borné à dix pages.
- **Une lecture incomplète n'est plus mise en cache.** Si une page tombe en cours de lecture, la méthode rend une liste vide au lieu d'une liste partielle, et ne garde rien : sans cela, une coupure réseau d'une seconde privait un acheteur de son opérateur pendant une heure, en silence. Un catalogue injoignable rend toujours une liste vide, jamais une erreur, et la boutique retombe sur la page hébergée.
- **L'espace finale de `provider_name` est retirée.** Leur champ rend « MTN » avec une espace, qu'une tuile ne doit pas afficher.

### Au passage

`via()` est à usage unique, le gestionnaire l'oublie après chaque opération. Le test qui vérifiait le cache du catalogue ne prouvait donc rien : son second appel retombait sur la passerelle par défaut, qui ne sait rien des opérateurs et rend une liste vide sans appeler personne. Corrigé, et le cache est maintenant réellement couvert.

## 2.4.0

Choisir l'opérateur soi-même, au lieu de la page de la passerelle. Version mineure : rien ne change pour qui n'appelle pas les nouvelles méthodes.

La page hébergée de DexPay demande le pays, le moyen de paiement, l'opérateur et un numéro que la boutique a déjà. Trois ou quatre écrans avant qu'un franc ne bouge, et chaque écran perd des acheteurs. Mesuré sur SAMABAC du 1er au 27 novembre 2026 : **56 % de conversion sur 439 paiements ouverts par PayDunya, 59 % sur 74 par Bictorys**. Quatre acheteurs sur dix ouvrent un paiement et ne le terminent pas, quelle que soit la passerelle, ce qui désigne le parcours et non le prestataire.

### Ajouté

- **Contrat `ChargesViaOperator`**, optionnel comme `SettlesFromGateway` et `ChargesOffSession`. Deux méthodes : `operators($pays)` pour ce que le compte peut vraiment débiter, et `chargeViaOperator($params, $operateur)` pour ouvrir le paiement sans la page de la passerelle.
- **`DexPayGateway` l'implémente.** Relevé le 27 novembre 2026 contre leur API : le chemin est `/checkout-sessions/{ref}/transaction-attempt` et non `/attempts` comme l'écrit leur guide, et l'appel n'exige aucune clé.
- **`PaymentManager::operators()`, `chargeViaOperator()` et `supportsOperatorChoice()`.** Une passerelle qui ne sait pas faire retombe sur `charge()`, donc une boutique peut offrir le chemin court là où il existe sans écrire deux fois son tunnel.

### Deux comportements à connaître avant de s'en servir

- **`mode` dit quoi faire.** `redirect` : ouvrir `redirect_url`, la page de l'opérateur lui-même. `push` : il n'y a rien à ouvrir, l'opérateur a sonné le téléphone de l'acheteur, et la boutique doit afficher un écran d'attente qui le dit.

  **Les deux opérateurs essayés rendent un lien**, et c'est contraire à leur documentation : Wave répond `pay.wave.com`, Orange Money répond `sugu.orange-sonatel.com`, là où leur guide annonce une demande USSD sans rien à ouvrir pour Orange Money, MTN et Moov. Relevé le 27 novembre 2026 sur un vrai compte, avec un vrai numéro, page confirmée joignable (HTTP 200). Le cas `push` reste traité parce qu'un opérateur peut encore se comporter ainsi, pas parce qu'on en a vu un le faire.

  **Une tentative vit dix minutes**, relevé sur la même sonde : un acheteur qui traîne doit pouvoir en relancer une.
- **Le repli est systématique.** Un opérateur qui refuse, un numéro que la passerelle n'accepte pas, un réseau qui tombe : tout revient en `redirect` sur la page hébergée. Un acheteur devant un cul-de-sac coûte plus cher qu'un acheteur avec un écran de trop.

Le catalogue des opérateurs est lu chez la passerelle et gardé une heure : ce qui est ouvert dépend du compte marchand, et une liste en dur proposerait un opérateur qui refusera l'acheteur. Un catalogue injoignable rend une liste vide, jamais une erreur.

## 2.3.2

DexPay : l'acheteur revenait sur une page qui ne savait pas ce qu'il avait payé.

### Corrigé

- **La référence voyage désormais dans l'adresse de retour**, comme chez PayDunya et PayTech. **DexPay n'ajoute rien à cette adresse** : vérifié le 26 novembre 2026 sur un paiement réel, l'acheteur revient sur l'adresse nue, sans référence, sans identifiant de transaction, sans statut. Leur documentation ne promet d'ailleurs aucun paramètre.

  Sans ce repère, une page de retour ne sait pas quelle commande vient d'être payée. Sur prepa.sn, cela s'est traduit par un acheteur qui avait réellement payé et qui est resté devant une page se rechargeant toutes les dix secondes, sans jamais voir son document. L'argent était encaissé, la commande réglée, le document prêt : seule l'adresse de retour ne disait pas laquelle.

## 2.3.1

DexPay éprouvée contre son API, et alignée sur ce qu'elle rend vraiment. Correctif : rien ne change pour les projets qui ne l'activent pas.

La 2.3.0 a été publiée sur la foi de la documentation seule. Cette version la confronte au réel.

### Corrigé

- **`identifiant()` lit là où l'identifiant se trouve vraiment.** La réponse de création ne porte ni `id` ni `transaction_id` à la racine de son bloc `data` : en bac à sable il vit sous `payment_attempt`, et l'identifiant de session n'apparaît qu'à la lecture. La version précédente laissait donc `gateway_reference` vide à l'ouverture d'un paiement. Sans conséquence sur l'encaissement, le webhook portant bien `transaction_id` à sa racine, mais le lien vers leur tableau de bord manquait.
- **Les fixtures des essais ne sont plus inventées.** Ce sont les réponses relevées sur leur API, y compris le corps exact d'une notification reçue après un paiement réel en bac à sable.

### Ce que la recette a établi

Clés de test, session créée, paiement validé à la main sur leur page (elle
refuse les clients automatisés), notification reçue sur un serveur public et
relevée dans son journal. Ce qui était supposé est désormais constaté :

- **La signature est bien le HMAC-SHA256 du corps brut avec la clé secrète**,
  en hexadécimal minuscule, sans préfixe. Les trois hypothèses concurrentes ont
  été essayées et aucune ne correspond : signature avec la clé publique,
  horodatage préfixé au corps, simple empreinte du corps. C'était le point le
  plus coûteux à rater, puisqu'une erreur ici refuse chaque notification en 403
  sans que rien ne le signale.
- **Le corps arrive à plat**, sans enveloppe `data`, et le succès s'écrit
  `completed`. La forme imbriquée de leur référence des événements reste
  acceptée, au cas où elle existe ailleurs.
- **La réponse de création ne porte ni `id` ni `transaction_id`** à la racine
  de son bloc `data`. En bac à sable une tentative est ouverte d'office et
  l'identifiant vit sous `payment_attempt`.
- **La lecture d'une session rend le corps à plat**, à la différence de la
  création, et elle porte le montant : le règlement depuis la page de retour
  peut donc contrôler qu'on a été payé ce qu'on attendait.
- **Une référence en double répond 400**, et non le 409 annoncé.
- **Le montant est sans décimale** : 1 000 envoyé, 1 000 XOF rendu.
- **C'est la clé qui choisit le bac à sable**, pas l'hôte (`isSandbox: true` sur
  une clé `pk_test_`).

Le corps exact reçu ce jour-là est figé dans `DexPayGatewayTest` : ce n'est pas
une reconstitution, c'est ce que leur serveur a envoyé.

## 2.3.0

DexPay, en page hébergée. Version mineure : rien ne change pour les projets qui ne l'activent pas.

**Cette passerelle n'a pas encore vu leur API.** Elle est écrite d'après la documentation de DexPay, qui se contredit sur plusieurs points décisifs, et elle est livrée désactivée. Elle ne doit pas encaisser un franc avant d'être passée sur leur bac à sable.

### Ajouté

- **Passerelle `dexpay`** (Sénégal, Côte d'Ivoire, Cameroun, Bénin, Burkina, Guinée selon ce que le compte a d'activé). Un POST ouvre une session de paiement, DexPay rend une adresse de page hébergée où le client choisit Wave, Orange Money ou sa carte. Même forme que PayTech et Bictorys : une URL à ouvrir, un webhook qui règle. Elle implémente `SettlesFromGateway`.
- **`SignatureVerifier::verifyDexPaySignature()`** : HMAC-SHA256 du corps brut, hexadécimal minuscule, comparé à temps constant.
- **Route `POST {webhook_path}/dexpay`** et sa méthode sur le contrôleur, comme les sept autres.
- **Cas `Gateway::DexPay`** dans l'enum, avec son libellé et ses pays.

### Ce que leur documentation ne tranche pas

Neuf points se contredisent d'une page à l'autre de `docs.dexpay.africa`. Chacun a été traité en acceptant les deux formes plutôt qu'en pariant sur l'une, parce que se tromper signifierait des paiements encaissés que la plateforme ignore. Les trois qui comptent :

- **Le corps du webhook.** Le guide le montre à plat, la référence des événements le montre sous une clé `data`. Les deux sont lus.
- **Le statut du succès.** « completed » dans le guide, « success » dans la référence. Les deux valent un paiement réussi.
- **Le bac à sable.** Leur page d'authentification donne un hôte dédié, leurs exemples utilisent l'hôte de production avec des clés `pk_test_`. L'adresse est donc réglable par `DEXPAY_API_URL`.

Les six autres (adresse de l'endpoint de tentative, casse de `payment_method`, unités du montant, devises acceptées, code de refus d'une référence en double, délais de renvoi) sont consignés dans les commentaires de `DexPayGateway`.

### Ce qui n'est pas couvert, et pourquoi

- **Le mode « tentative »**, qui permettrait de choisir l'opérateur depuis notre propre interface au lieu de la page hébergée. C'est la partie la plus contradictoire de leur documentation : deux adresses différentes pour le même appel. À écrire une fois le bac à sable ouvert.
- **Les remboursements.** Le webhook `checkout.refunded` est reconnu et journalisé en avertissement, mais aucun remboursement n'est prononcé tout seul : c'est une décision métier, et `transition()` ne touche de toute façon qu'une transaction encore en attente.

### Une limite à connaître

**Aucune protection contre le rejeu n'est possible sur les webhooks DexPay.** Ils envoient bien un `X-Webhook-Timestamp`, mais il ne fait pas partie de ce qui est signé : s'en servir pour borner l'âge d'une notification reviendrait à faire confiance à une valeur que n'importe qui peut réécrire. La protection tient donc ailleurs, là où elle tient déjà pour les autres passerelles : `transition()` ne fait sortir une transaction de l'attente qu'une seule fois, sous verrou. Une notification rejouée ne règle rien une deuxième fois et ne déclenche aucun second événement.

## 2.2.0

Bictorys, en page hébergée. Version mineure : rien ne change pour les projets qui ne l'activent pas.

### Ajouté

- **Passerelle `bictorys`** (Sénégal, Côte d'Ivoire, le reste de l'UEMOA selon ce que le compte a d'activé). Un POST ouvre la page de paiement Bictorys, où le client choisit Wave, Orange Money, MTN, Maxit ou la carte. Même forme que PayTech : une URL à ouvrir, un webhook qui règle. Elle implémente `SettlesFromGateway`.
- **`SignatureVerifier::verifyBictorysSignature()`**, qui accepte les deux formes documentées par Bictorys : le HMAC-SHA256 sur « {horodatage}.{corps} », et à défaut la clé statique de l'en-tête `X-Secret-Key`, comparée à temps constant. Leur horodatage est en millisecondes là où Stripe compte en secondes : lu comme des secondes, il situerait chaque message dans quelques millénaires et toute signature valide serait rejetée.
- **Route `POST {webhook_path}/bictorys`** et sa méthode sur le contrôleur, comme les six autres. `GatewayInterface` n'a pas bougé : les deux en-têtes de Bictorys sont ramenés à une seule chaîne, au format `t=...,v1=...` déjà utilisé pour Wave.
- **Cas `Gateway::Bictorys`** dans l'enum, avec son libellé et ses pays.

### Relevé sur leur sandbox, contre leur documentation

Leur guide d'intégration décrit une réponse de création qui n'est pas celle que
rend leur API. Vérifié le 18 novembre 2026 :

- La création répond **202**, pas 201, et rend `{type, link, chargeId, opToken}`.
  Ni `transactionId` ni `redirectUrl`, que leur documentation annonce. La
  passerelle lit donc `redirectUrl` puis `link`, et `transactionId` puis
  `chargeId`, pour marcher dans les deux cas.
- L'endpoint de statut s'ouvre bien avec cet identifiant de charge, mais ne rend
  que `{id, status}` : **jamais le montant**. Une page de retour ne peut donc pas
  régler un paiement réussi sans renoncer au contrôle du montant. Elle ne le
  fait pas : c'est le webhook qui règle, lui seul porte le montant.
- `/pay/v1/charges/{id}/status` répond 404 et `/pay/v1/transactions/{id}` sans
  suffixe répond 403.

### Corrigé

- **Un réglage `enabled` écrit « 1 » était lu de deux façons.** Les routes de webhook l'interprètent avec `filter_var` depuis toujours, `isEnabled()` et `enabledGateways()` le comparaient strictement à `true`. Un `AFRIPAY_WAVE_ENABLED=1` dans un `.env`, ou un `<env value="true"/>` de PHPUnit, qui vaut « 1 », enregistrait donc la route du webhook et faisait quand même échouer `charge()` en annonçant une passerelle désactivée. Les trois endroits lisent maintenant la même chose. Les valeurs déjà acceptées le restent à l'identique : seuls « 1 », « on » et « yes » cessent d'être lus comme un refus.

### Ce qui n'est pas couvert

- **L'API directe par opérateur** (`?payment_type=`). Elle rend un QR code pour Wave sur ordinateur, un message USSD à afficher, et réclame un code OTP pour Orange Money Côte d'Ivoire, là où `charge()` ne sait rendre qu'une URL. La couvrir demanderait un contrat supplémentaire, comme `ChargesOffSession` l'a été pour les prélèvements.
- **Les retraits (payouts).** Le package n'a aucune notion de retrait : leur clé privée n'a donc pas sa place dans sa configuration.
- **Le prélèvement hors session.** `canChargeOffSession('bictorys')` répond `false`, comme pour tout le Mobile Money.
- **Le remboursement automatique.** Un webhook `reversed` sur une transaction déjà réglée est journalisé en avertissement, jamais transformé en remboursement : c'est une décision métier, et `PaymentManager::refund()` reste là pour la prononcer.

### À vérifier avant de monter

- **La passerelle arrive désactivée** (`AFRIPAY_BICTORYS_ENABLED=false`). C'est voulu : un projet qui alimente son écran de paiement avec `AfriPay::enabledGateways()` afficherait sinon un bouton Bictorys sans identifiants derrière, dès le `composer update`. Rien n'apparaît tant que vous ne l'activez pas, et sans activation la route de webhook n'existe même pas.
- **Aucune migration, aucune table touchée** : `gateway` est un `string(30)`, « bictorys » y tient.
- **Les six autres passerelles sont inchangées.** Les 86 tests existants passent sans une modification.
- Trois réglages suffisent : `BICTORYS_API_KEY` (leur clé publique), `BICTORYS_WEBHOOK_SECRET` (un troisième secret, ni la publique ni la privée) et `BICTORYS_COUNTRY`. Chez Bictorys, les webhooks de test et de production se configurent séparément : les deux environnements se règlent dans leur tableau de bord, sinon la notification n'arrive jamais.
- **Le montant part en entier**, leur minimum est de 100 FCFA.

## 2.1.3

### Corrigé

- **La session d'enregistrement demande la création d'un client.** En `mode=setup` sans `customer`, la valeur par défaut `customer_creation=if_required` ne crée rien : Stripe ne la juge nécessaire que pour les abonnements et certains paiements. Or un prélèvement hors session exige `customer` autant que `payment_method`. La carte était donc autorisée par le client, puis perdue, et `confirmSavedMethod()` rendait `null` sans que rien n'explique pourquoi. La session passe désormais `customer_creation=always`.
- **Un enregistrement sans client est journalisé.** Mieux vaut ne rien garder qu'une carte inutilisable qu'on croira valide au premier prélèvement.

## 2.1.2

### Corrigé

- **Stripe comprend les PaymentIntent, pas seulement les sessions Checkout.** Un prélèvement hors session produit un PaymentIntent, qui dit `status` et `amount` là où une session dit `payment_status` et `amount_total`. Le lecteur ne connaissait que la session et rendait « en attente » pour un intent : un paiement confirmé après authentification forte n'était jamais réglé, parce que le webhook qui l'annonce était ignoré. Un intent en `requires_action` reste en attente, le client pouvant encore confirmer ; `canceled` et `requires_payment_method` le font échouer.
- **`verify()` interroge le bon endpoint.** Une référence `pi_` était cherchée sur `checkout/sessions`, qui rend 404 : la transaction restait en attente pour toujours.

## 2.1.1

### Corrigé

- **Propriétés déclarées sur le modèle Transaction.** L'analyse statique ne lit pas une migration : un projet hôte sous Larastan voyait `$transaction->status` comme une propriété inexistante et échouait sa propre analyse sur notre modèle. Docblocs seulement, aucun changement d'exécution.

## 2.1.0

Prélever une carte enregistrée, sans le client. Version mineure : rien ne change pour les projets qui n'en veulent pas.

### Ajouté

- **Contrat `ChargesOffSession`**, optionnel comme `SettlesFromGateway`, implémenté par Stripe seul. `charge()` a toujours besoin du client, puisqu'il rend une URL à ouvrir : c'est la bonne forme pour le Mobile Money, où chaque paiement s'autorise un par un. La facturation à la consommation et les abonnements ont besoin de l'inverse.
- **`startSavingMethod()`** ouvre la même page Checkout que `charge()`, en mode `setup`. Un paramètre de différence, aucun montant : rien n'est prélevé, le client autorise seulement. Le webhook, la vérification de signature et la page de retour continuent de fonctionner tels quels.
- **`confirmSavedMethod()`** lit l'autorisation terminée et garde les identifiants. La carte ne nous parvient jamais. Rend `null` tant que la session n'est pas finie, pour qu'une page de retour ouverte trop tôt n'enregistre rien ; la même carte autorisée deux fois met à jour une ligne au lieu d'en créer deux.
- **`chargeSaved()`** prélève sans le client, via un PaymentIntent `off_session` et `confirm`.
- **Table `afripay_payment_methods`**, polymorphe comme `afripay_transactions` : le moyen de paiement appartient à ce que l'application hôte facture. Aucun numéro de carte n'est stocké, seulement les deux identifiants et les quatre chiffres qu'un humain reconnaît.
- **`RequiresCustomerAuthentication`**, exception distincte. L'authentification forte s'applique même quand c'est l'entreprise qui prélève : la banque répond `authentication_required`, et ce n'est pas un refus. Traitée comme un échec ordinaire, elle ferait relancer puis suspendre un client dont la carte n'a jamais été refusée.
- **`PaymentMethod::hasExpired()`** : une date d'expiration se connaît à l'avance. Un client prévenu un mois avant change sa carte, un client prévenu par une coupure ne le fait pas.
- **`PaymentManager::canChargeOffSession()`** : demander avant de proposer un abonnement, plutôt que de le découvrir au premier prélèvement.

### À vérifier avant de monter

- **`php artisan migrate`** crée `afripay_payment_methods`. Aucune table existante n'est touchée.
- Les cinq autres passerelles sont inchangées. Une passerelle qui n'implémente pas le contrat est refusée explicitement par `PaymentManager`, et non en silence au moment du prélèvement.

## 2.0.0

Correctifs de fiabilité des paiements. Version majeure parce que `verify()` ne modifie plus la transaction : un projet en `^1.0` ne la reçoit pas sans le vouloir. Lire « À vérifier » avant de passer en `^2.0`.

### Changement incompatible

- **`verify()` est en lecture seule** pour Wave, PayDunya, Stripe et Orange Money. Le code qui appelait `AfriPay::verify($transaction)` puis lisait `$transaction->status` pour savoir si le paiement est reçu doit lire `$transaction->isConfirmedByGateway()` (ou `$transaction->remoteStatus`). Pour régler la transaction depuis la page de retour, appeler `verifyAndProcess()` avec `AFRIPAY_TRUST_WEBHOOK_ONLY=false`.

### Corrigé

- **Course entre la page de retour et le webhook.** `verify()` ne modifie plus la transaction pour Wave, PayDunya, Stripe et Orange Money : il lit le statut auprès de la passerelle et le place dans `$transaction->remoteStatus`, sans rien enregistrer. Avant, la page de retour passait la transaction en « payée » sans événement, et le webhook arrivé ensuite l'ignorait : `PaymentCompleted` ne partait jamais.
- **Idempotence.** Une transaction ne quitte « en attente » qu'une fois, sous verrou, et l'événement part à ce moment-là seulement. Un webhook rejoué, ou arrivé après la page de retour, ne déclenche plus rien (toutes passerelles).
- **PayDunya.** Le statut et le montant ne sont plus lus dans l'IPN, qui n'est pas signé : ils sont relus sur l'API de confirmation. La casse du statut (« Completed » ou « completed ») est indifférente.
- **Montant et devise.** Un paiement confirmé sans montant, ou d'un montant ou d'une devise différents de ceux de la transaction, échoue (Wave, PayDunya, Stripe).
- **Wave.** Signature lue avec plusieurs `v1=` (rotation de clé) ; l'événement `checkout.session.payment_failed` fait échouer la transaction ; un webhook sans montant est relu sur l'API.
- **Page de retour.** Une passerelle injoignable laisse la page sur « en attente » au lieu de lever une erreur.

### Ajouté

- `Transaction::isConfirmedByGateway()` : vrai si la transaction est payée en base, ou confirmée par la passerelle en attendant le webhook. C'est le test à utiliser sur la page de retour.
- Contrat `SettlesFromGateway` (`settle()`), implémenté par Wave, PayDunya, Stripe et Orange Money.
- `WAVE_TEST_AMOUNT` : montant facturé à la place du vrai, pour un essai en production. Vide par défaut.
- `ORANGE_MONEY_API_PATH` (défaut `orange-money-webpay/dev/v1`) et `ORANGE_MONEY_CURRENCY` (défaut `OUV`) : le passage en production d'Orange Money ne demande plus de modifier le code.
- Index unique sur (passerelle, référence). La migration ne touche jamais aux données : si des doublons existent, elle n'ajoute pas l'index et l'écrit dans le journal.

### À vérifier avant de monter

- **Wave ne facture plus 5 F en local ni en test.** Le montant de test dépendait de `APP_ENV` (`local` ou `testing`) ; il dépend désormais de `WAVE_TEST_AMOUNT`. Un poste qui comptait sur les 5 F doit renseigner `WAVE_TEST_AMOUNT=5`. Le paiement de ce montant vaut paiement attendu.
- **Routes des passerelles désactivées.** Seules les passerelles dont `AFRIPAY_*_ENABLED` est vrai ont leur route de webhook. Attention aux valeurs par défaut : Orange Money et PayPal sont désactivés par défaut, PayTech activé.
- **Page de retour avec `AFRIPAY_TRUST_WEBHOOK_ONLY=true`.** `$transaction->status` reste `pending` tant que le webhook n'est pas arrivé : tester `isConfirmedByGateway()` plutôt que `status->isCompleted()` pour afficher « paiement reçu ».
- **`php artisan migrate`** ajoute l'index unique ; lancer `route:cache` après avoir changé `AFRIPAY_*_ENABLED`.

PayPal et PayTech gardent leur fonctionnement, avec l'idempotence en plus.
