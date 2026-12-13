<?php

namespace PackageManager\cli;

use cli\interfaces\CLICommand;
use PackageManager\service\FrameworkUpdates;
use Throwable;

final class FrameworkUpdateCommand implements CLICommand
{
    private string $message = '';

    public function __construct(private readonly FrameworkUpdates $updates = new FrameworkUpdates()) {}

    public function getCommand(): string { return 'package_framework_update'; }

    public function getHelp(): string
    {
        return 'Update AWT and reconcile installed packages. Usage: php awt package_framework_update';
    }

    public function getArguments(): array { return []; }

    public function execute(string $command, array $args = []): void
    {
        if ($args !== []) {
            $this->message = $this->getHelp();
            return;
        }
        try {
            $this->message = $this->updates->run();
        } catch (Throwable $error) {
            $this->message = 'Coordinated update failed. ' . $error->getMessage();
        }
    }

    public function result(): string { return $this->message; }
}
