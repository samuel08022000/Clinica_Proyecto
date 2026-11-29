<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

final class StartClinicalSession extends StartSession
{
    public function __construct(SessionManager $manager, CacheFactory $cache)
    {
        parent::__construct($manager, fn () => $cache);
    }

    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        $readOnlyPoll = $request->isMethod('GET') && (
            $request->routeIs('secretaria.derivaciones.notices', 'secretaria.cupos.notices', 'medico.cupos.notices',
                'paciente.seguimiento', 'secretaria.seguimiento', 'medico.seguimiento', 'administracion.seguimiento')
            || $request->header('X-Clinical-Refresh') === '1'
        );
        if (! $readOnlyPoll) {
            return parent::handleStatefulRequest($request, $session, $next);
        }

        // Polling authenticates without aging flash or changing the form's previous URL.
        $request->setLaravelSession($this->startSession($request, $session));

        return $next($request);
    }
}
