<?php

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -20)]
final class ApiErrors
{
    public function __invoke(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $exception = $event->getThrowable();
        if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
            $event->setResponse(new JsonResponse(
                ['error' => $exception->getMessage() ?: 'Solicitud rechazada.'],
                $exception->getStatusCode(),
                $exception->getHeaders(),
            ));
        }
    }
}
