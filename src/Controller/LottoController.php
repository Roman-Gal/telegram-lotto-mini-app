<?php

namespace App\Controller;

use App\Lotto\RunStore;
use App\Lotto\Simulator;
use App\Security\TelegramAuth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class LottoController extends AbstractController
{
    #[Route('/', methods: ['GET'])]
    public function index(Request $request, TelegramAuth $auth): Response
    {
        return $this->render('lotto.html.twig', ['demo' => $auth->isDemo($request)]);
    }

    #[Route('/api/cabinet', methods: ['GET'])]
    public function cabinet(Request $request, TelegramAuth $auth, RunStore $store): JsonResponse
    {
        $user = $auth->user($request);
        return $this->json(['user' => $user, 'runs' => $store->history($user['id'])]);
    }

    #[Route('/api/runs', methods: ['POST'])]
    public function create(Request $request, TelegramAuth $auth, Simulator $simulator, RunStore $store): JsonResponse
    {
        $user = $auth->user($request);
        $body = $request->toArray();
        $store->consume($user['id'], 'create', 10, 60);
        $mode = $body['mode'] ?? 'foreground';
        $notify = $body['notify'] ?? false;
        if (!in_array($mode, ['foreground', 'background'], true) || !is_bool($notify) || ($notify && $mode !== 'background')) {
            throw new BadRequestHttpException('Некоректний режим симуляції або сповіщення.');
        }
        return $this->json($store->create($user['id'], $simulator->ticket($body['ticket'] ?? null), $mode, $notify), 201);
    }

    #[Route('/api/runs/{id}', requirements: ['id' => '[a-f0-9]{32}'], methods: ['GET'])]
    public function show(string $id, Request $request, TelegramAuth $auth, RunStore $store): JsonResponse
    {
        return $this->json($store->find($auth->user($request)['id'], $id));
    }

    #[Route('/api/runs/{id}/{action}', requirements: ['id' => '[a-f0-9]{32}', 'action' => 'advance|stop|pause|resume'], methods: ['POST'])]
    public function change(string $id, string $action, Request $request, TelegramAuth $auth, Simulator $simulator, RunStore $store): JsonResponse
    {
        $user = $auth->user($request);
        $store->consume($user['id'], 'batch', 12, 1);
        $version = $request->toArray()['version'] ?? null;
        if (!is_int($version) || $version < 0) {
            throw new BadRequestHttpException('Потрібна коректна версія симуляції.');
        }
        return $this->json($store->mutate($user['id'], $id, $version, static function (array $run) use ($action, $simulator): array {
            if ($action === 'advance') {
                if (($run['mode'] ?? 'foreground') === 'background') {
                    throw new ConflictHttpException('Цю симуляцію обчислює сервер.');
                }
                return $simulator->advance($run);
            }
            if (in_array($action, ['pause', 'resume'], true)) {
                if (($run['mode'] ?? '') !== 'background') {
                    throw new ConflictHttpException('Ця дія доступна для фонової симуляції.');
                }
                if ($action === 'pause' && $run['status'] === 'running') {
                    $run['status'] = 'paused';
                } elseif ($action === 'resume' && $run['status'] === 'paused') {
                    $run['status'] = 'running';
                }
            } elseif (in_array($run['status'], ['running', 'paused'], true)) {
                $run['status'] = 'stopped';
            }
            return $run;
        }));
    }
}
