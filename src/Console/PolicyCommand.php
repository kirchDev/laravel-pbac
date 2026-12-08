<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\PolicyStore;

final class PolicyCommand extends Command
{
    protected $signature = 'pbac:policy {--disable= : Disable the entry with this ID}';

    protected $description = 'List stored access policies or disable one entry';

    public function handle(PolicyStore $policies): int
    {
        $id = $this->option('disable');
        if (is_string($id) || is_int($id)) {
            try {
                $policies->setEnabled($id, false);
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            $this->info("Disabled policy entry [{$id}].");

            return self::SUCCESS;
        }

        $this->table(['ID', 'Name', 'Audience', 'Context', 'Enabled'], $policies->entries()->map(
            static fn (object $entry): array => [$entry->id, $entry->name, $entry->applies_to, $entry->context_type === null ? 'Global' : $entry->context_type.':'.$entry->context_id, $entry->enabled ? 'Yes' : 'No'],
        ));

        return self::SUCCESS;
    }
}
