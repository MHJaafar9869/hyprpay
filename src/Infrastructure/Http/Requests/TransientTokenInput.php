<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http\Requests;

use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Infrastructure\Http\Requests\Concerns\ReadsHostedFieldsInput;
use Illuminate\Http\Request;

/**
 * Validated input for the hosted fields calls that take only the card's transient token:
 * 3-D Secure setup and validation.
 *
 * Validation does not read the authentication transaction id or any result field: the server
 * uses the one it received when it enrolled the token.
 *
 * Body: `{"transient_token": "<jwt>"}`.
 *
 * @internal
 */
final readonly class TransientTokenInput
{
    use ReadsHostedFieldsInput;

    /**
     * @param  string  $transientToken  Transient token Microform minted for the payer's card
     */
    public function __construct(public string $transientToken) {}

    /**
     * Read and validate the request body.
     *
     * @throws HostedFieldsException When the transient token is missing or malformed.
     */
    public static function fromRequest(Request $request): self
    {
        return new self(self::transientToken($request));
    }
}
