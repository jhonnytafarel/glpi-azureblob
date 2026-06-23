<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Settings storage + admin config form.
 *
 * Values are read from the GLPI configuration table (context
 * `plugin:azureblob`) first, falling back to environment variables so a
 * Docker deployment can be configured without the UI:
 *
 *   AZURE_BLOB_ACCOUNT_URL / AZURE_BLOB_CONTAINER / AZURE_BLOB_SAS_TOKEN
 *   AZURE_BLOB_PUBLIC_BASE (optional)
 *
 * The SAS token is stored encrypted at rest using GLPI's instance key.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Azureblob;

use Config as GlpiConfig;
use GLPIKey;
use Html;
use Session;

final class Config
{
    /** GLPI configuration context for this plugin. */
    public const CONTEXT = 'plugin:azureblob';

    /** @var array<string, string> Default values for known config keys. */
    private const DEFAULTS = [
        'account_url'   => '',
        'container'     => '',
        'sas_token'     => '',
        'public_base'     => '',
        'allowed_types'   => '',
        'delete_on_purge' => '0',
        'async'           => '0',
        'is_active'       => '1',
        'last_error'    => '',
        'last_error_at' => '',
    ];

    /**
     * Create the configuration entries on plugin install.
     */
    public static function install(): void
    {
        $existing = GlpiConfig::getConfigurationValues(self::CONTEXT);
        $to_add = [];
        foreach (self::DEFAULTS as $key => $value) {
            if (!array_key_exists($key, $existing)) {
                $to_add[$key] = $value;
            }
        }
        if ($to_add !== []) {
            GlpiConfig::setConfigurationValues(self::CONTEXT, $to_add);
        }
    }

    /**
     * Drop the configuration entries on plugin uninstall.
     */
    public static function uninstall(): void
    {
        GlpiConfig::deleteConfigurationValues(self::CONTEXT, array_keys(self::DEFAULTS));
    }

    public static function getAccountUrl(): string
    {
        $value = self::getRawValue('account_url');
        if ($value === '') {
            $value = (string) getenv('AZURE_BLOB_ACCOUNT_URL');
        }
        return rtrim(trim($value), '/');
    }

    public static function getContainer(): string
    {
        $value = self::getRawValue('container');
        if ($value === '') {
            $value = (string) getenv('AZURE_BLOB_CONTAINER');
        }
        return trim($value, " \t\n\r\0\x0B/");
    }

    /**
     * The SAS token, decrypted, always normalized to start with "?".
     */
    public static function getSasToken(): string
    {
        $token = '';
        $stored = self::getRawValue('sas_token');
        if ($stored !== '') {
            $decrypted = (new GLPIKey())->decrypt($stored);
            if ($decrypted !== null && $decrypted !== '') {
                $token = $decrypted;
            }
        }
        if ($token === '') {
            $token = (string) getenv('AZURE_BLOB_SAS_TOKEN');
        }

        $token = trim($token);
        if ($token === '') {
            return '';
        }
        return ($token[0] === '?') ? $token : ('?' . $token);
    }

    /**
     * Public base url used to build the link stored in the database.
     * Falls back to the account url when not set.
     */
    public static function getPublicBase(): string
    {
        $value = self::getRawValue('public_base');
        if ($value === '') {
            $value = (string) getenv('AZURE_BLOB_PUBLIC_BASE');
        }
        $value = rtrim(trim($value), '/');
        return $value !== '' ? $value : self::getAccountUrl();
    }

