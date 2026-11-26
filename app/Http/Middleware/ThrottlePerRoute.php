<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:N,M` con un contador por ruta. El de Laravel usa uno solo por
 * cuenta para todas las rutas limitadas: los eventos de métricas (60 por
 * minuto) agotaban el límite de "Estoy en el súper" (6) o del cambio de email.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $scope = $route ? implode('|', $route->methods()).' '.$route->uri() : '';

        return sha1($scope.'|'.parent::resolveRequestSignature($request));
    }
}
