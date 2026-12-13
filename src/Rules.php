<?php

/**
 * @package     Site Failure Alerts
 * @copyright   (C) 2026 Agency Resource Keeper
 * @license     GNU General Public License version 2 or later
 */

namespace AgencyResourceKeeper\Plugin\System\SiteFailureAlerts;

\defined('_JEXEC') or die;

/**
 * The rules: plain thresholds the owner sets. No learning, no scoring.
 * Pure PHP, proven without Joomla: tests/rules_test.php.
 */
final class Rules
{
    public const CHECKS = ['scheduler', 'orders', 'stuck', 'forms', 'mail', 'home', 'admin'];

    public const MIN_ACTIVITY_30D = 3;

    public const BLANK_TEXT_CHARS = 50;

    /** Joomla task exit codes that mean "this run failed" (Status::INVALID_EXIT, NO_RELEASE, KNOCKOUT, TIMEOUT, NO_TASK, NO_ROUTINE). */
    public const FAILED_EXIT_CODES = [-2, 4, 5, 124, 125, 127];

    public static function defaults(): array
    {
        return [
            'enabled'         => array_fill_keys(self::CHECKS, true),
            'overdue_minutes' => 120,
            'orders_hours'    => 24,
            'stuck_days'      => 3,
            'forms_hours'     => 72,
        ];
    }

    /** @param mixed $in */
    public static function normalise($in): array
    {
        $d   = self::defaults();
        $in  = \is_array($in) ? $in : [];
        $out = $d;
        $en  = isset($in['enabled']) && \is_array($in['enabled']) ? $in['enabled'] : $d['enabled'];
        foreach (self::CHECKS as $c) {
            $out['enabled'][$c] = \array_key_exists($c, $en) ? (bool) $en[$c] : true;
        }
        $out['overdue_minutes'] = self::clamp($in['overdue_minutes'] ?? $d['overdue_minutes'], 15, 10080);
        $out['orders_hours']    = self::clamp($in['orders_hours'] ?? $d['orders_hours'], 1, 720);
        $out['stuck_days']      = self::clamp($in['stuck_days'] ?? $d['stuck_days'], 1, 60);
        $out['forms_hours']     = self::clamp($in['forms_hours'] ?? $d['forms_hours'], 1, 2160);

        return $out;
    }

