<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Install/uninstall of the mapping table and the Document "item_add" handler.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Azureblob;

use CommonDBTM;
use CronTask;
use DBmysql;

final class Hook
{
    /** Mapping table: one row per document mirrored to Azure. */
    public const TABLE = 'glpi_plugin_azureblob_blobs';

    /** Max upload attempts before a queued row is marked as "error". */
    public const MAX_ATTEMPTS = 3;

    /**
     * Create the mapping table on install.
     */
    public static function install(): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = self::TABLE;
        if (!$DB->tableExists($table)) {
            $sql = "CREATE TABLE `{$table}` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `documents_id` int unsigned NOT NULL DEFAULT '0',
                `blob_name` varchar(512) DEFAULT NULL,
                `url` text,
                `mime` varchar(255) DEFAULT NULL,
                `size` bigint unsigned DEFAULT NULL,
                `status` varchar(20) NOT NULL DEFAULT 'done',
                `attempts` int unsigned NOT NULL DEFAULT '0',
                `last_attempt` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `documents_id` (`documents_id`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
            $DB->doQuery($sql);
        } else {
            // Upgrade path: add the async/queue columns if missing.
            if (!$DB->fieldExists($table, 'mime')) {
                $DB->doQuery("ALTER TABLE `{$table}` ADD COLUMN `mime` varchar(255) DEFAULT NULL");
            }
            if (!$DB->fieldExists($table, 'size')) {
                $DB->doQuery("ALTER TABLE `{$table}` ADD COLUMN `size` bigint unsigned DEFAULT NULL");
            }
            if (!$DB->fieldExists($table, 'status')) {
                $DB->doQuery("ALTER TABLE `{$table}` ADD COLUMN `status` varchar(20) NOT NULL DEFAULT 'done'");
            }
            if (!$DB->fieldExists($table, 'attempts')) {
                $DB->doQuery("ALTER TABLE `{$table}` ADD COLUMN `attempts` int unsigned NOT NULL DEFAULT '0'");
            }
            if (!$DB->fieldExists($table, 'last_attempt')) {
                $DB->doQuery("ALTER TABLE `{$table}` ADD COLUMN `last_attempt` timestamp NULL DEFAULT NULL");
            }
        }

        Config::install();

        // Async mirror task (runs every 5 min; only does work when async mode is
        // on and there are pending/error rows). register() is a no-op if it
        // already exists.
        CronTask::register(MirrorTask::class, 'Mirror', 5 * MINUTE_TIMESTAMP, [
            'comment' => 'Azure Blob async mirror',
            'mode'    => CronTask::MODE_INTERNAL,
        ]);

        return true;
    }

    /**
     * Drop the mapping table on uninstall.
     */
    public static function uninstall(): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($DB->tableExists(self::TABLE)) {
            $table = self::TABLE;
            $DB->doQuery("DROP TABLE `{$table}`");
        }

        Config::uninstall();

        if ($DB->tableExists('glpi_crontasks')) {
            $DB->delete('glpi_crontasks', ['itemtype' => MirrorTask::class]);
        }

