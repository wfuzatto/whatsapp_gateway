<?php
declare(strict_types=1);

/**
 * Registro de chamadas feitas por integrações externas à API REST/MCP da ZapAPI.
 * O webhook Meta e chamadas internas à Graph API não iniciam este registro.
 */
final class WhatsAppIntegrationAudit {
    private static bool $active = false;
    private static bool $schemaReady = false;
    private static bool $flushed = false;
    private static string $requestId = '';
    private static string $protocol = 'rest';
    private static string $method = 'GET';
    private static string $endpoint = '/';
    private static string $operation = '';
    private static ?int $tenantId = null;
    private static ?int $accountId = null;
    private static ?int $credentialId = null;
    private static ?string $credentialType = null;
    private static ?string $credentialName = null;
    private static ?string $idempotencyKey = null;
    private static ?string $requestPayload = null;
    private static ?string $responsePayload = null;
    private static ?int $responseStatus = null;
    private static int $requestBytes = 0;
    private static int $startedAt = 0;

    public static function begin(string $method, string $path): void {
        if ($path !== '/mcp' && !str_starts_with($path, '/v1/')) return;
        // Reset request-local state so isolated tests and embedded entry points can reuse this process.
        self::$active = true;
        self::$flushed = false;
        self::$tenantId = null;
        self::$accountId = null;
        self::$credentialId = null;
        self::$credentialType = null;
        self::$credentialName = null;
        self::$idempotencyKey = null;
        self::$requestPayload = null;
        self::$responsePayload = null;
        self::$responseStatus = null;
        self::$requestId = bin2hex(random_bytes(16));
        self::$protocol = $path === '/mcp' ? 'mcp' : 'rest';
        self::$method = strtoupper(substr($method, 0, 10));
        self::$endpoint = self::normalizePath($path);
        self::$operation = self::$method . ' ' . self::$endpoint;
        self::$startedAt = hrtime(true);
        self::$requestBytes = max(0, (int)($_SERVER['CONTENT_LENGTH'] ?? 0));
        self::$idempotencyKey = self::headerValue('HTTP_IDEMPOTENCY_KEY', 180);
        header('X-ZapAPI-Request-ID: ' . self::$requestId);
        self::$requestPayload = self::encodeBounded([
            'query' => self::redact($_GET),
            'files' => self::uploadedFileMetadata($_FILES),
            'content_type' => substr((string)($_SERVER['CONTENT_TYPE'] ?? ''), 0, 120),
            'body_bytes' => self::$requestBytes
        ], 32000);
        register_shutdown_function([self::class, 'flush']);
    }

    public static function setContext(array $context): void {
        if (!self::$active) return;
        self::$tenantId = isset($context['tenant_id']) ? (int)$context['tenant_id'] : null;
        self::$accountId = isset($context['account_id']) ? (int)$context['account_id'] : null;
        self::$credentialId = isset($context['credential_id']) ? (int)$context['credential_id'] : null;
        self::$credentialType = isset($context['credential_type']) ? substr((string)$context['credential_type'], 0, 16) : null;
        self::$credentialName = isset($context['credential_name']) ? substr((string)$context['credential_name'], 0, 120) : null;
    }

    public static function setAccount(int $accountId): void {
        if (self::$active && $accountId > 0) self::$accountId = $accountId;
    }

    public static function captureRequestPayload(array $payload, ?string $mcpMethod = null, ?string $toolName = null, ?int $rawBytes = null): void {
        if (!self::$active) return;
        if ($rawBytes !== null) self::$requestBytes = max(0, $rawBytes);
        elseif (self::$requestBytes === 0) {
            $size = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (is_string($size)) self::$requestBytes = strlen($size);
        }
        if (self::$protocol === 'mcp') {
            $parts = [];
            if ($mcpMethod !== null && $mcpMethod !== '') $parts[] = $mcpMethod;
            if ($toolName !== null && $toolName !== '') $parts[] = $toolName;
            if ($parts) self::$operation = implode(' · ', $parts);
        }
        $existing = self::$requestPayload !== null ? json_decode(self::$requestPayload, true) : [];
        if (!is_array($existing)) $existing = [];
        $existing['body'] = self::redact($payload);
        self::$requestPayload = self::encodeBounded($existing, 32000);
    }

    public static function captureUnreadableBody(string $raw): void {
        if (!self::$active) return;
        if (self::$requestBytes === 0) self::$requestBytes = strlen($raw);
        $existing = self::$requestPayload !== null ? json_decode(self::$requestPayload, true) : [];
        if (!is_array($existing)) $existing = [];
        $existing['body'] = ['unparsed' => true, 'bytes' => strlen($raw), 'sha256' => hash('sha256', $raw)];
        self::$requestPayload = self::encodeBounded($existing, 32000);
    }

