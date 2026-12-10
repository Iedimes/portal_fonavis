<?php

namespace Tests\Unit;

use App\Services\SiiPersonaService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SiiPersonaServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(SiiPersonaService::CACHE_KEY_TOKEN);
        Cache::forget(SiiPersonaService::CACHE_KEY_CIRCUIT_OPEN);
    }

    public function test_caches_security_token_across_requests(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode(['success' => true, 'token' => 'tok-123'])),
            new Response(200, [], json_encode([
                'obtenerPersonaPorNroCedulaResponse' => [
                    'return' => [
                        'nombres' => 'JUAN',
                        'apellido' => 'PEREZ',
                        'cedula' => '1234567',
                        'sexo' => 'M',
                        'fechNacim' => '1990-05-10T00:00:00',
                        'nacionalidadBean' => 'PARAGUAYA',
                        'estadoCivil' => 'SOLTERO',
                    ],
                ],
            ])),
            new Response(200, [], json_encode([
                'obtenerPersonaPorNroCedulaResponse' => [
                    'return' => [
                        'nombres' => 'MARIA',
                        'apellido' => 'GOMEZ',
                        'cedula' => '7654321',
                        'sexo' => 'F',
                        'fechNacim' => '1992-08-20T00:00:00',
                        'nacionalidadBean' => 'PARAGUAYA',
                        'estadoCivil' => 'CASADA',
                    ],
                ],
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $service = new SiiPersonaService($client, [
            'connect_timeout' => 2,
            'timeout' => 4,
            'token_ttl_seconds' => 600,
            'circuit_breaker_seconds' => 180,
        ]);

        $first = $service->obtenerDatosPersona('1234567');
        $second = $service->obtenerDatosPersona('7654321');

        $this->assertSame('JUAN', $first['nombre']);
        $this->assertSame('1990-05-10', $first['fecha']);
        $this->assertSame('MARIA', $second['nombre']);
        // 1 POST /security + 2 GET personas = 3 requests totales (no 4)
        $this->assertCount(3, $history);
        $this->assertSame('POST', $history[0]['request']->getMethod());
        $this->assertSame('GET', $history[1]['request']->getMethod());
        $this->assertSame('GET', $history[2]['request']->getMethod());
    }

    public function test_always_retries_api_first_by_default_and_falls_back_to_local_sql_on_timeout(): void
    {
        $history = [];
        $mock = new MockHandler([
            new ConnectException('Connection timed out', new Request('POST', 'https://sii.paraguay.gov.py/security')),
            new Response(200, [], json_encode(['success' => true, 'token' => 'tok-ok'])),
            new Response(200, [], json_encode([
                'obtenerPersonaPorNroCedulaResponse' => [
                    'return' => [
                        'nombres' => 'PEDRO',
                        'apellido' => 'RUIZ',
                        'cedula' => '2222222',
                        'sexo' => 'M',
                        'fechNacim' => '1991-04-10T00:00:00',
                        'nacionalidadBean' => 'PARAGUAYA',
                        'estadoCivil' => 'SOLTERO',
                    ],
                ],
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $localCalls = 0;
        $localLookup = function (string $cedula) use (&$localCalls) {
            $localCalls++;

            return (object) [
                'BDINom' => 'CARLOS',
                'BDIAPE' => 'LOPEZ',
                'BDICed' => $cedula,
                'BDISexo' => 'M',
                'BDIFecNac' => '1985-03-15',
                'BDIEstCiv' => 'SOLTERO',
            ];
        };

        // Sin circuit_breaker_seconds (por defecto = 0): siempre consulta API primero
        $service = new SiiPersonaService($client, [
            'connect_timeout' => 2,
            'timeout' => 4,
        ], $localLookup);

        $res1 = $service->obtenerDatosPersona('1111111');
        $res2 = $service->obtenerDatosPersona('2222222');

        $this->assertSame('CARLOS', $res1['nombre']);
        $this->assertSame('PEDRO', $res2['nombre']);
        $this->assertFalse(Cache::has(SiiPersonaService::CACHE_KEY_CIRCUIT_OPEN));
        $this->assertCount(3, $history);
        $this->assertSame(1, $localCalls);
    }

    public function test_opens_circuit_breaker_on_connection_error_and_falls_back_to_local_sql(): void
    {
        $history = [];
        $mock = new MockHandler([
            new ConnectException('Connection timed out', new Request('POST', 'https://sii.paraguay.gov.py/security')),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $localCalls = 0;
        $localLookup = function (string $cedula) use (&$localCalls) {
            $localCalls++;

            return (object) [
                'BDINom' => 'CARLOS',
                'BDIAPE' => 'LOPEZ',
                'BDICed' => $cedula,
                'BDISexo' => 'M',
                'BDIFecNac' => '1985-03-15',
                'BDIEstCiv' => 'SOLTERO',
            ];
        };

        $service = new SiiPersonaService($client, [
            'connect_timeout' => 2,
            'timeout' => 4,
            'circuit_breaker_seconds' => 180,
        ], $localLookup);

        $res1 = $service->obtenerDatosPersona('1111111');
        $res2 = $service->obtenerDatosPersona('2222222');

        $this->assertSame('CARLOS', $res1['nombre']);
        $this->assertSame('1111111', $res1['cedula']);
        $this->assertSame('2222222', $res2['cedula']);
        $this->assertTrue(Cache::has(SiiPersonaService::CACHE_KEY_CIRCUIT_OPEN));
        // Solo 1 intento HTTP fallido; la segunda consulta fue directo a SQL local (0 intentos HTTP)
        $this->assertCount(1, $history);
        $this->assertSame(2, $localCalls);
    }

    public function test_refreshes_expired_cached_token_on_401_without_opening_circuit_breaker(): void
    {
        Cache::put(SiiPersonaService::CACHE_KEY_TOKEN, 'expired-token', 600);

        $history = [];
        $mock = new MockHandler([
            new Response(401, [], json_encode(['error' => 'Unauthorized'])),
            new Response(200, [], json_encode(['success' => true, 'token' => 'fresh-token'])),
            new Response(200, [], json_encode([
                'obtenerPersonaPorNroCedulaResponse' => [
                    'return' => [
                        'nombres' => 'ANA',
                        'apellido' => 'BENITEZ',
                        'cedula' => '3333333',
                        'sexo' => 'F',
                        'fechNacim' => '1995-01-01T00:00:00',
                        'nacionalidadBean' => 'PARAGUAYA',
                        'estadoCivil' => 'SOLTERA',
                    ],
                ],
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $service = new SiiPersonaService($client, [
            'connect_timeout' => 2,
            'timeout' => 4,
            'circuit_breaker_seconds' => 180,
        ]);

        $res = $service->obtenerDatosPersona('3333333');

        $this->assertSame('ANA', $res['nombre']);
        $this->assertFalse(Cache::has(SiiPersonaService::CACHE_KEY_CIRCUIT_OPEN));
        $this->assertSame('fresh-token', Cache::get(SiiPersonaService::CACHE_KEY_TOKEN));
        $this->assertCount(3, $history);
    }

    public function test_disabled_sii_goes_directly_to_local_sql(): void
    {
        $history = [];
        $mock = new MockHandler([]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $localLookup = function (string $cedula) {
            return (object) [
                'BDINom' => 'LUIS',
                'BDIAPE' => 'SILVA',
                'BDICed' => $cedula,
                'BDISexo' => 'M',
                'BDIFecNac' => '1988-11-11',
                'BDIEstCiv' => 'CASADO',
            ];
        };

        $service = new SiiPersonaService($client, [
            'enabled' => false,
        ], $localLookup);

        $res = $service->obtenerDatosPersona('4444444');

        $this->assertSame('LUIS', $res['nombre']);
        $this->assertCount(0, $history);
    }
}
