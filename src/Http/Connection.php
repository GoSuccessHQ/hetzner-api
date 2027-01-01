<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Http;

use Closure;
use Generator;
use GoSuccess\Hetzner\ClientOptions;
use GoSuccess\Hetzner\Exception\ApiException;
use GoSuccess\Hetzner\Exception\RateLimitException;
use GoSuccess\Hetzner\Exception\SerializationException;
use GoSuccess\Hetzner\Exception\TransportException;
use GoSuccess\Hetzner\Json;
use GoSuccess\Hetzner\Page;
use GoSuccess\Hetzner\Pagination;
use GoSuccess\Hetzner\RateLimit;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;

/**
 * JSON requests to one Hetzner API with the token, retries and the rate limit.
 *
 * Network failures and server errors (5xx) are retried with exponential
 * backoff for `GET`, `PUT` and `DELETE`, never for `POST`: a repeated
 * `POST /servers` orders a second server. A `429` is retried for every method
 * (the API did not run the request) after waiting for `RateLimit-Reset`.
 * Every other status outside 2xx, also a redirect, throws an {@see ApiException}.
 *
 * @internal
 */
final class Connection
{
    /** Entries per page when walking a whole list; the maximum of the Cloud API. */
    public const int PER_PAGE = 50;

    /** Seconds a transport's timer may end a request early, compared with this clock. */
    private const float TIMER_TOLERANCE = 0.01;

    /** Seconds for one attempt before a deadline when the options set no timeout. */
    private const float UNLIMITED_ATTEMPT = 60.0;

    private readonly string $baseUrl;

    private readonly Closure $sleep;

    private readonly Closure $now;

    private ?RateLimit $rateLimit = null;

