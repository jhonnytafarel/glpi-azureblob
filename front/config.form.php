<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Admin configuration screen (Account URL / Container / SAS Token).
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Azureblob\AzureClient;
use GlpiPlugin\Azureblob\Config;

include('../../../inc/includes.php');

Session::checkRight('config', READ);

// Note: CSRF is validated automatically by GLPI 11's CheckCsrfListener on every
// POST (it consumes the token), so we must NOT call Session::checkCSRF() again
// here — a second check would fail with "action not allowed". The form only has
// to include the `_glpi_csrf_token` hidden field (it does).

if (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);

    Config::updateFromForm($_POST);
    Session::addMessageAfterRedirect(
        __s('Azure Blob configuration updated.', 'azureblob')
    );
    Html::back();
}

if (isset($_POST['test'])) {
    Session::checkRight('config', UPDATE);

    $result = AzureClient::testConnection();
    Session::addMessageAfterRedirect(
        htmlspecialchars($result['message']),
        false,
        $result['success'] ? INFO : ERROR
    );
    Html::back();
}

Html::header(
    __('Azure Blob Storage', 'azureblob'),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins'
);

Config::showConfigForm();

Html::footer();
