<?php
declare(strict_types=1);

/**
 * Typed error for PostgREST failures. Carries only the App-level HTTP status,
 * a short code and a safe message. Raw PostgREST bodies are logged, never exposed.
 */
final class DbError extends RuntimeException
{
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $errCode,
        string $message,
    ) {
        parent::__construct($message, $httpStatus);
    }

    /** App JSON error shape. */
    public function toArray(): array
    {
        return ['ok' => false, 'error' => $this->getMessage(), 'code' => $this->errCode];
    }
}

final class Db
{
    private string $url;

    public function __construct(
        string $url,
        private string $key,
        private int $timeout = 15,
    ) {
        $this->url = rtrim($url, '/');
    }

    /** Build from load_env() output. Fails closed when config is missing. */
    public static function fromEnv(array $env): self
    {
        $url = (string)($env['SUPABASE_URL'] ?? '');
        $key = (string)($env['SUPABASE_SERVICE_KEY'] ?? '');
        if ($url === '' || $key === '') {
            throw new DbError(503, 'not_configured', 'Server not configured');
        }
        return new self($url, $key);
    }

    /** @return array<int,mixed> */
    public function get(string $table, string $query = ''): array
    {
        return $this->request('GET', $table . self::q($query));
    }

    /** @return array<int,mixed> */
    public function post(string $table, array $body, string $query = '', array $prefer = ['return=representation']): array
    {
        return $this->request('POST', $table . self::q($query), $body, $prefer);
    }

    /** @return array<int,mixed> */
    public function patch(string $table, string $query, array $body, array $prefer = ['return=representation']): array
    {
        return $this->request('PATCH', $table . self::q($query), $body, $prefer);
    }

    /** @return array<int,mixed> */
    public function delete(string $table, string $query, array $prefer = ['return=minimal']): array
    {
        if ($query === '') {
            throw new DbError(500, 'bad_request', 'Refusing unfiltered delete');
        }
        return $this->request('DELETE', $table . self::q($query), null, $prefer);
    }

    /**
     * Call /rest/v1/rpc/<fn>. Use exact p_* argument names. Empty args are sent as {}.
     * @return mixed decoded JSON (scalar, list or object)
     */
    public function rpc(string $fn, array $args = []): mixed
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $fn)) {
            throw new DbError(500, 'bad_function', 'Invalid function name');
        }
        return $this->request('POST', 'rpc/' . $fn, $args === [] ? (object)[] : $args);
    }

    private static function q(string $query): string
    {
        return $query === '' ? '' : '?' . ltrim($query, '?');
    }

    /** Map SQLSTATE / HTTP status to an App HTTP status. */
    public static function mapStatus(?string $sqlstate, int $httpStatus): int
    {
        return match ($sqlstate) {
            'P0002' => 404,
            '22023' => 400,
            '23505', '23514' => 409,
            '42501' => 403,
            '28000' => 401,
            '28P01' => 403,
            default => 502,
        };
    }

    private function request(string $method, string $path, array|object|null $body = null, array $prefer = []): mixed
    {
        $ch = curl_init($this->url . '/rest/v1/' . $path);
        $headers = ['apikey: ' . $this->key, 'Content-Type: application/json', 'Accept: application/json'];
        // sb_secret_ keys are not JWTs: apikey only. Legacy eyJ keys also need Bearer.
        if (str_starts_with($this->key, 'eyJ')) {
            $headers[] = 'Authorization: Bearer ' . $this->key;
        }
        if ($prefer) {
            $headers[] = 'Prefer: ' . implode(',', $prefer);
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $res = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);

        if ($res === false || $status === 0) {
            error_log("Db $method $path transport error: " . $err);
            throw new DbError(502, 'upstream_unavailable', 'Upstream unavailable');
        }
        if ($status >= 400) {
            $j = json_decode((string)$res, true);
            $sqlstate = is_array($j) && isset($j['code']) && is_string($j['code']) ? $j['code'] : null;
            $msg = is_array($j) && isset($j['message']) && is_string($j['message']) ? $j['message'] : '';
            error_log("Db $method $path failed ($status, " . ($sqlstate ?? '-') . '): ' . $msg);
            $app = self::mapStatus($sqlstate, $status);
            // Safe message: SQL-raised messages (P0002/22023/...) are app-authored; 5xx-mapped get a generic one.
            $safe = $app === 502 ? 'Upstream error' : ($msg !== '' ? $msg : 'Request failed');
            throw new DbError($app, $sqlstate ?? 'upstream_error', $safe);
        }
        if ($res === '' || $status === 204) {
            return [];
        }
        $out = json_decode((string)$res, true);
        return $out ?? [];
    }
}
