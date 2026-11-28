<?php

namespace Tests\Feature;

use Tests\TestCase;

class UrlCanonicaRecursosTest extends TestCase
{
    /** host público configurado; la petición interna llega por HTTP. */
    public function test_host_ngrok_con_peticion_http_genera_urls_https(): void
    {
        $origen = $this->origenPublico();

        $this->get('http://'.$this->hostPublico().'/')
            ->assertRedirect($origen.'/login');

        $this->assertOrigen($origen);
    }

    public function test_localhost_http_conserva_host_y_esquema(): void
    {
        $this->get('http://localhost/')
            ->assertRedirect('http://localhost/login');

        $this->assertOrigen('http://localhost');
    }

    public function test_127_0_0_1_http_conserva_host_y_esquema(): void
    {
        $this->get('http://127.0.0.1/')
            ->assertRedirect('http://127.0.0.1/login');

        $this->assertOrigen('http://127.0.0.1');
    }

    public function test_ip_lan_privada_http_conserva_host_y_esquema(): void
    {
        $ip = '192.168.1.50';

        $this->get('http://'.$ip.'/')
            ->assertRedirect('http://'.$ip.'/login');

        $this->assertOrigen('http://'.$ip);
    }

    public function test_x_forwarded_proto_falsificado_no_cambia_el_esquema(): void
    {
        // En localhost, un atacante dice que viene por HTTPS: se ignora.
        $this->get('http://localhost/', ['X-Forwarded-Proto' => 'https'])
            ->assertRedirect('http://localhost/login');
        $this->assertOrigen('http://localhost');

        // En el host público, dice que viene por HTTP: también se ignora.
        $this->get('http://'.$this->hostPublico().'/', ['X-Forwarded-Proto' => 'http'])
            ->assertRedirect($this->origenPublico().'/login');
        $this->assertOrigen($this->origenPublico());
    }

    public function test_x_forwarded_host_malicioso_no_cambia_el_host(): void
    {
        $this->get('http://localhost/', ['X-Forwarded-Host' => 'malicioso.invalid'])
            ->assertRedirect('http://localhost/login');

        $this->assertOrigen('http://localhost');
    }

    public function test_host_no_autorizado_es_rechazado_sin_generar_enlaces_externos(): void
    {
        $respuesta = $this->get('http://malicioso.invalid/');

        $respuesta->assertStatus(400);
        $respuesta->assertDontSee('malicioso.invalid');
    }

    public function test_asset_y_route_conservan_el_origen_de_cada_peticion(): void
    {
        // Una petición local no debe dejar el origen público "pegado".
        $this->get('http://localhost/');
        $this->assertOrigen('http://localhost');

        $this->get('http://'.$this->hostPublico().'/');
        $this->assertOrigen($this->origenPublico());

        $this->get('http://127.0.0.1/');
        $this->assertOrigen('http://127.0.0.1');
    }

    private function assertOrigen(string $origen): void
    {
        $this->assertSame($origen.'/style.css', asset('style.css'));
        $this->assertSame($origen.'/script.js', asset('script.js'));
        $this->assertSame($origen.'/login', route('login'));
    }

    private function hostPublico(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $this->assertIsString($host);

        return $host;
    }

    private function origenPublico(): string
    {
        $url = (string) config('app.url');

        $esquema = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        $puerto = parse_url($url, PHP_URL_PORT);

        $this->assertIsString($esquema);
        $this->assertIsString($host);

        $origen = $esquema.'://'.$host;

        if (is_int($puerto)) {
            $origen .= ':'.$puerto;
        }

        return $origen;
    }
}
