<?php

namespace App\Installation;

use Symfony\Component\HttpFoundation\Request;

final class HostingRequest
{
    public static function adapt(Request $request): Request
    {
        $route = $request->query->all()['route'] ?? null;
        if ($route !== null) {
            if (!is_string($route) || !preg_match('~\A/(?!/)[a-z0-9/_-]{0,240}\z~i', $route)) {
                throw new \InvalidArgumentException('Invalid route.');
            }
            $server = $request->server->all();
            $server['REQUEST_URI'] = $request->getBasePath().'/index.php'.$route;
            $request = $request->duplicate(server: $server);
        }
        $request->attributes->set('_pcm_query_routing', true);

        return $request;
    }
}
