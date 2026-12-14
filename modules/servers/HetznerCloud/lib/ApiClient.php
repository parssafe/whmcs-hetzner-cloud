<?php
namespace WHMCS\Module\Server\HetznerCloud;

final class ApiException extends \RuntimeException
{
    public $httpStatus;
    public $apiCode;
    public $ambiguous;
    public function __construct($code, $status, $ambiguous = false)
    {
        $this->apiCode = is_string($code) && preg_match('/^[a-z0-9_]{1,80}$/iD', $code) ? $code : 'invalid_response';
        $this->httpStatus = (int) $status;
        $this->ambiguous = (bool) $ambiguous;
        parent::__construct('Hetzner API: ' . $this->apiCode . ' (HTTP ' . $this->httpStatus . ').');
    }
}

/** Fixed origin, verified TLS, bounded reads; mutations are transmitted only once. */
final class ApiClient
{
    const ORIGIN = 'https://api.hetzner.cloud/v1';
    private $token;
    private $transport;
    private $deadline;
    public $accountId;
    public function __construct($token, $accountId = 0, callable $transport = null, $budget = 40)
    {
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $token)) {
            throw new \InvalidArgumentException('A valid Hetzner Cloud API token is required.');
        }
        $this->token = $token;
        $this->accountId = (int) $accountId;
        $this->transport = $transport;
        $this->deadline = microtime(true) + max(1, min(120, (int) $budget));
    }
    public function request($method, $path, array $body = [], array $query = [])
    {
        if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true)
            || !preg_match('~^/[a-z0-9_/]+$~D', $path) || strpos($path, '//') !== false) {
            throw new \InvalidArgumentException('Invalid API request.');
        }
        $url = self::ORIGIN . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $read = $method === 'GET';
        for ($attempt = 1; $attempt <= ($read ? 3 : 1); $attempt++) {
            $remaining = $this->deadline - microtime(true);
            if ($remaining < 1) { throw new ApiException('request_budget_exhausted', 0, false); }
            $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json', 'Content-Type: application/json', 'Expect:'];
            $json = $body ? json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '{}';
            if ($this->transport) {
                $r = ($this->transport)($method, $url, $headers, $json);
            } else {
                $ch = curl_init($url);
                $buffer = ''; $limitExceeded = false;
                curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_CONNECTTIMEOUT_MS => min(4500, (int) ($remaining * 1000)),
                    CURLOPT_TIMEOUT_MS => min($read ? 6000 : 24000, (int) ($remaining * 1000)),
                    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'WHMCS-HetznerCloud/1.0',
                    CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buffer, &$limitExceeded) {
                        if (strlen($buffer) + strlen($chunk) > 4 * 1024 * 1024) { $limitExceeded = true; return 0; }
                        $buffer .= $chunk; return strlen($chunk);
                    }]);
                if ($method !== 'GET') { curl_setopt($ch, CURLOPT_POSTFIELDS, $json); }
                curl_exec($ch);
                $r = ['status' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'errno' => curl_errno($ch), 'body' => $buffer];
                curl_close($ch);
                if ($limitExceeded) { throw new ApiException('response_too_large', $r['status'], !$read); }
            }
            $status = (int) ($r['status'] ?? 0); $errno = (int) ($r['errno'] ?? 0);
            if ($errno === 0 && $status === 204 && $method === 'DELETE') { return []; }
            $data = json_decode($r['body'] ?? '', true);
            $code = $data['error']['code'] ?? (is_array($data) ? 'http_error' : 'invalid_response');
            if (!is_string($code) || !preg_match('/^[a-z0-9_]{1,80}$/D', $code) || str_contains($code, $this->token)) {
                $code = 'invalid_response';
            }
            $ok = $errno === 0 && $status >= 200 && $status < 300 && is_array($data) && !isset($data['error']);
            if (function_exists('logModuleCall')) {
                $route = preg_replace('~/[0-9]+(?=/|$)~', '/{id}', $path);
                try { \logModuleCall('HetznerCloud', $method . ' ' . $route, ['attempts' => $attempt],
                    ['http_code' => $status, 'curl_errno' => $errno, 'code' => $ok ? 'OK' : $code]); }
                catch (\Throwable $e) { /* Logging must not change an accepted API result. */ }
            }
            if ($ok) { return $data; }
            $retryable = $errno !== 0 || in_array($status, [408, 429, 500, 502, 503, 504], true);
            if (!$read || !$retryable || $attempt === 3) {
                throw new ApiException($errno ? 'transport_' . $errno : $code, $status,
                    !$read && ($errno !== 0 || $status === 0 || $status >= 500 || $status === 408
                        || ($status >= 200 && $status < 300 && !is_array($data))));
            }
            usleep($attempt * 250000);
        }
        throw new ApiException('request_failed', 0);
    }
    public function all($path, $key, array $query = [])
    {
        $items = []; $seen = []; $page = 1; $total = null;
        do {
            $data = $this->request('GET', $path, [], array_merge($query, ['page' => $page, 'per_page' => 50]));
            if (!isset($data[$key]) || !is_array($data[$key]) || !array_is_list($data[$key])) { throw new ApiException('invalid_catalog', 200); }
            $pagination = $data['meta']['pagination'] ?? null;
            if (!is_array($pagination) || ($pagination['page'] ?? null) !== $page || !array_key_exists('next_page', $pagination)) {
                throw new ApiException('invalid_pagination', 200);
            }
            if (isset($pagination['total_entries'])) {
                $reported = $pagination['total_entries'];
                if (!is_int($reported) || $reported < 0 || ($total !== null && $total !== $reported)) { throw new ApiException('invalid_pagination', 200); }
                $total = $reported;
            }
            foreach ($data[$key] as $item) {
                if (!is_array($item) || empty($item['id']) || isset($seen[$item['id']])) { throw new ApiException('invalid_pagination', 200); }
                $seen[$item['id']] = true; $items[] = $item;
            }
            $next = $pagination['next_page'];
            if ($next !== null && (!is_int($next) || $next !== $page + 1 || $next > 100 || !$data[$key])) { throw new ApiException('invalid_pagination', 200); }
            if (isset($pagination['last_page']) && (!is_int($pagination['last_page']) || $pagination['last_page'] < $page
                || ($next === null && $pagination['last_page'] !== $page))) { throw new ApiException('invalid_pagination', 200); }
            $page = (int) $next;
        } while ($next !== null);
        if ($total !== null && count($items) !== $total) { throw new ApiException('invalid_pagination', 200); }
        return $items;
    }
}
