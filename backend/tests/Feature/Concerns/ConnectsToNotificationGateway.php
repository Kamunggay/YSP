<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Ratchet\RFC6455\Messaging\Frame;

trait ConnectsToNotificationGateway
{
    private string $gateway;

    private string $origin;

    private function useNotificationGateway(): void
    {
        $this->gateway = rtrim(getenv('NOTIFICATION_TEST_GATEWAY'), '/');
        $this->origin = rtrim(config('app.url'), '/');
    }

    private function signIn(User $user): array
    {
        $anonymous = $this->http()->get('/api/v1/auth/csrf');
        $this->assertSame(204, $anonymous->status(), $anonymous->body());
        $signed = $this->http($this->cookies($anonymous), ['X-Action-Key' => (string) Str::uuid()])
            ->post('/api/v1/auth/sign-in', ['login' => $user->email, 'password' => self::PASSWORD]);
        $this->assertSame(200, $signed->status(), $signed->body());
        if ($signed->json('data.next_step') === 'challenge_authenticator') {
            $seed = (string) $user->mfaCredential()->where('is_confirmed', true)->value('encrypted_seed');
            $signed = $this->http($this->cookies($signed), ['X-Action-Key' => (string) Str::uuid()])
                ->post('/api/v1/auth/authenticator/challenge', ['authenticator_code' => TOTP::createFromSecret($seed)->at(now()->timestamp)]);
            $this->assertSame(200, $signed->status(), $signed->body());
        }
        $this->assertNull($signed->json('data.next_step'), $signed->body());

        return $this->cookies($signed);
    }

    private function cookies(Response $response): array
    {
        $result = [];
        foreach ($response->toPsrResponse()->getHeader('Set-Cookie') as $header) {
            [$name, $value] = explode('=', explode(';', $header, 2)[0], 2);
            $result[$name] = rawurldecode($value);
        }

        return $result;
    }

    private function http(array $cookies = [], array $headers = []): PendingRequest
    {
        $header = $headers + [
            'Host' => $this->authority(), 'Origin' => $this->origin, 'Sec-Fetch-Site' => 'same-origin',
            'X-XSRF-TOKEN' => $cookies['XSRF-TOKEN'] ?? '',
        ];
        if ($cookies !== []) {
            $header['Cookie'] = 'ysp_session='.$cookies['ysp_session'].'; XSRF-TOKEN='.$cookies['XSRF-TOKEN'];
        }

        return Http::baseUrl($this->gateway)->withOptions(['verify' => false])->timeout(10)->acceptJson()->withHeaders($header);
    }

    private function authority(): string
    {
        return substr($this->origin, strpos($this->origin, '://') + 3);
    }

    private function connect(array $cookies): array
    {
        $secure = str_starts_with($this->gateway, 'https://');
        $host = parse_url($this->gateway, PHP_URL_HOST);
        $port = parse_url($this->gateway, PHP_URL_PORT) ?: ($secure ? 443 : 80);
        $socket = stream_socket_client(($secure ? 'tls://' : 'tcp://')."{$host}:{$port}", timeout: 4,
            context: stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]));
        $this->assertIsResource($socket);
        stream_set_timeout($socket, 4);
        $key = base64_encode(random_bytes(16));
        $app = config('notifications.app_key');
        fwrite($socket, "GET /app/{$app}?protocol=7 HTTP/1.1\r\nHost: ".$this->authority()
            ."\r\nOrigin: {$this->origin}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\n"
            ."Sec-WebSocket-Key: {$key}\r\nCookie: ysp_session={$cookies['ysp_session']}\r\n\r\n");
        $this->assertStringContainsString('101', fgets($socket));
        while (($line = fgets($socket)) !== false && $line !== "\r\n") {
        }
        $established = $this->receive($socket);
        $this->assertSame('pusher:connection_established', $established['event'] ?? null, json_encode($established));

        return [$socket, json_decode($established['data'], true, flags: JSON_THROW_ON_ERROR)['socket_id']];
    }

    private function subscribe($socket, string $path, array $body, array $cookies): void
    {
        $response = $this->http($cookies)->post($path, $body);
        $this->assertSame(200, $response->status(), $response->body());
        $signature = $response->json();
        $this->send($socket, 'pusher:subscribe', ['channel' => $body['channel_name'], ...$signature]);
        $this->assertSame('pusher_internal:subscription_succeeded', $this->receive($socket)['event']);
    }

    private function send($socket, string $event, array $data): void
    {
        fwrite($socket, (new Frame(json_encode(['event' => $event, 'data' => $data], JSON_THROW_ON_ERROR)))->maskPayload()->getContents());
    }

    private function receive($socket): ?array
    {
        $header = stream_get_contents($socket, 2);
        if (! $header || strlen($header) !== 2 || (ord($header[0]) & 0xF) === 8) {
            return null;
        }

        $length = ord($header[1]) & 0x7F;
        if ($length === 126) {
            $length = unpack('n', stream_get_contents($socket, 2))[1];
        }

        return json_decode(stream_get_contents($socket, $length), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertQuiet($socket): void
    {
        $read = [$socket];
        $write = $except = [];
        $ready = stream_select($read, $write, $except, 0, 250000);
        if ($ready !== 0) {
            $this->assertSame(0, $ready, 'Unexpected frame: '.json_encode($this->receive($socket)));
        }
        $this->assertSame(0, $ready);
    }

    private function assertFenced($socket): void
    {
        $read = [$socket];
        $write = $except = [];
        $ready = stream_select($read, $write, $except, 0, 250000);
        if ($ready === 0) {
            return;
        }
        $frame = $this->receive($socket);
        $this->assertNull($frame, 'Unexpected frame on fenced socket: '.json_encode($frame));
        $this->assertFalse(stream_get_meta_data($socket)['timed_out']);
    }

    private function drainFrames($socket): int
    {
        $count = 0;
        while (true) {
            $read = [$socket];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 250000) !== 1) {
                break;
            }
            $this->assertNotNull($this->receive($socket));
            $count++;
        }

        return $count;
    }
}
