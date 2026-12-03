<?php
/**
 * What each ad really brought: orders by ad source, campaign and ad (from the
 * UTM tags the buyer arrived with), and how many of them were delivered,
 * returned or turned out fake.
 *
 * @package Noksha
 */

namespace Noksha\Analytics;

use Noksha\Orders\Repository as Orders;

final class AdResults {
    public const RANGES = [7, 14, 30, 90];

    /** Orders still on their way to an end. */
    private const OPEN = ['pending', 'awaiting_payment', 'no_answer', 'confirmed', 'paid', 'shipped'];

    /** Orders that never became a sale. */
    private const DROPPED = ['fake', 'cancelled'];

    /** What the seller spent on ads, as typed in: one entry per campaign and date span. */
    public const SPEND_OPTION = 'noksha_ad_spend';

    private const SPEND_KEEP = 500;

    /** Product costs and courier charges, for the profit. */
    public const COSTS_OPTION = 'noksha_profit_costs';

    /** utm_source spellings of one platform. */
    private const SOURCES = [
        'facebook' => ['facebook', 'fb', 'meta', 'instagram', 'ig', 'messenger', 'an', 'audience_network'],
        'tiktok' => ['tiktok', 'tt'],
        'google' => ['google', 'youtube', 'adwords', 'gads'],
    ];

