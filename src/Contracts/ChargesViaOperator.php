<?php

namespace SunuCode\AfriPay\Contracts;

use SunuCode\AfriPay\Models\Transaction;

/**
 * A gateway that lets the merchant pick the operator, instead of its own page.
 *
 * `charge()` opens the gateway's hosted page, where the customer chooses a
 * country, a payment method, an operator, and types a phone number the shop
 * usually already has. That is three or four screens before any money moves,
 * and every screen loses buyers: on SAMABAC, between 41 and 44 % of opened
 * payments were never completed, whichever gateway served them.
 *
 * This contract removes those screens. The shop asks for the operator in its
 * own checkout, where the customer already is, and the gateway is told
 * directly. What happens next depends on the operator, and the caller must
 * handle both: Wave answers with a link to open, Orange Money sends a request
 * to the customer's phone and answers with nothing to open at all.
 *
 * Optional on purpose, like SettlesFromGateway and ChargesOffSession: a
 * gateway that cannot do this simply does not implement it.
 */
interface ChargesViaOperator
{
    /**
     * The operators this account can actually charge, for a country.
     *
     * Read from the gateway rather than written down here: what is open
     * depends on the merchant account, and a hard-coded list would offer a
     * buyer an operator that refuses them.
     *
     * `currency` is the operator's own settlement currency, not the
     * merchant's, and the caller must compare the two before offering a tile.
     * They differ: on one real account, Orange Money Guinea settles in GNF
     * and both Cameroonian operators in XAF, while the nine others are in
     * XOF. A shop pricing in XOF cannot charge the Guinean tile unless the
     * gateway converts, which is the gateway's answer to give, not ours.
     *
     * `logo` is a URL the gateway hosts, so a multi-country checkout has no
     * images to source. It can be empty, and a caller must render a tile
     * without one. `fee` is the announced percentage, informative only.
     *
     * @return array<int, array{code: string, name: string, type: string, currency: string, logo: string, fee: float|null}>
     */
    public function operators(string $country = 'SN'): array;

    /**
     * Open a payment on a named operator, without the gateway's own page.
     *
     * `mode` tells the caller what to do, and it is not a detail:
     * - `redirect`: open `redirect_url`, the operator's own payment page ;
     * - `push`: nothing to open. The operator has sent a request to the
     *   customer's phone, and the shop must show a waiting screen that says
     *   so, then let the notification settle the payment.
     *
     * Falls back to the hosted page rather than losing the sale: an operator
     * that refuses, a phone number the gateway will not take, a network that
     * drops, all come back as `redirect` on the gateway's own page. A buyer
     * who reaches a dead end is worse than a buyer with one screen too many.
     *
     * @param  array{
     *     amount: float,
     *     currency?: string,
     *     description?: string,
     *     reference?: string,
     *     success_url: string,
     *     error_url: string,
     *     metadata?: array<string, mixed>,
     * }  $params
     * @return array{transaction: Transaction, redirect_url: ?string, mode: string}
     */
    public function chargeViaOperator(array $params, string $operator): array;
}
