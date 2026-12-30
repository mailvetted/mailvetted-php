<?php

declare(strict_types=1);

namespace Mailvetted;

use Mailvetted\Exception\AuthenticationException;
use Mailvetted\Exception\ConnectionException;
use Mailvetted\Exception\InsufficientCreditsException;
use Mailvetted\Exception\InvalidRequestException;
use Mailvetted\Exception\MailvettedException;
use Mailvetted\Exception\NotFoundException;
use Mailvetted\Exception\PermissionDeniedException;
use Mailvetted\Exception\RateLimitException;

/**
 * Official PHP client for the Mailvetted email verification API.
 *
 *     $mv = new Mailvetted\Mailvetted('ev_live_...');   // or set MAILVETTED_API_KEY
 *     $r = $mv->verify('jane@example.com');
 *     echo $r['state'];                                   // deliverable / undeliverable / risky / unknown
 *
 * Test keys (ev_test_...) never use credits: the part before @ picks the sample result.
 */
final class Mailvetted
{
    public const VERSION = '0.1.0';
    public const BATCH_MAX = 500;

    private string $apiKey;
    private string $baseUrl;
    /** @var callable(string, string, array<string,string>, ?string, int): array{int, array<string,string>, string} */
    private $transport;
    /** @var array{limit?: int, remaining?: int, reset?: int} */
    public array $rateLimit = [];

    /**
     * @param array{base_url?: string, timeout?: int, max_retries?: int, transport?: callable} $options
     */
    private int $maxRetries;

    public function __construct(?string $apiKey = null, array $options = [])
    {
        $this->apiKey = $apiKey ?: (string) (getenv('MAILVETTED_API_KEY') ?: '');
        if ($this->apiKey === '') {
            throw new MailvettedException('No API key. Pass it to the constructor or set MAILVETTED_API_KEY.');
        }
        $this->baseUrl = rtrim($options['base_url'] ?? (getenv('MAILVETTED_BASE_URL') ?: 'https://mailvetted.com'), '/');
        $this->maxRetries = max(0, (int) ($options['max_retries'] ?? 2));
        $timeout = (int) ($options['timeout'] ?? 40);
        $this->transport = $options['transport'] ?? static fn (string $method, string $url, array $headers, ?string $body) =>
            self::curl($method, $url, $headers, $body, $timeout);
    }

    /** Verify one address. */
    public function verify(string $email, bool $activity = false): array
    {
        $q = ['email' => $email] + ($activity ? ['activity' => 'true'] : []);
        return $this->request('GET', '/api/v1/verify', $q);
    }

    /**
     * Start a bulk verification of up to 500 addresses.
     *
     * @param list<string> $emails
     */
    public function createBatch(array $emails, ?string $callbackUrl = null, bool $activity = false): array
    {
        if (count($emails) > self::BATCH_MAX) {
            throw new \InvalidArgumentException('A batch takes at most 500 addresses; use verifyMany() for more.');
        }
        $body = ['emails' => array_values($emails)];
        if ($callbackUrl) {
            $body['callback_url'] = $callbackUrl;
        }
        if ($activity) {
            $body['activity'] = true;
        }
        return $this->request('POST', '/api/v1/batch', [], $body);
    }

    public function getBatch(int $id): array
    {
        return $this->request('GET', '/api/v1/batch/' . $id);
    }

    public function listBatches(?string $status = null, ?int $limit = null): array
    {
        $q = array_filter(['status' => $status, 'limit' => $limit !== null ? (string) $limit : null]);
        return $this->request('GET', '/api/v1/batches', $q)['batches'] ?? [];
    }

    /** Poll until the batch is finished (by default also the second check of catch-all addresses). */
    public function waitForBatch(int $id, int $timeout = 3600, int $interval = 5, bool $waitForCatchAll = true): array
    {
        $deadline = time() + $timeout;
        $delay = max(1, $interval);
        while (true) {
            $b = $this->getBatch($id);
            $final = in_array($b['status'] ?? '', ['completed', 'cancelled', 'failed'], true);
            if ($final && (!$waitForCatchAll || ($b['status'] ?? '') !== 'completed' || ($b['catch_all_final'] ?? true))) {
                return $b;
            }
            if (time() + $delay > $deadline) {
                throw new MailvettedException("Batch $id didn't finish within $timeout seconds.", 0, 'timeout', $b);
            }
            $this->sleep($delay);
            $delay = (int) min(ceil($delay * 1.5), 30);
        }
    }

    /**
     * Verify any number of addresses in batches of 500; returns one result per input, in order.
     *
     * @param iterable<string> $emails
     */
    public function verifyMany(iterable $emails, int $timeout = 21600): array
    {
        $given = [];
        foreach ($emails as $e) {
            $e = trim((string) $e);
            if ($e !== '') {
                $given[] = $e;
            }
        }
        $unique = [];
        foreach ($given as $e) {
            $unique[strtolower($e)] ??= $e;
        }
        $unique = array_values($unique);
        $byEmail = [];
        $deadline = time() + $timeout;
        foreach (array_chunk($unique, self::BATCH_MAX) as $chunk) {
            $batch = $this->createBatch($chunk);
            $done = $this->waitForBatch((int) $batch['id'], max(1, $deadline - time()));
            foreach ($done['emails'] ?? [] as $r) {
                $byEmail[strtolower((string) $r['email'])] = $r;
            }
        }
        return array_map(
            static fn (string $e) => $byEmail[strtolower($e)] ?? ['email' => $e, 'state' => 'unknown', 'reason' => 'not_returned'],
            $given,
        );
    }

