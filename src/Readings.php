<?php

/**
 * @package     Site Failure Alerts
 * @copyright   (C) 2026 Agency Resource Keeper
 * @license     GNU General Public License version 2 or later
 */

namespace AgencyResourceKeeper\Plugin\System\SiteFailureAlerts;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * What the checks read. Counts and dates only — never a name, address, amount or message.
 * A reading the site cannot give is null ("not measured here").
 */
final class Readings
{
    /** @var DatabaseInterface */
    private $db;

    public function __construct(DatabaseInterface $db)
    {
        $this->db = $db;
    }

    public function collect(array $settings, string $homeUrl, int $now, int $mailFailures24h): array
    {
        $on = $settings['enabled'];

        return [
            'scheduler' => !empty($on['scheduler']) ? $this->scheduler($settings, $now) : null,
            'orders'    => (!empty($on['orders']) || !empty($on['stuck'])) ? $this->orders($settings, $now) : null,
            'forms'     => !empty($on['forms']) ? $this->forms($now) : null,
            'mail'      => !empty($on['mail']) ? ['smtp_error' => $this->smtp(), 'failed_24h' => $mailFailures24h] : null,
            'home'      => !empty($on['home']) && $homeUrl !== '' ? $this->home($homeUrl) : null,
            'admins'    => $this->admins(),
        ];
    }

    private function has(string $table): bool
    {
        $prefixed = str_replace('#__', $this->db->getPrefix(), $table);

        return \in_array($prefixed, $this->db->getTableList(), true);
    }

    /** Joomla's Task Scheduler (4.1+). */
    public function scheduler(array $s, int $now): ?array
    {
        if (!$this->has('#__scheduler_tasks')) {
            return null;
        }
        try {
            $q = $this->db->getQuery(true)
                ->select($this->db->quoteName(['title', 'next_execution', 'last_exit_code', 'locked']))
                ->from($this->db->quoteName('#__scheduler_tasks'))
                ->where($this->db->quoteName('state') . ' = 1');
            $rows = $this->db->setQuery($q)->loadAssocList();
        } catch (\Throwable $e) {
            return null;
        }
        $out = ['overdue' => 0, 'overdue_titles' => [], 'failed' => 0, 'failed_titles' => [], 'stuck' => 0];
        foreach ($rows as $row) {
            $next = $row['next_execution'] ? strtotime($row['next_execution'] . ' UTC') : false;
            if ($next !== false && $next < $now - $s['overdue_minutes'] * 60) {
                $out['overdue']++;
                if (\count($out['overdue_titles']) < 3) {
                    $out['overdue_titles'][] = (string) $row['title'];
                }
            }
            if (\in_array((int) $row['last_exit_code'], Rules::FAILED_EXIT_CODES, true)) {
                $out['failed']++;
                if (\count($out['failed_titles']) < 3) {
                    $out['failed_titles'][] = (string) $row['title'];
                }
            }
            $locked = $row['locked'] ? strtotime($row['locked'] . ' UTC') : false;
            if ($locked !== false && $locked < $now - 3600) {
                $out['stuck']++;
            }
        }

        return $out;
    }

