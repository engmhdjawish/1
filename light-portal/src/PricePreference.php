<?php

declare(strict_types=1);

namespace LightPortal;

final class PricePreference
{
    public const SYP = 'syp';
    public const USD = 'usd';
    public const COOKIE = 'light_store_price_currency';

    public static function current(): string
    {
        $cookie = strtolower(trim((string) ($_COOKIE[self::COOKIE] ?? '')));
        if ($cookie === self::USD) {
            return self::USD;
        }

        return self::SYP;
    }

    public static function set(string $currency): string
    {
        $currency = $currency === self::USD ? self::USD : self::SYP;
        setcookie(self::COOKIE, $currency, [
            'expires' => time() + 86400 * 365,
            'path' => '/',
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $currency;

        return $currency;
    }

    public static function priceMode(): string
    {
        return self::current();
    }
}
