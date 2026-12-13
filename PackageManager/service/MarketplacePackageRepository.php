<?php

namespace PackageManager\service;

use dbms\facade\DataBase;
use package\model\repository\PackageRepository;
use RuntimeException;

final class MarketplacePackageRepository extends PackageRepository
{
    public function __construct(private readonly array $source)
    {
        parent::__construct();
    }

    public function newPackage(array $data): ?int
    {
        return $this->database()->transaction(function () use ($data): int {
            $id = parent::newPackage($data);
            if (!$id) throw new RuntimeException('Could not register the Marketplace package.');
            $this->saveSource($id);
            return $id;
        });
    }

    public function updatePackage(int $id, array $data): bool
    {
        return $this->database()->transaction(function () use ($id, $data): bool {
            if (!parent::updatePackage($id, $data)) return false;
            $this->saveSource($id);
            return true;
        });
    }

    private function saveSource(int $id): void
    {
        if (!self::find($id)) {
            $this->insertSource($id);
            return;
        }
        $this->database()->source('packagemanager_marketplace')->whereEquals('package_id', $id)->update($this->source);
    }

    public function insertSource(int $id): void
    {
        $this->database()->source('packagemanager_marketplace')->insert(['package_id' => $id] + $this->source);
    }

    public static function find(int $id): ?array
    {
        return (new DataBase())->source('packagemanager_marketplace')->whereEquals('package_id', $id)->first();
    }
}