    /**
     * @param (Closure(float): void)|null $sleep Waits the given seconds; replaceable for tests.
     * @param (Closure(): float)|null     $now   The current Unix time; replaceable for tests.
     */
    public function __construct(
        string $baseUrl,
        #[SensitiveParameter]
        private readonly string $token,
        private readonly ClientOptions $options,
        private readonly HttpClient $httpClient,
        ?Closure $sleep = null,
        ?Closure $now = null,
    ) {
        // Printable ASCII without spaces, so the token cannot break the Authorization header.
        if (preg_match('/^[\x21-\x7E]+$/D', $token) !== 1) {
            throw new InvalidArgumentException('The API token must be printable ASCII without spaces.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
        $this->now = $now ?? static fn(): float => microtime(true);
    }

    /**
     * Send a request and return the decoded JSON object (`[]` for an empty body).
     *
     * @param array<string, string|int|list<string>> $query Lists are sent as repeated keys.
     * @param array<string, mixed>|null              $body  Encoded as JSON; use `(object) []`
     *                                                      for an empty object.
     * @param float|null $deadline Unix time of this connection's clock at which the
     *                             request ends, retries and waits included.
     *
     * @return array<string, mixed>
     *
     * @throws DeadlineException     if the deadline leaves no time for a (further) attempt
     * @throws ApiException          for a status outside 2xx after the retries
     * @throws TransportException    for a network failure after the retries
     * @throws SerializationException if the body cannot be encoded or the answer is no JSON object
     */
    public function request(Method $method, string $path, array $query = [], #[SensitiveParameter] ?array $body = null, ?float $deadline = null): array
    {
        $headers = [
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
            'User-Agent' => $this->options->userAgent,
        ];
        $json = null;

        if ($body !== null) {
            try {
                $json = json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            } catch (JsonException) {
                throw new SerializationException("The body of {$method->value} {$path} cannot be encoded as JSON.");
            }

            $headers['Content-Type'] = 'application/json';
        }

        $request = new Request(
            method: $method,
            uri: $this->baseUrl . '/' . ltrim($path, '/') . self::query($query),
            headers: $headers,
            body: $json,
            timeout: $this->options->timeout,
            connectTimeout: $this->options->connectTimeout,
        );

        $response = $this->send($request, $deadline);

        if (!$response->isSuccessful) {
            throw ApiException::fromResponse($response, $request, ($this->now)());
        }

        if (trim($response->body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (!\is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new SerializationException("The answer to {$method->value} {$path} (HTTP {$response->statusCode}) is not a JSON object.");
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * One page of a list.
     *
     * @template T
     *
     * @param array<string, string|int|list<string>>        $query
     * @param Closure(array<string, mixed>, string): T $map Gets each item and its path (`servers[3]`).
     *
     * @return Page<T>
     */
    public function page(string $path, string $itemsKey, array $query, Closure $map): Page
    {
        $data = $this->request(Method::Get, $path, $query);
        $items = [];

        foreach (Json::list($data, $itemsKey, '') as $index => $item) {
            $items[] = $map($item, "{$itemsKey}[{$index}]");
        }

        return new Page($items, Pagination::fromResponse($data));
    }

    /**
     * Every entry of a list, page by page with {@see PER_PAGE} entries; ends when
     * `next_page` is null or does not grow.
     *
     * @throws SerializationException after `ClientOptions::$maxPages` pages that all
     *                                announced a next one
     *
     * @template T
     *
     * @param array<string, string|int|list<string>>        $query
     * @param Closure(array<string, mixed>, string): T $map
     *
     * @return Generator<int, T>
     */
    public function pages(string $path, string $itemsKey, array $query, Closure $map): Generator
    {
        $page = 1;

        for ($walked = 1; ; $walked++) {
            $result = $this->page($path, $itemsKey, [...$query, 'page' => $page, 'per_page' => self::PER_PAGE], $map);

            yield from $result->items;

            $next = $result->pagination->nextPage;

            if ($next === null || $next <= $page) {
                return;
            }

            if ($walked >= $this->options->maxPages) {
                throw new SerializationException("GET {$path} announced more than {$this->options->maxPages} pages.");
            }

            $page = $next;
        }
    }

    /**
     * The rate limit of the last response that reported it.
     */
    public function lastRateLimit(): ?RateLimit
    {
        return $this->rateLimit;
    }

    /**
     * The current Unix time of the connection's clock.
     */
    public function now(): float
    {
        return ($this->now)();
    }

    /**
     * Wait the given seconds with the connection's sleep function.
     */
    public function sleep(float $seconds): void
    {
        ($this->sleep)($seconds);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'token' => '********', 'options' => $this->options];
    }

    private function send(#[SensitiveParameter] Request $request, ?float $deadline): Response
    {
        for ($attempt = 0; ; $attempt++) {
            $retriesLeft = $attempt < $this->options->maxRetries;

            try {
                $response = $this->httpClient->send($deadline === null ? $request : $this->within($request, $deadline));
            } catch (TransportException $exception) {
                if (!$retriesLeft || !$request->method->isIdempotent()) {
                    // The time left was the timeout: the deadline ended the request.
                    if ($deadline !== null && $this->now() >= $deadline - self::TIMER_TOLERANCE) {
                        throw new DeadlineException('The deadline ended the request.', previous: $exception);
                    }

                    throw $exception;
                }

                $this->pause($this->backoff($attempt), $deadline);

                continue;
            }

            $this->rateLimit = RateLimit::fromResponse($response) ?? $this->rateLimit;

            if ($response->statusCode === 429 && $retriesLeft && $this->options->retryOnRateLimit) {
                $announced = RateLimitException::announcedDelay($response, ($this->now)()) ?? 0.0;
                $this->pause(min($this->options->maxRetryDelay, max($this->options->retryBaseDelay, $announced)), $deadline);

                continue;
            }

            if ($response->statusCode >= 500 && $retriesLeft && $request->method->isIdempotent()) {
                $this->pause($this->backoff($attempt), $deadline);

                continue;
            }

            return $response;
        }
    }

    /**
     * The request with no more time than the deadline leaves.
     */
    private function within(#[SensitiveParameter] Request $request, float $deadline): Request
    {
        $left = $deadline - $this->now();

        if ($left <= 0.0) {
            throw new DeadlineException('No time is left for the request.');
        }

        // A timeout of 0.0 means no limit. The transport then only gives up a stalled
        // connection, which it no longer does once the request has a timeout.
        $timeout = $request->timeout > 0.0 ? $request->timeout : self::UNLIMITED_ATTEMPT;

        return new Request($request->method, $request->uri, $request->headers, $request->body, min($timeout, $left), $request->connectTimeout);
    }

    /**
     * Wait before a retry, unless the retry could only start at the deadline or later.
     */
    private function pause(float $seconds, ?float $deadline): void
    {
        if ($deadline !== null && $this->now() + $seconds >= $deadline) {
            throw new DeadlineException('No time is left for a retry.');
        }

        $this->sleep($seconds);
    }

    private function backoff(int $attempt): float
    {
        return min($this->options->maxRetryDelay, $this->options->retryBaseDelay * (2 ** $attempt));
    }

    /**
     * @param array<string, string|int|list<string>> $query
     */
    private static function query(array $query): string
    {
        $pairs = [];

        foreach ($query as $name => $value) {
            foreach (\is_array($value) ? $value : [$value] as $item) {
                $pairs[] = rawurlencode($name) . '=' . rawurlencode((string) $item);
            }
        }

        return $pairs === [] ? '' : '?' . implode('&', $pairs);
    }
}
