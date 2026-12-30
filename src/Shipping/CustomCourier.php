<?php
/**
 * The shop's own couriers: any delivery service Bepari does not connect to, or the
 * shop's own rider. There can be several; the shop picks one for each order.
 * Nothing is sent anywhere: the shop hands the parcel over itself, and Bepari keeps
 * the name, the tracking code and the order's status.
 *
 * @package Bepari
 */

namespace Bepari\Shipping;

use Bepari\Options;

final class CustomCourier implements Courier {
    /** The setting they live under, and the id of the first one. */
    public const ID = 'custom';
    public const MAX = 20;

    public function __construct(private string $courier_id, private string $tracking = '') {
    }

    public function id(): string {
        return $this->courier_id;
    }

    public static function is_own(string $id): bool {
        return $id === self::ID || preg_match('/^own_[a-z0-9]{4,16}$/', $id) === 1;
    }

    /**
     * Every own courier, the removed ones too: their old orders still need the name.
     *
     * @return list<array{id:string,name:string,track_url:string,removed:bool}>
     */
    public static function all(): array {
        return self::stored((array) (Options::settings()['couriers'][self::ID] ?? []));
    }

    /** @return list<array{id:string,name:string,track_url:string,removed:bool}> The ones in use now. */
    public static function listed(): array {
        return array_values(array_filter(self::all(), static fn (array $row): bool => !$row['removed']));
    }

    public static function find(string $id): ?array {
        foreach (self::all() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    public static function name(string $id): string {
        return (string) (self::find($id)['name'] ?? '');
    }

    public function ready(): bool {
        $row = self::find($this->courier_id);
        return $row !== null && !$row['removed'] && !empty(Options::settings()['couriers'][self::ID]['enabled']);
    }

    public function book(array $order): array {
        if (!$this->ready()) {
            return ['error' => 'courier_not_ready'];
        }
        return ['ok' => true, 'consignment_id' => '', 'tracking_code' => self::clean_code($this->tracking)];
    }

    public static function clean_code(string $code): string {
        return bepari_clip(sanitize_text_field($code), 64);
    }

    /** The shop's tracking address, kept with its {code} mark; '' when it is no web address. */
    public static function clean_url(string $url): string {
        $url = trim($url);
        if ($url !== '' && !preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
            $url = 'https://' . $url;
        }
        if (!preg_match('~^https?://[^\s/]+\.~i', $url)) {
            return '';
        }
        // esc_url_raw() drops curly brackets.
        return str_replace('bpr-code-mark', '{code}', esc_url_raw(str_replace('{code}', 'bpr-code-mark', $url)));
    }

    /** Where the buyer follows the parcel; without {code} the address is the courier's own search page. */
    public static function track_link(string $id, string $code): string {
        return str_replace('{code}', rawurlencode($code), (string) (self::find($id)['track_url'] ?? ''));
    }

    /**
     * What the settings screen sent, made safe. A courier left out of the list is kept
     * as removed, and one added again under the same name is the same courier.
     *
     * @param mixed $input
     * @param mixed $current
     */
    public static function clean_setting($input, $current): array {
        $current = is_array($current) ? $current : [];
        $input = is_array($input) ? $input : [];
        $known = [];
        foreach (self::stored($current) as $row) {
            $known[$row['id']] = $row;
        }
        $list = [];
        $names = [];
        foreach (is_array($input['list'] ?? null) ? $input['list'] : array_values($known) as $row) {
            $name = is_array($row) ? bepari_clip(sanitize_text_field((string) ($row['name'] ?? '')), 40) : '';
            $key = self::name_key($name);
            if ($name === '' || !empty($row['removed']) || isset($names[$key]) || count($list) >= self::MAX) {
                continue;
            }
            $names[$key] = true;
            $id = (string) ($row['id'] ?? '');
            if (!isset($known[$id])) {
                $id = '';
                foreach ($known as $old) {
                    if ($old['removed'] && self::name_key($old['name']) === $key && !isset($list[$old['id']])) {
                        $id = $old['id'];
                        break;
                    }
                }
            }
            if ($id === '' || isset($list[$id])) {
                $id = 'own_' . strtolower(wp_generate_password(8, false));
            }
            $list[$id] = ['id' => $id, 'name' => $name, 'track_url' => self::clean_url((string) ($row['track_url'] ?? '')), 'removed' => false];
        }
        foreach ($known as $id => $row) {
            if (!isset($list[$id])) {
                $list[$id] = ['removed' => true] + $row;
            }
        }
        return [
            'enabled' => !empty($input === [] ? ($current['enabled'] ?? false) : ($input['enabled'] ?? false)),
            'list' => array_values($list),
        ];
    }

    private static function name_key(string $name): string {
        return function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name);
    }

    private static function stored(array $setting): array {
        $list = is_array($setting['list'] ?? null) ? $setting['list'] : [];
        // 0.6.9 kept a single courier.
        if ($list === [] && trim((string) ($setting['name'] ?? '')) !== '') {
            $list = [['id' => self::ID, 'name' => $setting['name'], 'track_url' => $setting['track_url'] ?? '']];
        }
        $rows = [];
        foreach ($list as $row) {
            if (is_array($row) && self::is_own((string) ($row['id'] ?? '')) && trim((string) ($row['name'] ?? '')) !== '') {
                $rows[] = [
                    'id' => (string) $row['id'],
                    'name' => trim((string) $row['name']),
                    'track_url' => (string) ($row['track_url'] ?? ''),
                    'removed' => !empty($row['removed']),
                ];
            }
        }
        return $rows;
    }
}