    /**
     * @return array{range:int, totals:array<string, mixed>, sources:list<array<string, mixed>>, tagged:int}
     */
    public static function report(int $days): array {
        $days = in_array($days, self::RANGES, true) ? $days : 30;
        global $wpdb;
        $table = Orders::table();
        [$from, $to] = self::span($days);
        $start = $from . ' 00:00:00';
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, page_id, status, total, shipping, collect_amount, attribution FROM {$table} WHERE created_at >= %s ORDER BY id DESC LIMIT 20000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $start
        ), ARRAY_A);

        // What each finished order left after the product, the courier and the COD charge.
        $costs = self::costs();
        $items = self::items_of(array_map(static fn ($row) => (int) $row['id'], array_filter($rows, static fn ($row) => !in_array($row['status'], self::DROPPED, true))));
        $products = [];
        foreach ($rows as &$row) {
            $row['margin'] = 0.0;
            $row['missing'] = false;
            $lines = $items[(int) $row['id']] ?? [];
            if ($row['status'] === 'delivered') {
                $goods = 0.0;
                foreach ($lines as $line) {
                    $unit = self::unit_cost($line, (int) $row['page_id'], $costs);
                    if ($unit === null) {
                        $row['missing'] = true;
                    } else {
                        $goods += $unit * (int) $line['qty'];
                    }
                }
                $row['margin'] = (float) $row['total'] - $goods - $costs['delivered_fee'] - (float) $row['collect_amount'] * $costs['cod_percent'] / 100;
            } elseif ($row['status'] === 'returned') {
                $row['margin'] = -$costs['return_fee'];
            }
            foreach ($lines as $line) {
                $key = self::cost_key($line, (int) $row['page_id']);
                if (!isset($products[$key])) {
                    $products[$key] = [
                        'key' => $key,
                        'name' => (string) $line['name'],
                        'qty' => 0,
                        'cost' => isset($costs['items'][$key]) ? (float) $costs['items'][$key] : null,
                        'storeCost' => self::store_cost($line),
                        'price' => (float) $line['price'],
                    ];
                }
                $products[$key]['qty'] += (int) $line['qty'];
            }
        }
        unset($row);
        usort($products, static fn ($a, $b) => $b['qty'] <=> $a['qty']);

        $totals = self::blank();
        $sources = [];
        $tagged = 0;
        foreach ($rows as $row) {
            $attr = json_decode((string) ($row['attribution'] ?? ''), true);
            $attr = is_array($attr) ? $attr : [];
            $source = self::source($attr);
            $campaign = self::label($attr['utm_campaign'] ?? '');
            $ad = self::label($attr['utm_content'] ?? '');
            if ($campaign !== '') {
                $tagged++;
            }
            self::add($totals, $row);
            if (!isset($sources[$source])) {
                $sources[$source] = self::blank() + ['key' => $source, 'campaigns' => []];
            }
            self::add($sources[$source], $row);
            $campaigns = &$sources[$source]['campaigns'];
            if (!isset($campaigns[$campaign])) {
                $campaigns[$campaign] = self::blank() + ['name' => $campaign, 'ads' => []];
            }
            self::add($campaigns[$campaign], $row);
            if (!isset($campaigns[$campaign]['ads'][$ad])) {
                $campaigns[$campaign]['ads'][$ad] = self::blank() + ['name' => $ad];
            }
            self::add($campaigns[$campaign]['ads'][$ad], $row);
            unset($campaigns);
        }

        // Spend can come for a campaign with no orders in these days, too.
        $spend = self::spend_between($from, $to);
        foreach ($spend as $source => $by_campaign) {
            foreach (array_keys($by_campaign) as $campaign) {
                if (!isset($sources[$source])) {
                    $sources[$source] = self::blank() + ['key' => $source, 'campaigns' => []];
                }
                if (!isset($sources[$source]['campaigns'][$campaign])) {
                    $sources[$source]['campaigns'][$campaign] = self::blank() + ['name' => $campaign, 'ads' => []];
                }
            }
        }

        $out = [];
        foreach ($sources as $source) {
            $campaigns = [];
            foreach ($source['campaigns'] as $campaign) {
                $ads = array_map([self::class, 'finish'], array_values($campaign['ads']));
                usort($ads, [self::class, 'by_orders']);
                $campaign['ads'] = $ads;
                $campaign['spend'] = round((float) ($spend[$source['key']][$campaign['name']] ?? 0), 2);
                $source['spend'] += $campaign['spend'];
                $totals['spend'] += $campaign['spend'];
                $campaigns[] = self::finish($campaign);
            }
            usort($campaigns, [self::class, 'by_orders']);
            $source['campaigns'] = array_slice($campaigns, 0, 50);
            $out[] = self::finish($source);
        }
        usort($out, [self::class, 'by_orders']);

        return [
            'range' => $days,
            'from' => $from,
            'to' => $to,
            'totals' => self::finish($totals),
            'sources' => $out,
            // Every product sold, up to 500, so each can get its cost.
            'products' => array_slice($products, 0, 500),
            'fees' => [
                'deliveredFee' => $costs['delivered_fee'],
                'returnFee' => $costs['return_fee'],
                'codPercent' => $costs['cod_percent'],
            ],
            // Orders that came with a campaign name: without UTM tags there is little to split.
            'tagged' => $tagged,
        ];
    }

    /** facebook, tiktok, google, another utm_source, or "none" (direct or untagged). */
    public static function source(array $attr): string {
        $raw = strtolower(trim((string) ($attr['utm_source'] ?? '')));
        if ($raw !== '') {
            foreach (self::SOURCES as $key => $names) {
                if (in_array($raw, $names, true) || str_starts_with($raw, $key)) {
                    return $key;
                }
            }
            return substr(sanitize_key($raw), 0, 40) ?: 'none';
        }
        // A click id tells the platform even without UTM tags.
        if (!empty($attr['fbclid']) || !empty($attr['fbc'])) {
            return 'facebook';
        }
        if (!empty($attr['ttclid'])) {
            return 'tiktok';
        }
        if (!empty($attr['gclid'])) {
            return 'google';
        }
        return 'none';
    }

    private static function label($value): string {
        return noksha_clip(trim(sanitize_text_field((string) $value)), 120);
    }

    /** @return array{0:string, 1:string} The first and last day (site time) of the last $days days. */
    public static function span(int $days): array {
        return [wp_date('Y-m-d', time() - ($days - 1) * DAY_IN_SECONDS), wp_date('Y-m-d')];
    }

    /**
     * Saves what a campaign cost over the last $days days. Zero removes it.
     *
     * @return true|\WP_Error
     */
    public static function save_spend(string $source, string $campaign, float $amount, int $days) {
        $days = in_array($days, self::RANGES, true) ? $days : 30;
        $source = substr(sanitize_key($source), 0, 40);
        $campaign = self::label($campaign);
        if ($source === '' || $amount < 0 || $amount > 100000000) {
            return new \WP_Error('noksha_bad_spend', 'Check the amount.', ['status' => 400]);
        }
        [$from, $to] = self::span($days);
        $entries = self::entries();
        $key = md5($source . '|' . $campaign . '|' . $from . '|' . $to);
        if ($amount <= 0) {
            unset($entries[$key]);
        } else {
            $entries[$key] = ['source' => $source, 'campaign' => $campaign, 'amount' => round($amount, 2), 'from' => $from, 'to' => $to, 'saved' => time()];
        }
        if (count($entries) > self::SPEND_KEEP) {
            uasort($entries, static fn ($a, $b) => $b['saved'] <=> $a['saved']);
            $entries = array_slice($entries, 0, self::SPEND_KEEP, true);
        }
        update_option(self::SPEND_OPTION, $entries, false);
        return true;
    }

    /** @return array<string, array<string, mixed>> */
    private static function entries(): array {
        $stored = get_option(self::SPEND_OPTION, []);
        return is_array($stored) ? $stored : [];
    }

    /**
     * Spend that falls between two days, by source and campaign. An entry for
     * another span counts with the share of its days inside this one.
     *
     * @return array<string, array<string, float>>
     */
    private static function spend_between(string $from, string $to): array {
        $out = [];
        $start = strtotime($from . ' 00:00:00 UTC');
        $end = strtotime($to . ' 00:00:00 UTC');
        foreach (self::entries() as $entry) {
            $e_start = strtotime((string) $entry['from'] . ' 00:00:00 UTC');
            $e_end = strtotime((string) $entry['to'] . ' 00:00:00 UTC');
            if (!$e_start || !$e_end || $e_end < $start || $e_start > $end) {
                continue;
            }
            $days = (int) round(($e_end - $e_start) / DAY_IN_SECONDS) + 1;
            $inside = (int) round((min($end, $e_end) - max($start, $e_start)) / DAY_IN_SECONDS) + 1;
            $share = (float) $entry['amount'] * $inside / max(1, $days);
            $source = (string) $entry['source'];
            $campaign = (string) $entry['campaign'];
            $out[$source][$campaign] = ($out[$source][$campaign] ?? 0) + $share;
        }
        return $out;
    }

    /**
     * The seller's costs: per product (by cost_key), and the courier charges.
     *
     * @return array{items:array<string, float>, delivered_fee:float, return_fee:float, cod_percent:float}
     */
    public static function costs(): array {
        $stored = get_option(self::COSTS_OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        return [
            'items' => is_array($stored['items'] ?? null) ? array_map('floatval', $stored['items']) : [],
            'delivered_fee' => (float) ($stored['delivered_fee'] ?? 0),
            'return_fee' => (float) ($stored['return_fee'] ?? 0),
            'cod_percent' => (float) ($stored['cod_percent'] ?? 1),
        ];
    }

    /**
     * Saves product costs (an empty value forgets one) and the courier charges.
     *
     * @param array<string, mixed> $input {items: {key: cost|''}, deliveredFee, returnFee, codPercent}
     */
    public static function save_costs(array $input): array {
        $costs = self::costs();
        foreach ((array) ($input['items'] ?? []) as $key => $value) {
            $key = (string) $key;
            if (!preg_match('/^(p\d+|n\d+:[a-f0-9]{12})$/', $key)) {
                continue;
            }
            if ($value === '' || $value === null) {
                unset($costs['items'][$key]);
            } elseif (is_numeric($value) && (float) $value >= 0) {
                $costs['items'][$key] = round(min((float) $value, 100000000), 2);
            }
        }
        foreach (['deliveredFee' => 'delivered_fee', 'returnFee' => 'return_fee'] as $field => $name) {
            if (isset($input[$field]) && is_numeric($input[$field])) {
                $costs[$name] = round(max(0, min((float) $input[$field], 100000)), 2);
            }
        }
        if (isset($input['codPercent']) && is_numeric($input['codPercent'])) {
            $costs['cod_percent'] = round(max(0, min((float) $input['codPercent'], 20)), 2);
        }
        // Up to 2000 products; the oldest typed ones go first.
        $costs['items'] = array_slice($costs['items'], -2000, null, true);
        update_option(self::COSTS_OPTION, $costs, false);
        return $costs;
    }

    /** One product's key: a store product (or variation) by id, a written one by page and name. */
    public static function cost_key(array $line, int $page_id): string {
        $id = (int) ($line['variation_id'] ?? 0) ?: (int) ($line['product_id'] ?? 0);
        if ($id > 0) {
            return 'p' . $id;
        }
        return 'n' . $page_id . ':' . substr(md5(strtolower(trim((string) ($line['name'] ?? '')))), 0, 12);
    }

    /** The cost typed in Noksha, else WooCommerce's own cost (when that feature is on). */
    private static function unit_cost(array $line, int $page_id, array $costs): ?float {
        $key = self::cost_key($line, $page_id);
        if (isset($costs['items'][$key])) {
            return (float) $costs['items'][$key];
        }
        return self::store_cost($line);
    }

    /** WooCommerce's Cost of goods for a product, when the shop uses it. */
    private static function store_cost(array $line): ?float {
        $id = (int) ($line['variation_id'] ?? 0) ?: (int) ($line['product_id'] ?? 0);
        // Only when the shop turned on WooCommerce's Cost of goods: asking otherwise logs a notice.
        if ($id <= 0 || !function_exists('wc_get_product') || get_option('woocommerce_feature_cost_of_goods_sold_enabled') !== 'yes') {
            return null;
        }
        $product = wc_get_product($id);
        if (!$product) {
            return null;
        }
        $cost = null;
        if (method_exists($product, 'get_cogs_total_value')) {
            $cost = (float) $product->get_cogs_total_value();
        } elseif (method_exists($product, 'get_cogs_value')) {
            $cost = (float) $product->get_cogs_value();
        }
        return $cost !== null && $cost > 0 ? $cost : null;
    }

    /**
     * Order lines, by order.
     *
     * @param int[] $ids
     * @return array<int, list<array<string, mixed>>>
     */
    private static function items_of(array $ids): array {
        global $wpdb;
        $out = [];
        $table = Orders::items_table();
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $list = implode(',', array_map('intval', $chunk));
            $rows = $wpdb->get_results("SELECT order_id, name, qty, price, product_id, variation_id FROM {$table} WHERE order_id IN ({$list})", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ((array) $rows as $row) {
                $out[(int) $row['order_id']][] = $row;
            }
        }
        return $out;
    }

    /** @return array<string, int|float> */
    private static function blank(): array {
        return ['orders' => 0, 'dropped' => 0, 'open' => 0, 'delivered' => 0, 'returned' => 0, 'deliveredValue' => 0.0, 'returnedShipping' => 0.0, 'spend' => 0.0, 'margin' => 0.0, 'missingCost' => 0];
    }

    private static function add(array &$bucket, array $row): void {
        $status = (string) $row['status'];
        $bucket['orders']++;
        if (in_array($status, self::DROPPED, true)) {
            $bucket['dropped']++;
        } elseif ($status === 'delivered') {
            $bucket['delivered']++;
            $bucket['deliveredValue'] += (float) $row['total'];
            $bucket['margin'] += (float) ($row['margin'] ?? 0);
            $bucket['missingCost'] += !empty($row['missing']) ? 1 : 0;
        } elseif ($status === 'returned') {
            $bucket['returned']++;
            $bucket['margin'] += (float) ($row['margin'] ?? 0);
            // The delivery charge spent on a parcel that came back.
            $bucket['returnedShipping'] += (float) $row['shipping'];
        } elseif (in_array($status, self::OPEN, true)) {
            $bucket['open']++;
        }
    }

    /** Adds the rates. */
    private static function finish(array $bucket): array {
        $done = $bucket['delivered'] + $bucket['returned'];
        $bucket['deliveredValue'] = round((float) $bucket['deliveredValue'], 2);
        $bucket['returnedShipping'] = round((float) $bucket['returnedShipping'], 2);
        // Of the parcels that reached an end, how many the buyer took.
        $bucket['deliveryRate'] = $done > 0 ? round($bucket['delivered'] / $done * 100, 1) : null;
        // Of all orders, how many were fake or cancelled.
        $bucket['dropRate'] = $bucket['orders'] > 0 ? round($bucket['dropped'] / $bucket['orders'] * 100, 1) : null;
        $spend = round((float) ($bucket['spend'] ?? 0), 2);
        $bucket['spend'] = $spend;
        // What one order, and one delivered order, cost in ads.
        $bucket['costPerOrder'] = $spend > 0 && $bucket['orders'] > 0 ? round($spend / $bucket['orders'], 2) : null;
        $bucket['costPerDelivered'] = $spend > 0 && $bucket['delivered'] > 0 ? round($spend / $bucket['delivered'], 2) : null;
        // Taka from delivered orders for each taka spent on ads.
        $bucket['returnOnAds'] = $spend > 0 ? round($bucket['deliveredValue'] / $spend, 2) : null;
        // What is left of the finished orders after the products, courier, COD charge and ads.
        $bucket['margin'] = round((float) $bucket['margin'], 2);
        $bucket['profit'] = round((float) $bucket['margin'] - $spend, 2);
        // Enough finished parcels, all with a product cost, to tell profit from loss.
        $finished = $bucket['delivered'] + $bucket['returned'];
        $bucket['verdict'] = $finished < 3 || $bucket['missingCost'] > 0 ? null : ($bucket['profit'] < 0 ? 'loss' : 'profit');
        return $bucket;
    }

    private static function by_orders(array $a, array $b): int {
        return [$b['delivered'], $b['orders']] <=> [$a['delivered'], $a['orders']];
    }
}
