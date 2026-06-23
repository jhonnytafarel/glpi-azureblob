<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Sidebar menu entry (Administration > Azure Blob) that opens the dashboard.
 * Registered via the `menu_toadd` plugin hook in setup.php.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Azureblob;

use CommonGLPI;
use Session;

final class Menu extends CommonGLPI
{
    public static function getTypeName($nb = 0): string
    {
        return __('Azure Blob Storage', 'azureblob');
    }

    public static function getMenuName(): string
    {
        return __('Azure Blob', 'azureblob');
    }

    public static function getIcon(): string
    {
        return 'ti ti-cloud-upload';
    }

    /**
     * Only admins (config right) see the entry; the page enforces it as well.
     */
    public static function canView(): bool
    {
        return Session::haveRight('config', READ);
    }

    /**
     * Menu definition consumed by GLPI's menu builder.
     *
     * @return array<string, mixed>
     */
    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }

        return [
            'title' => self::getMenuName(),
            'page'  => '/plugins/azureblob/front/dashboard.php',
            'icon'  => self::getIcon(),
        ];
    }
}
