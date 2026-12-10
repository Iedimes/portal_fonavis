<?php

namespace App\Services;

use App\Models\Persona;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SiiPersonaService
{
    public const CACHE_KEY_TOKEN = 'sii_api_bearer_token';
    public const CACHE_KEY_CIRCUIT_OPEN = 'sii_api_circuit_open';

    protected ClientInterface $client;
    protected bool $enabled;
    protected string $baseUrl;
    protected string $username;
    protected string $password;
    protected float $connectTimeout;
    protected float $timeout;
    protected int $tokenTtlSeconds;
    protected int $circuitBreakerSeconds;

    /** @var callable|null */
    protected $localLookup;

    public function __construct(?ClientInterface $client = null, ?array $config = null, ?callable $localLookup = null)
    {
        $cfg = $config ?? (config('services.sii') ?? []);

        $this->enabled = (bool) ($cfg['enabled'] ?? true);
        $this->baseUrl = rtrim((string) ($cfg['base_url'] ?? 'https://sii.paraguay.gov.py'), '/');
        $this->username = (string) ($cfg['username'] ?? 'muvhConsulta');
        $this->password = (string) ($cfg['password'] ?? '*Sipp*2025**');
        $this->connectTimeout = max(0.5, (float) ($cfg['connect_timeout'] ?? 3));
        $this->timeout = max($this->connectTimeout, (float) ($cfg['timeout'] ?? 5));
        $this->tokenTtlSeconds = max(30, (int) ($cfg['token_ttl_seconds'] ?? 600));
        $this->circuitBreakerSeconds = max(0, (int) ($cfg['circuit_breaker_seconds'] ?? 0));
        $this->localLookup = $localLookup;

        $this->client = $client ?? new Client([
            'connect_timeout' => $this->connectTimeout,
            'timeout' => $this->timeout,
        ]);
    }

    /**
     * Obtiene los datos de una persona por cédula desde la API del SII con timeouts cortos,
     * caché de token y circuit breaker hacia la base de datos SQL local (Persona).
     */
    public function obtenerDatosPersona(string $cedula): ?array
    {
        $cedula = trim($cedula);
        if ($cedula === '') {
            return null;
        }

        if (!$this->enabled) {
            return $this->obtenerDesdeBdLocal($cedula);
        }

        // Si el circuit breaker está abierto (SII caído recientemente), ir directo a SQL local sin esperar
        if ($this->circuitBreakerSeconds > 0 && Cache::has(self::CACHE_KEY_CIRCUIT_OPEN)) {
            Log::info('SII en pausa (circuit breaker activo), consultando BD local directamente', [
                'cedula' => $cedula,
            ]);

            return $this->obtenerDesdeBdLocal($cedula);
        }

        try {
            $usedCachedToken = Cache::has(self::CACHE_KEY_TOKEN);
            $token = $this->obtenerToken();

            try {
                $response = $this->consultarPersonaEnApi($cedula, $token);
            } catch (ClientException $e) {
                $status = $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;

                // Si el token en caché expiró (401/403), renovarlo una sola vez sin activar el circuit breaker
                if (in_array($status, [401, 403], true) && $usedCachedToken) {
                    Cache::forget(self::CACHE_KEY_TOKEN);
                    $token = $this->obtenerToken(true);
                    $response = $this->consultarPersonaEnApi($cedula, $token);
                } else {
                    throw $e;
                }
            }

            $persona = json_decode($response->getBody()->getContents());

            if (!isset($persona->obtenerPersonaPorNroCedulaResponse->return)) {
                Log::warning('API SII respondió pero sin estructura esperada, intentando con BD local', [
                    'cedula' => $cedula,
                    'respuesta' => $persona,
                ]);

                return $this->obtenerDesdeBdLocal($cedula);
            }

            $p = $persona->obtenerPersonaPorNroCedulaResponse->return;

            if (!$p || isset($p->error)) {
                return null;
            }

            return [
                'nombre' => $p->nombres ?? '',
                'apellido' => $p->apellido ?? '',
                'cedula' => $p->cedula ?? $cedula,
                'sexo' => $p->sexo ?? '',
                'fecha' => !empty($p->fechNacim) ? Carbon::parse($p->fechNacim)->toDateString() : '',
                'nac' => $p->nacionalidadBean ?? '',
                'est' => $p->estadoCivil ?? '',
            ];
        } catch (\Throwable $e) {
            $this->abrirCircuitBreaker();

            Log::warning('Error al obtener datos desde la API SII, usando BD local', [
                'cedula' => $cedula,
                'mensaje' => $e->getMessage(),
                'circuit_breaker_seconds' => $this->circuitBreakerSeconds,
            ]);

            return $this->obtenerDesdeBdLocal($cedula);
        }
    }

    /**
     * Obtiene el Bearer token desde caché o autenticándose contra /security.
     */
    protected function obtenerToken(bool $forceRefresh = false): string
    {
        if (!$forceRefresh) {
            $cached = Cache::get(self::CACHE_KEY_TOKEN);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $auth = $this->client->request('POST', $this->baseUrl . '/security', [
            'connect_timeout' => $this->connectTimeout,
            'timeout' => $this->timeout,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => [
                'username' => $this->username,
                'password' => $this->password,
            ],
        ]);

        $tokenData = json_decode($auth->getBody()->getContents());

        if (empty($tokenData->success) || empty($tokenData->token)) {
            throw new \RuntimeException('API SII /security sin éxito o sin token.');
        }

        $token = (string) $tokenData->token;
        $ttl = $this->calcularTtlToken($token);
        Cache::put(self::CACHE_KEY_TOKEN, $token, $ttl);

        return $token;
    }

    /**
     * Ejecuta la consulta GET por número de cédula contra la API del SII.
     */
    protected function consultarPersonaEnApi(string $cedula, string $token)
    {
        return $this->client->request(
            'GET',
            $this->baseUrl . '/frontend-identificaciones/api/persona/obtenerPersonaPorCedula/' . rawurlencode($cedula),
            [
                'connect_timeout' => $this->connectTimeout,
                'timeout' => $this->timeout,
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Accept' => 'application/json',
                ],
            ]
        );
    }

    /**
     * Si el token es un JWT con claim `exp`, limita el TTL en caché para vencer 60s antes de expirar.
     */
    protected function calcularTtlToken(string $token): int
    {
        $parts = explode('.', $token);
        if (count($parts) === 3) {
            $payloadJson = base64_decode(strtr($parts[1], '-_', '+/'), true);
            if ($payloadJson !== false) {
                $payload = json_decode($payloadJson, true);
                if (is_array($payload) && isset($payload['exp']) && is_numeric($payload['exp'])) {
                    $remaining = (int) $payload['exp'] - time() - 60;
                    if ($remaining > 30) {
                        return min($this->tokenTtlSeconds, $remaining);
                    }
                }
            }
        }

        return $this->tokenTtlSeconds;
    }

    /**
     * Activa la pausa temporal para evitar timeouts repetitivos si el SII está caído.
     */
    protected function abrirCircuitBreaker(): void
    {
        if ($this->circuitBreakerSeconds > 0) {
            Cache::put(self::CACHE_KEY_CIRCUIT_OPEN, true, $this->circuitBreakerSeconds);
        }
    }

    /**
     * Consulta de respaldo en la tabla local Persona (SQL Server IDENTIFICACIONES).
     */
    public function obtenerDesdeBdLocal(string $cedula): ?array
    {
        $persona = $this->localLookup
            ? call_user_func($this->localLookup, $cedula)
            : Persona::where('BDICed', $cedula)->first();

        if (!$persona) {
            Log::error('No se encontró la persona en la BD local', ['cedula' => $cedula]);

            return null;
        }

        return [
            'nombre' => $persona->BDINom,
            'apellido' => $persona->BDIAPE,
            'cedula' => $persona->BDICed,
            'sexo' => $persona->BDISexo,
            'fecha' => $persona->BDIFecNac,
            'nac' => '',
            'est' => $persona->BDIEstCiv,
        ];
    }
}
