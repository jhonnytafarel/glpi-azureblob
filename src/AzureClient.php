<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Tiny Azure Blob Storage client. Uploads a local file with a single signed
 * HTTP PUT (the "Put Blob" REST operation). No Azure SDK required.
 *
 *   PUT {account}/{container}/{blob}{sas}
 *   x-ms-blob-type: BlockBlob
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Azureblob;

final class AzureClient
{
    /**
     * Upload a local file to the configured Azure Blob container.
     *
     * @param string $local_path Absolute path of the file on disk.
     * @param string $blob_name  Target blob name (may contain "/" segments).
     * @param string $mime       Content-Type to store on the blob.
     *
     * @return string|null The public blob url (without SAS) on success, or null
     *                     on failure.
     */
    public static function upload(string $local_path, string $blob_name, string $mime): ?string
    {
        if (!is_file($local_path)) {
            return null;
        }

        $container   = Config::getContainer();
        $encoded     = self::encodeBlobName($blob_name);
        $upload_url  = Config::getAccountUrl() . '/' . $container . '/' . $encoded . Config::getSasToken();
        $public_url  = Config::getPublicBase() . '/' . $container . '/' . $encoded;

        $handle = fopen($local_path, 'rb');
        if ($handle === false) {
            return null;
        }

        $ch = curl_init($upload_url);
        curl_setopt_array($ch, [
            CURLOPT_PUT            => true,
            CURLOPT_INFILE         => $handle,
            CURLOPT_INFILESIZE     => (int) filesize($local_path),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'x-ms-blob-type: BlockBlob',
                'Content-Type: ' . ($mime !== '' ? $mime : 'application/octet-stream'),
            ],
            CURLOPT_TIMEOUT        => 120,
        ]);

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error    = curl_error($ch);
        curl_close($ch);
        fclose($handle);

        // "Put Blob" returns 201 Created on success.
        if ($status === 201) {
            return $public_url;
        }

        trigger_error(
            sprintf(
                '[azureblob] upload failed (HTTP %d) for "%s": %s %s',
                $status,
                $blob_name,
                $error,
                is_string($response) ? substr($response, 0, 300) : ''
            ),
            E_USER_WARNING
        );
        return null;
    }

    /**
     * Delete a blob from the configured container.
     *
     * @return bool True when the blob is gone (deleted, or already absent).
     */
    public static function delete(string $blob_name): bool
    {
        if (!Config::isConfigured() || $blob_name === '') {
            return false;
        }

        $url = Config::getAccountUrl() . '/' . Config::getContainer() . '/'
            . self::encodeBlobName($blob_name) . Config::getSasToken();

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        // 202 Accepted = deleted; 404 = already gone (both are "success").
        if ($status === 202 || $status === 404) {
            return true;
        }

        trigger_error(
            sprintf(
                '[azureblob] delete failed (HTTP %d) for "%s": %s %s',
                $status,
                $blob_name,
                $error,
                is_string($response) ? substr($response, 0, 200) : ''
            ),
            E_USER_WARNING
        );
        return false;
    }

    /**
     * Validate the saved configuration by uploading (and then trying to delete)
     * a tiny test blob.
     *
     * @return array{success: bool, message: string}
     */
    public static function testConnection(): array
    {
        if (!Config::isConfigured()) {
            return [
                'success' => false,
                'message' => __('Preencha Account URL, Container e SAS Token (e salve) antes de testar.', 'azureblob'),
            ];
        }

        $blob    = 'glpi-azureblob-connection-test.txt';
        $url     = Config::getAccountUrl() . '/' . Config::getContainer() . '/' . rawurlencode($blob);
        $put_url = $url . Config::getSasToken();
        $content = 'glpi azureblob connection test ' . date('c');

        $ch = curl_init($put_url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'PUT',
            CURLOPT_POSTFIELDS     => $content,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'x-ms-blob-type: BlockBlob',
                'Content-Type: text/plain',
            ],
            CURLOPT_TIMEOUT        => 30,
        ]);
        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($status === 201) {
            // Best-effort cleanup (needs delete permission on the SAS; ignored).
            $del = curl_init($put_url);
            curl_setopt_array($del, [
                CURLOPT_CUSTOMREQUEST  => 'DELETE',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
            ]);
            curl_exec($del);
            curl_close($del);

            return [
                'success' => true,
                'message' => __('Conexão OK — blob de teste enviado com sucesso (HTTP 201).', 'azureblob'),
            ];
        }

        return [
            'success' => false,
            'message' => sprintf(
                __('Falhou (HTTP %d). %s %s', 'azureblob'),
                $status,
                $error,
                is_string($response) ? substr($response, 0, 200) : ''
            ),
        ];
    }

    /**
     * Percent-encode each path segment of a blob name while keeping "/" as the
     * virtual-directory separator.
     */
    private static function encodeBlobName(string $name): string
    {
        $segments = explode('/', $name);
        return implode('/', array_map('rawurlencode', $segments));
    }
}
