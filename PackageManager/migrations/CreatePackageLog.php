<?php

namespace PackageManager\migrations;

use dbms\DBMS;
use dbms\facade\Field;
use dbms\interfaces\ISourceManager;

final class CreatePackageLog
{
    public static function up(int $packageId, ?ISourceManager $schema = null): void
    {
        $schema ??= DBMS::configure()->open()->schema();
        if ($schema->sourceExists('packagemanager_log')) {
            return;
        }

        $schema->define('packagemanager_log')->ownedBy($packageId)
            ->field(Field::INT('id')->primary()->generated())
            ->field(Field::INT('account_id')->nullable()->index())
            ->field(Field::VARCHAR('account_name', 255))
            ->field(Field::VARCHAR('package_name', 255))
            ->field(Field::VARCHAR('action', 32))
            ->field(Field::VARCHAR('outcome', 32))
            ->field(Field::TEXT('message'))
            ->field(Field::DATETIME('created_at')->index())
            ->foreignKey('fk_packagemanager_log_account', ['account_id'], 'awt_admin', ['id'], 'SET NULL')
            ->create();
    }
}