    public function account(): array
    {
        return $this->request('GET', '/api/v1/account');
    }

    /**
     * Find a work email. Keys: full_name or first_name + last_name, and domain or company.
     *
     * @param array{full_name?: string, first_name?: string, last_name?: string, domain?: string, company?: string} $person
     */
    public function find(array $person): array
    {
        return $this->request('GET', '/api/v1/find', array_filter($person));
    }

    /** @param list<array<string,string>> $people */
    public function createFindBatch(array $people): array
    {
        return $this->request('POST', '/api/v1/find/batch', [], ['people' => array_values($people)]);
    }

    public function getFindBatch(int $id): array
    {
        return $this->request('GET', '/api/v1/find/batch/' . $id);
    }

    /**
     * Check the X-Signature header of a batch webhook. Pass the raw request body (file_get_contents('php://input')).
     */
    public static function verifyWebhook(string $secret, string $body, string $signatureHeader, int $tolerance = 300, ?int $now = null): bool
    {
        if ($secret === '' || $signatureHeader === '') {
            return false;
        }
        $parts = [];
        foreach (explode(',', $signatureHeader) as $p) {
            $kv = explode('=', trim($p), 2);
            if (count($kv) === 2) {
                $parts[$kv[0]] = $kv[1];
            }
        }
        if (!isset($parts['t'], $parts['v1']) || !ctype_digit($parts['t'])) {
            return false;
        }
        $ts = (int) $parts['t'];
        if (abs(($now ?? time()) - $ts) > $tolerance) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $ts . '.' . $body, $secret), $parts['v1']);
    }

    /** @var callable(int): void|null */
    public $sleeper = null;

    private function sleep(int $seconds): void
    {
        ($this->sleeper ?? static fn (int $s) => sleep($s))($seconds);
    }

    private function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = $this->baseUrl . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'mailvetted-php/' . self::VERSION,
            'X-Client' => 'mailvetted-php/' . self::VERSION,
        ];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        for ($attempt = 0; ; $attempt++) {
            try {
                [$status, $respHeaders, $raw] = ($this->transport)($method, $url, $headers, $payload);
            } catch (ConnectionException $e) {
                // A POST may have reached the server; repeating it would start a second batch.
                if ($method === 'GET' && $attempt < $this->maxRetries) {
                    $this->sleep(min(2 ** ($attempt + 1), 8));
                    continue;
                }
                throw $e;
            }
            $h = array_change_key_case($respHeaders, CASE_LOWER);
            $limits = [];
            foreach (['limit', 'remaining', 'reset'] as $k) {
                if (isset($h["x-ratelimit-$k"]) && ctype_digit((string) $h["x-ratelimit-$k"])) {
                    $limits[$k] = (int) $h["x-ratelimit-$k"];
                }
            }
            if ($limits) {
                $this->rateLimit = $limits;
            }
            $data = $raw === '' ? [] : json_decode($raw, true);
            if ($status >= 200 && $status < 300) {
                if (!is_array($data)) {
                    throw new MailvettedException("The API returned something that isn't JSON.", $status, 'bad_response');
                }
                return $data;
            }
            $err = self::toException($status, is_array($data) ? $data : [], $h);
            $retry = $err instanceof RateLimitException || ($status >= 500 && $method === 'GET');
            if ($retry && $attempt < $this->maxRetries) {
                $wait = $err instanceof RateLimitException && $err->getRetryAfter() > 0 ? min($err->getRetryAfter(), 60) : min(2 ** ($attempt + 1), 8);
                $this->sleep($wait);
                continue;
            }
            throw $err;
        }
    }

    private static function toException(int $status, array $data, array $headers): MailvettedException
    {
        $e = is_array($data['error'] ?? null) ? $data['error'] : [];
        $message = (string) ($e['message'] ?? "HTTP $status");
        $code = (string) ($e['code'] ?? '');
        $class = [401 => AuthenticationException::class, 402 => InsufficientCreditsException::class,
            403 => PermissionDeniedException::class, 404 => NotFoundException::class,
            422 => InvalidRequestException::class, 429 => RateLimitException::class][$status] ?? MailvettedException::class;
        $ex = new $class($message, $status, $code, $data);
        if ($ex instanceof RateLimitException) {
            $ex->withRetryAfter((int) ($headers['retry-after'] ?? 0));
        }
        return $ex;
    }

    /** @return array{int, array<string,string>, string} */
    private static function curl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => "$k: $v", array_keys($headers), $headers),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $kv = explode(':', $line, 2);
                if (count($kv) === 2) {
                    $respHeaders[trim($kv[0])] = trim($kv[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $msg = curl_error($ch);
            curl_close($ch);
            throw new ConnectionException('Could not reach the API: ' . $msg);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, $respHeaders, (string) $raw];
    }
}
