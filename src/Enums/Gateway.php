<?php

namespace SunuCode\AfriPay\Enums;

enum Gateway: string
{
    case Wave = 'wave';
    case Stripe = 'stripe';
    case PayDunya = 'paydunya';
    case OrangeMoney = 'orange_money';
    case PayPal = 'paypal';
    case PayTech = 'paytech';
    case Bictorys = 'bictorys';
    case DexPay = 'dexpay';

    public function label(): string
    {
        return match ($this) {
            self::Wave => 'Wave',
            self::Stripe => 'Stripe',
            self::PayDunya => 'PayDunya',
            self::OrangeMoney => 'Orange Money',
            self::PayPal => 'PayPal',
            self::PayTech => 'PayTech',
            self::Bictorys => 'Bictorys',
            self::DexPay => 'DexPay',
        };
    }

    /**
     * Countries where this gateway operates.
     *
     * @return array<string>
     */
    public function countries(): array
    {
        return match ($this) {
            self::Wave => ['SN', 'CI', 'ML', 'BF'],
            self::OrangeMoney => ['SN', 'CI', 'ML', 'BF', 'CM', 'GN'],
            self::PayDunya => ['SN', 'CI', 'BJ', 'TG', 'BF', 'ML'],
            self::PayTech => ['SN'],
            // Codes ISO, comme les autres passerelles. Bictorys attend les
            // siens dans ses appels (« BK » pour le Burkina dans leur table),
            // portés par le réglage `BICTORYS_COUNTRY`, pas par cette liste.
            // Seuls SN et CI sont confirmés par leurs tests de sandbox.
            self::Bictorys => ['SN', 'CI', 'BF', 'ML', 'TG', 'BJ'],
            // Les six pays que leur catalogue d'opérateurs accepte en filtre.
            // Ce qui est réellement ouvert dépend du compte marchand.
            self::DexPay => ['SN', 'CI', 'CM', 'BJ', 'BF', 'GN'],
            self::Stripe => [],  // Global
            self::PayPal => [],  // Global
        };
    }

    public function isLocal(): bool
    {
        return in_array($this, [self::Wave, self::OrangeMoney, self::PayDunya, self::PayTech, self::Bictorys, self::DexPay]);
    }

    public function isGlobal(): bool
    {
        return in_array($this, [self::Stripe, self::PayPal]);
    }
}
