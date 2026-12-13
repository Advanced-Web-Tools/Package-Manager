<?php

namespace PackageManager\service;

use admin\Admin;
use dbms\facade\DataBase;
use installer\framework\FrameworkReleaseSource;
use installer\framework\FrameworkUpdater;
use installer\framework\FrameworkVersion;
use package\facade\PackageFacade;
use RuntimeException;
use service\ServiceRepository;
use Throwable;

final class FrameworkUpdates
{
    public function __construct(
        private readonly FrameworkReleaseSource $releases = new FrameworkReleaseSource(),
        private readonly DependencyDownload $download = new DependencyDownload(),
    ) {}

    public function run(?Admin $actor = null): string
    {
        if ($actor !== null) Access::administrator($actor);
        $packages = new Packages();
        return $packages->locked(function () use ($actor, $packages): string {
            // Also exclude the native updater while the package plan is being applied.
            $lock = fopen(FRAMEWORK_STORAGE . 'framework-update.lock', 'c');
            if ($lock === false) throw new RuntimeException('Could not open the framework update lock.');
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Another framework update holds the lock.');
                return $this->update($actor, $packages);
            } finally {
                fclose($lock);
            }
        });
    }

    private function update(?Admin $actor, Packages $packages): string
    {
        $tag = $this->releases->latestTag();
        $target = ltrim($tag, 'v');
        $current = FrameworkVersion::current();
        if (version_compare($target, $current, '<=')) {
            return "Installed AWT {$current}. Latest GitHub release {$target}.";
        }

        $log = new ActionLog();
        $audit = $log->begin($actor, 'AWT', 'update');
        try {
            $facade = new PackageFacade();
            $installed = array_column($facade->getInstalled(), null, 'name');
            $candidates = $markets = [];
            foreach ($installed as $name => $package) {
                if ($package->type === 0 || ($package->system_package && !$package->status)) continue;
                $source = MarketplacePackageRepository::find($package->id);
                if ($source === null) continue;

                $market = Marketplace::fromSource($source, $this->download);
                $markets[$name] = new MarketplaceInstallation($market, frameworkVersion: $target);
                try {
                    $candidate = $markets[$name]->updateCandidate($package, (int) $source['storefront_id']);
                    if ($candidate !== null) $candidates[$name] = $candidate;
                } catch (Throwable $error) {
                    throw new RuntimeException('Could not check ' . $name . ' for AWT ' . $target . '. ' . $error->getMessage(), 0, $error);
                }
            }

            $plan = (new FrameworkPackagePlan())->build($target, $installed, $candidates);
            $message = $this->apply($packages, $facade, $log, $actor, $current, $tag, $installed, $markets, $plan);
        } catch (Throwable $error) {
            $log->finish($audit, 'failed', $error->getMessage());
            throw $error;
        }
        $log->finish($audit, 'success', $message);
        return $message;
    }

    private function apply(
        Packages $packages,
        PackageFacade $facade,
        ActionLog $log,
        ?Admin $actor,
        string $current,
        string $tag,
        array $installed,
        array $markets,
        array $plan,
    ): string {
        $stage = FRAMEWORK_STORAGE . 'package-framework-' . bin2hex(random_bytes(12));
        if (!mkdir($stage, 0700)) throw new RuntimeException('Could not create the framework update staging directory.');
        $release = new FrameworkRelease($this->releases, $tag, rtrim(ROOT, '/'), $stage);
        $frameworkChanged = $keepStage = false;
        $movers = [];
        try {
            $bytes = 0;
            foreach ($plan['updates'] as $name => &$update) {
                $update['path'] = $stage . '/package-' . $installed[$name]->id . '.zip';
                $markets[$name]->downloadCandidate($update, $update['path']);
                $bytes += filesize($update['path']);
                if ($bytes > 200 * 1024 * 1024) throw new RuntimeException('Package update archives exceed 200 MB.');
            }
            unset($update);

            $release->backup($current, $plan['disable'] ? ServiceRepository::getStoragePath() : null);
            $updater = new FrameworkUpdater(ROOT, $stage . '/updater.lock', $release);
            $message = (new DataBase())->transaction(function () use (
                $packages, $facade, $log, $actor, $installed, $plan, $updater, &$frameworkChanged, &$movers,
            ): string {
                $message = $updater->run();
                $frameworkChanged = true;

                foreach ($plan['disable'] as $name) {
                    $audit = $log->begin($actor, $name, 'disable');
                    $facade->disablePackage($installed[$name]->id);
                    $log->finish($audit, 'success', 'Disabled by the AWT update because the package or a required dependency is incompatible.');
                }
                foreach ($plan['updates'] as $name => $update) {
                    $mover = $movers[$name] = new PackageVersionMover('', PACKAGES);
                    $packages->applyFrameworkRelease($actor, $update, $mover);
                }
                return $message;
            });
        } catch (Throwable $error) {
            $failed = [];
            foreach (array_reverse($movers, true) as $name => $mover) {
                try {
                    $mover->finish(false);
                } catch (Throwable $restoreError) {
                    $failed[] = $name . ': ' . $restoreError->getMessage();
                }
            }
            if ($frameworkChanged) $failed = array_merge($failed, $release->restore());
            if ($failed) {
                $keepStage = true;
                throw new RuntimeException('Update rollback was incomplete. Framework backups remain in ' . $stage . '. '
                    . implode(', ', $failed) . '. Original error: ' . $error->getMessage(), 0, $error);
            }
            throw $error;
        } finally {
            if (!$keepStage) {
                foreach (new \FilesystemIterator($stage) as $file) @unlink($file->getPathname());
                @rmdir($stage);
            }
        }
        foreach ($movers as $name => $mover) {
            try {
                $mover->finish(true);
            } catch (Throwable $error) {
                error_log('PackageManager: could not remove the backup for ' . $name . '. ' . $error->getMessage());
            }
        }

        $updated = [];
        foreach ($plan['updates'] as $name => $update) $updated[] = $name . ' ' . $update['manifest']['version'];
        if ($updated) $message .= ' Packages updated: ' . implode(', ', $updated) . '.';
        if ($plan['disable']) $message .= ' Packages disabled: ' . implode(', ', $plan['disable']) . '.';
        return $message;
    }
}
