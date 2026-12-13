<?php

namespace PackageManager\service;

use admin\Admin;
use dbms\facade\DataBase;

class ActionLog
{
    public function begin(?Admin $actor, string $package, string $action): int
    {
        $name = $actor === null ? 'AWT automation' : Access::actor($actor);
        $id = (new DataBase())->source('packagemanager_log')->insert([
            'account_id' => $actor?->id, 'account_name' => $name,
            'package_name' => $package, 'action' => $action, 'outcome' => 'pending',
            'message' => 'Action started.', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if (!$id) throw new \RuntimeException('Unable to record this action. No change was started.');
        return $id;
    }

    public function finish(int $id, string $outcome, string $message, ?string $packageName = null): void
    {
        $values = ['outcome' => $outcome, 'message' => $message];
        if ($packageName !== null) $values['package_name'] = $packageName;
        $database = new DataBase();
        if (!$database->updateMatching($database->source('packagemanager_log')->whereEquals('id', $id), $values)) throw new \RuntimeException('Action ran, but its log outcome could not be saved. Review installed packages before retrying.');
    }

    public function history(Admin $actor, int $page = 1, int $limit = 26): array
    {
        Access::administrator($actor);
        if ($page < 1 || $page > 1000000 || !in_array($limit, [5, 26], true)) throw new \InvalidArgumentException('Invalid log page.');
        return (new DataBase())->source('packagemanager_log')
            ->select(['account_name', 'package_name', 'action', 'outcome', 'message', 'created_at'])
            ->orderByDescending('id')->limit($limit, ($page - 1) * 25)->get();
    }
}
