<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Support\Value;

/**
 * The Geidea platform a merchant account lives on.
 *
 * Geidea runs one platform per country, each with its own API host and hosted-page script. A
 * merchant's public key and API password are valid on one of them only, so the region is part of the
 * credentials: the wrong region means every call is refused as unauthenticated. Pre-authorisation with
 * a later capture exists on the Saudi platform alone, and Geidea enables it merchant by merchant.
 */
enum GeideaRegion: string
{
    case Egypt = 'egypt';
    case Ksa = 'ksa';
    case Uae = 'uae';

    /**
     * Resolve the region a set of credentials targets.
     *
     * Read in order from `extra.region` (`egypt`, `ksa` or `uae`, with `eg`, `sa` and `ae` accepted),
     * then from a host that is one of Geidea's API hosts, then from the credentials' country code. Null
     * when none of them names a region, so the caller can refuse the call instead of guessing. A region
     * that is named but not understood is null too, and never falls through to the host or country.
     */
    public static function fromCredentials(GatewayCredentials $credentials): ?self
    {
        $named = strtolower(Value::string($credentials->extra('region')));

        return match (true) {
            filled($named) => self::tryFromName($named),
            default => self::tryFromHost(strtolower($credentials->host)) ?? self::tryFromCountry($credentials->country),
        };
    }

    /**
     * The region a spelled-out name refers to, or null for a name Geidea has no platform under.
     */
    public static function tryFromName(string $name): ?self
    {
        return match ($name) {
            'egypt', 'egy', 'eg' => self::Egypt,
            'ksa', 'sa' => self::Ksa,
            'uae', 'ae' => self::Uae,
            default => null,
        };
    }

    /**
     * The region whose API host this is, or null for any other host.
     */
    public static function tryFromHost(string $host): ?self
    {
        foreach (self::cases() as $region) {
            if ($region->apiHost() === $host) {
                return $region;
            }
        }

        return null;
    }

    /**
     * The region of an ISO country code, or null for a country Geidea has no platform in.
     */
    public static function tryFromCountry(string $country): ?self
    {
        return match (strtoupper($country)) {
            'EG' => self::Egypt,
            'SA' => self::Ksa,
            'AE' => self::Uae,
            default => null,
        };
    }

    /**
     * The API host of the region's platform.
     */
    public function apiHost(): string
    {
        return match ($this) {
            self::Egypt => 'api.merchant.geidea.net',
            self::Ksa => 'api.ksamerchant.geidea.net',
            self::Uae => 'api.geidea.ae',
        };
    }

    /**
     * The base URL every API path is appended to.
     */
    public function apiBaseUrl(): string
    {
        return 'https://'.$this->apiHost();
    }

    /**
     * The script that renders Geidea's hosted payment page in the payer's browser.
     */
    public function checkoutScriptUrl(): string
    {
        return match ($this) {
            self::Egypt => 'https://www.merchant.geidea.net/hpp/geideaCheckout.min.js',
            self::Ksa => 'https://www.ksamerchant.geidea.net/hpp/geideaCheckout.min.js',
            self::Uae => 'https://payments.geidea.ae/hpp/geideaCheckout.min.js',
        };
    }

    /**
     * Whether the platform offers pre-authorisation with a later capture.
     */
    public function allowsPreAuthorization(): bool
    {
        return $this === self::Ksa;
    }
}
