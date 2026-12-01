<?php

namespace App\Telegram;

final class TelegramException extends \RuntimeException
{
    public function __construct(public readonly int $errorCode = 0, public readonly int $retryAfter = 0)
    {
        parent::__construct('Telegram request failed (code '.$errorCode.').');
    }
}
