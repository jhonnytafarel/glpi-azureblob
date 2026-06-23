<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Mirrors every uploaded document/image to an Azure Blob Storage container
 * and stores the resulting blob URL in the database. The local copy is kept
 * untouched, so GLPI keeps working normally (preview/download from disk); the
 * Azure link is an extra, available in `glpi_plugin_azureblob_blobs`.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Azureblob\Hook;

define('PLUGIN_AZUREBLOB_VERSION', '1.1.0');

// Minimal / maximal supported GLPI version.
define('PLUGIN_AZUREBLOB_MIN_GLPI_VERSION', '11.0.0');
define('PLUGIN_AZUREBLOB_MAX_GLPI_VERSION', '11.0.99');

/**
 * Init hooks of the plugin.
 * REQUIRED
 */
function plugin_init_azureblob(): void
{
    /** @var array<string, mixed> $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['azureblob'] = true;

    // Fired right after any Document (file/image upload, ticket attachment,
    // inline image, ...) is created. We mirror it to Azure Blob and save the
    // link. Failures are logged and never block the upload.
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['azureblob'] = [
        'Document' => [Hook::class, 'documentAdd'],
    ];

    // When a Document is permanently deleted, optionally remove its blob from
    // Azure too (controlled by the "delete_on_purge" setting).
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE]['azureblob'] = [
        'Document' => [Hook::class, 'documentPurge'],
    ];

    // Config screen (the cog/gear icon on Setup > Plugins).
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['azureblob'] = 'front/config.form.php';

    // Sidebar menu entry (Administration > Azure Blob) opening the dashboard.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['azureblob'] = [
        'admin' => \GlpiPlugin\Azureblob\Menu::class,
    ];
}

/**
 * Get the name and the version of the plugin.
 * REQUIRED
 *
 * @return array<string, mixed>
 */
function plugin_version_azureblob(): array
{
    return [
        'name'         => 'Azure Blob Storage',
        'version'      => PLUGIN_AZUREBLOB_VERSION,
        'author'       => 'jhonnytafarel',
        'license'      => 'MIT',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_AZUREBLOB_MIN_GLPI_VERSION,
                'max' => PLUGIN_AZUREBLOB_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Check pre-requisites before install.
 * OPTIONAL
 */
function plugin_azureblob_check_prerequisites(): bool
{
    return true;
}

/**
 * Check configuration process.
 * OPTIONAL
 *
 * @param bool $verbose Whether to display a message on failure.
 */
function plugin_azureblob_check_config(bool $verbose = false): bool
{
    if ($verbose && !\GlpiPlugin\Azureblob\Config::isConfigured()) {
        echo __('Azure Blob is not configured (set the AZURE_BLOB_* environment variables).', 'azureblob');
    }

    // Always allow activation so it can be configured afterwards.
    return true;
}