    /**
     * @return array{problems: array<string,array{text:string,event:bool}>, state: array<string,mixed>}
     */
    public static function evaluate(array $r, array $s, array $state): array
    {
        $on = $s['enabled'];
        $p  = [];

        // 1. Scheduled tasks are not running, or keep failing.
        $sc = $r['scheduler'] ?? null;
        if (!empty($on['scheduler']) && \is_array($sc)) {
            $why = [];
            if ($sc['overdue'] > 0) {
                $why[] = sprintf(
                    '%d scheduled %s overdue by more than %d minutes (%s) — the scheduler is not being triggered',
                    $sc['overdue'],
                    $sc['overdue'] === 1 ? 'task is' : 'tasks are',
                    $s['overdue_minutes'],
                    implode(', ', $sc['overdue_titles'])
                );
            }
            if ($sc['failed'] > 0) {
                $why[] = sprintf('%d scheduled %s on the last run (%s)', $sc['failed'], $sc['failed'] === 1 ? 'task failed' : 'tasks failed', implode(', ', $sc['failed_titles']));
            }
            if ($sc['stuck'] > 0) {
                $why[] = sprintf('%d scheduled %s been locked for more than an hour', $sc['stuck'], $sc['stuck'] === 1 ? 'task has' : 'tasks have');
            }
            if ($why) {
                $p['scheduler'] = self::problem(ucfirst(implode('; ', $why)) . '. See System → Scheduled Tasks.');
            }
        }

        // 2. The shop stopped taking orders.
        $o = $r['orders'] ?? null;
        if (!empty($on['orders']) && \is_array($o) && $o['n_30d'] >= self::MIN_ACTIVITY_30D
            && $o['last_age_h'] !== null && $o['last_age_h'] >= $s['orders_hours']) {
            $p['orders'] = self::problem(sprintf('No new orders for %d hours. In the last 30 days this shop took %d orders: check the checkout and the payment method.', $o['last_age_h'], $o['n_30d']));
        }

        // 3. Paid orders left waiting.
        if (!empty($on['stuck']) && \is_array($o) && ($o['stuck'] ?? 0) >= 1) {
            $p['stuck'] = self::problem(sprintf('%d paid %s been waiting to be shipped for more than %d days.', $o['stuck'], $o['stuck'] === 1 ? 'order has' : 'orders have', $s['stuck_days']));
        }

        // 4. The forms went silent.
        $f = $r['forms'] ?? null;
        if (!empty($on['forms']) && \is_array($f) && $f['n_30d'] >= self::MIN_ACTIVITY_30D
            && $f['last_age_h'] !== null && $f['last_age_h'] >= $s['forms_hours']) {
            $p['forms'] = self::problem(sprintf('No form submissions for %d hours. In the last 30 days the forms received %d: send a test submission and check that it arrives.', $f['last_age_h'], $f['n_30d']));
        }

        // 5. Mail: the mail server does not answer, or alerts could not be sent.
        $m = $r['mail'] ?? null;
        if (!empty($on['mail']) && \is_array($m)) {
            if ($m['smtp_error'] !== '') {
                $p['mail'] = self::problem(sprintf('The mail server set in Global Configuration does not answer (%s). E-mails from the site may not be leaving.', $m['smtp_error']));
            } elseif ($m['failed_24h'] >= 1) {
                $p['mail'] = self::problem(sprintf('%d alert %s from this watch could not be sent in the last 24 hours, so the site\'s other e-mails are probably failing too. Check Global Configuration → Mail.', $m['failed_24h'], $m['failed_24h'] === 1 ? 'e-mail' : 'e-mails'));
            }
        }

        // 6. The home page.
        $h = $r['home'] ?? null;
        if (!empty($on['home']) && \is_array($h)) {
            if ($h['error'] !== '') {
                $p['home'] = self::problem(sprintf('The home page did not answer (%s).', $h['error']));
            } elseif ($h['code'] !== 200) {
                $p['home'] = self::problem(sprintf('The home page answered with error %d.', $h['code']));
            } elseif ($h['text_n'] < self::BLANK_TEXT_CHARS) {
                $p['home'] = self::problem('The home page opens but shows almost nothing (a blank page).');
            }
        }

        // 7. A new Super User. An event, told once.
        $a    = $r['admins'] ?? null;
        $prev = isset($state['admins_n']) ? (int) $state['admins_n'] : null;
        if (\is_array($a)) {
            if (!empty($on['admin']) && $prev !== null && $a['n'] > $prev) {
                $p['admin'] = self::problem(sprintf('A new Super User account appeared: there are now %d (there were %d). If nobody on your team created it, treat it as a break-in.', $a['n'], $prev), true);
            }
            $state['admins_n'] = $a['n'];
        }

        return ['problems' => $p, 'state' => $state];
    }

    /**
     * @return array{new: array<string,string>, cleared: list<string>, open: array<string,int>}
     */
    public static function diff(array $problems, array $open, int $now): array
    {
        $new = [];
        $cleared = [];
        $next = [];
        foreach ($problems as $k => $pr) {
            if (!isset($open[$k])) {
                $new[$k] = $pr['text'];
            }
            if (!$pr['event']) {
                $next[$k] = isset($open[$k]) ? (int) $open[$k] : $now;
            }
        }
        foreach ($open as $k => $since) {
            if (!isset($problems[$k])) {
                $cleared[] = (string) $k;
            }
        }

        return ['new' => $new, 'cleared' => $cleared, 'open' => $next];
    }

    public static function visibleTextLength(string $html): int
    {
        $t = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $t = strip_tags($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        return mb_strlen(trim($t));
    }

    private static function problem(string $text, bool $event = false): array
    {
        return ['text' => $text, 'event' => $event];
    }

    /** @param mixed $v */
    private static function clamp($v, int $lo, int $hi): int
    {
        $n = is_numeric($v) ? (int) $v : $lo;

        return max($lo, min($hi, $n));
    }
}
