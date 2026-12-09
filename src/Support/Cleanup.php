<?php
/**
 * Old data that nothing shows any more: page-view records and unfinished orders.
 * Orders are never touched.
 *
 * @package Bepari
 */

namespace Bepari\Support;

use Bepari\Options;

final class Cleanup {
    public const HOOK = 'bepari_cleanup';
    public const OPTION = 'bepari_cleanup';
    /** Days to keep; 0 keeps for ever. Reports look back 60 days at most, so 90 is the least. */
    public const CHOICES = [0, 90, 180, 365];
    public const DEFAULT_DAYS = 180;

    private const BATCH = 2000;
    /** A run stops after this many seconds; the next day picks up the rest. */
    private const BUDGET = 20;

    public static function register(): void {
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', [self::class, 'ensure_scheduled']);
    }

    public static function ensure_scheduled(): void {
        if (!wp_next_scheduled(self::HOOK)) {
            // A quiet hour for the site, whatever its time zone.
            wp_schedule_event(strtotime('tomorrow 03:00 ' . wp_timezone_string()) ?: time() + DAY_IN_SECONDS, 'daily', self::HOOK);
        }
    }

    /** @return array{events:int,leads:int} Days to keep, per kind of data. */
    public static function days(): array {
        $saved = (array) (Options::settings()['cleanup'] ?? []);
        $pick = static fn ($value) => in_array((int) $value, self::CHOICES, true) ? (int) $value : self::DEFAULT_DAYS;
        return ['events' => $pick($saved['events_days'] ?? self::DEFAULT_DAYS), 'leads' => $pick($saved['leads_days'] ?? self::DEFAULT_DAYS)];
    }

    /** @return array{events:int,leads:int} How many rows were removed. */
    public static function run(): array {
        global $wpdb;
        $days = self::days();
        $done = ['events' => 0, 'leads' => 0];
        $stop = microtime(true) + self::BUDGET;
        foreach ([
            'events' => [\Bepari\Analytics\Tracker::table(), 'created_at'],
            'leads' => [\Bepari\Leads\Repository::table(), 'updated_at'],
        ] as $kind => [$table, $column]) {
            if ($days[$kind] === 0) {
                continue;
            }
            $cutoff = self::cutoff($days[$kind]);
            do {
                $removed = (int) $wpdb->query($wpdb->prepare(
                    $kind === 'events' ? 'DELETE FROM %i WHERE created_at < %s LIMIT %d' : 'DELETE FROM %i WHERE updated_at < %s LIMIT %d',
                    $table,
                    $cutoff,
                    self::BATCH
                ));
                $done[$kind] += $removed;
            } while ($removed === self::BATCH && microtime(true) < $stop);
        }
        update_option(self::OPTION, ['time' => time()] + $done, false);
        return $done;
    }

    /**
     * What a run would remove now, and the last run.
     *
     * @return array{days:array<string,int>,pending:array<string,int>,last:?array<string,int>}
     */
    public static function status(): array {
        global $wpdb;
        $days = self::days();
        $pending = ['events' => 0, 'leads' => 0];
        if ($days['events'] > 0) {
            $pending['events'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE created_at < %s', \Bepari\Analytics\Tracker::table(), self::cutoff($days['events'])));
        }
        if ($days['leads'] > 0) {
            $pending['leads'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE updated_at < %s', \Bepari\Leads\Repository::table(), self::cutoff($days['leads'])));
        }
        $last = get_option(self::OPTION);
        return [
            'days' => $days,
            'pending' => $pending,
            'last' => is_array($last) ? ['time' => (int) ($last['time'] ?? 0), 'events' => (int) ($last['events'] ?? 0), 'leads' => (int) ($last['leads'] ?? 0)] : null,
        ];
    }

    private static function cutoff(int $days): string {
        return wp_date('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    }
}
