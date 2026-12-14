<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Sopheak\Core\Services\RecordConfigService;

/**
 * Deletes webhook delivery rows older than a retention, in batches (sp-api-go `clean-webhook-deliveries`).
 */
class CleanWebhookDeliveriesCommand extends Command
{
    private const string TABLE = 'sp_webhook_deliveries';

    private const int MAX_BATCH = 100000;

    protected $signature = 'sp-api:clean-webhook-deliveries
                            {--dry-run : Show what would be deleted without actually deleting}
                            {--force : Force deletion without confirmation}
                            {--days= : Override retention days from config}
                            {--batch-size=1000 : Number of records to delete per batch}';

    /**
     * The deprecated old-prefix name stays registered as an alias (SPAPI-145); see CleanAuditLogsCommand.
     *
     * @var list<string>
     */
    protected $aliases = ['sp-laravel-api:clean-webhook-deliveries'];

    protected $description = 'Clean old webhook deliveries based on retention configuration';

    public function handle(): int
    {
        if (!(bool) config('webhooks.enabled', false)) {
            $this->error('The webhooks module is disabled (SP_LARAVEL_API_WEBHOOKS_ENABLED): there is nothing to clean.');

            return self::FAILURE;
        }

        $daysOption = $this->option('days');
        if (null !== $daysOption && '' !== trim((string) $daysOption)) {
            if (1 !== preg_match('/^-?\d+$/', trim((string) $daysOption))) {
                $this->error('--days must be a whole number.');

                return self::FAILURE;
            }

            $days = (int) $daysOption;
        } else {
            $days = RecordConfigService::webhookRetentionDays() ?? 0;
            if (0 === $days) {
                $this->error('No retention period configured. Set SP_LARAVEL_API_WEBHOOKS_RETENTION_DAYS or use --days option.');

                return self::FAILURE;
            }
        }

        if ($days <= 0) {
            $this->error('Retention days must be greater than 0.');

            return self::FAILURE;
        }

        $batchOption = trim((string) $this->option('batch-size'));
        $batchSize = 1 === preg_match('/^\d+$/', $batchOption) ? (int) $batchOption : 0;
        if ($batchSize < 1 || $batchSize > self::MAX_BATCH) {
            $this->error(sprintf('--batch-size must be between 1 and %d.', self::MAX_BATCH));

            return self::FAILURE;
        }

        $isDryRun = (bool) $this->option('dry-run');
        $isForced = (bool) $this->option('force');
        $cutoff = Carbon::now()->subDays($days);

        $this->info('Webhook Delivery Cleanup');
        $this->info('========================');
        $this->line(sprintf('Retention period: %d days', $days));
        $this->line('Cutoff date: ' . $cutoff->format('Y-m-d H:i:s'));
        $this->line('Batch size: ' . $batchSize);

        if ($isDryRun) {
            $this->warn('DRY RUN MODE - No data will be deleted');
        }

        $total = DB::table(self::TABLE)->where('created_at', '<', $cutoff)->count();

        if (0 === $total) {
            $this->info(sprintf('No webhook deliveries found older than %d days.', $days));

            return self::SUCCESS;
        }

        $this->line('Records to be deleted: ' . $total);

        if ($isDryRun) {
            $this->info(sprintf('DRY RUN: Would delete %d webhook deliveries.', $total));

            return self::SUCCESS;
        }

        if (!$isForced) {
            if (!$this->input->isInteractive()) {
                $this->error('Pass --force to run without a prompt.');

                return self::FAILURE;
            }

            if (!$this->confirm(sprintf('Are you sure you want to delete %d webhook deliveries?', $total))) {
                $this->info('Operation cancelled.');

                return self::SUCCESS;
            }
        }

        $deleted = 0;

        do {
            // Select the keys first, then delete by key: a plain DELETE ... LIMIT is not portable across drivers.
            $ids = DB::table(self::TABLE)->where('created_at', '<', $cutoff)->limit($batchSize)->pluck('id')->all();
            $batchDeleted = [] === $ids ? 0 : DB::table(self::TABLE)->whereIn('id', $ids)->delete();
            $deleted += $batchDeleted;
        } while ($batchDeleted > 0);

        $this->info(sprintf('Successfully deleted %d webhook deliveries.', $deleted));
        $this->line('Remaining webhook deliveries: ' . DB::table(self::TABLE)->count());

        return self::SUCCESS;
    }
}
