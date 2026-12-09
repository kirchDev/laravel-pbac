<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\PolicyStore;

final class PolicyCommand extends Command
{
    protected $signature = 'pbac:policy
        {--enable= : Enable the entry with this ID}
        {--disable= : Disable the entry with this ID}
        {--delete= : Delete the entry with this ID}
        {--force : Delete without asking for confirmation}';

    protected $description = 'List, enable, disable or delete stored access policies';

    public function handle(PolicyStore $policies): int
    {
        $actions = array_values(array_filter(
            ['enable', 'disable', 'delete'],
            fn (string $action): bool => $this->input->hasParameterOption('--'.$action, true),
        ));
        if ($actions === []) {
            $this->table(['ID', 'Name', 'Audience', 'Context', 'Enabled'], $policies->entries()->map(
                static fn (object $entry): array => [$entry->id, $entry->name, $entry->applies_to, $entry->context_type === null ? 'Global' : $entry->context_type.':'.$entry->context_id, $entry->enabled ? 'Yes' : 'No'],
            ));

            return self::SUCCESS;
        }
        if (count($actions) > 1) {
            $this->error('Choose only one of --enable, --disable or --delete.');

            return self::FAILURE;
        }

        $action = $actions[0];
        $id = $this->option($action);
        if ((! is_string($id) && ! is_int($id)) || $id === '') {
            $this->error("Pass a policy entry ID to --{$action}.");

            return self::FAILURE;
        }

        try {
            if ($action === 'delete') {
                if (! $this->option('force') && (! $this->input->isInteractive() || ! $this->confirm("Delete policy entry [{$id}]?"))) {
                    $this->error('Deletion requires confirmation or --force.');

                    return self::FAILURE;
                }
                $policies->delete($id);
                $message = 'Deleted';
            } else {
                $enabled = $action === 'enable';
                $policies->setEnabled($id, $enabled);
                $message = $enabled ? 'Enabled' : 'Disabled';
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info("{$message} policy entry [{$id}].");

        return self::SUCCESS;
    }
}
