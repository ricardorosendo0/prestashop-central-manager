<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Input
{
    public static function json(Request $request, int $limit = 8192): array
    {
        if (strlen($request->getContent()) > $limit) {
            throw new HttpException(413, 'La solicitud supera el tamaño permitido.');
        }
        try {
            return $request->toArray();
        } catch (\JsonException|\Symfony\Component\HttpFoundation\Exception\JsonException) {
            throw new BadRequestHttpException('Se esperaba un objeto JSON.');
        }
    }

    public static function text(array $data, string $key, int $max): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) {
            throw new BadRequestHttpException("Campo inválido: $key.");
        }

        return trim($value);
    }

    public static function email(array $data): string
    {
        $email = strtolower(self::text($data, 'email', 180));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BadRequestHttpException('El correo electrónico es inválido.');
        }

        return $email;
    }

    public static function password(array $data): string
    {
        $password = $data['password'] ?? null;
        if (!is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72) {
            throw new BadRequestHttpException('La contraseña necesita al menos 12 caracteres y un máximo de 72 bytes.');
        }

        return $password;
    }
}