        return true;
    }

    /**
     * "item_add" handler for Document: mirror the freshly uploaded file to
     * Azure Blob and record its link. Never throws — a storage failure must not
     * break the user's upload (the file already exists locally).
     *
     * @param CommonDBTM $item The created Document.
     */
    public static function documentAdd(CommonDBTM $item): void
    {
        try {
            if (!Config::isActive() || !Config::isConfigured()) {
                return;
            }

            $filepath = (string) ($item->fields['filepath'] ?? '');
            $doc_id   = (int) ($item->fields['id'] ?? 0);
            if ($filepath === '' || $doc_id === 0) {
                return;
            }

            // Allowed-types filter: skip silently when the extension is not in
            // the configured allow-list (this is an intentional skip, not an
            // error).
            $filename = (string) ($item->fields['filename'] ?? '');
            if (!Config::isTypeAllowed($filename, $filepath)) {
                return;
            }

            $mime       = (string) ($item->fields['mime'] ?? '');
            $now        = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
            $local_path = GLPI_DOC_DIR . '/' . $filepath;
            $size       = is_file($local_path) ? (int) filesize($local_path) : null;

            /** @var DBmysql $DB */
            global $DB;

            // Async mode: just queue it. The MirrorTask cron uploads it later
            // (and retries on failure), so a slow Azure never blocks the user.
            if (Config::isAsync()) {
                $DB->insert(self::TABLE, [
                    'documents_id'  => $doc_id,
                    'blob_name'     => $filepath,
                    'url'           => '',
                    'mime'          => $mime,
                    'size'          => $size,
                    'status'        => 'pending',
                    'attempts'      => 0,
                    'date_creation' => $now,
                ]);
                return;
            }

            // Synchronous mode: upload right now (blob name mirrors the GLPI
            // relative path to stay organized and collision-free).
            $url = AzureClient::upload($local_path, $filepath, $mime);
            if ($url === null) {
                Config::setLastError('Upload failed for "' . $filepath . '" (document #' . $doc_id . ').');
                return;
            }

            $DB->insert(self::TABLE, [
                'documents_id'  => $doc_id,
                'blob_name'     => $filepath,
                'url'           => $url,
                'mime'          => $mime,
                'size'          => $size,
                'status'        => 'done',
                'attempts'      => 1,
                'date_creation' => $now,
            ]);
        } catch (\Throwable $e) {
            trigger_error('[azureblob] ' . $e->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * "pre_item_purge" handler for Document: when enabled, delete the mirrored
     * blob(s) from Azure as the GLPI document is permanently removed, and drop
     * the mapping row. Never throws.
     *
     * @param CommonDBTM $item The Document being purged.
     */
    public static function documentPurge(CommonDBTM $item): void
    {
        try {
            if (!Config::isDeleteOnPurge() || !Config::isConfigured()) {
                return;
            }

            /** @var DBmysql $DB */
            global $DB;

            $doc_id = (int) ($item->fields['id'] ?? 0);
            if ($doc_id === 0 || !$DB->tableExists(self::TABLE)) {
                return;
            }

            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['documents_id' => $doc_id]]) as $row) {
                $blob = (string) ($row['blob_name'] ?? '');

                // Drop the mapping row only when the blob is actually gone, so a
                // failed delete (e.g. SAS without delete permission) can be
                // retried / inspected instead of silently losing the reference.
                if ($blob === '' || AzureClient::delete($blob)) {
                    $DB->delete(self::TABLE, ['id' => (int) $row['id']]);
                } else {
                    Config::setLastError('Delete failed for blob "' . $blob . '" (document #' . $doc_id . ').');
                }
            }
        } catch (\Throwable $e) {
            trigger_error('[azureblob] ' . $e->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Stats for the config status panel.
     *
     * @return array{total: int, pending: int, last_at: ?string, last_url: ?string}
     */
    public static function getStats(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return ['total' => 0, 'pending' => 0, 'last_at' => null, 'last_url' => null];
        }

        $total    = (int) countElementsInTable(self::TABLE, ['status' => 'done']);
        $pending  = (int) countElementsInTable(self::TABLE, ['status' => ['pending', 'error']]);
        $last_at  = null;
        $last_url = null;

        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['status' => 'done'], 'ORDER' => 'id DESC', 'LIMIT' => 1]) as $row) {
            $last_at  = $row['date_creation'] ?? null;
            $last_url = $row['url'] ?? null;
        }

        return ['total' => $total, 'pending' => $pending, 'last_at' => $last_at, 'last_url' => $last_url];
    }

    /**
     * Aggregated data for the dashboard page.
     *
     * @return array{
     *     done: int, pending: int, errors: int, total_bytes: int,
     *     last: list<array<string, mixed>>,
     *     per_day: array<string, int>,
     *     cron: ?array{id:int, state:int, lastrun:?string, frequency:int}
     * }
     */
    public static function getDashboardData(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $empty = [
            'done' => 0, 'pending' => 0, 'errors' => 0, 'total_bytes' => 0,
            'last' => [], 'per_day' => [], 'cron' => null,
        ];
        if (!$DB->tableExists(self::TABLE)) {
            return $empty;
        }

        $done    = (int) countElementsInTable(self::TABLE, ['status' => 'done']);
        $pending = (int) countElementsInTable(self::TABLE, ['status' => 'pending']);
        $errors  = (int) countElementsInTable(self::TABLE, ['status' => 'error']);

        // Total bytes mirrored.
        $total_bytes = 0;
        foreach ($DB->request([
            'SELECT' => ['SUM' => 'size AS total'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['status' => 'done'],
        ]) as $row) {
            $total_bytes = (int) ($row['total'] ?? 0);
        }

        // Last uploads.
        $last = [];
        foreach ($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['status' => 'done'],
            'ORDER' => 'id DESC',
            'LIMIT' => 10,
        ]) as $row) {
            $last[] = $row;
        }

        // Uploads per day (last 30 days).
        $per_day = [];
        foreach ($DB->request([
            'SELECT' => [
                new \Glpi\DBAL\QueryExpression('DATE(' . $DB->quoteName('date_creation') . ') AS ' . $DB->quoteName('d')),
                new \Glpi\DBAL\QueryExpression('COUNT(*) AS ' . $DB->quoteName('c')),
            ],
            'FROM'   => self::TABLE,
            'WHERE'  => [
                'status' => 'done',
                new \Glpi\DBAL\QueryExpression($DB->quoteName('date_creation') . ' >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)'),
            ],
            'GROUPBY' => 'd',
            'ORDER'   => 'd ASC',
        ]) as $row) {
            $per_day[(string) $row['d']] = (int) $row['c'];
        }

        // Mirror cron status.
        $cron = null;
        if ($DB->tableExists('glpi_crontasks')) {
            foreach ($DB->request([
                'FROM'  => 'glpi_crontasks',
                'WHERE' => ['itemtype' => MirrorTask::class, 'name' => 'Mirror'],
                'LIMIT' => 1,
            ]) as $row) {
                $cron = [
                    'id'        => (int) $row['id'],
                    'state'     => (int) $row['state'],
                    'lastrun'   => $row['lastrun'] ?? null,
                    'frequency' => (int) $row['frequency'],
                ];
            }
        }

        return [
            'done' => $done, 'pending' => $pending, 'errors' => $errors,
            'total_bytes' => $total_bytes, 'last' => $last,
            'per_day' => $per_day, 'cron' => $cron,
        ];
    }
}