    /** VirtueMart or HikaShop. */
    public function orders(array $s, int $now): ?array
    {
        $since = gmdate('Y-m-d H:i:s', $now - 30 * 86400);
        $old   = gmdate('Y-m-d H:i:s', $now - $s['stuck_days'] * 86400);
        try {
            if ($this->has('#__virtuemart_orders')) {
                $t = $this->db->quoteName('#__virtuemart_orders');
                // P = pending (unfinished checkout), X = cancelled, R = refunded: not sales. C = confirmed (paid), not shipped yet.
                $row = $this->db->setQuery("SELECT COUNT(*) AS n, MAX(created_on) AS last FROM $t WHERE created_on >= " . $this->db->quote($since) . " AND order_status NOT IN ('P','X','R')")->loadAssoc();
                $stuck = (int) $this->db->setQuery("SELECT COUNT(*) FROM $t WHERE order_status = 'C' AND created_on < " . $this->db->quote($old))->loadResult();
                $last = $row['last'] ? strtotime($row['last'] . ' UTC') : null;
            } elseif ($this->has('#__hikashop_order')) {
                $t = $this->db->quoteName('#__hikashop_order');
                $row = $this->db->setQuery("SELECT COUNT(*) AS n, MAX(order_created) AS last FROM $t WHERE order_type = 'sale' AND order_created >= " . (int) ($now - 30 * 86400) . " AND order_status NOT IN ('created','cancelled','refunded')")->loadAssoc();
                $stuck = (int) $this->db->setQuery("SELECT COUNT(*) FROM $t WHERE order_type = 'sale' AND order_status = 'confirmed' AND order_created < " . (int) ($now - $s['stuck_days'] * 86400))->loadResult();
                $last = $row['last'] ? (int) $row['last'] : null;
            } else {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return [
            'n_30d'      => (int) ($row['n'] ?? 0),
            'last_age_h' => $last ? intdiv(max(0, $now - $last), 3600) : null,
            'stuck'      => $stuck,
        ];
    }

    /** RSForm! Pro submissions and Convert Forms conversions. */
    public function forms(int $now): ?array
    {
        $since = gmdate('Y-m-d H:i:s', $now - 30 * 86400);
        $sources = [
            '#__rsform_submissions'      => 'DateSubmitted',
            '#__convertforms_conversions' => 'created',
        ];
        $n = 0;
        $last = null;
        $any = false;
        foreach ($sources as $table => $col) {
            if (!$this->has($table)) {
                continue;
            }
            try {
                $c = $this->db->quoteName($col);
                $row = $this->db->setQuery('SELECT COUNT(*) AS n, MAX(' . $c . ') AS last FROM ' . $this->db->quoteName($table) . ' WHERE ' . $c . ' >= ' . $this->db->quote($since))->loadAssoc();
            } catch (\Throwable $e) {
                continue;
            }
            $any = true;
            $n += (int) $row['n'];
            if ($row['last']) {
                $last = max((int) $last, (int) strtotime($row['last'] . ' UTC'));
            }
        }
        if (!$any) {
            return null;
        }

        return ['n_30d' => $n, 'last_age_h' => $last ? intdiv(max(0, $now - $last), 3600) : null];
    }

    /** When the site sends through SMTP: does that server answer? Connects and reads the greeting only. */
    public function smtp(): string
    {
        $cfg = Factory::getApplication()->getConfig();
        if ((string) $cfg->get('mailer') !== 'smtp' || (string) $cfg->get('smtphost') === '') {
            return '';
        }
        $host = (string) $cfg->get('smtphost');
        $port = (int) $cfg->get('smtpport', 25);
        $s = @stream_socket_client(((string) $cfg->get('smtpsecure') === 'ssl' ? 'ssl://' : '') . $host . ':' . $port, $errno, $errstr, 10);
        if (!$s) {
            return self::short($errstr !== '' ? $errstr : 'connection refused');
        }
        stream_set_timeout($s, 10);
        $line = (string) fgets($s, 512);
        @fwrite($s, "QUIT\r\n");
        fclose($s);

        return strpos($line, '220') === 0 ? '' : self::short('unexpected greeting: ' . trim($line));
    }

    /** Active accounts in any group that holds core.admin (Super Users). */
    public function admins(): ?array
    {
        try {
            $ids = $this->db->setQuery($this->db->getQuery(true)->select('id')->from('#__usergroups'))->loadColumn();
            $groups = array_values(array_filter(array_map('intval', $ids), function ($g) {
                return Access::checkGroup($g, 'core.admin');
            }));
            if (!$groups) {
                return ['n' => 0];
            }
            $q = $this->db->getQuery(true)
                ->select('COUNT(DISTINCT m.user_id)')
                ->from($this->db->quoteName('#__user_usergroup_map', 'm'))
                ->join('INNER', $this->db->quoteName('#__users', 'u') . ' ON u.id = m.user_id')
                ->where('u.block = 0')
                ->where('m.group_id IN (' . implode(',', $groups) . ')');

            return ['n' => (int) $this->db->setQuery($q)->loadResult()];
        } catch (\Throwable $e) {
            \Joomla\CMS\Log\Log::add('Super User count failed: ' . $e->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'sitefailurealerts');

            return null;
        }
    }

    public function home(string $url): array
    {
        try {
            $http = HttpFactory::getHttp([], ['curl', 'stream']);
            $res  = $http->get($url, ['User-Agent' => 'Site Failure Alerts (self-check)'], 15);

            return ['code' => (int) $res->code, 'text_n' => Rules::visibleTextLength((string) $res->body), 'error' => ''];
        } catch (\Throwable $e) {
            return ['code' => 0, 'text_n' => 0, 'error' => self::short($e->getMessage())];
        }
    }

    public static function short(string $m): string
    {
        $m = (string) preg_replace('/\s+/', ' ', $m);
        $m = (string) preg_replace('/\s*\(see https?:[^)]*\).*$/', '', $m);

        return mb_substr(trim($m), 0, 160);
    }
}
