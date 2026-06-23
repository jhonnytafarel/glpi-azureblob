<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Dashboard page: upload totals, mirrored MB, recent uploads, per-day chart
 * and the Mirror cron status.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Azureblob\Dashboard;
use GlpiPlugin\Azureblob\Menu;

include('../../../inc/includes.php');

Session::checkRight('config', READ);

Html::header(
    __('Azure Blob Storage', 'azureblob'),
    $_SERVER['PHP_SELF'],
    'admin',
    Menu::class
);

Dashboard::show();

Html::footer();
