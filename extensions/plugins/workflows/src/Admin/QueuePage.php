<?php

declare(strict_types=1);

namespace CmsWorkflows\Admin;

use Cms\Extension\Api\PluginContext;
use CmsWorkflows\ApprovalGuard;
use CmsWorkflows\Listeners;
use CmsWorkflows\Store;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * "Waiting for my review" (permission content.view): the open rounds whose
 * current level waits on the signed-in user. Holders of workflows.manage
 * also see every open round.
 */
final class QueuePage
{
    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $me = $context->users()->current()['uuid'] ?? null;
        $manager = $context->users()->can('workflows.manage');
        $store = new Store($context);
        $now = $context->clock()->now()->getTimestamp();
        $mine = [];
        $all = [];
        foreach ($store->openRounds() as $round) {
            $pending = Listeners::pending($round, $store->approvals($round['id'], $round['revision']));
            $level = $round['levels'][$round['level']] ?? null;
            if ($level === null) {
                continue;
            }
            $hours = intdiv(max(0, $now - Store::time($round['level_started_at'])->getTimestamp()), 3600);
            $row = [
                'item' => $round['item'],
                'title' => $round['title'],
                'type' => $round['type'],
                'language' => $round['language'],
                'link' => Listeners::link($round),
                'level' => $round['level'] + 1,
                'levels' => count($round['levels']),
                'level_name' => ApprovalGuard::name($level, '', $context->site()->defaultLanguage),
                'level_names' => $level['name'],
                'waiting' => $hours,
                'late' => $hours >= $level['hours'],
                'since' => Store::time($round['level_started_at']),
                'pending' => count($pending),
            ];
            if ($me !== null && in_array($me, $pending, true)) {
                $mine[] = $row;
            }
            if ($manager) {
                $all[] = $row;
            }
        }

        return $context->http()->admin($request, '@workflows/admin/queue.html.twig', [
            'mine' => $mine,
            'all' => $all,
            'manager' => $manager,
        ]);
    }
}
