<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RegistrationOtpFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->withoutVite();
    }

    #[Test]
    public function registration_form_preserves_fields_route_and_csrf(): void
    {
        $response = $this->get('/registro')->assertOk()
            ->assertSee('action="'.route('register.store').'"', false)
            ->assertSee('name="_token"', false);

        foreach (['ci', 'nombre_completo', 'fecha_nacimiento', 'telefono', 'email', 'ciudad_residencia', 'password', 'password_confirmation'] as $field) {
            $response->assertSee('name="'.$field.'"', false);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function registration_validation_happens_before_database_or_quarkus_access(): void
    {
        $this->from('/registro')->post('/registro', [
            'email' => 'invalido',
            'password' => 'debil',
            'password_confirmation' => 'distinta',
        ])->assertRedirect('/registro')->assertSessionHasErrors([
            'ci', 'nombre_completo', 'fecha_nacimiento', 'telefono', 'email', 'ciudad_residencia', 'password',
        ]);

        Http::assertNothingSent();
    }

    #[Test]
    public function registration_enforces_eight_digit_ci_real_full_name_and_adult_age(): void
    {
        $minorDate = now('America/La_Paz')->subYears(17)->toDateString();

        $this->from('/registro')->post('/registro', [
            'ci' => '1234abcd',
            'nombre_completo' => 'aaa',
            'fecha_nacimiento' => $minorDate,
            'telefono' => '78778387',
            'email' => 'paciente@example.test',
            'ciudad_residencia' => 'La Paz',
            'password' => 'ClaveSegura123',
            'password_confirmation' => 'ClaveSegura123',
        ])->assertRedirect('/registro')->assertSessionHasErrors([
            'ci', 'nombre_completo', 'fecha_nacimiento',
        ]);

        Http::assertNothingSent();
    }

    #[Test]
    public function registration_includes_ci_scanner_between_contact_and_verification(): void
    {
        $this->get('/registro')
            ->assertOk()
            ->assertSeeInOrder(['Identidad', 'Contacto', 'Escanear CI', 'Verificación'])
            ->assertSee('data-ci-scanner', false)
            ->assertSee('Capturar CI')
            ->assertSee('Selfie en vivo')
            ->assertSee('Reiniciar escaneo')
            ->assertSee('name="require_ci_verification"', false)
            ->assertSee(route('ci-scanner.process'), false)
            ->assertSee(route('ci-scanner.confirm'), false)
            ->assertSee(route('ci-scanner.verify'), false)
            ->assertSee(route('ci-scanner.reset'), false);
    }

    #[Test]
    public function ci_scanner_processes_in_memory_jpeg_and_confirms_bolivian_ci(): void
    {
        $img = imagecreatetruecolor(20, 12);
        ob_start();
        imagejpeg($img, null, 85);
        $jpegBinary = (string) ob_get_clean();
        imagedestroy($img);

        $dataUri = 'data:image/jpeg;base64,'.base64_encode($jpegBinary);

        $this->postJson(route('ci-scanner.process'), [
            'lado' => 'anverso',
            'imagen' => $dataUri,
            'ocr_texto' => "ESTADO PLURINACIONAL DE BOLIVIA\nCEDULA DE IDENTIDAD\nC.I. 7845123-1A\nNOMBRES: JUAN CARLOS PEREZ\n12/05/1995",
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'lado' => 'anverso',
                'anverso_capturado' => true,
                'ci' => '7845123',
                'complemento' => '1A',
                'ci_con_complemento' => '7845123-1A',
                'nombre' => 'Juan Carlos Perez',
            ]);

        $this->postJson(route('ci-scanner.process'), [
            'lado' => 'reverso',
            'imagen' => $dataUri,
            'ocr_texto' => "DOMICILIO: LA PAZ\n7845123",
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'lado' => 'reverso',
                'anverso_capturado' => true,
                'reverso_capturado' => true,
            ]);

        $this->postJson(route('ci-scanner.process'), [
            'imagen' => 'data:image/jpeg;base64,NO_ES_IMAGEN',
        ])->assertStatus(422);

        $this->postJson(route('ci-scanner.confirm'), [
            'ci' => '7845123-1a',
            'nombre' => 'Juan Carlos Pérez',
            'anverso_capturado' => true,
            'reverso_capturado' => false,
        ])->assertStatus(422);

        $this->postJson(route('ci-scanner.confirm'), [
            'ci' => '7845123-1a',
            'nombre' => 'Juan Carlos Pérez',
            'anverso_capturado' => true,
            'reverso_capturado' => true,
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'ci' => '7845123-1A',
                'ci_numerico' => '7845123',
                'nombre' => 'Juan Carlos Pérez',
                'anverso_capturado' => true,
                'reverso_capturado' => true,
            ]);
    }

    #[Test]
    public function ci_scanner_verifies_identity_with_java_microservice_and_enforces_registration_gate(): void
    {
        config()->set('services.ci_ocr.url', 'http://ocr.test:8081');
        config()->set('services.ci_ocr.key', 'test-secret');

        $img = imagecreatetruecolor(24, 16);
        ob_start();
        imagejpeg($img, null, 85);
        $jpegBinary = (string) ob_get_clean();
        $dataUri = 'data:image/jpeg;base64,'.base64_encode($jpegBinary);

        // 1. Verificación aprobada Nivel 1 + Nivel 2
        Http::fake([
            'http://ocr.test:8081/api/v1/ci/verificar' => Http::sequence()
                ->push([
                    'ok' => true,
                    'aprobado' => true,
                    'puntaje' => 100,
                    'similitud_facial' => 0.62,
                    'similitud_porcentaje' => 89,
                    'ci_detectado' => '7845123',
                    'nombre_detectado' => 'Juan Carlos Perez',
                    'checks' => [
                        'nitidez_ok' => true,
                        'rostro_en_ci' => true,
                        'rostro_en_selfie' => true,
                        'formato_boliviano' => true,
                        'vigencia_ok' => true,
                        'coincidencia_ci' => true,
                        'coincidencia_nombre' => true,
                        'coincidencia_facial' => true,
                        'qr_reverso_leido' => true,
                    ],
                    'motivos_rechazo' => [],
                    'message' => 'Verificación documental y biométrica aprobada (89% de coincidencia facial).',
                ], 200)
                ->push([
                    'ok' => true,
                    'aprobado' => false,
                    'puntaje' => 55,
                    'similitud_facial' => 0.14,
                    'similitud_porcentaje' => 27,
                    'checks' => ['coincidencia_facial' => false],
                    'motivos_rechazo' => ['El rostro de la selfie no coincide con la foto del CI.'],
                    'message' => 'La verificación no aprobó todas las pruebas.',
                ], 200)
                ->pushStatus(503),
        ]);

        $this->postJson(route('ci-scanner.verify'), [
            'anverso' => $dataUri,
            'reverso' => $dataUri,
            'selfie' => $dataUri,
            'ci' => '7845123',
            'nombre' => 'Juan Carlos Pérez',
            'fecha_nacimiento' => '1995-05-12',
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'aprobado' => true,
                'puntaje' => 100,
                'similitud_porcentaje' => 89,
            ])
            ->assertSessionHas('ci_scanner_confirmed.aprobado', true);

        // 2. Rechazo facial limpia confirmación previa en sesión
        $this->postJson(route('ci-scanner.verify'), [
            'anverso' => $dataUri,
            'reverso' => $dataUri,
            'selfie' => $dataUri,
            'ci' => '7845123',
            'nombre' => 'Juan Carlos Pérez',
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'aprobado' => false,
            ])
            ->assertSessionMissing('ci_scanner_confirmed');

        // 3. Falla del microservicio devuelve 503 controlado
        $this->postJson(route('ci-scanner.verify'), [
            'anverso' => $dataUri,
            'reverso' => $dataUri,
            'selfie' => $dataUri,
            'ci' => '7845123',
            'nombre' => 'Juan Carlos Pérez',
        ])->assertStatus(503);

        // 4. Registro desde formulario exige verificación previa aprobada
        $this->from('/registro')->post('/registro', [
            'require_ci_verification' => '1',
            'ci' => '7845123',
            'nombre_completo' => 'Juan Carlos Pérez',
            'fecha_nacimiento' => '1995-05-12',
            'telefono' => '78778387',
            'email' => 'paciente@example.test',
            'ciudad_residencia' => 'La Paz',
            'password' => 'ClaveSegura123',
            'password_confirmation' => 'ClaveSegura123',
        ])->assertRedirect('/registro')->assertSessionHasErrors('ci_verification');

        // 5. Reiniciar escaneo limpia la sesión
        $this->withSession(['ci_scanner_confirmed' => ['aprobado' => true]])
            ->postJson(route('ci-scanner.reset'))
            ->assertOk()
            ->assertSessionMissing('ci_scanner_confirmed');
    }

    #[Test]
    public function otp_screen_preserves_verify_resend_and_credential_request_forms(): void
    {
        $this->get('/verificar-correo')->assertOk()
            ->assertSee('action="'.route('verification.email.request').'"', false)
            ->assertSee('name="_token"', false);

        $response = $this->withSession([
            'registration_verification_token' => 'reto-opaco',
        ])->get('/verificar-correo')->assertOk()
            ->assertSee('action="'.route('verification.email.verify').'"', false)
            ->assertSee('action="'.route('verification.email.resend').'"', false);

        $this->assertGreaterThanOrEqual(2, substr_count($response->getContent(), 'name="_token"'));
        Http::assertNothingSent();
    }

    #[Test]
    public function otp_validation_rejects_malformed_codes_without_calling_quarkus(): void
    {
        $this->from('/verificar-correo')->post('/verificar-correo', ['code' => '12'])
            ->assertRedirect('/verificar-correo')
            ->assertSessionHasErrors('code');

        Http::assertNothingSent();
    }

    #[Test]
    public function otp_screen_does_not_render_a_secret_from_session(): void
    {
        $this->withSession([
            'registration_verification_token' => 'reto-opaco',
            'registration_masked_destination' => 'p***@example.invalid',
        ])->get('/verificar-correo')
            ->assertOk()
            ->assertDontSee('reto-opaco');
    }
}
