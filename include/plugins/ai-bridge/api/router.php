<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: checks who calls, finds the endpoint and writes the answer.
// The order of the checks is fixed by docs/api-contract.md, section 4.

namespace AiBridge;

foreach (array('api_error', 'keys', 'network', 'log', 'text', 'correlation', 'cursor', 'input', 'db', 'secret', 'settings',
    'bot', 'time', 'fields', 'files', 'tickets', 'auto_kind', 'thread', 'search_text', 'search_index',
    'ticket_filter', 'list_cursor', 'ticket_list', 'catalog', 'write', 'notes', 'change_check', 'metadata', 'replies',
    'test_mode') as $name) {
    require_once dirname(__DIR__) . "/lib/$name.php";
}
require_once __DIR__ . '/reading.php';
require_once __DIR__ . '/endpoints.php';

final class Router
{
    private const MAX_BODY = 1048576;
    private string $requestId;

    /** @param \AiBridgeConfig[] $configs settings of every enabled instance */
    public function __construct(private readonly array $configs)
    {
        $given = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        $this->requestId = preg_match('/^[A-Za-z0-9-]{8,64}\z/', $given) ? $given : bin2hex(random_bytes(8));
    }

    /** Address below /api that osTicket hands to the bridge, whatever the method. */
    public static function pattern(): string
    {
        return '^/ai-bridge/v1(?P<path>/.*)?$';
    }

    public function handle(string $path): never
    {
        $startedAt = microtime(true);
        ob_start();
        $name = '-';
        try {
            if (str_starts_with($path, '/__test__/')) {
                $name = 'test';
                $answer = $this->test($path);
            } else {
                $answer = $this->product($path, $name);
            }
        } catch (ApiError $e) {
            $answer = $this->error($e);
        } catch (\Throwable $e) {
            Log::failure($e);
            $answer = $this->error(new ApiError('INTERNAL_ERROR'));
        }
        // Whatever osTicket or a PHP warning printed must not get into the answer.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        Log::write($this->requestId, $name, $answer[0], $startedAt);
        $this->send(...$answer);
    }

    /** @return array{0: int, 1: array|string} */
    private function product(string $path, string &$name): array
    {
        $settings = new Settings($this->configs[0]);
        $this->checkCaller($settings);
        $key = Keys::match((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''), $settings->keys())
            ?? throw new ApiError('UNAUTHORIZED');
        list($endpoint, $id) = Endpoints::find($path);
        $name = $endpoint['name'];
        self::checkMethod($endpoint['method']);
        if (!in_array($key, $endpoint['keys'], true)) {
            throw new ApiError('KEY_NOT_ALLOWED');
        }
        if (count($this->configs) !== 1) {
            throw new ApiError('FEATURE_DISABLED');
        }
        return (new Endpoints($settings, Bot::find($settings), $key))
            ->call($name, $id, static fn () => new Input($endpoint['method'] === 'POST' ? self::json() : $_GET));
    }

    private static function checkMethod(string $wanted): void
    {
        // 1.18.1 and 1.16.6 have already followed "_method" and removed it from $_GET.
        parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);
        if (isset($query['_method']) || isset($_POST['_method'])) {
            throw new ApiError('INVALID_REQUEST');
        }
        if (self::method() !== $wanted) {
            throw new ApiError('METHOD_NOT_ALLOWED');
        }
    }

    private function checkCaller(Settings $settings): void
    {
        $proxies = self::proxies();
        $allowed = Network::items($settings->text('allowed_ips'));
        $isAllowed = in_array('*', $allowed, true) || Network::contains($allowed, (string) $_SERVER['REMOTE_ADDR']);
        // With a proxy list that trusts everybody the caller could choose the address.
        if (Network::trustsEverybody($proxies) || !$isAllowed) {
            throw new ApiError('FORBIDDEN_IP');
        }
        if ($settings->isOn('require_https') && !Network::isHttps($_SERVER, Network::peer($_SERVER), $proxies)) {
            throw new ApiError('HTTPS_REQUIRED');
        }
    }

    /** @return string[] osTicket's own setting TRUSTED_PROXIES */
    public static function proxies(): array
    {
        return defined('TRUSTED_PROXIES') ? Network::items((string) TRUSTED_PROXIES) : array();
    }

    private function test(string $path): array
    {
        $chain = Network::items((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        $isPrivate = !array_filter(array(Network::peer($_SERVER), ...$chain), static fn ($ip) => !Network::isPrivate($ip));
        $key = (string) getenv('OSTICKET_TEST_KEY');
        $isRight = strlen($key) >= 32 && hash_equals($key, (string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        if (!TestMode::isOn() || !$isPrivate || !$isRight) {
            throw new ApiError('NOT_FOUND');
        }
        require_once TestMode::file();
        return (new TestEndpoints())->call(self::method(), $path,
            static fn () => new Input(self::method() === 'POST' ? self::json() : array()));
    }

    private static function method(): string
    {
        return (string) $_SERVER['REQUEST_METHOD'];
    }

    private static function json(): array
    {
        $data = json_decode(self::body(), true, 16);
        // "{}" and "[]" look alike here; each endpoint then misses its fields.
        if ($data !== array() && (!is_array($data) || array_is_list($data))) {
            throw new ApiError('INVALID_REQUEST');
        }
        return $data;
    }

    private static function body(): string
    {
        if (!preg_match('~^application/json\s*(;|$)~i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))) {
            throw new ApiError('INVALID_REQUEST');
        }
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($body) > self::MAX_BODY) {
            throw new ApiError('PAYLOAD_TOO_LARGE');
        }
        return $body;
    }

    private function error(ApiError $e): array
    {
        $body = array('ok' => false, 'error_code' => $e->errorCode, 'message' => $e->getMessage(), 'reasons' => $e->reasons);
        if (self::method() === 'POST') {
            $body['stored'] = Write::hasStarted() ? 'unknown' : $e->stored;
        }
        return array($e->status(), $body + array('request_id' => $this->requestId));
    }

    private function send(int $status, array|string $body): never
    {
        http_response_code($status);
        header('X-Request-Id: ' . $this->requestId);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if ($status === 503) {
            header('Retry-After: 2');
        }
        if (is_string($body)) {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment');
        } else {
            header('Content-Type: application/json; charset=UTF-8');
            $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }
}
