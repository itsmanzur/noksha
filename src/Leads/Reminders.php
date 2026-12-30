<?php
/**
 * One reminder SMS to a visitor who typed a phone number and left without
 * ordering, with a link back to the page.
 *
 * A scheduled task looks every ten minutes for leads that have waited long
 * enough. Each lead gets at most one SMS, only within a day of leaving, never
 * to a blocked number, and not when that phone has ordered since (on any page).
 * An order from a reminded lead counts as recovered on the Leads screen.
 *
 * @package Bepari
 */

namespace Bepari\Leads;

use Bepari\Fraud\Blacklist;
use Bepari\Notify\Sms;
use Bepari\Options;
use Bepari\Pages\Repository as Pages;

final class Reminders {
    public const HOOK = 'bepari_lead_reminders';
    public const DELAYS = [30, 60, 180];
    /** Leads older than this are left alone. */
    private const MAX_AGE = DAY_IN_SECONDS;
    private const BATCH = 100;
    /** Most reminder SMS in any 24 hours, so a flood of fake numbers cannot drain the SMS balance. */
    private const DAILY_CAP = 100;

    public static function register(): void {
        add_filter('cron_schedules', [self::class, 'schedule_interval']);
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', [self::class, 'ensure_scheduled']);
    }

    /** @param array<string, array<string, mixed>> $schedules */
    public static function schedule_interval(array $schedules): array {
        $schedules['bepari_ten_minutes'] = ['interval' => 10 * MINUTE_IN_SECONDS, 'display' => 'Every 10 minutes (Bepari)'];
        return $schedules;
    }

    /** The task runs only while the reminder SMS is switched on. */
    public static function ensure_scheduled(): void {
        $next = wp_next_scheduled(self::HOOK);
        if (self::enabled() && !$next) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'bepari_ten_minutes', self::HOOK);
        } elseif (!self::enabled() && $next) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    public static function enabled(): bool {
        $sms = Options::settings()['sms'];
        return !empty($sms['enabled']) && !empty($sms['events']['abandoned']['enabled']);
    }

    /** Minutes to wait after the visitor left. */
    public static function delay(): int {
        $delay = (int) (Options::settings()['sms']['reminder_delay'] ?? 60);
        return in_array($delay, self::DELAYS, true) ? $delay : 60;
    }

    /**
     * Send the reminders that are due.
     *
     * @return int How many were sent.
     */
    public static function run(): int {
        if (!self::enabled()) {
            return 0;
        }
        global $wpdb;
        $table = Repository::table();
        // wp_date() moves to the site's time zone itself, so it starts from plain UTC time.
        $now = time();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE converted = 0 AND reminded_at IS NULL AND reminder_skipped = 0 AND created_at <= %s AND created_at >= %s ORDER BY id LIMIT %d",
            wp_date('Y-m-d H:i:s', $now - self::delay() * MINUTE_IN_SECONDS),
            wp_date('Y-m-d H:i:s', $now - self::MAX_AGE),
            self::BATCH
        ), ARRAY_A);
        $sent = 0;
        $day_ago = wp_date('Y-m-d H:i:s', $now - DAY_IN_SECONDS);
        $cap = max(0, (int) apply_filters('bepari_reminder_daily_cap', self::DAILY_CAP));
        $sent_today = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE reminded_at >= %s",
            $day_ago
        ));
        foreach ((array) $rows as $lead) {
            if ($sent_today >= $cap) {
                break;
            }
            $phone = (string) $lead['phone'];
            // Only a real visit: the lead's session must have opened this page before the number came in.
            // A number posted straight to the API, with no visit behind it, gets no SMS.
            if (!self::had_visit($lead)) {
                self::skip((int) $lead['id']);
                continue;
            }
            // Ordered since (here or on another page): no reminder.
            if (\Bepari\Orders\Repository::phone_count($phone, (string) $lead['created_at']) > 0) {
                $wpdb->update($table, ['converted' => 1, 'updated_at' => current_time('mysql')], ['id' => (int) $lead['id']]);
                continue;
            }
            // One reminder per phone a day, however many pages it left a number on.
            $already = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE phone = %s AND reminded_at >= %s",
                $phone,
                $day_ago
            ));
            $message = $already > 0 || Blacklist::has($phone) ? null : self::message($lead);
            if ($message === null) {
                self::skip((int) $lead['id']);
                continue;
            }
            // Marked first, so a slow or failed send is never repeated.
            $wpdb->update($table, ['reminded_at' => current_time('mysql')], ['id' => (int) $lead['id']]);
            $sent_today++;
            if (Sms::send($phone, $message, ['context' => 'abandoned'])) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * No SMS for this lead. Kept apart from reminded_at, which means an SMS went
     * out: the daily cap, the Leads screen and the data export all read it.
     */
    private static function skip(int $lead_id): void {
        global $wpdb;
        $wpdb->update(Repository::table(), ['reminder_skipped' => 1], ['id' => $lead_id]);
    }

    /** Whether the lead's visit opened the page at least a few seconds before the number was typed. */
    private static function had_visit(array $lead): bool {
        $session = (string) ($lead['session_id'] ?? '');
        if (strlen($session) < 8) {
            return false;
        }
        global $wpdb;
        // updated_at moves with the session when the same number comes back on a new visit.
        // Both tables keep local time as text, so the 5 seconds are taken off in that same clock.
        $typed = strtotime((string) ($lead['updated_at'] ?? $lead['created_at']) . ' UTC');
        $before = gmdate('Y-m-d H:i:s', ($typed ?: time()) - 5);
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM %i WHERE page_id = %d AND session_id = %s AND event_name IN ('page_view', 'checkout_start') AND created_at <= %s LIMIT 1",
            \Bepari\Analytics\Tracker::table(),
            (int) $lead['page_id'],
            $session,
            $before
        ));
    }

    /** The reminder text for a lead, or null when its page is gone. */
    public static function message(array $lead): ?string {
        $page_id = (int) $lead['page_id'];
        $link = get_post_status($page_id) === 'publish' ? (string) get_permalink($page_id) : '';
        if ($link === '') {
            return null;
        }
        $doc = Pages::document($page_id);
        return Sms::message('abandoned', [
            'customer_name' => (string) $lead['name'],
            'phone' => (string) $lead['phone'],
            'language' => $doc['language'],
            'product_name' => (string) ($doc['offer']['productName'] ?? get_the_title($page_id)),
            // The order that follows shows where it came from.
            'page_link' => add_query_arg(['utm_source' => 'sms', 'utm_medium' => 'sms', 'utm_campaign' => 'recovery'], $link),
        ]);
    }

    /**
     * Orders that came from reminded leads, in the last days.
     *
     * @return array{orders:int,revenue:float,reminded:int}
     */
    public static function stats(int $days = 30): array {
        global $wpdb;
        $leads = Repository::table();
        $orders = \Bepari\Orders\Repository::table();
        $since = wp_date('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(o.total), 0) AS revenue
             FROM {$leads} l INNER JOIN {$orders} o ON o.id = l.order_id
             WHERE l.reminded_at IS NOT NULL AND l.reminded_at >= %s AND o.status NOT IN ('cancelled', 'fake')",
            $since
        ), ARRAY_A);
        $reminded = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$leads} WHERE reminded_at >= %s", $since));
        return [
            'orders' => (int) ($row['orders'] ?? 0),
            'revenue' => round((float) ($row['revenue'] ?? 0), 2),
            'reminded' => $reminded,
        ];
    }
}