    /**
     * Allowed file extensions (lower-case, without dot). Empty = no restriction.
     *
     * @return list<string>
     */
    public static function getAllowedTypes(): array
    {
        $raw = self::getRawValue('allowed_types');
        if ($raw === '') {
            $raw = (string) getenv('AZURE_BLOB_ALLOWED_TYPES');
        }

        $types = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $type) {
            $type = strtolower(ltrim(trim($type), '.'));
            if ($type !== '') {
                $types[] = $type;
            }
        }
        return array_values(array_unique($types));
    }

    /**
     * Whether a file may be mirrored, based on the allowed-extensions list.
     * An empty allow-list means "everything is allowed".
     */
    public static function isTypeAllowed(string $filename, string $filepath = ''): bool
    {
        $allowed = self::getAllowedTypes();
        if ($allowed === []) {
            return true;
        }

        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext === '' && $filepath !== '') {
            $ext = strtolower((string) pathinfo($filepath, PATHINFO_EXTENSION));
        }

        return $ext !== '' && in_array($ext, $allowed, true);
    }

    /**
     * Whether mirroring is currently enabled (master on/off switch).
     */
    public static function isActive(): bool
    {
        // Default to active when never set.
        return self::getRawValue('is_active') !== '0';
    }

    /**
     * Whether the blob should be deleted from Azure when the GLPI document is
     * purged. Off by default (it is destructive and needs delete permission on
     * the SAS).
     */
    public static function isDeleteOnPurge(): bool
    {
        return self::getRawValue('delete_on_purge') === '1';
    }

    /**
     * Whether uploads are queued and processed by the MirrorTask cron (async)
     * instead of during the user's request. Off by default.
     */
    public static function isAsync(): bool
    {
        return self::getRawValue('async') === '1';
    }

    /**
     * Whether the minimum settings are present to attempt an upload.
     */
    public static function isConfigured(): bool
    {
        return self::getAccountUrl() !== ''
            && self::getContainer() !== ''
            && self::getSasToken() !== '';
    }

    /**
     * Expiry date encoded in the SAS token (the `se` parameter), if any.
     */
    public static function getSasExpiry(): ?\DateTimeImmutable
    {
        $token = self::getSasToken();
        if ($token === '') {
            return null;
        }
        parse_str(ltrim($token, '?'), $params);
        $se = $params['se'] ?? '';
        if (!is_string($se) || $se === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($se);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Record the last upload error so the admin can see it on the config page.
     */
    public static function setLastError(string $message): void
    {
        GlpiConfig::setConfigurationValues(self::CONTEXT, [
            'last_error'    => mb_substr($message, 0, 1000),
            'last_error_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array{message: string, at: string}
     */
    public static function getLastError(): array
    {
        return [
            'message' => self::getRawValue('last_error'),
            'at'      => self::getRawValue('last_error_at'),
        ];
    }

    /**
     * Persist the configuration submitted from the admin form.
     *
     * @param array<string, mixed> $input Raw form input.
     */
    public static function updateFromForm(array $input): void
    {
        $values = [];

        if (array_key_exists('account_url', $input)) {
            $values['account_url'] = rtrim(trim((string) $input['account_url']), '/');
        }
        if (array_key_exists('container', $input)) {
            $values['container'] = trim((string) $input['container'], " \t\n\r\0\x0B/");
        }
        if (array_key_exists('public_base', $input)) {
            $values['public_base'] = rtrim(trim((string) $input['public_base']), '/');
        }
        if (array_key_exists('allowed_types', $input)) {
            $values['allowed_types'] = trim((string) $input['allowed_types']);
        }

        // Checkboxes: present => on, absent => off.
        $values['is_active'] = (isset($input['is_active']) && (string) $input['is_active'] !== '0') ? '1' : '0';
        $values['delete_on_purge'] = (isset($input['delete_on_purge']) && (string) $input['delete_on_purge'] !== '0') ? '1' : '0';
        $values['async'] = (isset($input['async']) && (string) $input['async'] !== '0') ? '1' : '0';

        // Only update the token when a non-empty value is submitted, so re-saving
        // the form without retyping it keeps the stored one.
        if (isset($input['sas_token']) && trim((string) $input['sas_token']) !== '') {
            $values['sas_token'] = (new GLPIKey())->encrypt(trim((string) $input['sas_token']));
        }

        if ($values !== []) {
            GlpiConfig::setConfigurationValues(self::CONTEXT, $values);
        }
    }

    /**
     * Render the configuration form (used by front/config.form.php).
     */
    public static function showConfigForm(): void
    {
        $account    = self::getRawValue('account_url') !== '' ? self::getRawValue('account_url') : (string) getenv('AZURE_BLOB_ACCOUNT_URL');
        $container  = self::getRawValue('container') !== '' ? self::getRawValue('container') : (string) getenv('AZURE_BLOB_CONTAINER');
        $public     = self::getRawValue('public_base') !== '' ? self::getRawValue('public_base') : (string) getenv('AZURE_BLOB_PUBLIC_BASE');
        $types      = self::getRawValue('allowed_types') !== '' ? self::getRawValue('allowed_types') : (string) getenv('AZURE_BLOB_ALLOWED_TYPES');
        $has_token  = self::getSasToken() !== '';
        $configured = self::isConfigured();
        $active     = self::isActive();
        $del_purge  = self::isDeleteOnPurge();
        $async      = self::isAsync();

        $action = Html::getPrefixedUrl('/plugins/azureblob/front/config.form.php');
        $csrf   = Session::getNewCSRFToken();
        $e = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES);

        $status = $configured
            ? "<span class='badge bg-success'>" . $e(__('Configured', 'azureblob')) . "</span>"
            : "<span class='badge bg-warning'>" . $e(__('Not configured yet', 'azureblob')) . "</span>";

        // -------- Main settings form --------
        echo "<form method='post' action='" . $e($action) . "' class='mb-3'>";
        echo "<input type='hidden' name='_glpi_csrf_token' value='" . $e($csrf) . "'>";
        echo "<div class='card'><div class='card-body'>";
        echo "<div class='d-flex align-items-center mb-3'><h3 class='me-2 mb-0'>Azure Blob Storage</h3>" . $status . "</div>";

        echo "<a href='" . Html::getPrefixedUrl('/plugins/azureblob/front/dashboard.php') . "' class='btn btn-sm btn-outline-primary mb-3'>"
            . "<i class='ti ti-chart-bar me-1'></i>" . $e(__('Abrir Dashboard', 'azureblob')) . "</a>";

        echo "<div class='form-check form-switch mb-2'>"
            . "<input class='form-check-input' type='checkbox' name='is_active' value='1' id='azb_active' " . ($active ? 'checked' : '') . ">"
            . "<label class='form-check-label' for='azb_active'>" . $e(__('Ativo (espelhar uploads para o Azure)', 'azureblob')) . "</label></div>";

        echo "<div class='form-check form-switch mb-3'>"
            . "<input class='form-check-input' type='checkbox' name='delete_on_purge' value='1' id='azb_delpurge' " . ($del_purge ? 'checked' : '') . ">"
            . "<label class='form-check-label' for='azb_delpurge'>" . $e(__('Apagar o blob no Azure quando o documento for excluído no GLPI', 'azureblob')) . "</label>"
            . "<div><small class='form-text text-muted'>" . $e(__('Requer permissão de delete no SAS Token.', 'azureblob')) . "</small></div></div>";

        echo "<div class='form-check form-switch mb-3'>"
            . "<input class='form-check-input' type='checkbox' name='async' value='1' id='azb_async' " . ($async ? 'checked' : '') . ">"
            . "<label class='form-check-label' for='azb_async'>" . $e(__('Upload assíncrono (enfileira e envia via cron, com retry)', 'azureblob')) . "</label>"
            . "<div><small class='form-text text-muted'>" . $e(__('Não trava o upload do usuário se o Azure estiver lento. Processa a cada ~5 min pela ação automática.', 'azureblob')) . "</small></div></div>";

        echo "<div class='mb-3'><label class='form-label'>Account URL</label>"
            . "<input type='text' class='form-control' name='account_url' value='" . $e($account) . "' placeholder='https://suaconta.blob.core.windows.net'></div>";

        echo "<div class='mb-3'><label class='form-label'>Container</label>"
            . "<input type='text' class='form-control' name='container' value='" . $e($container) . "' placeholder='glpi-uploads'></div>";

        echo "<div class='mb-3'><label class='form-label'>SAS Token</label>"
            . "<input type='password' class='form-control' name='sas_token' value='' placeholder='" . ($has_token ? '********' : 'sv=...&amp;sig=...') . "'>"
            . "<small class='form-text text-muted'>" . $e(__('Permissão de escrita. Deixe em branco para manter o atual.', 'azureblob')) . "</small>"
            . self::renderSasExpiry($e) . "</div>";

        echo "<div class='mb-3'><label class='form-label'>" . $e(__('Public base (opcional)', 'azureblob')) . "</label>"
            . "<input type='text' class='form-control' name='public_base' value='" . $e($public) . "' placeholder='https://cdn.exemplo.com'>"
            . "<small class='form-text text-muted'>" . $e(__('Usado para montar o link salvo. Padrão: a própria Account URL.', 'azureblob')) . "</small></div>";

        echo "<div class='mb-3'><label class='form-label'>" . $e(__('Tipos permitidos (opcional)', 'azureblob')) . "</label>"
            . "<input type='text' class='form-control' name='allowed_types' value='" . $e($types) . "' placeholder='jpg,jpeg,png,gif,webp,pdf'>"
            . "<small class='form-text text-muted'>" . $e(__('Só estas extensões vão para o Azure. Vazio = todos os tipos.', 'azureblob')) . "</small></div>";

        echo "<button type='submit' name='update' class='btn btn-primary'>" . $e(__('Save')) . "</button>";
        echo "</div></div></form>";

        // -------- Test connection (separate form, tests the SAVED config) --------
        echo "<form method='post' action='" . $e($action) . "' class='mb-3'>";
        echo "<input type='hidden' name='_glpi_csrf_token' value='" . $e($csrf) . "'>";
        echo "<button type='submit' name='test' class='btn btn-outline-secondary'>"
            . "<i class='ti ti-plug-connected me-1'></i>" . $e(__('Testar conexão', 'azureblob')) . "</button>";
        echo "<small class='form-text text-muted'>" . $e(__('Envia um blob de teste com a configuração já salva.', 'azureblob')) . "</small>";
        echo "</form>";

        // -------- Status panel --------
        self::renderStatusPanel($e);
    }

    /**
     * Small line under the SAS field warning about token expiry.
     */
    private static function renderSasExpiry(callable $e): string
    {
        $expiry = self::getSasExpiry();
        if ($expiry === null) {
            return '';
        }

        $now  = new \DateTimeImmutable('now');
        $days = (int) $now->diff($expiry)->format('%r%a');
        $when = $expiry->format('Y-m-d H:i');

        if ($expiry <= $now) {
            return "<div class='text-danger mt-1'><i class='ti ti-alert-triangle me-1'></i>"
                . $e(sprintf(__('SAS EXPIRADO em %s. Os uploads vão falhar — gere um novo token.', 'azureblob'), $when)) . "</div>";
        }
        if ($days <= 7) {
            return "<div class='text-warning mt-1'><i class='ti ti-clock me-1'></i>"
                . $e(sprintf(__('SAS expira em %d dia(s) (%s).', 'azureblob'), $days, $when)) . "</div>";
        }
        return "<div class='text-muted mt-1'>" . $e(sprintf(__('SAS válido até %s (%d dias).', 'azureblob'), $when, $days)) . "</div>";
    }

    /**
     * Status card: totals, last upload and last error.
     */
    private static function renderStatusPanel(callable $e): void
    {
        $stats = Hook::getStats();
        $error = self::getLastError();

        echo "<div class='card'><div class='card-body'>";
        echo "<h4>" . $e(__('Status', 'azureblob')) . "</h4>";
        echo "<ul class='list-unstyled mb-0'>";
        echo "<li><strong>" . $e(__('Arquivos enviados', 'azureblob')) . ":</strong> " . (int) $stats['total'] . "</li>";

        if ((int) ($stats['pending'] ?? 0) > 0) {
            echo "<li class='text-warning'><strong>" . $e(__('Na fila (aguardando cron)', 'azureblob')) . ":</strong> " . (int) $stats['pending'] . "</li>";
        }

        if ($stats['last_at'] !== null) {
            $link = $stats['last_url'] !== null && $stats['last_url'] !== ''
                ? " — <a href='" . $e($stats['last_url']) . "' target='_blank' rel='noopener'>" . $e(__('ver último', 'azureblob')) . "</a>"
                : '';
            echo "<li><strong>" . $e(__('Último envio', 'azureblob')) . ":</strong> " . $e($stats['last_at']) . $link . "</li>";
        } else {
            echo "<li class='text-muted'>" . $e(__('Nenhum arquivo enviado ainda.', 'azureblob')) . "</li>";
        }

        if ($error['message'] !== '') {
            echo "<li class='text-danger'><strong>" . $e(__('Último erro', 'azureblob')) . ":</strong> "
                . $e($error['at']) . " — " . $e($error['message']) . "</li>";
        }
        echo "</ul></div></div>";
    }

    /**
     * Read a raw stored value from the GLPI config table.
     */
    private static function getRawValue(string $name): string
    {
        $values = GlpiConfig::getConfigurationValues(self::CONTEXT, [$name]);
        return isset($values[$name]) ? trim((string) $values[$name]) : '';
    }
}
