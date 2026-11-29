<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class QueuePollingSessionTest extends TestCase
{
    #[DataProvider('polls')]
    public function test_polling_preserves_form_return_url_and_flash_until_normal_navigation(string $name, array $headers): void
    {
        Route::middleware('web')->get('/_test/queue-session/form', function () {
            session()->flash('success', 'Confirmación ficticia conservada');

            return 'Formulario';
        });
        Route::middleware('web')->get('/_test/queue-session/poll', fn () => response()->json(['previous' => session()->previousUrl()]))->name($name);
        Route::middleware('web')->get('/_test/queue-session/result', fn () => session('success', 'Sin confirmación'));
        $this->get('/_test/queue-session/form')->assertOk();
        $this->getJson('/_test/queue-session/poll', $headers)->assertOk()->assertJsonPath('previous', url('/_test/queue-session/form'));
        $this->getJson('/_test/queue-session/poll', $headers)->assertOk()->assertJsonPath('previous', url('/_test/queue-session/form'));
        $this->get('/_test/queue-session/result')->assertOk()->assertSee('Confirmación ficticia conservada');
        $this->get('/_test/queue-session/result')->assertOk()->assertSee('Sin confirmación');
    }

    public static function polls(): array
    {
        return [
            'paciente' => ['paciente.seguimiento', []],
            'secretaria' => ['secretaria.seguimiento', []],
            'medico' => ['medico.seguimiento', []],
            'administracion' => ['administracion.seguimiento', []],
            'fragmento html' => ['test.fragment', ['X-Clinical-Refresh' => '1']],
        ];
    }
}
