<?php
declare(strict_types=1);

/** Load KEY=VALUE pairs from .env (project root) into an array. */
function load_env(string $path): array
{
    $env = [];
    if (is_readable($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $env[trim($k)] = trim($v, " \t\"'");
        }
    }
    foreach (['SUPABASE_URL', 'SUPABASE_SERVICE_KEY', 'APP_PASSWORD_HASH', 'SUPABASE_TABLE'] as $k) {
        if (($v = getenv($k)) !== false) {
            $env[$k] = $v;
        }
    }
    return $env;
}

final class Supabase
{
    public function __construct(
        private string $url,
        private string $key,
        private string $table = 'checklist_state',
    ) {
        $this->url = rtrim($url, '/');
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        $rows = $this->request('GET', '?select=key,value&limit=5000');
        $out = [];
        foreach ($rows as $r) {
            $out[$r['key']] = $r['value'];
        }
        return $out;
    }

    /** @param array<string,mixed> $changes null value = delete */
    public function apply(array $changes): void
    {
        $upserts = [];
        $deletes = [];
        foreach ($changes as $k => $v) {
            if ($v === null) {
                $deletes[] = (string)$k;
            } else {
                $upserts[] = ['key' => (string)$k, 'value' => $v, 'updated_at' => gmdate('c')];
            }
        }
        if ($upserts) {
            $this->request('POST', '?on_conflict=key', $upserts, [
                'Prefer: resolution=merge-duplicates,return=minimal',
            ]);
        }
        if ($deletes) {
            $list = implode(',', array_map(fn($k) => '"' . $k . '"', $deletes));
            $this->request('DELETE', '?key=in.(' . rawurlencode($list) . ')', null, ['Prefer: return=minimal']);
        }
    }

    private function request(string $method, string $query, ?array $body = null, array $headers = []): array
    {
        $ch = curl_init($this->url . '/rest/v1/' . $this->table . $query);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => array_merge(
                ['apikey: ' . $this->key, 'Content-Type: application/json'],
                // New sb_secret_ keys are not JWTs and go only in `apikey`;
                // legacy service_role JWTs (eyJ...) also need the Bearer header.
                str_starts_with($this->key, 'eyJ') ? ['Authorization: Bearer ' . $this->key] : [],
                $headers,
            ),
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        if ($res === false || $code >= 400) {
            error_log("Supabase $method failed ($code): " . ($err ?: (string)$res));
            throw new RuntimeException('Supabase request failed');
        }
        return $res === '' ? [] : (json_decode($res, true) ?? []);
    }
}
