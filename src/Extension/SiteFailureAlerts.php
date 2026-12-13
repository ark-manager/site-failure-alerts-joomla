<?php

/**
 * @package     Site Failure Alerts
 * @copyright   (C) 2026 Agency Resource Keeper
 * @license     GNU General Public License version 2 or later
 */

namespace AgencyResourceKeeper\Plugin\System\SiteFailureAlerts\Extension;

use AgencyResourceKeeper\Plugin\System\SiteFailureAlerts\Readings;
use AgencyResourceKeeper\Plugin\System\SiteFailureAlerts\Rules;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

/**
 * Checks the site at most every 15 minutes, after a page has been sent to the visitor
 * (Joomla has no cron of its own to rely on: if visits stop, the site is down anyway — and
 * the home-page check of any outside uptime monitor covers that).
 */
final class SiteFailureAlerts extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    public const LABELS = [
        'scheduler' => 'Scheduled tasks',
        'orders'    => 'Orders',
        'stuck'     => 'Waiting orders',
        'forms'     => 'Forms',
        'mail'      => 'E-mail',
        'home'      => 'Home page',
        'admin'     => 'Super Users',
    ];

    private const EVERY = 900;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            'onAfterRespond'    => 'onAfterRespond',
            'onAfterDispatch'   => 'onAfterDispatch',
        ];
    }

    /** Count mail failures: Joomla logs "Error in Mail API" on the "mail" category. */
    public function onAfterInitialise(): void
    {
        // The watch's own troubles go to administrator/logs/sitefailurealerts.php.
        Log::addLogger(['text_file' => 'sitefailurealerts.php'], Log::ALL, ['sitefailurealerts']);
    }

    /** Joomla does not log a failed send (only in debug mode): the watch counts its own. */
    private function recordAlertFailure(): void
    {
        try {
            $list   = (array) $this->get('mail_failures', []);
            $list[] = time();
            $this->put('mail_failures', \array_slice($list, -500));
        } catch (\Throwable $e) {
            // Never break anything for a watch.
        }
    }

    public function onAfterRespond(): void
    {
        $marker = JPATH_ROOT . '/tmp/sitefailurealerts.look';
        $now    = time();
        if (is_file($marker) && filemtime($marker) > $now - self::EVERY) {
            return;
        }
        @touch($marker, $now);
        if (\function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            $this->run('web', $now);
        } catch (\Throwable $e) {
            Log::add('Site Failure Alerts could not run: ' . $e->getMessage(), Log::WARNING, 'sitefailurealerts');
        }
    }

    /** Open problems shown to Super Users on the administrator home page. */
    public function onAfterDispatch(): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('administrator') || $app->getInput()->get('option') !== 'com_cpanel') {
            return;
        }
        $user = $app->getIdentity();
        if (!$user || !$user->authorise('core.admin')) {
            return;
        }
        $texts = (array) $this->get('texts', []);
        foreach ($texts as $k => $text) {
            $app->enqueueMessage('Site Failure Alerts — ' . (self::LABELS[$k] ?? $k) . ': ' . htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'), 'warning');
        }
    }

    public function settings(): array
    {
        $p = $this->params;
        $enabled = [];
        foreach (Rules::CHECKS as $c) {
            $enabled[$c] = (bool) $p->get('check_' . $c, 1);
        }

        return Rules::normalise([
            'enabled'         => $enabled,
            'overdue_minutes' => $p->get('overdue_minutes', 120),
            'orders_hours'    => $p->get('orders_hours', 24),
            'stuck_days'      => $p->get('stuck_days', 3),
            'forms_hours'     => $p->get('forms_hours', 72),
        ]);
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $raw = (string) $this->params->get('recipients', '');
        if (trim($raw) === '') {
            $raw = (string) $this->getApplication()->get('mailfrom');
        }
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $a) {
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) {
                $out[] = $a;
            }
        }

        return array_values(array_unique($out));
    }

    public function run(string $source, ?int $now = null): array
    {
        $now = $now ?? time();
        $db  = $this->getDatabase();
        // One run at a time: a short lock row, taken atomically.
        try {
            $db->setQuery('INSERT INTO ' . $db->quoteName('#__sitefailurealerts') . ' (name, value) VALUES (' . $db->quote('lock') . ', ' . $db->quote((string) $now) . ')')->execute();
        } catch (\Throwable $e) {
            $held = (int) $this->get('lock', 0);
            if ($held > $now - 120) {
                return ['ran' => false];
            }
            $this->put('lock', $now); // stale lock left by a crash
        }
        try {
            $settings = $this->settings();
            $home     = (string) $this->params->get('home_url', '') ?: Uri::root();
            $failures = array_values(array_filter((array) $this->get('mail_failures', []), function ($t) use ($now) {
                return (int) $t >= $now - 86400;
            }));
            $readings = (new Readings($db))->collect($settings, $home, $now, \count($failures));
            $ev       = Rules::evaluate($readings, $settings, (array) $this->get('memory', []));
            $open     = (array) $this->get('open', []);
            $d        = Rules::diff($ev['problems'], $open, $now);

            $sent = false;
            if ($d['new'] || $d['cleared']) {
                $sent = $this->tell($d['new'], $d['cleared'], $ev['problems']);
                if (!$sent) {
                    $d['open'] = $open;
                }
            }
            $this->put('open', $d['open']);
            $this->put('texts', array_map(function ($p) {
                return $p['text'];
            }, array_filter($ev['problems'], function ($p) {
                return !$p['event'];
            })));
            if ($sent || (!$d['new'] && !$d['cleared'])) {
                $this->put('memory', $ev['state']);
            }
            // Re-read: a failed alert in this very run was just added.
            $this->put('mail_failures', array_values(array_filter((array) $this->get('mail_failures', []), function ($t) use ($now) {
                return (int) $t >= $now - 86400;
            })));
            $this->put('last_run', ['at' => $now, 'from' => $source]);

            return ['ran' => true, 'problems' => array_map(function ($p) {
                return $p['text'];
            }, $ev['problems']), 'new' => $d['new'], 'cleared' => $d['cleared'], 'sent' => $sent];
        } finally {
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__sitefailurealerts') . ' WHERE name = ' . $db->quote('lock'))->execute();
        }
    }

    private function tell(array $new, array $cleared, array $all): bool
    {
        $lines = [];
        foreach ($new as $k => $t) {
            $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $t;
        }
        foreach ($cleared as $k) {
            $lines[] = '✓ ' . (self::LABELS[$k] ?? $k) . ' — back to normal.';
        }
        $still = array_diff_key($all, $new);
        if ($still) {
            $lines[] = '';
            $lines[] = 'Still open:';
            foreach ($still as $k => $p) {
                $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $p['text'];
            }
        }
        $site    = (string) $this->getApplication()->get('sitename');
        $subject = $new
            ? sprintf('[%s] %d silent %s found', $site, \count($new), \count($new) === 1 ? 'failure' : 'failures')
            : sprintf('[%s] back to normal', $site);

        return $this->send($subject, implode("\n", $lines));
    }

    public function send(string $subject, string $body): bool
    {
        $to = $this->recipients();
        if (!$to) {
            return true;
        }
        $app   = $this->getApplication();
        $body .= "\n\n— Site Failure Alerts on " . $app->get('sitename') . "\n\n"
            . "Looking after many client sites? Agency Resource Keeper reads every site and server\n"
            . "against its own normal and gives your team one prioritised list: https://www.ark-manager.com/\n";
        try {
            $mailer = Factory::getMailer();
            $mailer->setSender([(string) $app->get('mailfrom'), (string) $app->get('fromname')]);
            $mailer->addRecipient($to);
            $mailer->setSubject($subject);
            $mailer->setBody($body);
            $mailer->isHtml(false);

            if ($mailer->send()) {
                return true;
            }
            $this->recordAlertFailure();

            return false;
        } catch (\Throwable $e) {
            Log::add('Site Failure Alerts could not send its alert: ' . $e->getMessage(), Log::WARNING, 'sitefailurealerts');
            $this->recordAlertFailure();

            return false;
        }
    }

    /** @return mixed */
    public function get(string $name, $default = null)
    {
        $db = $this->getDatabase();
        $v  = $db->setQuery($db->getQuery(true)->select('value')->from('#__sitefailurealerts')->where('name = ' . $db->quote($name)))->loadResult();
        if ($v === null) {
            return $default;
        }
        $d = json_decode((string) $v, true);

        return $d === null && $v !== 'null' ? $default : $d;
    }

    /** @param mixed $value */
    public function put(string $name, $value): void
    {
        // Delete + insert: works on MySQL, MariaDB and PostgreSQL alike.
        $db = $this->getDatabase();
        $t  = $db->quoteName('#__sitefailurealerts');
        $db->setQuery('DELETE FROM ' . $t . ' WHERE name = ' . $db->quote($name))->execute();
        $db->setQuery('INSERT INTO ' . $t . ' (name, value) VALUES (' . $db->quote($name) . ', ' . $db->quote((string) json_encode($value)) . ')')->execute();
    }
}
