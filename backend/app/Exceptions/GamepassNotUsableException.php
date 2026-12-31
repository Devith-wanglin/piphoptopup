<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * Nobody could buy this gamepass, so the customer would pay for nothing. The customer can repair it and try again.
 */
class GamepassNotUsableException extends ApiException implements ShouldntReport
{
    public static function notFound(): self
    {
        return new self('GAMEPASS_NOT_FOUND', 422, 'Roblox does not know this gamepass');
    }

    public static function notOwned(): self
    {
        return new self('GAMEPASS_NOT_OWNED', 422, 'This gamepass belongs to another Roblox account or to a group');
    }

    public static function usedBefore(): self
    {
        return new self('GAMEPASS_USED', 422, 'This gamepass was already used for another order. Please create a new one');
    }

    public static function notForSale(): self
    {
        return new self('GAMEPASS_NOT_FOR_SALE', 422, 'This gamepass is not for sale');
    }

    public static function wrongPrice(int $priceRobux): self
    {
        return new self('GAMEPASS_WRONG_PRICE', 422, "The price of this gamepass must be exactly {$priceRobux} Robux");
    }
}
