<?php

namespace App\Command;

use App\Telegram\BotClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:telegram:setup', description: 'Configure the bot menu and authenticated webhook from private environment variables.')]
final class TelegramSetupCommand extends Command
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly string $appUrl,
        private readonly string $ownerId,
        private readonly string $webhookSecret,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (filter_var($this->appUrl, FILTER_VALIDATE_URL) === false || parse_url($this->appUrl, PHP_URL_SCHEME) !== 'https'
            || !preg_match('/^[1-9][0-9]*$/D', $this->ownerId)
            || !preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $this->webhookSecret)) {
            $io->error('Set an HTTPS APP_URL, numeric TELEGRAM_OWNER_ID and random TELEGRAM_WEBHOOK_SECRET (32+ characters).');
            return Command::FAILURE;
        }
        $me = $this->bot->call('getMe');
        $this->bot->call('setChatMenuButton', ['menu_button' => [
            'type' => 'web_app', 'text' => 'Відкрити Lotto', 'web_app' => ['url' => $this->appUrl],
        ]]);
        $this->bot->call('setMyCommands', ['commands' => [['command' => 'start', 'description' => 'Відкрити особистий Lotto']]]);
        $this->bot->call('setWebhook', [
            'url' => rtrim($this->appUrl, '/').'/telegram/webhook',
            'secret_token' => $this->webhookSecret,
            'allowed_updates' => ['message'],
            'max_connections' => 2,
        ]);
        $io->success('Configured @'.$me['username'].'. Open its private chat and press Start.');
        $io->note('For a profile Launch App button and ?startapp links, also set Main Mini App in @BotFather.');
        return Command::SUCCESS;
    }
}
