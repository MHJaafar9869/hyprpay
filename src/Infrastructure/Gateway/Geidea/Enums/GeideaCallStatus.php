<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * How a call to Geidea ended.
 *
 * Refused and unreachable are kept apart because they mean opposite things for money. A refusal is
 * Geidea's answer: nothing moved and the same request may be sent again. An unreachable call is no
 * answer at all, so the request may well have been carried out and a caller must neither assume it
 * failed nor send it a second time.
 */
enum GeideaCallStatus: string
{
    case Accepted = 'accepted';
    case Refused = 'refused';
    case Unreachable = 'unreachable';
}
