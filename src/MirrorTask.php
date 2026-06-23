<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Async mirror CronTask. When the "async" mode is enabled, uploads are queued
 * (rows with status=pending) instead of being sent during the user's request;
 * this task drains the queue and retries failures up to Hook::MAX_ATTEMPTS.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Azureblob;

use CommonGLPI;
use CronTask;
use DBmysql;

final class MirrorTask extends CommonGLPI
{
    public static function getTypeName($nb = 0): string
    {
        return __('Azure Blob Storage', 'azureblob');
    }

    /**
     * Cron task description shown on Setup > Automatic actions.
     *
     * @param string $name
     * @return array{description: string}
     */
    public static function cronInfo($name): array
    {
        return [
            'description' => __('Envia ao Azure os arquivos pendentes (modo assíncrono) e re-tenta as falhas.', 'azureblob'),
        ];
    }

    /**
     * Drain the pending/error queue.
     *
     * @return int >0 when work was done, 0 when idle.
     */
    public static function cronMirror(CronTask $task): int
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!Config::isConfigured() || !$DB->tableExists(Hook::TABLE)) {
            return 0;
        }

        $processed = 0;
        $rows = $DB->request([
            'FROM'  => Hook::TABLE,
            'WHERE' => [
                'status'   => ['pending', 'error'],
                'attempts' => ['<', Hook::MAX_ATTEMPTS],
            ],
            'LIMIT' => 100,
        ]);

        foreach ($rows as $row) {
            $id       = (int) $row['id'];
            $blob     = (string) $row['blob_name'];
            $mime     = (string) ($row['mime'] ?? '');
            $attempts = (int) $row['attempts'] + 1;
            $local    = GLPI_DOC_DIR . '/' . $blob;
            $now      = date('Y-m-d H:i:s');

            $url = is_file($local) ? AzureClient::upload($local, $blob, $mime) : null;

            if ($url !== null) {
                $DB->update(Hook::TABLE, [
                    'url'          => $url,
                    'status'       => 'done',
                    'attempts'     => $attempts,
                    'last_attempt' => $now,
                ], ['id' => $id]);
                $task->addVolume(1);
                $processed++;
            } else {
                $DB->update(Hook::TABLE, [
                    'status'       => ($attempts >= Hook::MAX_ATTEMPTS) ? 'error' : 'pending',
                    'attempts'     => $attempts,
                    'last_attempt' => $now,
                ], ['id' => $id]);
                Config::setLastError(sprintf('Async upload failed for "%s" (tentativa %d).', $blob, $attempts));
            }
        }

        return $processed > 0 ? 1 : 0;
    }
}
