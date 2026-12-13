<?php

/**
 * @package     Site Failure Alerts
 * @copyright   (C) 2026 Agency Resource Keeper
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use AgencyResourceKeeper\Plugin\System\SiteFailureAlerts\Extension\SiteFailureAlerts;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $plugin = new SiteFailureAlerts(
                    $container->get(DispatcherInterface::class),
                    (array) PluginHelper::getPlugin('system', 'sitefailurealerts')
                );
                $plugin->setApplication(Factory::getApplication());
                $plugin->setDatabase($container->get(DatabaseInterface::class));

                return $plugin;
            }
        );
    }
};
