<?php

namespace PackageManager\migrations;

use dbms\DBMS;
use dbms\facade\Field;
use dbms\interfaces\ISourceManager;

final class CreateMarketplaceSources
{
    public static function up(int $packageId, ?ISourceManager $schema = null): void
    {
        $schema ??= DBMS::configure()->open()->schema();
        if ($schema->sourceExists('packagemanager_marketplace')) {
            return;
        }

        $schema->define('packagemanager_marketplace')->ownedBy($packageId)
            ->field(Field::INT('package_id')->primary())
            ->field(Field::INT('storefront_id'))
            ->field(Field::INT('release_id'))
            ->field(Field::TEXT('latest_url'))
            ->field(Field::TEXT('download_url'))
            ->foreignKey('fk_packagemanager_marketplace_package', ['package_id'], 'awt_package', ['id'], 'CASCADE')
            ->create();
    }
}
