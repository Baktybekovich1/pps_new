<?php

namespace App\Exception;

/**
 * The person may not sign in. The message is shown to them, errorCode tells
 * the site which case it is.
 */
class BilimtrackLoginDenied extends \RuntimeException
{
    private function __construct(
        public readonly int    $status,
        public readonly string $errorCode,
        string                 $message,
    )
    {
        parent::__construct($message);
    }

    public static function codeInvalid(): self
    {
        return new self(401, 'code_invalid', 'Ссылка для входа устарела или уже использована. Войдите ещё раз.');
    }

    public static function notTeacher(): self
    {
        return new self(403, 'not_teacher', 'Рейтинг ППС доступен только преподавателям.');
    }

    public static function linkReview(): self
    {
        return new self(409, 'link_review', 'В рейтинге уже есть похожий аккаунт. Администратор проверит, ваш ли он, и откроет вход.');
    }
}
