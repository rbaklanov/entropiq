<?php

namespace App\Support;

class Seller
{
    public static function name(): ?string
    {
        return config('app.seller.name') ?: null;
    }

    public static function inn(): ?string
    {
        return config('app.seller.inn') ?: null;
    }

    public static function address(): ?string
    {
        return config('app.seller.address') ?: null;
    }

    public static function email(): string
    {
        return config('app.seller.email') ?: 'support@entropiq.ru';
    }

    public static function hasRequisites(): bool
    {
        return self::name() !== null && self::inn() !== null;
    }

    /** @return array<string, string> */
    public static function replacements(): array
    {
        return [
            'seller' => self::documentRequisites(),
            'email' => self::email(),
            'site' => (string) config('app.url'),
        ];
    }

    /**
     * Personal data consent and the offer name the operator's address (152-FZ, article 9), the footer does not.
     */
    public static function documentRequisites(): string
    {
        $address = self::address();

        if (self::name() === null || $address === null) {
            return self::requisites();
        }

        return __('legal.seller_requisites_with_address', [
            'requisites' => self::requisites(),
            'address' => $address,
        ]);
    }

    public static function requisites(): string
    {
        $name = self::name();

        if ($name === null) {
            return __('legal.seller_pending');
        }

        return __('legal.seller_requisites', [
            'name' => $name,
            'inn' => self::inn() ?? __('legal.seller_inn_pending'),
        ]);
    }
}
