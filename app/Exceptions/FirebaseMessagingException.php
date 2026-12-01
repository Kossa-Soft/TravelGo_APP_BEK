<?php

namespace App\Exceptions;

use RuntimeException;

class FirebaseMessagingException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false, public readonly int $retryAfter = 0)
    {
        parent::__construct(self::label($reason));
    }

    public static function label(string $reason): string
    {
        return match ($reason) {
            'missing' => 'Сначала сохраните ключ Firebase.',
            'invalid_credentials' => 'Firebase отклонил учётные данные.',
            'permission_denied' => 'Firebase отклонил доступ к проекту. Проверьте роль сервисного аккаунта и включение FCM API.',
            'apple_credentials' => 'Firebase отклонил настройки APNs. Проверьте ключ Apple в консоли Firebase.',
            'unavailable' => 'Firebase временно недоступен.',
            'unregistered' => 'Токен устройства больше не зарегистрирован.',
            'wrong_project' => 'Токен устройства принадлежит другому проекту Firebase.',
            default => 'Firebase отклонил запрос.',
        };
    }
}
