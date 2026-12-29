<?php
/**
 * Books parcels with the configured courier.
 *
 * @package Bepari
 */

namespace Bepari\Shipping;

use Bepari\Options;
use Bepari\Orders\Repository as Orders;

final class Manager {
    public const NAMES = ['steadfast' => 'Steadfast', 'pathao' => 'Pathao', 'redx' => 'RedX'];

    /** The courier's name for people: the shop's own one goes by the name it was given. */
    public static function label(string $id): string {
        if ($id === CustomCourier::ID) {
            return CustomCourier::name();
        }
        return self::NAMES[$id] ?? $id;
    }

    /** @param string $tracking A tracking code typed by the shop; only its own courier uses it. */
    public function get(string $id, string $tracking = ''): ?Courier {
        return match ($id) {
            'steadfast' => new SteadfastCourier(),
            'pathao' => new PathaoCourier(),
            'redx' => new RedxCourier(),
            CustomCourier::ID => new CustomCourier($tracking),
            default => null,
        };
    }

    public function available(): array {
        $ready = [];
        foreach (['steadfast', 'pathao', 'redx', CustomCourier::ID] as $id) {
            $courier = $this->get($id);
            if ($courier && $courier->ready()) {
                $ready[] = $id;
            }
        }
        return $ready;
    }

    public function book(int $order_id, string $courier_id, bool $force = false, string $tracking = ''): array|\WP_Error {
        $order = Orders::find($order_id);
        if (!$order) {
            return new \WP_Error('bepari_not_found', 'Order not found.', ['status' => 404]);
        }
        $status = (string) ($order['status'] ?? '');
        if (in_array($status, ['cancelled', 'returned', 'delivered'], true)) {
            return new \WP_Error('bepari_not_bookable', 'This order cannot be booked.', ['status' => 409]);
        }
        if (!$force && !in_array($status, ['confirmed', 'paid'], true)) {
            return new \WP_Error('bepari_confirm_first', 'Confirm the order first.', ['status' => 409]);
        }
        if (!$force && ($order['consignment_id'] ?? '') !== '') {
            return new \WP_Error(
                'bepari_already_booked',
                sprintf('Already booked with %s.', self::label((string) $order['courier']) ?: 'courier'),
                ['status' => 409]
            );
        }
        $courier = $this->get($courier_id, $tracking);
        if (!$courier || !$courier->ready()) {
            return new \WP_Error('bepari_courier_not_ready', 'Courier is not configured.', ['status' => 400]);
        }
        $result = $courier->book($order);
        if (empty($result['ok'])) {
            \Bepari\Support\Failures::add('courier', (string) ($result['error'] ?? 'courier_failed'), [
                'order_id' => $order_id,
                'order' => (string) ($order['order_number'] ?? ''),
                'context' => $courier_id,
                'detail' => (string) ($result['raw'] ?? ''),
            ]);
            Orders::add_note($order_id, sprintf(
                'Booking with %s failed (%s): %s',
                $courier_id,
                (string) ($result['error'] ?? 'courier_failed'),
                bepari_clip((string) ($result['raw'] ?? ''), 300)
            ));
            return new \WP_Error('bepari_' . ($result['error'] ?? 'courier_failed'), 'Courier booking failed.', [
                'status' => 422,
                'raw' => $result['raw'] ?? '',
            ]);
        }
        \Bepari\Support\Failures::resolve('courier', $order_id);
        // Status change fires bepari_order_status_changed → Sms::order_shipped once.
        Orders::update($order_id, [
            'status' => 'shipped',
            'courier' => $courier_id,
            'consignment_id' => $result['consignment_id'] ?? '',
            'tracking_code' => $result['tracking_code'] ?? '',
            // No news comes from the shop's own courier.
            'courier_status' => $courier_id === CustomCourier::ID ? '' : 'booked',
        ], true, 'courier');
        $fresh = Orders::find($order_id);
        return Orders::detail($fresh ?: $order);
    }

    public static function public_status(): array {
        $settings = Options::settings();
        $secrets = Options::secrets();
        return [
            'available' => (new self())->available(),
            'couriers' => [
                'steadfast' => [
                    'enabled' => !empty($settings['couriers']['steadfast']['enabled']),
                    'ready' => (new SteadfastCourier())->ready(),
                    'has_keys' => ($secrets['steadfast_api_key'] ?? '') !== '' && ($secrets['steadfast_secret_key'] ?? '') !== '',
                ],
                'pathao' => [
                    'enabled' => !empty($settings['couriers']['pathao']['enabled']),
                    'ready' => (new PathaoCourier())->ready(),
                    'store_id' => (string) ($settings['couriers']['pathao']['store_id'] ?? ''),
                    'has_keys' => ($secrets['pathao_client_id'] ?? '') !== '',
                ],
                'redx' => [
                    'enabled' => !empty($settings['couriers']['redx']['enabled']),
                    'ready' => (new RedxCourier())->ready(),
                    'store_id' => (string) ($settings['couriers']['redx']['store_id'] ?? ''),
                    'has_keys' => ($secrets['redx_api_key'] ?? '') !== '',
                ],
                CustomCourier::ID => [
                    'enabled' => !empty($settings['couriers'][CustomCourier::ID]['enabled']),
                    'ready' => (new CustomCourier())->ready(),
                    'name' => CustomCourier::name(),
                ],
            ],
        ];
    }
}
