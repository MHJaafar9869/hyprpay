<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaEndpoint;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaRegion;
use Hyprpay\Payments\Infrastructure\Support\Value;
use JsonException;
use Throwable;

/**
 * Sends requests to the merchant's Geidea platform and hands back its status and decoded JSON body.
 *
 * Every request carries HTTP Basic credentials, the public key (the credentials' merchant id) and the
 * API password (their shared secret), and goes to the region's host. A region that cannot be resolved
 * fails the call before it is sent.
 *
 * Null means no answer: the request never completed, Geidea failed on its own side (5xx), or what came
 * back was not JSON. A 4xx carrying Geidea's JSON is an answer and is returned like a 2xx, because that
 * is where Geidea puts its refusals and their codes. Calls that move money are sent once: Geidea
 * documents no idempotency key and promises nothing about a repeated capture, void or refund, so a
 * request to an endpoint whose {@see GeideaEndpoint::movesMoney()} is true is marked not replayable,
 * and a retrying transport never sends it again once it may have reached Geidea.
 */
final readonly class GeideaClient
{
    /**
     * @param  HttpClient  $http  The outbound HTTP port.
     * @param  GatewayCredentials  $credentials  The merchant's credentials, whose `extra.region` picks the platform.
     */
    public function __construct(
        private HttpClient $http,
        private GatewayCredentials $credentials,
    ) {}

    /**
     * The region the credentials target.
     *
     * @throws GatewayRequestException When no region can be resolved from the credentials.
     */
    public function region(): GeideaRegion
    {
        return GeideaRegion::fromCredentials($this->credentials) ?? throw new GatewayRequestException(
            status: 0,
            responseBody: '',
            message: "Geidea region is not configured: set extra.region to 'egypt', 'ksa' or 'uae'.",
        );
    }

    /**
     * POST a JSON body to an endpoint.
     *
     * @param  array<string, mixed>  $body
     */
    public function send(GeideaEndpoint $endpoint, array $body): ?GeideaReply
    {
        return $this->dispatch('POST', $this->url($endpoint), $this->encode($body), ! $endpoint->movesMoney());
    }

    /**
     * GET an endpoint, optionally with a trailing path segment and a query string.
     *
     * @param  array<string, string>  $query
     */
    public function read(GeideaEndpoint $endpoint, string $suffix = '', array $query = []): ?GeideaReply
    {
        $url = $this->url($endpoint).$suffix.($query === [] ? '' : '?'.http_build_query($query));

        return $this->dispatch('GET', $url, null, true);
    }

    /**
     * Send the request and decode the answer, treating a transport failure as no answer.
     *
     * @param  bool  $replayable  Whether a retrying transport may send the request again; false for a call that moves money.
     */
    private function dispatch(string $method, string $url, ?string $body, bool $replayable): ?GeideaReply
    {
        $headers = [
            'Authorization' => 'Basic '.base64_encode($this->credentials->merchantId.':'.$this->credentials->sharedSecret),
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        try {
            $response = $this->http->send(new HttpRequest($method, $url, $headers, $body, $replayable));
        } catch (Throwable) {
            return null;
        }

        $decoded = json_decode($response->body, true);

        return match (true) {
            $response->status >= 500, ! is_array($decoded) => null,
            default => new GeideaReply($response->status, Value::array($decoded)),
        };
    }

    /**
     * The full URL of an endpoint on the credentials' region.
     */
    private function url(GeideaEndpoint $endpoint): string
    {
        return $this->region()->apiBaseUrl().$endpoint->value;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function encode(array $body): string
    {
        try {
            return GeideaAmount::spliceInto(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (JsonException $jsonException) {
            throw new GatewayRequestException(
                status: 0,
                responseBody: '',
                message: 'Failed to encode Geidea request payload: '.$jsonException->getMessage(),
            );
        }
    }
}
