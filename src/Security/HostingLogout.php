<?php

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Event\LogoutEvent;

#[AsEventListener(event: LogoutEvent::class, dispatcher: 'security.event_dispatcher.main', priority: 128)]
final class HostingLogout
{
    public function __invoke(LogoutEvent $event): void
    {
        if ($event->getRequest()->attributes->getBoolean('_pcm_query_routing')) {
            $event->setResponse(new Response('', 204));
        }
    }
}
