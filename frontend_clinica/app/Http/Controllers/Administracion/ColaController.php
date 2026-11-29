<?php

namespace App\Http\Controllers\Administracion;

use App\Http\Controllers\Controller;
use App\Http\Requests\Administracion\AgendaInsightsRequest;
use Illuminate\Http\RedirectResponse;

class ColaController extends Controller
{
    public function index(AgendaInsightsRequest $request): RedirectResponse
    {
        return redirect()->route('administracion.agendas.index', $request->safe()->only(['medico', 'especialidad', 'periodo', 'fecha']));
    }
}