    public static function setResponse(int $status, mixed $payload): void {
        if (!self::$active) return;
        self::$responseStatus = max(100, min(599, $status));
        self::$responsePayload = self::encodeBounded(self::redact($payload), 32000);
    }

    public static function flush(): void {
        if (!self::$active || self::$flushed || self::$tenantId === null || self::$tenantId < 1) return;
        self::$flushed = true;
        try {
            self::ensureSchema();
            $status = self::$responseStatus ?? http_response_code();
            $duration = self::$startedAt > 0 ? (int)min(4294967295, (hrtime(true) - self::$startedAt) / 1000000) : 0;
            $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ? (string)$_SERVER['REMOTE_ADDR'] : null;
            $agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
            $pdo = db();
            $stmt = $pdo->prepare('INSERT INTO whatsapp_integration_requests
                (request_id,tenant_id,account_id,credential_type,credential_id,credential_name,protocol,http_method,
                 endpoint,operation,http_status,duration_ms,source_ip,user_agent,idempotency_key,request_body_bytes,
                 request_payload,response_payload)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([
                self::$requestId, self::$tenantId, self::$accountId, self::$credentialType, self::$credentialId,
                self::$credentialName, self::$protocol, self::$method, self::$endpoint, self::$operation,
                $status ?: 500, $duration, $ip, $agent, self::$idempotencyKey, self::$requestBytes,
                self::$requestPayload, self::$responsePayload
            ]);
        } catch (Throwable $e) {
            // Auditoria indisponível nunca deve impedir a integração de responder.
            error_log('integration audit failure: ' . get_class($e));
        }
    }

    public static function ensureSchema(): void {
        if (self::$schemaReady) return;
        db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_integration_requests (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
          tenant_id BIGINT UNSIGNED NOT NULL,
          account_id BIGINT UNSIGNED DEFAULT NULL,
          credential_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
          credential_id BIGINT UNSIGNED DEFAULT NULL,
          credential_name VARCHAR(120) DEFAULT NULL,
          protocol ENUM('rest','mcp') NOT NULL,
          http_method VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
          endpoint VARCHAR(255) NOT NULL,
          operation VARCHAR(160) NOT NULL,
          http_status SMALLINT UNSIGNED NOT NULL DEFAULT 500,
          duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
          source_ip VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
          user_agent VARCHAR(255) DEFAULT NULL,
          idempotency_key VARCHAR(180) DEFAULT NULL,
          request_body_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
          request_payload JSON DEFAULT NULL,
          response_payload JSON DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_integration_request_id (request_id),
          INDEX idx_integration_tenant_time (tenant_id,created_at,id),
          INDEX idx_integration_account_time (tenant_id,account_id,created_at,id),
          INDEX idx_integration_credential_time (tenant_id,credential_type,credential_id,created_at),
          FOREIGN KEY (tenant_id) REFERENCES whatsapp_tenants(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$schemaReady = true;
    }

    private static function normalizePath(string $path): string {
        $path = preg_replace('~/+~', '/', $path) ?? '/';
        $path = preg_replace('~(?<=/)[0-9]{3,}(?=/|$)~', '{id}', $path) ?? $path;
        return substr($path, 0, 255);
    }

    private static function headerValue(string $key, int $max): ?string {
        $value = $_SERVER[$key] ?? null;
        if (!is_string($value) || $value === '') return null;
        return substr($value, 0, $max);
    }

    private static function uploadedFileMetadata(array $files): array {
        $out = [];
        foreach ($files as $key => $file) {
            if (!is_array($file)) continue;
            $out[substr((string)$key, 0, 80)] = [
                'name' => isset($file['name']) ? basename((string)$file['name']) : '',
                'type' => isset($file['type']) ? substr((string)$file['type'], 0, 120) : '',
                'bytes' => max(0, (int)($file['size'] ?? 0)),
                'error' => (int)($file['error'] ?? UPLOAD_ERR_NO_FILE)
            ];
        }
        return $out;
    }

    private static function redact(mixed $value, int $depth = 0): mixed {
        if ($depth > 20) return '[depth limited]';
        if (!is_array($value)) {
            if (is_string($value)) return substr($value, 0, 12000);
            if (is_scalar($value) || $value === null) return $value;
            return '[unsupported value]';
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/authorization|access.?token|app.?secret|verify.?token|password|api.?key|client.?secret|secret|(^|[^a-z0-9])token([^a-z0-9]|$)/i', $key)) {
                $out[$key] = '[redacted]';
            } else {
                $out[$key] = self::redact($item, $depth + 1);
            }
        }
        return $out;
    }

    private static function encodeBounded(mixed $value, int $maxBytes): string {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($encoded)) $encoded = '{"unavailable":true}';
        if (strlen($encoded) <= $maxBytes) return $encoded;
        return (string)json_encode([
            '_truncated' => true,
            'original_bytes' => strlen($encoded),
            'sha256' => hash('sha256', $encoded),
            'preview' => substr($encoded, 0, 24000)
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
