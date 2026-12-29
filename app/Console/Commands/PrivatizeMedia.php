<?php

namespace App\Console\Commands;

use App\Services\ProtectedFilePrivatizer;
use Illuminate\Console\Command;

class PrivatizeMedia extends Command
{
    protected $signature = 'media:privatize {--dry-run : Report only; do not copy, delete or update rows}';

    protected $description = 'Move protected media to private storage, verify SHA-256 and remove verified public copies';

    public function handle(ProtectedFilePrivatizer $privatizer): int
    {
        $dry = (bool) $this->option('dry-run');
        $report = $privatizer->run($dry);

        $this->table(['Metric', 'Count'], [
            ['Copied', $report['copied']],
            ['Removed public copies', $report['removed_public']],
            ['Already private', $report['existing']],
            ['Missing', $report['missing']],
            ['Failed', $report['failed']],
            ['Hash conflicts', $report['conflict']],
            ['Malformed paths', $report['skipped']],
            ['External URLs (not private files)', $report['external']],
            ['Unresolved (blocking)', $report['unresolved']],
        ]);

        foreach ($report['issues'] as $issue) {
            $this->warn(sprintf('[%s] %s.%s id=%d path=%s %s', $issue['status'], $issue['table'], $issue['field'], $issue['id'], $issue['path'], $issue['message'] ?? ''));
        }
        if ($dry) {
            $this->info('Dry run: no files or database rows were changed.');
        }
        if ($report['unresolved'] > 0) {
            $this->error('Protected media migration is incomplete. Resolve the issues above and run the command again.');

            return self::FAILURE;
        }
        $this->info('All protected media references are safe.');

        return self::SUCCESS;
    }
}
