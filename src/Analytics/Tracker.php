<?php
/**
 * First-party page views, checkout starts, and order totals.
 *
 * @package Bepari
 */

namespace Bepari\Analytics;

use Bepari\Orders\Repository as Orders;

final class Tracker {
    /** Below this many visits a conversion rate is noise, so it is reported as null. */
    private const MIN_CONVERSION_VISITS = 30;

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'bepari_events';
    }

    public static function record(int $page_id, string $event, string $session, string $variant = ''): void {
        global $wpdb;
        if (!in_array($event, ['page_view', 'checkout_start', 'order_placed'], true)) {
            return;
        }
        $variant = in_array($variant, ['a', 'b'], true) ? $variant : '';
        $row = [
            'page_id' => $page_id,
            'event_name' => $event,
            'session_id' => bepari_clip($session, 64),
            'created_at' => current_time('mysql'),
        ];
        if (self::has_variant_column()) {
            $row['variant'] = $variant;
        }
        $wpdb->insert(self::table(), $row);
    }

    /**
     * Which sections a visit scrolled to. One row per visit and section, named "r:<section id>".
     * No personal data: only the anonymous visit id the page already uses for page views.
     *
     * @param array<int,string> $section_ids
     */
    public static function record_reach(int $page_id, string $session, array $section_ids): void {
        global $wpdb;
        $session = bepari_clip($session, 64);
        if ($session === '') {
            return;
        }
        $names = [];
        foreach (array_slice($section_ids, 0, 30) as $id) {
            $id = sanitize_key((string) $id);
            if ($id !== '' && strlen($id) <= 24) {
                $names['r:' . $id] = true;
            }
        }
        if ($names === []) {
            return;
        }
        $have = $wpdb->get_col($wpdb->prepare(
            'SELECT event_name FROM %i WHERE page_id = %d AND session_id = %s AND event_name LIKE %s',
            self::table(),
            $page_id,
            $session,
            'r:%'
        ));
        foreach (array_keys($names) as $name) {
            if (in_array($name, (array) $have, true)) {
                continue;
            }
            $wpdb->insert(self::table(), [
                'page_id' => $page_id,
                'event_name' => $name,
                'session_id' => $session,
                'created_at' => current_time('mysql'),
            ]);
        }
    }

    /**
     * Share of visits that reached each section of a page.
     *
     * @return array{visits:int,sections:array<string,array{sessions:int,percent:int}>}
     */
    public static function reach_report(int $page_id, int $days): array {
        global $wpdb;
        $days = in_array($days, [1, 7, 14, 30], true) ? $days : 7;
        $start = wp_date('Y-m-d 00:00:00', time() - ($days - 1) * DAY_IN_SECONDS);
        $table = self::table();
        $visits = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT session_id) FROM %i WHERE page_id = %d AND event_name = 'page_view' AND created_at >= %s AND session_id <> ''",
            $table,
            $page_id,
            $start
        ));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT event_name, COUNT(DISTINCT session_id) sessions FROM %i WHERE page_id = %d AND event_name LIKE %s AND created_at >= %s GROUP BY event_name',
            $table,
            $page_id,
            'r:%',
            $start
        ), ARRAY_A);
        $sections = [];
        foreach ((array) $rows as $row) {
            $sessions = (int) $row['sessions'];
            $sections[substr((string) $row['event_name'], 2)] = [
                'sessions' => $sessions,
                'percent' => $visits > 0 ? min(100, (int) round($sessions / $visits * 100)) : 0,
            ];
        }
        return ['visits' => $visits, 'sections' => $sections];
    }

    public static function ensure(int $page_id, string $event, string $session, string $variant = ''): void {
        global $wpdb;
        $session = bepari_clip($session, 64);
        if ($session === '' || !in_array($event, ['page_view', 'checkout_start', 'order_placed'], true)) {
            return;
        }
        $found = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE page_id = %d AND event_name = %s AND session_id = %s LIMIT 1',
            self::table(),
            $page_id,
            $event,
            $session
        ));
        if ($found) {
            return;
        }
        self::record($page_id, $event, $session, $variant);
    }

    private static function has_variant_column(): bool {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        global $wpdb;
        $has = (bool) $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', self::table(), 'variant'));
        return $has;
    }

    public static function report(int $days): array {
        $days = in_array($days, [1, 7, 14, 30], true) ? $days : 7;
        // wp_date() moves to the site's time zone itself, so it starts from plain UTC time.
        $now = time();
        $start = wp_date('Y-m-d 00:00:00', $now - ($days - 1) * DAY_IN_SECONDS);
        $today = wp_date('Y-m-d 00:00:00', $now);
        $prev_start = wp_date('Y-m-d 00:00:00', $now - (2 * $days - 1) * DAY_IN_SECONDS);
        $funnel = self::funnel($start);
        $prev = self::funnel_before($prev_start, $start);
        $today_totals = self::totals($today);
        $yesterday = self::totals_before(
            wp_date('Y-m-d 00:00:00', $now - DAY_IN_SECONDS),
            $today
        );

        return [
            'range' => $days,
            'today' => $today_totals,
            'funnel' => $funnel,
            'deltas' => [
                'orders' => self::pct_delta((float) $funnel['orders'], (float) $prev['orders']),
                'revenue' => self::pct_delta((float) $funnel['revenue'], (float) $prev['revenue']),
                'conversion' => self::pct_delta($funnel['conversion'], $prev['conversion']),
            ],
            'todayDeltas' => [
                'orders' => self::pct_delta((float) $today_totals['orders'], (float) $yesterday['orders']),
                'revenue' => self::pct_delta((float) $today_totals['revenue'], (float) $yesterday['revenue']),
                'conversion' => self::pct_delta($today_totals['conversion'], $yesterday['conversion']),
            ],
            'series' => self::series($start, $days),
            'topPages' => self::top_pages($start),
            'recentOrders' => Orders::query(['per_page' => 8, 'page' => 1])['orders'],
            'ab' => self::ab_split($start),
            'codReconcile' => self::cod_reconcile($start),
            'codOpen' => self::cod_open_balance(),
            'byDistrict' => self::ops_by('district_name', $start),
            'byPage' => self::ops_by_page($start),
            'byProduct' => self::by_product($start),
        ];
    }

    private static function pct_delta(?float $current, ?float $previous): ?int {
        if ($current === null || $previous === null || $previous <= 0) {
            return null;
        }
        return (int) round(($current - $previous) / $previous * 100);
    }

    private static function funnel_before(string $start, string $end): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) orders, COALESCE(SUM(total),0) revenue, SUM(CASE WHEN payment_method = %s THEN 1 ELSE 0 END) cod FROM %i WHERE created_at >= %s AND created_at < %s AND status IN (%s,%s,%s,%s,%s,%s,%s)',
            'cod',
            Orders::table(),
            $start,
            $end,
            ...Orders::COUNTABLE
        ), ARRAY_A);
        $orders = (int) ($row['orders'] ?? 0);
        $visits = self::stage_sessions_between('page_view', $start, $end);
        $buyers = self::buyer_sessions_between($start, $end);
        return [
            'orders' => $orders,
            'revenue' => (float) ($row['revenue'] ?? 0),
            'conversion' => self::conversion_rate($visits, $buyers),
        ];
    }

    private static function totals_before(string $start, string $end): array {
        return self::funnel_before($start, $end);
    }

    private static function stage_sessions_between(string $event, string $start, string $end): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM (SELECT session_id FROM %i WHERE event_name = %s AND created_at >= %s AND created_at < %s AND session_id <> %s'
            . ' UNION SELECT session_id FROM %i WHERE created_at >= %s AND created_at < %s AND session_id <> %s AND status IN (%s,%s,%s,%s,%s,%s,%s)) AS sessions',
            self::table(),
            $event,
            $start,
            $end,
            '',
            Orders::table(),
            $start,
            $end,
            '',
            ...Orders::COUNTABLE
        ));
    }

    private static function buyer_sessions_between(string $start, string $end): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT session_id) FROM %i WHERE created_at >= %s AND created_at < %s AND session_id <> %s AND status IN (%s,%s,%s,%s,%s,%s,%s)',
            Orders::table(),
            $start,
            $end,
            '',
            ...Orders::COUNTABLE
        ));
    }

    private static function cod_open_balance(): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) open_count,
                COALESCE(SUM(COALESCE(NULLIF(collect_amount, 0), total)), 0) unsettled
             FROM %i
             WHERE payment_method = 'cod'
               AND IFNULL(cod_settled, 0) = 0
               AND status IN ('confirmed','paid','shipped','delivered')",
            Orders::table()
        ), ARRAY_A);
        return [
            'unsettled' => (float) ($row['unsettled'] ?? 0),
            'open' => (int) ($row['open_count'] ?? 0),
        ];
    }

    private static function ops_by(string $column, string $start): array {
        global $wpdb;
        $allowed = ['district_name', 'upazila_name', 'division_name'];
        if (!in_array($column, $allowed, true)) {
            return [];
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT
                CASE WHEN %i = '' OR %i IS NULL THEN '—' ELSE %i END AS label,
                COUNT(*) placed,
                SUM(CASE WHEN status IN ('confirmed','paid','shipped','delivered') THEN 1 ELSE 0 END) confirmed,
                SUM(CASE WHEN status IN ('shipped','delivered','returned') THEN 1 ELSE 0 END) shipped,
                SUM(CASE WHEN status = 'returned' THEN 1 ELSE 0 END) returned
             FROM %i
             WHERE created_at >= %s AND status <> 'cancelled'
             GROUP BY label
             ORDER BY placed DESC
             LIMIT 12",
            $column,
            $column,
            $column,
            Orders::table(),
            $start
        ), ARRAY_A);
        $out = [];
        foreach ((array) $rows as $row) {
            $placed = (int) $row['placed'];
            $confirmed = (int) $row['confirmed'];
            $shipped = (int) $row['shipped'];
            $returned = (int) $row['returned'];
            $out[] = [
                'label' => (string) $row['label'],
                'placed' => $placed,
                'confirmed' => $confirmed,
                'returned' => $returned,
                'confirmRate' => $placed > 0 ? round($confirmed / $placed * 100, 1) : 0,
                'returnRate' => $shipped > 0 ? round($returned / $shipped * 100, 1) : 0,
            ];
        }
        return $out;
    }

    private static function ops_by_page(string $start): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT page_id,
                COUNT(*) placed,
                SUM(CASE WHEN status IN ('confirmed','paid','shipped','delivered') THEN 1 ELSE 0 END) confirmed,
                SUM(CASE WHEN status IN ('shipped','delivered','returned') THEN 1 ELSE 0 END) shipped,
                SUM(CASE WHEN status = 'returned' THEN 1 ELSE 0 END) returned
             FROM %i
             WHERE created_at >= %s AND status <> 'cancelled'
             GROUP BY page_id
             ORDER BY placed DESC
             LIMIT 12",
            Orders::table(),
            $start
        ), ARRAY_A);
        $out = [];
        foreach ((array) $rows as $row) {
            $id = (int) $row['page_id'];
            $post = get_post($id);
            $placed = (int) $row['placed'];
            $confirmed = (int) $row['confirmed'];
            $shipped = (int) $row['shipped'];
            $returned = (int) $row['returned'];
            $out[] = [
                'id' => $id,
                'title' => $post ? $post->post_title : '#' . $id,
                'placed' => $placed,
                'confirmed' => $confirmed,
                'returned' => $returned,
                'confirmRate' => $placed > 0 ? round($confirmed / $placed * 100, 1) : 0,
                'returnRate' => $shipped > 0 ? round($returned / $shipped * 100, 1) : 0,
            ];
        }
        return $out;
    }

    private static function ab_split(string $start): array {
        if (!self::has_variant_column()) {
            return ['a' => ['visits' => 0, 'orders' => 0], 'b' => ['visits' => 0, 'orders' => 0]];
        }
        global $wpdb;
        $out = ['a' => ['visits' => 0, 'orders' => 0], 'b' => ['visits' => 0, 'orders' => 0]];
        $visits = $wpdb->get_results($wpdb->prepare(
            "SELECT variant, COUNT(DISTINCT session_id) visits FROM %i WHERE event_name = 'page_view' AND created_at >= %s AND variant IN ('a','b') GROUP BY variant",
            self::table(),
            $start
        ), ARRAY_A);
        $orders = $wpdb->get_results($wpdb->prepare(
            "SELECT variant, COUNT(*) orders FROM %i WHERE created_at >= %s AND status <> 'cancelled' AND variant IN ('a','b') GROUP BY variant",
            Orders::table(),
            $start
        ), ARRAY_A);
        foreach ((array) $visits as $row) {
            $out[$row['variant']]['visits'] = (int) $row['visits'];
        }
        foreach ((array) $orders as $row) {
            $out[$row['variant']]['orders'] = (int) $row['orders'];
        }
        return $out;
    }

    private static function cod_reconcile(string $start): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) open_count,
                COALESCE(SUM(COALESCE(NULLIF(collect_amount, 0), total)),0) expected,
                COALESCE(SUM(CASE WHEN IFNULL(cod_settled, 0) = 1 THEN COALESCE(cod_received, NULLIF(collect_amount, 0), total) ELSE 0 END),0) received,
                COALESCE(SUM(CASE WHEN IFNULL(cod_settled, 0) = 0 THEN COALESCE(NULLIF(collect_amount, 0), total) ELSE 0 END),0) unsettled
             FROM %i
             WHERE payment_method = 'cod' AND created_at >= %s AND status IN ('shipped','delivered','paid','confirmed')",
            Orders::table(),
            $start
        ), ARRAY_A);
        return [
            'expected' => (float) ($row['expected'] ?? 0),
            'received' => (float) ($row['received'] ?? 0),
            'unsettled' => (float) ($row['unsettled'] ?? 0),
            'open' => (int) ($row['open_count'] ?? 0),
        ];
    }

    public static function page_counts(array $ids): array {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        $empty = [];
        foreach ($ids as $id) {
            $empty[$id] = ['visits' => 0, 'orders' => 0, 'buyers' => 0];
        }
        if ($ids === []) {
            return $empty;
        }
        // One query per kind for the whole list, one %d placeholder per page id.
        $visits = $wpdb->get_results($wpdb->prepare(
            "SELECT page_id, COUNT(*) visits FROM (
                SELECT page_id, session_id FROM %i WHERE event_name = 'page_view' AND session_id <> '' AND page_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")
                UNION SELECT page_id, session_id FROM %i WHERE status <> 'cancelled' AND session_id <> '' AND page_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')
             ) AS sessions GROUP BY page_id',
            self::table(),
            ...$ids,
            ...[Orders::table()],
            ...$ids
        ), ARRAY_A);
        $orders = $wpdb->get_results($wpdb->prepare(
            "SELECT page_id, COUNT(*) orders FROM %i WHERE status <> 'cancelled' AND page_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ') GROUP BY page_id',
            Orders::table(),
            ...$ids
        ), ARRAY_A);
        $buyers = $wpdb->get_results($wpdb->prepare(
            "SELECT page_id, COUNT(DISTINCT session_id) buyers FROM %i WHERE status <> 'cancelled' AND session_id <> '' AND page_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ') GROUP BY page_id',
            Orders::table(),
            ...$ids
        ), ARRAY_A);
        foreach ((array) $visits as $row) {
            $empty[(int) $row['page_id']]['visits'] = (int) $row['visits'];
        }
        foreach ((array) $orders as $row) {
            $empty[(int) $row['page_id']]['orders'] = (int) $row['orders'];
        }
        foreach ((array) $buyers as $row) {
            $empty[(int) $row['page_id']]['buyers'] = (int) $row['buyers'];
        }
        return $empty;
    }

    private static function totals(string $start): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) orders, COALESCE(SUM(total),0) revenue, SUM(CASE WHEN payment_method = %s THEN 1 ELSE 0 END) cod FROM %i WHERE created_at >= %s AND status IN (%s,%s,%s,%s,%s,%s,%s)',
            'cod',
            Orders::table(),
            $start,
            ...Orders::COUNTABLE
        ), ARRAY_A);
        $orders = (int) ($row['orders'] ?? 0);
        $visits = self::stage_sessions('page_view', $start);
        $buyers = self::buyer_sessions($start);
        return [
            'orders' => $orders,
            'revenue' => (float) ($row['revenue'] ?? 0),
            'visits' => $visits,
            'conversion' => self::conversion_rate($visits, $buyers),
            'codShare' => $orders > 0 ? round(((int) $row['cod']) / $orders * 100) : 0,
        ];
    }

    private static function funnel(string $start): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) orders, COALESCE(SUM(total),0) revenue, SUM(CASE WHEN payment_method = %s THEN 1 ELSE 0 END) cod FROM %i WHERE created_at >= %s AND status IN (%s,%s,%s,%s,%s,%s,%s)',
            'cod',
            Orders::table(),
            $start,
            ...Orders::COUNTABLE
        ), ARRAY_A);
        $orders = (int) ($row['orders'] ?? 0);
        $cod = (int) ($row['cod'] ?? 0);
        $visits = self::stage_sessions('page_view', $start);
        $buyers = self::buyer_sessions($start);
        return [
            'visits' => $visits,
            'checkouts' => self::stage_sessions('checkout_start', $start),
            'orders' => $orders,
            'revenue' => (float) ($row['revenue'] ?? 0),
            'cod' => $cod,
            'prepaid' => max(0, $orders - $cod),
            'conversion' => self::conversion_rate($visits, $buyers),
        ];
    }

    /** @return float|null Null when not enough visit volume. */
    private static function conversion_rate(int $visits, int $buyers): ?float {
        if ($visits < self::MIN_CONVERSION_VISITS) {
            return null;
        }
        return round($buyers / $visits * 100, 1);
    }

    private static function series(string $start, int $days): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT DATE(created_at) day, COUNT(*) orders, COALESCE(SUM(total),0) revenue FROM %i WHERE created_at >= %s AND status IN (%s,%s,%s,%s,%s,%s,%s) GROUP BY DATE(created_at)',
            Orders::table(),
            $start,
            ...Orders::COUNTABLE
        ), ARRAY_A);
        $map = [];
        foreach ((array) $rows as $row) {
            $map[$row['day']] = [
                'orders' => (int) $row['orders'],
                'revenue' => (float) $row['revenue'],
            ];
        }
        $series = [];
        $stamp = strtotime($start);
        for ($i = 0; $i < $days; $i++) {
            $day = wp_date('Y-m-d', $stamp + $i * DAY_IN_SECONDS);
            $series[] = [
                'date' => $day,
                'orders' => $map[$day]['orders'] ?? 0,
                'revenue' => $map[$day]['revenue'] ?? 0,
            ];
        }
        return $series;
    }

    private static function top_pages(string $start): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT page_id, COUNT(*) orders, COALESCE(SUM(total),0) revenue FROM %i WHERE created_at >= %s AND status IN (%s,%s,%s,%s,%s,%s,%s) GROUP BY page_id ORDER BY revenue DESC LIMIT 5',
            Orders::table(),
            $start,
            ...Orders::COUNTABLE
        ), ARRAY_A);
        $pages = [];
        foreach ((array) $rows as $row) {
            $id = (int) $row['page_id'];
            $post = get_post($id);
            $pages[] = [
                'id' => $id,
                'title' => $post ? $post->post_title : '#' . $id,
                'orders' => (int) $row['orders'],
                'revenue' => (float) $row['revenue'],
                'visits' => self::stage_sessions('page_view', $start, $id),
            ];
        }
        return $pages;
    }

    private static function stage_sessions(string $event, string $start, int $page_id = 0): int {
        global $wpdb;
        // A page id of 0 means every page.
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM (SELECT session_id FROM %i WHERE event_name = %s AND created_at >= %s AND session_id <> %s AND (%d = 0 OR page_id = %d)'
            . ' UNION SELECT session_id FROM %i WHERE created_at >= %s AND session_id <> %s AND (%d = 0 OR page_id = %d) AND status IN (%s,%s,%s,%s,%s,%s,%s)) AS sessions',
            self::table(),
            $event,
            $start,
            '',
            $page_id,
            $page_id,
            Orders::table(),
            $start,
            '',
            $page_id,
            $page_id,
            ...Orders::COUNTABLE
        ));
    }

    private static function buyer_sessions(string $start, int $page_id = 0): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT session_id) FROM %i WHERE created_at >= %s AND session_id <> %s AND (%d = 0 OR page_id = %d) AND status IN (%s,%s,%s,%s,%s,%s,%s)',
            Orders::table(),
            $start,
            '',
            $page_id,
            $page_id,
            ...Orders::COUNTABLE
        ));
    }

    /**
     * Sales by product, from the order lines: orders, pieces and money, how many
     * went as an add-on, each option's pieces, and for a page's main product its
     * page visits and conversion. Same orders as the funnel (countable statuses).
     *
     * @return list<array<string, mixed>>
     */
    public static function by_product(string $start, int $limit = 20): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT i.order_id, i.name, i.qty, i.price, i.product_id, i.variation_id, o.page_id,
                ((SELECT COALESCE(SUM(earlier.qty), 0) FROM %i earlier WHERE earlier.order_id = i.order_id AND earlier.id < i.id) < o.qty) AS is_main
             FROM %i i
             INNER JOIN %i o ON o.id = i.order_id
             WHERE o.created_at >= %s AND o.status IN (%s,%s,%s,%s,%s,%s,%s)',
            Orders::items_table(),
            Orders::items_table(),
            Orders::table(),
            $start,
            ...Orders::COUNTABLE
        ), ARRAY_A);

        $products = [];
        foreach ((array) $rows as $row) {
            $product_id = (int) $row['product_id'];
            // A custom product has no store id: it is that page's own product.
            $key = $product_id > 0 ? 'p' . $product_id : 'c' . (int) $row['page_id'] . ':' . $row['name'];
            if (!isset($products[$key])) {
                $products[$key] = [
                    'key' => $key,
                    'productId' => $product_id,
                    'pageId' => $product_id > 0 ? 0 : (int) $row['page_id'],
                    'name' => (string) $row['name'],
                    'orders' => [],
                    'units' => 0,
                    'revenue' => 0.0,
                    'addonUnits' => 0,
                    'mainOrders' => [],
                    'options' => [],
                ];
            }
            $qty = (int) $row['qty'];
            $products[$key]['orders'][(int) $row['order_id']] = true;
            $products[$key]['units'] += $qty;
            $products[$key]['revenue'] += $qty * (float) $row['price'];
            if ((int) $row['is_main'] === 1) {
                $products[$key]['mainOrders'][(int) $row['order_id']] = (int) $row['page_id'];
            } else {
                $products[$key]['addonUnits'] += $qty;
            }
            $variation_id = (int) $row['variation_id'];
            if ($variation_id > 0) {
                $products[$key]['options'][$variation_id] = ($products[$key]['options'][$variation_id] ?? 0) + $qty;
            }
        }

        $out = [];
        foreach ($products as $product) {
            // Visits: the pages where this product was the main product.
            $pages = array_unique(array_values($product['mainOrders']));
            $visits = 0;
            foreach ($pages as $page_id) {
                $visits += self::stage_sessions('page_view', $start, (int) $page_id);
            }
            $main_orders = count($product['mainOrders']);
            $name = $product['name'];
            $options = [];
            if ($product['productId'] > 0 && function_exists('wc_get_product')) {
                $wc = wc_get_product($product['productId']);
                if ($wc) {
                    $name = $wc->get_name();
                }
                foreach ($product['options'] as $variation_id => $units) {
                    $variation = wc_get_product((int) $variation_id);
                    $label = $variation instanceof \WC_Product_Variation ? wc_get_formatted_variation($variation, true, false, false) : '#' . $variation_id;
                    $options[] = ['id' => (int) $variation_id, 'label' => (string) $label, 'units' => (int) $units];
                }
                usort($options, static fn($a, $b) => $b['units'] <=> $a['units']);
            }
            $out[] = [
                'key' => $product['key'],
                'productId' => $product['productId'],
                'pageId' => $product['pageId'],
                'name' => $name,
                'orders' => count($product['orders']),
                'units' => $product['units'],
                'revenue' => round($product['revenue'], 2),
                'addonUnits' => $product['addonUnits'],
                'visits' => $visits,
                'conversion' => $pages !== [] ? self::conversion_rate($visits, $main_orders) : null,
                'options' => $options,
            ];
        }
        usort($out, static fn($a, $b) => $b['revenue'] <=> $a['revenue']);
        return array_slice($out, 0, max(1, $limit));
    }

    private static function status_sql(): string {
        return "'" . implode("','", Orders::COUNTABLE) . "'";
    }
}
