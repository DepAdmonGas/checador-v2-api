<?php

declare(strict_types=1);

namespace App\Services;

/** Test-only replacement for the external Telegram transport; never performs network I/O. */
final class TelegramService
{
    public function sendMessage(int $chatId, string $message, string $parseMode = 'HTML'): bool
    {
        if ($chatId < 1 || $parseMode !== 'HTML'
            || preg_match('/\b([0-9]{8})\b/', $message, $match) !== 1) return false;
        $GLOBALS['remote_capture_test_codes'][] = $match[1];
        return true;
    }
}
