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

    // ------------------------------------------------------------ Supabase Storage (Phase 2 receipts)

    /** Upload raw bytes to <bucket>/<path>. Never overwrites (x-upsert false). */
    public function storageUpload(string $bucket, string $path, string $bytes, string $mime): void
    {
        $this->storage('POST', 'object/' . $bucket . '/' . $path, $bytes, ['Content-Type: ' . $mime, 'x-upsert: false']);
    }

    /** Download an object's bytes. */
    public function storageGet(string $bucket, string $path): string
    {
        return $this->storage('GET', 'object/' . $bucket . '/' . $path);
    }

    /** Delete objects by path (missing objects are not an error). */
    public function storageDelete(string $bucket, array $paths): void
    {
        if ($paths === []) {
            return;
        }
        $this->storage('DELETE', 'object/' . $bucket, json_encode(['prefixes' => array_values($paths)], JSON_THROW_ON_ERROR),
            ['Content-Type: application/json']);
    }

    /** Create a private bucket if it does not exist. Returns true when created. */
    public function storageEnsureBucket(string $bucket, int $maxBytes, array $mimes): bool
    {
        try {
            $this->storage('GET', 'bucket/' . $bucket);
            return false;
        } catch (DbError $e) {
            if ($e->httpStatus !== 404 && $e->httpStatus !== 400) {
                throw $e;
            }
        }
        $this->storage('POST', 'bucket', json_encode([
            'id' => $bucket, 'name' => $bucket, 'public' => false,
            'file_size_limit' => $maxBytes, 'allowed_mime_types' => $mimes,
        ], JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
        return true;
    }

    /** Raw Storage API call. Storage requires the key both as apikey and as Bearer. */
    private function storage(string $method, string $path, ?string $body = null, array $extra = []): string
    {
        // Encode each path segment, keep the slashes.
        $enc = implode('/', array_map('rawurlencode', explode('/', $path)));
        $ch = curl_init($this->url . '/storage/v1/' . $enc);
        $headers = array_merge(['apikey: ' . $this->key, 'Authorization: Bearer ' . $this->key], $extra);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($res === false || $status === 0) {
            error_log("Storage $method transport error: " . curl_error($ch));
            throw new DbError(502, 'upstream_unavailable', 'Upstream unavailable');
        }
        if ($status >= 400) {
            $j = json_decode((string)$res, true);
            $code = is_array($j) ? (string)($j['statusCode'] ?? $j['error'] ?? '') : '';
            error_log("Storage $method $path failed ($status): " . substr((string)$res, 0, 300));
            $app = ($status === 404 || $code === '404' || (is_array($j) && ($j['error'] ?? '') === 'not_found')) ? 404 : 502;
            throw new DbError($app, 'storage_error', $app === 404 ? 'not_found' : 'Upstream error');
        }
        return (string)$res;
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
