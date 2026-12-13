<?php

namespace PackageManager\service;

use package\dependency\Dependency;
use RuntimeException;

final class FrameworkPackagePlan
{
    private int $attempts = 0;

    public static function compatible(string $version, array $manifest): bool
    {
        return version_compare($version, $manifest['minimum_awt_version'], '>=')
            && (empty($manifest['maximum_awt_version']) || version_compare($version, $manifest['maximum_awt_version'], '<='));
    }

    public function build(string $version, array $installed, array $releases): array
    {
        $this->attempts = 0;
        $choices = $active = $required = $dependents = [];
        foreach ($installed as $name => $package) {
            $current = $package->toArray();
            $current['dependencies'] = $package->getDependencies();
            if (isset($releases[$name])) $choices[$name][] = $releases[$name];
            if (self::compatible($version, $current)) $choices[$name][] = ['manifest' => $current];
            if (!$package->status) continue;

            $active[$name] = $choices[$name] ?? [];
            if ($package->system_package || $package->type === 0) $required[$name] = ['*'];
            foreach ($current['dependencies'] as $dependency) {
                $dependents[$dependency['name']][] = $name;
            }
        }

        $selected = $this->resolve($required, $active);
        if ($selected === null) {
            $protected = [];
            foreach ($required as $name => $constraints) {
                $protected[$name] = $constraints;
                if ($this->resolve($protected, $active) === null) {
                    throw new RuntimeException('AWT ' . $version . ' cannot keep system package ' . $name
                        . ' and its required dependencies active alongside the other system packages.');
                }
            }
        }
        foreach ($active as $name => $options) {
            if (isset($selected[$name])) {
                $required[$name] = ['*'];
                continue;
            }
            if (!$options) continue;
            $next = $this->resolve([$name => ['*']] + $required, $active);
            if ($next === null) continue;
            $required[$name] = ['*'];
            $selected = $next;
        }

        $disable = [];
        $visit = function (string $name) use (&$visit, &$disable, $selected, $dependents): void {
            if (isset($selected[$name]) || array_key_exists($name, $disable)) return;
            $disable[$name] = false;
            foreach ($dependents[$name] ?? [] as $dependent) $visit($dependent);
            unset($disable[$name]);
            $disable[$name] = true;
        };
        foreach (array_keys($active) as $name) $visit($name);

        // Update dormant packages only when their releases also resolve against installed packages.
        foreach ($choices as $name => $options) {
            if (isset($selected[$name]) || !isset($options[0]['source'])) continue;
            $next = $this->resolve([$name => ['*']], $choices, $selected);
            if ($next !== null) $selected = $next;
        }
        $ordered = $this->ordered($selected);
        $updates = array_filter($ordered, static fn(array $entry): bool => isset($entry['source']));
        return ['updates' => $updates, 'disable' => array_keys($disable)];
    }

    private function resolve(array $pending, array $choices, array $selected = []): ?array
    {
        while ($pending !== []) {
            $name = array_key_first($pending);
            $constraints = $pending[$name];
            unset($pending[$name]);

            if (isset($selected[$name])) {
                if (!$this->matches($selected[$name], $constraints)) return null;
                continue;
            }

            foreach ($choices[$name] ?? [] as $choice) {
                if (!$this->matches($choice, $constraints)) continue;
                if (++$this->attempts > 100000) throw new RuntimeException('Package version constraints exceed the update planning limit.');
                $dependencies = [];
                foreach ($choice['manifest']['dependencies'] as $dependency) {
                    $target = $dependency['name'];
                    $dependencies[$target] ??= $pending[$target] ?? [];
                    $dependencies[$target][] = $dependency['version'];
                }
                $solution = $this->resolve($dependencies + $pending, $choices, $selected + [$name => $choice]);
                if ($solution !== null) return $solution;
            }
            return null;
        }
        return $this->ordered($selected) === null ? null : $selected;
    }

    private function matches(array $choice, array $constraints): bool
    {
        foreach ($constraints as $constraint) {
            if (!Dependency::matchesVersion($choice['manifest']['version'], $constraint)) return false;
        }
        return true;
    }

    private function ordered(array $selected): ?array
    {
        $ordered = $visiting = [];
        $visit = function (string $name) use (&$visit, &$ordered, &$visiting, $selected): bool {
            if (isset($ordered[$name])) return true;
            if (isset($visiting[$name])) return false;
            $visiting[$name] = true;
            foreach ($selected[$name]['manifest']['dependencies'] as $dependency) {
                if (!$visit($dependency['name'])) return false;
            }
            unset($visiting[$name]);
            $ordered[$name] = $selected[$name];
            return true;
        };
        foreach (array_keys($selected) as $name) {
            if (!$visit($name)) return null;
        }
        return $ordered;
    }
}
