<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Install / uninstall entry points (called by GLPI on plugin install).
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Azureblob\Hook;

/**
 * Plugin install process.
 * REQUIRED
 */
function plugin_azureblob_install(): bool
{
    return Hook::install();
}

/**
 * Plugin uninstall process.
 * REQUIRED
 */
function plugin_azureblob_uninstall(): bool
{
    return Hook::uninstall();
}
