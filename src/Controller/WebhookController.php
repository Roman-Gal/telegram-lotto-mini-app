<?php

namespace App\Controller;

use App\Telegram\BotClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class WebhookController
{
    public function __construct(
        private readonly string $webhookSecret,
        private readonly string $ownerId,
        private readonly string $appUrl,
    ) {}

    #[Route('/telegram/webhook', methods: ['POST'])]
    public function __invoke(Request $request, BotClient $bot): JsonResponse
    {
        if ($this->webhookSecret === '' || !hash_equals($this->webhookSecret, $request->headers->get('X-Telegram-Bot-Api-Secret-Token', ''))) {
            throw new AccessDeniedHttpException();
        }
        $message = $request->toArray()['message'] ?? [];
        if (($message['chat']['type'] ?? '') !== 'private'
            || (string) ($message['from']['id'] ?? '') !== $this->ownerId
            || (string) ($message['chat']['id'] ?? '') !== $this->ownerId) {
            return new JsonResponse(['ok' => true]);
        }
        if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)?(?:\s|$)/', $message['text'] ?? '')) {
            $bot->call('sendMessage', [
                'chat_id' => $this->ownerId,
                'text' => 'Твій особистий Lotto. Вибери шість чисел і перевір, скільки розіграшів знадобиться для повного збігу.',
                'reply_markup' => ['inline_keyboard' => [[['text' => 'Відкрити Lotto', 'web_app' => ['url' => $this->appUrl]]]]],
            ]);
        }
        return new JsonResponse(['ok' => true]);
    }
}
