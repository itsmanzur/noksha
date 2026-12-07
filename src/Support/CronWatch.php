<?php
/**
 * Are WordPress's scheduled tasks running on time? WP-Cron only runs when someone
 * visits the site, so a quiet site can send reminder and review SMS hours late.
 * A small task beats every ten minutes; long gaps between beats give it away.
 *
 * @package Noksha
 */

namespace Noksha\Support;

use Noksha\Options;

final class CronWatch {
    public const HOOK = 'noksha_heartbeat';
    public const OPTION = 'noksha_cron';

    /** No beat for this long means tasks are not running now. */
    private const SILENT = 30 * MINUTE_IN_SECONDS;
    /** A gap this long in the last day means tasks ran only now and then. */
    private const GAP = HOUR_IN_SECONDS;
    /** Less than this watched: too early to say. */
    private const WARM_UP = HOUR_IN_SECONDS;

    public static function register(): void {
        add_filter('cron_schedules', [self::class, 'schedule_interval']);
        add_action(self::HOOK, [self::class, 'beat']);
        add_action('init', [self::class, 'ensure_scheduled']);
    }

    /** @param array<string, array<string, mixed>> $schedules */
    public static function schedule_interval(array $schedules): array {
        $schedules['noksha_ten_minutes'] = ['interval' => 10 * MINUTE_IN_SECONDS, 'display' => 'Every 10 minutes (Noksha)'];
        return $schedules;
    }

    public static function ensure_scheduled(): void {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'noksha_ten_minutes', self::HOOK);
        }
        if (get_option(self::OPTION) === false) {
            add_option(self::OPTION, ['started' => time(), 'last' => 0, 'gaps' => []], '', false);
        }
    }

    public static function beat(?int $now = null): void {
        $now = $now ?? time();
        $seen = self::stored();
        $since = $seen['last'] ?: $seen['started'] ?: $now;
        $gaps = array_values(array_filter($seen['gaps'], static fn ($gap) => $gap[0] > $now - DAY_IN_SECONDS));
        // Only the gaps that matter are kept.
        if ($now - $since >= self::GAP) {
            $gaps[] = [$now, $now - $since];
        }
        update_option(self::OPTION, [
            'started' => $seen['started'] ?: $now,
            'last' => $now,
            'gaps' => array_slice($gaps, -50),
        ], false);
    }

    /** The tasks that matter if they run late. */
    public static function jobs(): array {
        $settings = Options::settings();
        $jobs = [];
        if (\Noksha\Leads\Reminders::enabled()) {
            $jobs[] = 'reminders';
        }
        if (\Noksha\Reviews\Reviews::enabled()) {
            $jobs[] = 'reviews';
        }
        foreach (['manual_bkash', 'manual_nagad'] as $wallet) {
            if (!empty($settings['gateways'][$wallet]['enabled']) && !empty($settings['gateways'][$wallet]['auto_verify'])) {
                $jobs[] = 'wallet';
                break;
            }
        }
        return $jobs;
    }

    /**
     * state: ok, late (not running now, or only now and then in the last day) or
     * new (watched for too short a time to say). worst is the longest wait in minutes.
     *
     * @return array{state:string, worst:int, silent:int, jobs:list<string>, disabled:bool, command:string, define:string}
     */
    public static function status(?int $now = null): array {
        $now = $now ?? time();
        $seen = self::stored();
        $started = $seen['started'] ?: $now;
        $silent = $now - ($seen['last'] ?: $started);
        $gaps = array_column(array_filter($seen['gaps'], static fn ($gap) => $gap[0] > $now - DAY_IN_SECONDS), 1);
        $worst = (int) max(array_merge([$silent], $gaps));
        if ($silent >= self::SILENT || $worst >= self::GAP) {
            $state = 'late';
        } elseif ($now - $started < self::WARM_UP) {
            $state = 'new';
        } else {
            $state = 'ok';
        }
        return [
            'state' => $state,
            'worst' => (int) round($worst / MINUTE_IN_SECONDS),
            'silent' => (int) round($silent / MINUTE_IN_SECONDS),
            'jobs' => self::jobs(),
            // The host's own cron is expected to call wp-cron.php.
            'disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'command' => '*/5 * * * * wget -q -O /dev/null "' . site_url('wp-cron.php?doing_wp_cron') . '" >/dev/null 2>&1',
            'define' => "define('DISABLE_WP_CRON', true);",
        ];
    }

    /** @return array{started:int, last:int, gaps:list<array{0:int,1:int}>} */
    private static function stored(): array {
        $value = get_option(self::OPTION, []);
        $value = is_array($value) ? $value : [];
        return [
            'started' => (int) ($value['started'] ?? 0),
            'last' => (int) ($value['last'] ?? 0),
            'gaps' => is_array($value['gaps'] ?? null) ? array_values($value['gaps']) : [],
        ];
    }
}
